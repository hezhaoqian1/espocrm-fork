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
use Espo\Core\Exceptions\Error as EspoError;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\FileStorage\Manager as FileStorageManager;
use Espo\Core\Job\Job\Data as JobData;
use Espo\Core\Name\Field;
use Espo\Core\ORM\Repository\Option\SaveOption;
use Espo\Core\ORM\Type\FieldType;
use Espo\Core\Record\ServiceFactory as RecordServiceFactory;
use Espo\Entities\Attachment;
use Espo\Entities\Email;
use Espo\Entities\Import as ImportEntity;
use Espo\Entities\ImportEntity as ImportEntityEntity;
use Espo\Entities\ImportError;
use Espo\Entities\Job;
use Espo\Entities\Note;
use Espo\Entities\Role;
use Espo\Entities\Team;
use Espo\Entities\User;
use Espo\Modules\Crm\Entities\Account;
use Espo\Modules\Crm\Entities\Contact;
use Espo\Modules\Crm\Entities\DocumentFolder;
use Espo\Modules\Crm\Entities\KnowledgeBaseArticle;
use Espo\Modules\Crm\Entities\Meeting;
use Espo\Modules\Crm\Entities\TargetList;
use Espo\Modules\Crm\Entities\Task;
use Espo\ORM\Name\Attribute;
use Espo\ORM\Query\SelectBuilder as OrmSelectBuilder;
use Espo\Tools\Export\Factory as ExportFactory;
use Espo\Tools\Export\Params as ExportParams;
use Espo\Tools\Import\Import;
use Espo\Tools\Import\Jobs\RunIdle;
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
    public function testBlankDelimiterAndEmptyQuotedRowsDoNotTruncateImport(): void
    {
        $this->createImportUser();

        $csv =
            "name,description\n" .
            "Account 1,First\n" .
            "\n" .
            "Account 2,Second\n" .
            ",\n" .
            "Account 3,Third\n" .
            "\"\",\"\"\n" .
            "Account 4,Fourth\n";

        $result = $this->runAccountImport($csv, ['name', 'description']);

        $this->assertEquals(4, $result->getCountCreated());
        $this->assertEquals(0, $result->getCountError());

        $importId = $result->getId();
        $this->assertNotNull($importId);

        $importRecord = $this->getEntityManager()
            ->getRDBRepositoryByClass(ImportEntity::class)
            ->getById($importId);

        $this->assertNotNull($importRecord);
        $this->assertEquals(ImportEntity::STATUS_COMPLETE, $importRecord->get('status'));

        $this->assertEquals('First', $this->findAccount('Account 1')?->getDescription());
        $this->assertEquals('Second', $this->findAccount('Account 2')?->getDescription());
        $this->assertEquals('Third', $this->findAccount('Account 3')?->getDescription());
        $this->assertEquals('Fourth', $this->findAccount('Account 4')?->getDescription());
    }

    /**
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testSingleColumnCsvWithBlankLinesAndTrailingNewline(): void
    {
        $this->createImportUser();

        $csv = "name\nAcme\n\nBeta\n\n";

        $result = $this->runAccountImport($csv, ['name']);

        $this->assertEquals(2, $result->getCountCreated());
        $this->assertEquals(0, $result->getCountError());
        $this->assertNotNull($this->findAccount('Acme'));
        $this->assertNotNull($this->findAccount('Beta'));
    }

    /**
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testExportErrorsRowIndexAlignmentAfterEmptyRows(): void
    {
        $this->createImportUser();

        $csv =
            "name,website\n" .
            "Acme,https://example.com\n" .
            "\n" .
            ",\n" .
            "\"\",\"\"\n" .
            "Bad Row,not a url\n" .
            "Beta,https://example.org\n";

        $result = $this->runAccountImport($csv, ['name', 'website']);

        $this->assertEquals(2, $result->getCountCreated());
        $this->assertEquals(1, $result->getCountError());
        $this->assertNotNull($this->findAccount('Acme'));
        $this->assertNotNull($this->findAccount('Beta'));
        $this->assertNull($this->findAccount('Bad Row'));

        $importId = $result->getId();
        $this->assertNotNull($importId);

        $service = $this->getInjectableFactory()->create(ImportService::class);
        $exportAttachmentId = $service->exportErrors($importId);

        $this->assertNotNull($exportAttachmentId);

        $exportAttachment = $this->getEntityManager()
            ->getRDBRepositoryByClass(Attachment::class)
            ->getById($exportAttachmentId);

        $this->assertNotNull($exportAttachment);

        /** @var FileStorageManager $fileStorageManager */
        $fileStorageManager = $this->getContainer()->get('fileStorageManager');

        $exportedContents = $fileStorageManager->getContents($exportAttachment);

        $this->assertEquals(
            "name,website\nBad Row,not a url\n",
            $exportedContents
        );
    }

    /**
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testUpdateClearsTrailingEmptyColumn(): void
    {
        $this->createUser('test', [
            Role::FIELD_DATA => [
                'Import' => true,
                Account::ENTITY_TYPE => [
                    Table::ACTION_CREATE => Table::LEVEL_YES,
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_EDIT => Table::LEVEL_ALL,
                ],
            ],
        ]);

        $this->authenticate('test');

        $em = $this->getEntityManager();

        $account1 = $em->getRDBRepositoryByClass(Account::class)->getNew();
        $account1->setMultiple([
            'name' => 'Account 1',
            'billingAddressCity' => 'Old City',
            'description' => 'Old Desc',
        ]);
        $em->saveEntity($account1);

        $account2 = $em->getRDBRepositoryByClass(Account::class)->getNew();
        $account2->setMultiple([
            'name' => 'Account 2',
            'billingAddressCity' => 'Keep City',
            'description' => 'Old Desc 2',
        ]);
        $em->saveEntity($account2);

        $id1 = $account1->getId();
        $id2 = $account2->getId();

        // Row 1 clears two trailing empty columns with trailing LF;
        // Row 2 clears one trailing empty column at EOF without trailing LF.
        $csv =
            "id,name,billingAddressCity,description\n" .
            "{$id1},Account 1,,\n" .
            "{$id2},Account 2,Keep City,";

        $result = $this->runAccountImport(
            $csv,
            ['id', 'name', 'billingAddressCity', 'description'],
            Params::create()
                ->withAction(Params::ACTION_UPDATE)
                ->withHeaderRow()
                ->withUpdateBy([0])
        );

        $this->assertEquals(2, $result->getCountUpdated());
        $this->assertEquals(0, $result->getCountError());

        $reloaded1 = $em->getRDBRepositoryByClass(Account::class)->getById($id1);
        $this->assertNotNull($reloaded1);
        $this->assertEquals('Account 1', $reloaded1->getName());
        $this->assertNull($reloaded1->get('billingAddressCity'));
        $this->assertNull($reloaded1->get('description'));

        $reloaded2 = $em->getRDBRepositoryByClass(Account::class)->getById($id2);
        $this->assertNotNull($reloaded2);
        $this->assertEquals('Account 2', $reloaded2->getName());
        $this->assertEquals('Keep City', $reloaded2->get('billingAddressCity'));
        $this->assertNull($reloaded2->get('description'));
    }

    /**
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testZeroFirstColumnRowIsNotSkipped(): void
    {
        $this->createImportUser();

        $csv =
            "name,description\n" .
            "0,\n" .
            "After Zero,Ok\n";

        $result = $this->runAccountImport($csv, ['name', 'description']);

        $this->assertEquals(2, $result->getCountCreated());
        $this->assertEquals(0, $result->getCountError());

        $zeroAccount = $this->findAccount('0');
        $this->assertNotNull($zeroAccount);
        $this->assertNull($zeroAccount->getDescription());

        $afterZero = $this->findAccount('After Zero');
        $this->assertNotNull($afterZero);
        $this->assertEquals('Ok', $afterZero->getDescription());

        // Short 1-column row with '0' in a multi-column import must also not be skipped.
        $shortRowResult = $this->runAccountImport("name,description\n0\n", ['name', 'description']);
        $this->assertEquals(1, $shortRowResult->getCountCreated());
        $this->assertEquals(0, $shortRowResult->getCountError());
    }

    /**
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testMultibyteUtf8VarcharTruncation(): void
    {
        $this->createImportUser();

        $nameSplitCjk = 'a' . str_repeat('中', 255);
        $citySplitCjk = 'b' . str_repeat('中', 120);

        $namePureCjk = str_repeat('中', 260);
        $cityValid = 'Tokyo';

        $nameSplitEmoji = 'x' . str_repeat('😀', 255);
        $citySplitEmoji = 'y' . str_repeat('😀', 120);

        $csv =
            "name,billingAddressCity\n" .
            "{$nameSplitCjk},{$citySplitCjk}\n" .
            "{$namePureCjk},{$cityValid}\n" .
            "{$nameSplitEmoji},{$citySplitEmoji}\n";

        $result = $this->runAccountImport($csv, ['name', 'billingAddressCity']);

        $this->assertEquals(3, $result->getCountCreated());
        $this->assertEquals(0, $result->getCountError());

        // Account.name maxLength = 249, Account.billingAddressCity maxLength = 100.
        $expectedName1 = 'a' . str_repeat('中', 248);
        $expectedCity1 = 'b' . str_repeat('中', 99);

        $account1 = $this->findAccount($expectedName1);
        $this->assertNotNull($account1);
        $this->assertEquals(249, mb_strlen((string) $account1->getName(), 'UTF-8'));
        $this->assertTrue(mb_check_encoding((string) $account1->getName(), 'UTF-8'));
        $this->assertEquals($expectedCity1, $account1->get('billingAddressCity'));
        $this->assertEquals(100, mb_strlen((string) $account1->get('billingAddressCity'), 'UTF-8'));
        $this->assertTrue(mb_check_encoding((string) $account1->get('billingAddressCity'), 'UTF-8'));

        $expectedName2 = str_repeat('中', 249);

        $account2 = $this->findAccount($expectedName2);
        $this->assertNotNull($account2);
        $this->assertEquals(249, mb_strlen((string) $account2->getName(), 'UTF-8'));
        $this->assertTrue(mb_check_encoding((string) $account2->getName(), 'UTF-8'));
        $this->assertEquals($cityValid, $account2->get('billingAddressCity'));

        $expectedName3 = 'x' . str_repeat('😀', 248);
        $expectedCity3 = 'y' . str_repeat('😀', 99);

        $account3 = $this->findAccount($expectedName3);
        $this->assertNotNull($account3);
        $this->assertEquals(249, mb_strlen((string) $account3->getName(), 'UTF-8'));
        $this->assertTrue(mb_check_encoding((string) $account3->getName(), 'UTF-8'));
        $this->assertEquals($expectedCity3, $account3->get('billingAddressCity'));
        $this->assertEquals(100, mb_strlen((string) $account3->get('billingAddressCity'), 'UTF-8'));
        $this->assertTrue(mb_check_encoding((string) $account3->get('billingAddressCity'), 'UTF-8'));
    }

    /**
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testQuotedCellsStartingWithNewlineDelimiterOrEscapedQuote(): void
    {
        $this->createImportUser();

        $csv =
            "name,description,billingAddressCity\n" .
            '"""quoted"""' . ",\"\nLine2\",\",val\"\n" .
            '",leadingComma","""hello""",""""' . "\n";

        $warnings = [];

        set_error_handler(
            static function (int $severity, string $message, string $file, int $line) use (&$warnings): bool {
                $warnings[] = "{$severity}: {$message} ({$file}:{$line})";

                return true;
            }
        );

        try {
            $result = $this->runAccountImport($csv, ['name', 'description', 'billingAddressCity']);
        } finally {
            restore_error_handler();
        }

        $this->assertSame([], $warnings, 'Unexpected PHP warnings during CSV import: ' . implode('; ', $warnings));
        $this->assertEquals(2, $result->getCountCreated());
        $this->assertEquals(0, $result->getCountError());

        $account1 = $this->findAccount('"quoted"');
        $this->assertNotNull($account1);
        $this->assertEquals("\nLine2", $account1->getDescription());
        $this->assertEquals(',val', $account1->get('billingAddressCity'));

        $account2 = $this->findAccount(',leadingComma');
        $this->assertNotNull($account2);
        $this->assertEquals('"hello"', $account2->getDescription());
        $this->assertEquals('"', $account2->get('billingAddressCity'));
    }

    /**
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testCsvEdgeCasesDelimitersLineEndingsAndEmptyOnlyFile(): void
    {
        $this->createImportUser();

        // CRLF + CR line endings, multiline quoted blank line, inner quote in unquoted cell,
        // backslash before closing quote.
        $csv =
            "name,description\r\n" .
            "\"Multi\r\n\r\nLine\",\"Desc 1\"\r\n" .
            "\r\n" .
            "12\" Monitor,\"C:\\path\\\"\r" .
            ",\r" .
            "After CR,Ok\r\n";

        $result = $this->runAccountImport($csv, ['name', 'description']);

        $this->assertEquals(3, $result->getCountCreated());
        $this->assertEquals(0, $result->getCountError());

        $this->assertEquals('Desc 1', $this->findAccount("Multi\n\nLine")?->getDescription());
        $this->assertEquals('C:\\path\\', $this->findAccount('12" Monitor')?->getDescription());
        $this->assertEquals('Ok', $this->findAccount('After CR')?->getDescription());

        // Tab delimiter + single-quote text qualifier with blank line and escaped quotes.
        $tsv =
            "name\tdescription\n" .
            "'''SingleQuoted'''\t'\nTabLine2'\n" .
            "\n" .
            "\t\n" .
            "TabRow2\t\n";

        $tsvResult = $this->runAccountImport(
            $tsv,
            ['name', 'description'],
            Params::create()
                ->withHeaderRow()
                ->withSkipDuplicateChecking()
                ->withDelimiter('\t')
                ->withTextQualifier("'")
        );

        $this->assertEquals(2, $tsvResult->getCountCreated());
        $this->assertEquals(0, $tsvResult->getCountError());
        $this->assertEquals("\nTabLine2", $this->findAccount("'SingleQuoted'")?->getDescription());
        $this->assertNotNull($this->findAccount('TabRow2'));

        // Empty-only CSV (blank, delimiter-only, empty-quoted) completes cleanly with 0 records and 0 errors.
        $emptyOnlyResult = $this->runAccountImport(
            "\n,\n\"\",\"\"\n",
            ['name', 'description'],
            Params::create()->withSkipDuplicateChecking()
        );

        $this->assertEquals(0, $emptyOnlyResult->getCountCreated());
        $this->assertEquals(0, $emptyOnlyResult->getCountError());

        // Empty string delimiter and text qualifier fall back cleanly to defaults.
        $fallbackResult = $this->runAccountImport(
            "name,description\nFallback Row,Works\n",
            ['name', 'description'],
            Params::create()
                ->withHeaderRow()
                ->withSkipDuplicateChecking()
                ->withDelimiter('')
                ->withTextQualifier('')
        );

        $this->assertEquals(1, $fallbackResult->getCountCreated());
        $this->assertEquals('Works', $this->findAccount('Fallback Row')?->getDescription());

        // Invalid multi-character delimiter throws Espo Error (not uncaught ValueError).
        try {
            $this->runAccountImport(
                "name,description\nBadDelim,Val\n",
                ['name', 'description'],
                Params::create()->withHeaderRow()->withDelimiter('::')
            );
            $this->fail('Expected Espo Error for invalid delimiter.');
        } catch (EspoError $e) {
            $this->assertStringContainsString('Invalid delimiter', $e->getMessage());
        }

        // Invalid multi-character text qualifier throws Espo Error (not uncaught ValueError).
        try {
            $this->runAccountImport(
                "name,description\nBadQual,Val\n",
                ['name', 'description'],
                Params::create()->withHeaderRow()->withTextQualifier('""')
            );
            $this->fail('Expected Espo Error for invalid text qualifier.');
        } catch (EspoError $e) {
            $this->assertStringContainsString('Invalid text qualifier', $e->getMessage());
        }
    }

    /**
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testMalformedQuotesAndLeadingEmptyCell(): void
    {
        $this->createImportUser();

        // Leading empty cell: ",LeadingEmpty" -> ['', 'LeadingEmpty'].
        $leadingEmptyResult = $this->runAccountImport(
            "description,name\n,LeadingEmpty\n",
            ['description', 'name']
        );

        $this->assertEquals(1, $leadingEmptyResult->getCountCreated());
        $this->assertEquals(0, $leadingEmptyResult->getCountError());

        $leadingAccount = $this->findAccount('LeadingEmpty');
        $this->assertNotNull($leadingAccount);
        $this->assertNull($leadingAccount->getDescription());

        // Unclosed quote at EOF must terminate cleanly without hanging or PHP warnings.
        $unclosedResult = $this->runAccountImport(
            "name,description\n\"Unclosed,value",
            ['name', 'description']
        );

        $this->assertEquals(1, $unclosedResult->getCountCreated());
        $this->assertEquals(0, $unclosedResult->getCountError());

        $unclosedAccount = $this->findAccount('Unclosed,value');
        $this->assertNotNull($unclosedAccount);
        $this->assertNull($unclosedAccount->getDescription());

        // Solitary unclosed quote at EOF yields an empty row and terminates cleanly.
        $solitaryQuoteResult = $this->runAccountImport(
            '"',
            ['name'],
            Params::create()->withSkipDuplicateChecking()
        );

        $this->assertEquals(0, $solitaryQuoteResult->getCountCreated());
        $this->assertEquals(0, $solitaryQuoteResult->getCountError());

        // Stray characters after closing quote before separator, newline, and EOF.
        $strayResult = $this->runAccountImport(
            "name,description\n\"Foo\"Bar,Desc 1\n\"Baz\"Qux\"Quux\",\"End\"Tail",
            ['name', 'description']
        );

        $this->assertEquals(2, $strayResult->getCountCreated());
        $this->assertEquals(0, $strayResult->getCountError());

        $this->assertEquals('Desc 1', $this->findAccount('FooBar')?->getDescription());
        $this->assertEquals('EndTail', $this->findAccount('BazQux"Quux"')?->getDescription());
    }

    /**
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testLocaleIndependentUtf8CsvParsing(): void
    {
        $this->createImportUser();

        $csv =
            "name,billingAddressCity,description\n" .
            "表,能,申\n" .
            "€100,—dash,“smartquotes”\n" .
            "\"中文,测试\",City,\"😀表情\"\n";

        $previousLocale = setlocale(LC_CTYPE, '0');

        $localesToTest = ['Chinese_China.936', 'Japanese_Japan.932'];
        $testedAny = false;

        try {
            foreach ($localesToTest as $locale) {
                if (setlocale(LC_CTYPE, $locale) === false) {
                    continue;
                }

                $testedAny = true;

                $result = $this->runAccountImport(
                    $csv,
                    ['name', 'billingAddressCity', 'description']
                );

                $this->assertEquals(3, $result->getCountCreated(), "Locale {$locale}: countCreated");
                $this->assertEquals(0, $result->getCountError(), "Locale {$locale}: countError");

                $acc1 = $this->findAccount('表');
                $this->assertNotNull($acc1, "Locale {$locale}: account '表' missing");
                $this->assertEquals('能', $acc1->get('billingAddressCity'));
                $this->assertEquals('申', $acc1->getDescription());

                $acc2 = $this->findAccount('€100');
                $this->assertNotNull($acc2, "Locale {$locale}: account '€100' missing");
                $this->assertEquals('—dash', $acc2->get('billingAddressCity'));
                $this->assertEquals('“smartquotes”', $acc2->getDescription());

                $acc3 = $this->findAccount('中文,测试');
                $this->assertNotNull($acc3, "Locale {$locale}: account '中文,测试' missing");
                $this->assertEquals('City', $acc3->get('billingAddressCity'));
                $this->assertEquals('😀表情', $acc3->getDescription());

                // Remove created accounts so the next locale iteration verifies fresh DB rows.
                $em = $this->getEntityManager();
                $em->removeEntity($acc1);
                $em->removeEntity($acc2);
                $em->removeEntity($acc3);
            }
        } finally {
            if (is_string($previousLocale)) {
                setlocale(LC_CTYPE, $previousLocale);
            }
        }

        if (!$testedAny) {
            $result = $this->runAccountImport(
                $csv,
                ['name', 'billingAddressCity', 'description']
            );

            $this->assertEquals(3, $result->getCountCreated());
            $this->assertEquals(0, $result->getCountError());
            $this->assertEquals('能', $this->findAccount('表')?->get('billingAddressCity'));
            $this->assertEquals('😀表情', $this->findAccount('中文,测试')?->getDescription());
        }
    }

    /**
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testLeadingWhitespaceBeforeQuotesPreservedRfc4180(): void
    {
        $this->createImportUser();

        $csv =
            "name,description\n" .
            " \"Acme\" Corp,First\n" .
            " \"hello\",Second\n" .
            "\t\"tabQuote\",Third\n";

        $result = $this->runAccountImport($csv, ['name', 'description']);

        $this->assertEquals(3, $result->getCountCreated());
        $this->assertEquals(0, $result->getCountError());

        $this->assertEquals('First', $this->findAccount(' "Acme" Corp')?->getDescription());
        $this->assertEquals('Second', $this->findAccount(' "hello"')?->getDescription());
        $this->assertEquals('Third', $this->findAccount("\t\"tabQuote\"")?->getDescription());
    }

    /**
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testSingleByteZeroContentsWithoutHeaderOrNewline(): void
    {
        $this->createImportUser();

        $result = $this->runAccountImport(
            '0',
            ['name'],
            Params::create()
                ->withHeaderRow(false)
                ->withSkipDuplicateChecking()
        );

        $this->assertEquals(1, $result->getCountCreated());
        $this->assertEquals(0, $result->getCountError());
        $this->assertNotNull($this->findAccount('0'));
    }

    /**
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testUtf8BomExcelCsvHandling(): void
    {
        $this->createImportUser();

        // 1. Headered CSV with UTF-8 BOM + multi-line quoted header must stay 1 header row.
        $res1 = $this->runAccountImport(
            "\xEF\xBB\xBF\"Account\nName\",Description\nBom Header Ok,First\n",
            ['name', 'description']
        );

        $this->assertEquals(1, $res1->getCountCreated());
        $this->assertEquals(0, $res1->getCountError());
        $this->assertEquals('First', $this->findAccount('Bom Header Ok')?->getDescription());
        $this->assertNull($this->findAccount('Name"'));

        // 2. Headerless CSV with UTF-8 BOM + quoted cell.
        $res2 = $this->runAccountImport(
            "\xEF\xBB\xBF\"Bom Quoted\",Second\n",
            ['name', 'description'],
            Params::create()->withHeaderRow(false)->withSkipDuplicateChecking()
        );

        $this->assertEquals(1, $res2->getCountCreated());
        $this->assertEquals('Second', $this->findAccount('Bom Quoted')?->getDescription());

        // 3. Headerless CSV with UTF-8 BOM + '0,'.
        $res3 = $this->runAccountImport(
            "\xEF\xBB\xBF0,\n",
            ['name', 'description'],
            Params::create()->withHeaderRow(false)->withSkipDuplicateChecking()
        );

        $this->assertEquals(1, $res3->getCountCreated());
        $this->assertNotNull($this->findAccount('0'));

        // 4. Headerless CSV with UTF-8 BOM + leading blank line must skip blank line.
        $res4 = $this->runAccountImport(
            "\xEF\xBB\xBF\nAfter Bom Blank,Third\n",
            ['name', 'description'],
            Params::create()->withHeaderRow(false)->withSkipDuplicateChecking()
        );

        $this->assertEquals(1, $res4->getCountCreated());
        $this->assertEquals('Third', $this->findAccount('After Bom Blank')?->getDescription());

        // 5. BOM-only file completes cleanly with 0 records and 0 errors.
        $res5 = $this->runAccountImport(
            "\xEF\xBB\xBF",
            ['name'],
            Params::create()->withHeaderRow(false)->withSkipDuplicateChecking()
        );

        $this->assertEquals(0, $res5->getCountCreated());
        $this->assertEquals(0, $res5->getCountError());
    }

    /**
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testInvalidDelimiterAndQualifierCombinations(): void
    {
        $this->createImportUser();

        $invalidParamsList = [
            [Params::create()->withHeaderRow()->withDelimiter("\n"), 'Invalid delimiter'],
            [Params::create()->withHeaderRow()->withDelimiter("\r"), 'Invalid delimiter'],
            [Params::create()->withHeaderRow()->withTextQualifier("\n"), 'Invalid text qualifier'],
            [Params::create()->withHeaderRow()->withTextQualifier("\r"), 'Invalid text qualifier'],
            [
                Params::create()->withHeaderRow()->withDelimiter('"')->withTextQualifier('"'),
                'cannot be the same',
            ],
        ];

        foreach ($invalidParamsList as [$params, $expectedMessage]) {
            try {
                $this->runAccountImport(
                    "name,description\nAcme,Ok\n",
                    ['name', 'description'],
                    $params
                );
                $this->fail("Expected Espo Error containing '{$expectedMessage}'.");
            } catch (EspoError $e) {
                $this->assertStringContainsString($expectedMessage, $e->getMessage());
            }
        }
    }

    /**
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testResumeStartFromLastIndexAcrossEmptyRows(): void
    {
        $this->createImportUser();

        $em = $this->getEntityManager();

        $csv =
            "name,description\n" .
            "Account 1,First\n" .
            "\n" .
            ",\n" .
            "\"\",\"\"\n" .
            "Account 2,Second\n";

        $attachment = $em->getRDBRepositoryByClass(Attachment::class)->getNew();
        $attachment
            ->setName('resume.csv')
            ->setType('text/csv')
            ->setRole(Import::FILE_ROLE)
            ->setContents($csv);
        $em->saveEntity($attachment);

        $params = Params::create()
            ->withHeaderRow()
            ->withSkipDuplicateChecking()
            ->withManualMode();

        $initialResult = $this->getInjectableFactory()
            ->create(Import::class)
            ->setEntityType(Account::ENTITY_TYPE)
            ->setParams($params)
            ->setAttachmentId($attachment->getId())
            ->setAttributeList(['name', 'description'])
            ->run();

        $importId = $initialResult->getId();
        $this->assertNotNull($importId);

        // Simulate row 1 already imported and crash before empty rows 2..4 & row 5.
        $existingAcc = $em->getRDBRepositoryByClass(Account::class)->getNew();
        $existingAcc->setMultiple(['name' => 'Account 1', 'description' => 'First']);
        $em->saveEntity($existingAcc);

        $importRecord = $em->getRDBRepositoryByClass(ImportEntity::class)->getById($importId);
        $this->assertNotNull($importRecord);
        $importRecord->set('status', ImportEntity::STATUS_IN_PROCESS);
        $importRecord->set('lastIndex', 1);
        $em->saveEntity($importRecord);

        $service = $this->getInjectableFactory()->create(ImportService::class);
        $resumeResult = $service->importById($importId, startFromLastIndex: true, forceResume: true);

        $this->assertEquals(1, $resumeResult->getCountCreated());
        $this->assertEquals(0, $resumeResult->getCountError());

        $countAcc1 = $em->getRDBRepositoryByClass(Account::class)
            ->where([Field::NAME => 'Account 1'])
            ->count();
        $this->assertEquals(1, $countAcc1);

        $acc2 = $this->findAccount('Account 2');
        $this->assertNotNull($acc2);
        $this->assertEquals('Second', $acc2->getDescription());

        $reloadedImport = $em->getRDBRepositoryByClass(ImportEntity::class)->getById($importId);
        $this->assertNotNull($reloadedImport);
        $this->assertEquals(ImportEntity::STATUS_COMPLETE, $reloadedImport->get('status'));
        $this->assertEquals(5, $reloadedImport->get('lastIndex'));
    }

    /**
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testCreateAndUpdateTrailingEmptyColumnAndDefaultValues(): void
    {
        $this->createUser('test', [
            Role::FIELD_DATA => [
                'Import' => true,
                Account::ENTITY_TYPE => [
                    Table::ACTION_CREATE => Table::LEVEL_YES,
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_EDIT => Table::LEVEL_ALL,
                ],
            ],
        ]);

        $this->authenticate('test');

        $em = $this->getEntityManager();

        $existing = $em->getRDBRepositoryByClass(Account::class)->getNew();
        $existing->setMultiple([
            'name' => 'Existing Acc',
            'description' => 'Old Desc',
        ]);
        $em->saveEntity($existing);

        // ACTION_CREATE with defaultValues must preserve default for non-bool trailing empty column.
        $createRes = $this->runAccountImport(
            "name,description\nCreated With Default,\n",
            ['name', 'description'],
            Params::create()
                ->withAction(Params::ACTION_CREATE)
                ->withHeaderRow()
                ->withSkipDuplicateChecking()
                ->withDefaultValues(['description' => 'Default Desc'])
        );

        $this->assertEquals(1, $createRes->getCountCreated());
        $this->assertEquals('Default Desc', $this->findAccount('Created With Default')?->getDescription());

        // ACTION_CREATE_AND_UPDATE: existing row clears trailing empty column to null,
        // while new row preserves defaultValues.
        $upsertRes = $this->runAccountImport(
            "name,description\nExisting Acc,\nBrand New Acc,\n",
            ['name', 'description'],
            Params::create()
                ->withAction(Params::ACTION_CREATE_AND_UPDATE)
                ->withHeaderRow()
                ->withSkipDuplicateChecking()
                ->withUpdateBy([0])
                ->withDefaultValues(['description' => 'Upsert Default'])
        );

        $this->assertEquals(1, $upsertRes->getCountUpdated());
        $this->assertEquals(1, $upsertRes->getCountCreated());
        $this->assertEquals(0, $upsertRes->getCountError());

        $reloadedExisting = $em->getRDBRepositoryByClass(Account::class)->getById($existing->getId());
        $this->assertNotNull($reloadedExisting);
        $this->assertNull($reloadedExisting->getDescription());
        $this->assertEquals('Upsert Default', $this->findAccount('Brand New Acc')?->getDescription());
    }

    /**
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testPersonNameAndTwoByteUtf8VarcharTruncation(): void
    {
        $this->createUser('test', [
            Role::FIELD_DATA => [
                'Import' => true,
                Contact::ENTITY_TYPE => [
                    Table::ACTION_CREATE => Table::LEVEL_YES,
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_EDIT => Table::LEVEL_ALL,
                ],
            ],
        ]);

        $this->authenticate('test');

        $em = $this->getEntityManager();

        // 2-byte accented Latin & Cyrillic (byte 100 splits 2-byte char when prefixed by 1 ASCII byte),
        // plus 3-byte CJK & 4-byte emoji on Contact firstName/lastName (maxLength = 100).
        $firstCyrillic = 'a' . str_repeat('Ж', 110);
        $lastAccented = 'b' . str_repeat('é', 110);

        $firstCjk = 'c' . str_repeat('中', 110);
        $lastEmoji = 'd' . str_repeat('😀', 110);

        $csv =
            "name\n" .
            "{$firstCyrillic} {$lastAccented}\n" .
            "{$firstCjk} {$lastEmoji}\n";

        $attachment = $em->getRDBRepositoryByClass(Attachment::class)->getNew();
        $attachment
            ->setName('contacts.csv')
            ->setType('text/csv')
            ->setRole(Import::FILE_ROLE)
            ->setContents($csv);
        $em->saveEntity($attachment);

        $result = $this->getInjectableFactory()
            ->create(Import::class)
            ->setEntityType(Contact::ENTITY_TYPE)
            ->setParams(
                Params::create()
                    ->withHeaderRow()
                    ->withSkipDuplicateChecking()
                    ->withPersonNameFormat('f l')
            )
            ->setAttachmentId($attachment->getId())
            ->setAttributeList(['name'])
            ->run();

        $this->assertEquals(2, $result->getCountCreated());
        $this->assertEquals(0, $result->getCountError());

        $expectedFirst1 = 'a' . str_repeat('Ж', 99);
        $expectedLast1 = 'b' . str_repeat('é', 99);

        $contact1 = $em->getRDBRepositoryByClass(Contact::class)
            ->where(['firstName' => $expectedFirst1])
            ->findOne();

        $this->assertNotNull($contact1);
        $this->assertEquals(100, mb_strlen((string) $contact1->get('firstName'), 'UTF-8'));
        $this->assertEquals($expectedLast1, $contact1->get('lastName'));
        $this->assertEquals(100, mb_strlen((string) $contact1->get('lastName'), 'UTF-8'));
        $this->assertTrue(mb_check_encoding((string) $contact1->get('firstName'), 'UTF-8'));
        $this->assertTrue(mb_check_encoding((string) $contact1->get('lastName'), 'UTF-8'));

        $expectedFirst2 = 'c' . str_repeat('中', 99);
        $expectedLast2 = 'd' . str_repeat('😀', 99);

        $contact2 = $em->getRDBRepositoryByClass(Contact::class)
            ->where(['firstName' => $expectedFirst2])
            ->findOne();

        $this->assertNotNull($contact2);
        $this->assertEquals(100, mb_strlen((string) $contact2->get('firstName'), 'UTF-8'));
        $this->assertEquals($expectedLast2, $contact2->get('lastName'));
        $this->assertEquals(100, mb_strlen((string) $contact2->get('lastName'), 'UTF-8'));
        $this->assertTrue(mb_check_encoding((string) $contact2->get('firstName'), 'UTF-8'));
        $this->assertTrue(mb_check_encoding((string) $contact2->get('lastName'), 'UTF-8'));
    }

    /**
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testExportCsvRoundTripIntoImport(): void
    {
        $em = $this->getEntityManager();

        $em->createEntity(Account::ENTITY_TYPE, [
            'name' => '0',
            'billingAddressCity' => 'C:\\path\\',
            'description' => null,
        ]);

        $em->createEntity(Account::ENTITY_TYPE, [
            'name' => 'Acme, "Quoted" 中文 😀',
            'billingAddressCity' => 'Berlin',
            'description' => "Line 1\n\nLine 3",
        ]);

        $exportFactory = $this->getInjectableFactory()->create(ExportFactory::class);

        $exportAttachmentId = $exportFactory
            ->create()
            ->setParams(
                ExportParams::create(Account::ENTITY_TYPE)
                    ->withAttributeList(['name', 'billingAddressCity', 'description'])
                    ->withFormat('csv')
            )
            ->run()
            ->getAttachmentId();

        $exportAttachment = $em->getRDBRepositoryByClass(Attachment::class)->getById($exportAttachmentId);
        $this->assertNotNull($exportAttachment);

        /** @var FileStorageManager $fileStorageManager */
        $fileStorageManager = $this->getContainer()->get('fileStorageManager');
        $exportedCsv = $fileStorageManager->getContents($exportAttachment);

        // Delete originals, then re-import the exported CSV and verify exact fidelity.
        foreach ($em->getRDBRepositoryByClass(Account::class)->find() as $acc) {
            $em->removeEntity($acc);
        }

        $this->createImportUser();

        $importResult = $this->runAccountImport(
            $exportedCsv,
            ['name', 'billingAddressCity', 'description']
        );

        $this->assertEquals(2, $importResult->getCountCreated());
        $this->assertEquals(0, $importResult->getCountError());

        $zero = $this->findAccount('0');
        $this->assertNotNull($zero);
        $this->assertEquals('C:\\path\\', $zero->get('billingAddressCity'));
        $this->assertNull($zero->getDescription());

        $complex = $this->findAccount('Acme, "Quoted" 中文 😀');
        $this->assertNotNull($complex);
        $this->assertEquals('Berlin', $complex->get('billingAddressCity'));
        $this->assertEquals("Line 1\n\nLine 3", $complex->getDescription());
    }

    /**
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testAssignmentPermissionEnforcedOnImport(): void
    {
        $em = $this->getEntityManager();

        $team1 = $em->createEntity(Team::ENTITY_TYPE, ['name' => 'Team One']);
        $team2 = $em->createEntity(Team::ENTITY_TYPE, ['name' => 'Team Two']);

        $otherUser = $this->createUser([
            'userName' => 'other_assign_user',
            'firstName' => 'Other',
            'lastName' => 'Assignee',
            'teamsIds' => [$team2->getId()],
            'defaultTeamId' => $team2->getId(),
        ]);

        $teammate = $this->createUser([
            'userName' => 'teammate_assign_user',
            'firstName' => 'Team',
            'lastName' => 'Mate',
            'teamsIds' => [$team1->getId()],
            'defaultTeamId' => $team1->getId(),
        ]);

        $userNo = $this->createUser([
            'userName' => 'assign_no_user',
            'firstName' => 'No',
            'lastName' => 'Assign',
            'teamsIds' => [$team1->getId()],
            'defaultTeamId' => $team1->getId(),
        ], [
            Role::FIELD_DATA => [
                'Import' => true,
                Account::ENTITY_TYPE => [
                    Table::ACTION_CREATE => Table::LEVEL_YES,
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_EDIT => Table::LEVEL_ALL,
                ],
                User::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                ],
                Team::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                ],
            ],
            'assignmentPermission' => Table::LEVEL_NO,
        ]);

        $this->createUser([
            'userName' => 'assign_no_strict_user',
            'firstName' => 'Strict',
            'lastName' => 'User',
            'teamsIds' => [$team1->getId()],
            'defaultTeamId' => $team1->getId(),
        ], [
            Role::FIELD_DATA => [
                'Import' => true,
                Account::ENTITY_TYPE => [
                    Table::ACTION_CREATE => Table::LEVEL_YES,
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_EDIT => Table::LEVEL_ALL,
                ],
            ],
            'assignmentPermission' => Table::LEVEL_NO,
        ]);

        $this->createUser([
            'userName' => 'assign_team_user',
            'firstName' => 'Team',
            'lastName' => 'Assigner',
            'teamsIds' => [$team1->getId()],
            'defaultTeamId' => $team1->getId(),
        ], [
            Role::FIELD_DATA => [
                'Import' => true,
                Account::ENTITY_TYPE => [
                    Table::ACTION_CREATE => Table::LEVEL_YES,
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_EDIT => Table::LEVEL_ALL,
                ],
                User::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_TEAM,
                ],
                Team::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                ],
            ],
            'assignmentPermission' => Table::LEVEL_TEAM,
        ]);

        $this->authenticate('assign_no_user');

        // 1. Positive control: LEVEL_NO without assignedUserId succeeds and self-assigns + adds defaultTeam.
        $selfResult = $this->runAccountImport(
            "name\nSelf Assigned Acc\n",
            ['name']
        );

        $this->assertEquals(1, $selfResult->getCountCreated());
        $this->assertEquals(0, $selfResult->getCountError());

        $selfAccount = $this->findAccount('Self Assigned Acc');
        $this->assertNotNull($selfAccount);
        $this->assertEquals($userNo->getId(), $selfAccount->get('assignedUserId'));
        $this->assertEquals([$team1->getId()], $selfAccount->getLinkMultipleIdList(Field::TEAMS));

        // 2. LEVEL_NO with explicit CSV assignedUserId = otherUser -> TYPE_NO_ACCESS.
        $resId = $this->runAccountImport(
            "name,assignedUserId\nAssign By Id,{$otherUser->getId()}\n",
            ['name', 'assignedUserId']
        );

        $this->assertEquals(0, $resId->getCountCreated());
        $this->assertEquals(1, $resId->getCountError());
        $this->assertNull($this->findAccount('Assign By Id'));
        $this->assertSingleImportErrorType($resId, ImportError::TYPE_NO_ACCESS);

        // 3. LEVEL_NO with CSV assignedUserName = "Other Assignee" -> TYPE_NO_ACCESS.
        $resName = $this->runAccountImport(
            "name,assignedUserName\nAssign By Name,Other Assignee\n",
            ['name', 'assignedUserName'],
            Params::create()
                ->withHeaderRow()
                ->withSkipDuplicateChecking()
                ->withPersonNameFormat('f l')
        );

        $this->assertEquals(0, $resName->getCountCreated());
        $this->assertEquals(1, $resName->getCountError());
        $this->assertNull($this->findAccount('Assign By Name'));
        $this->assertSingleImportErrorType($resName, ImportError::TYPE_NO_ACCESS);

        // 4. LEVEL_NO with CSV teamsIds = team2 -> TYPE_NO_ACCESS.
        $resTeam = $this->runAccountImport(
            "name,teamsIds\nAssign Other Team,{$team2->getId()}\n",
            ['name', 'teamsIds']
        );

        $this->assertEquals(0, $resTeam->getCountCreated());
        $this->assertEquals(1, $resTeam->getCountError());
        $this->assertNull($this->findAccount('Assign Other Team'));
        $this->assertSingleImportErrorType($resTeam, ImportError::TYPE_NO_ACCESS);

        // 5. LEVEL_NO with defaultValues.assignedUserId = otherUser -> TYPE_NO_ACCESS.
        $resDefault = $this->runAccountImport(
            "name\nAssign Default User\n",
            ['name'],
            Params::create()
                ->withHeaderRow()
                ->withSkipDuplicateChecking()
                ->withDefaultValues(['assignedUserId' => $otherUser->getId()])
        );

        $this->assertEquals(0, $resDefault->getCountCreated());
        $this->assertEquals(1, $resDefault->getCountError());
        $this->assertNull($this->findAccount('Assign Default User'));
        $this->assertSingleImportErrorType($resDefault, ImportError::TYPE_NO_ACCESS);

        // 6. ACTION_UPDATE reassigning assignedUserId to otherUser -> TYPE_NO_ACCESS.
        $resUpdateOther = $this->runAccountImport(
            "id,assignedUserId\n{$selfAccount->getId()},{$otherUser->getId()}\n",
            ['id', 'assignedUserId'],
            Params::create()
                ->withAction(Params::ACTION_UPDATE)
                ->withHeaderRow()
                ->withUpdateBy([0])
        );

        $this->assertEquals(0, $resUpdateOther->getCountUpdated());
        $this->assertEquals(1, $resUpdateOther->getCountError());
        $this->assertSingleImportErrorType($resUpdateOther, ImportError::TYPE_NO_ACCESS);
        $this->assertEquals(
            $userNo->getId(),
            $this->getEntityManager()->getRDBRepositoryByClass(Account::class)->getById($selfAccount->getId())?->get('assignedUserId')
        );

        // 7. ACTION_UPDATE clearing assignedUserId to null under LEVEL_NO -> TYPE_NO_ACCESS.
        $resUpdateClear = $this->runAccountImport(
            "id,assignedUserId\n{$selfAccount->getId()},\n",
            ['id', 'assignedUserId'],
            Params::create()
                ->withAction(Params::ACTION_UPDATE)
                ->withHeaderRow()
                ->withUpdateBy([0])
        );

        $this->assertEquals(0, $resUpdateClear->getCountUpdated());
        $this->assertEquals(1, $resUpdateClear->getCountError());
        $this->assertSingleImportErrorType($resUpdateClear, ImportError::TYPE_NO_ACCESS);
        $this->assertEquals(
            $userNo->getId(),
            $this->getEntityManager()->getRDBRepositoryByClass(Account::class)->getById($selfAccount->getId())?->get('assignedUserId')
        );

        // 8. ACTION_UPDATE adding foreign team2 -> TYPE_NO_ACCESS.
        $resUpdateTeam = $this->runAccountImport(
            "id,teamsIds\n{$selfAccount->getId()},{$team2->getId()}\n",
            ['id', 'teamsIds'],
            Params::create()
                ->withAction(Params::ACTION_UPDATE)
                ->withHeaderRow()
                ->withUpdateBy([0])
        );

        $this->assertEquals(0, $resUpdateTeam->getCountUpdated());
        $this->assertEquals(1, $resUpdateTeam->getCountError());
        $this->assertSingleImportErrorType($resUpdateTeam, ImportError::TYPE_NO_ACCESS);

        // 9. LEVEL_NO with strict User.read = own and explicit assignedUserName = otherUser -> TYPE_NO_ACCESS (no silent self-assign).
        $this->authenticate('assign_no_strict_user');

        $resStrictName = $this->runAccountImport(
            "name,assignedUserName\nAssign Strict Name,Other Assignee\n",
            ['name', 'assignedUserName'],
            Params::create()
                ->withHeaderRow()
                ->withSkipDuplicateChecking()
                ->withPersonNameFormat('f l')
        );

        $this->assertEquals(0, $resStrictName->getCountCreated());
        $this->assertEquals(1, $resStrictName->getCountError());
        $this->assertNull($this->findAccount('Assign Strict Name'));
        $this->assertSingleImportErrorType($resStrictName, ImportError::TYPE_NO_ACCESS);

        // 10-12. assignmentPermission = 'team': teammate passes, non-teammate & foreign team fail.
        $this->authenticate('assign_team_user');

        $resTeammate = $this->runAccountImport(
            "name,assignedUserId\nTeammate Acc,{$teammate->getId()}\n",
            ['name', 'assignedUserId']
        );

        $this->assertEquals(1, $resTeammate->getCountCreated());
        $this->assertEquals(0, $resTeammate->getCountError());
        $this->assertEquals($teammate->getId(), $this->findAccount('Teammate Acc')?->get('assignedUserId'));

        $resNonTeammate = $this->runAccountImport(
            "name,assignedUserId\nNon Teammate Acc,{$otherUser->getId()}\n",
            ['name', 'assignedUserId']
        );

        $this->assertEquals(0, $resNonTeammate->getCountCreated());
        $this->assertEquals(1, $resNonTeammate->getCountError());
        $this->assertNull($this->findAccount('Non Teammate Acc'));
        $this->assertSingleImportErrorType($resNonTeammate, ImportError::TYPE_NO_ACCESS);

        $resForeignTeam = $this->runAccountImport(
            "name,assignedUserId,teamsIds\nForeign Team Acc,{$teammate->getId()},{$team2->getId()}\n",
            ['name', 'assignedUserId', 'teamsIds']
        );

        $this->assertEquals(0, $resForeignTeam->getCountCreated());
        $this->assertEquals(1, $resForeignTeam->getCountError());
        $this->assertNull($this->findAccount('Foreign Team Acc'));
        $this->assertSingleImportErrorType($resForeignTeam, ImportError::TYPE_NO_ACCESS);
    }

    /**
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testLinkCheckEnforcedOnImport(): void
    {
        $em = $this->getEntityManager();
        $adminUser = $this->getContainer()->getByClass(User::class);

        $secretCorp = $em->createEntity(Account::ENTITY_TYPE, [
            'name' => 'SecretCorp',
            'assignedUserId' => $adminUser->getId(),
        ]);

        $adminAcme = $em->createEntity(Account::ENTITY_TYPE, [
            'name' => 'Acme',
            'assignedUserId' => $adminUser->getId(),
        ]);

        $this->createUser('link_no_read', [
            Role::FIELD_DATA => [
                'Import' => true,
                Account::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_NO,
                ],
                Contact::ENTITY_TYPE => [
                    Table::ACTION_CREATE => Table::LEVEL_YES,
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_EDIT => Table::LEVEL_ALL,
                ],
            ],
        ]);

        $ownUser = $this->createUser('link_own_read', [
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

        $ownAcme = $em->createEntity(Account::ENTITY_TYPE, [
            'name' => 'Acme',
            'assignedUserId' => $ownUser->getId(),
        ]);

        // Part A: Account.read = no
        $this->authenticate('link_no_read');

        $resNoReadId = $this->runEntityImport(
            Contact::ENTITY_TYPE,
            "lastName,accountId\nBlockedById,{$secretCorp->getId()}\n",
            ['lastName', 'accountId']
        );

        $this->assertEquals(0, $resNoReadId->getCountCreated());
        $this->assertEquals(1, $resNoReadId->getCountError());
        $this->assertSingleImportErrorType($resNoReadId, ImportError::TYPE_NO_ACCESS);
        $this->assertNull(
            $this->getEntityManager()->getRDBRepositoryByClass(Contact::class)->where(['lastName' => 'BlockedById'])->findOne()
        );

        $resNoReadDefault = $this->runEntityImport(
            Contact::ENTITY_TYPE,
            "lastName\nBlockedByDefault\n",
            ['lastName'],
            Params::create()
                ->withHeaderRow()
                ->withSkipDuplicateChecking()
                ->withDefaultValues(['accountId' => $secretCorp->getId()])
        );

        $this->assertEquals(0, $resNoReadDefault->getCountCreated());
        $this->assertEquals(1, $resNoReadDefault->getCountError());
        $this->assertSingleImportErrorType($resNoReadDefault, ImportError::TYPE_NO_ACCESS);
        $this->assertNull(
            $this->getEntityManager()->getRDBRepositoryByClass(Contact::class)->where(['lastName' => 'BlockedByDefault'])->findOne()
        );

        // Foreign name lookup under Account.read = no: SecretCorp behaves identically to NonExistentCorp.
        $resNoReadName = $this->runEntityImport(
            Contact::ENTITY_TYPE,
            "lastName,accountName\nOracleSecret,SecretCorp\nOracleMissing,NonExistentCorp\n",
            ['lastName', 'accountName']
        );

        $this->assertEquals(2, $resNoReadName->getCountCreated());
        $this->assertEquals(0, $resNoReadName->getCountError());

        $oracleSecret = $this->getEntityManager()
            ->getRDBRepositoryByClass(Contact::class)
            ->where(['lastName' => 'OracleSecret'])
            ->findOne();
        $oracleMissing = $this->getEntityManager()
            ->getRDBRepositoryByClass(Contact::class)
            ->where(['lastName' => 'OracleMissing'])
            ->findOne();

        $this->assertNotNull($oracleSecret);
        $this->assertNotNull($oracleMissing);
        $this->assertNull($oracleSecret->getAccount()?->getId());
        $this->assertNull($oracleMissing->getAccount()?->getId());

        // Part B: Account.read = own
        $this->authenticate('link_own_read');

        $resOwnId = $this->runEntityImport(
            Contact::ENTITY_TYPE,
            "lastName,accountId\nOwnBlockedById,{$secretCorp->getId()}\n",
            ['lastName', 'accountId']
        );

        $this->assertEquals(0, $resOwnId->getCountCreated());
        $this->assertEquals(1, $resOwnId->getCountError());
        $this->assertSingleImportErrorType($resOwnId, ImportError::TYPE_NO_ACCESS);

        $resOwnDefault = $this->runEntityImport(
            Contact::ENTITY_TYPE,
            "lastName\nOwnBlockedByDefault\n",
            ['lastName'],
            Params::create()
                ->withHeaderRow()
                ->withSkipDuplicateChecking()
                ->withDefaultValues(['accountId' => $secretCorp->getId()])
        );

        $this->assertEquals(0, $resOwnDefault->getCountCreated());
        $this->assertEquals(1, $resOwnDefault->getCountError());
        $this->assertSingleImportErrorType($resOwnDefault, ImportError::TYPE_NO_ACCESS);

        // Foreign name under Account.read = own: SecretCorp not linked, shared "Acme" links user's own Acme (not admin's).
        $resOwnName = $this->runEntityImport(
            Contact::ENTITY_TYPE,
            "lastName,accountName\nOwnSecretCheck,SecretCorp\nOwnSharedAcme,Acme\n",
            ['lastName', 'accountName']
        );

        $this->assertEquals(2, $resOwnName->getCountCreated());
        $this->assertEquals(0, $resOwnName->getCountError());

        $ownSecretContact = $this->getEntityManager()
            ->getRDBRepositoryByClass(Contact::class)
            ->where(['lastName' => 'OwnSecretCheck'])
            ->findOne();
        $ownAcmeContact = $this->getEntityManager()
            ->getRDBRepositoryByClass(Contact::class)
            ->where(['lastName' => 'OwnSharedAcme'])
            ->findOne();

        $this->assertNotNull($ownSecretContact);
        $this->assertNull($ownSecretContact->getAccount()?->getId());

        $this->assertNotNull($ownAcmeContact);
        $this->assertNotEquals($adminAcme->getId(), $ownAcmeContact->getAccount()?->getId());
        $this->assertEquals($ownAcme->getId(), $ownAcmeContact->getAccount()?->getId());
    }

    /**
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testUserPasswordAndSystemAttributesStrippedOnImport(): void
    {
        // Authenticated as admin by default.
        // 1. User CSV with password in the middle column preserves column indices and leaves password null.
        $resMid = $this->runEntityImport(
            User::ENTITY_TYPE,
            "userName,password,lastName\npwd_mid_user,RawPlainSecret1,MidLastName\n",
            ['userName', 'password', 'lastName']
        );

        $this->assertEquals(1, $resMid->getCountCreated());
        $this->assertEquals(0, $resMid->getCountError());

        $midUser = $this->getEntityManager()
            ->getRDBRepositoryByClass(User::class)
            ->where(['userName' => 'pwd_mid_user'])
            ->findOne();

        $this->assertNotNull($midUser);
        $this->assertEquals('MidLastName', $midUser->get('lastName'));
        $this->assertNull($midUser->get(User::FIELD_PASSWORD));

        // 2. User CSV with password at the end + passwordConfirm.
        $resEnd = $this->runEntityImport(
            User::ENTITY_TYPE,
            "userName,lastName,password,passwordConfirm\npwd_end_user,EndLastName,RawPlainSecret2,RawPlainSecret2\n",
            ['userName', 'lastName', 'password', 'passwordConfirm']
        );

        $this->assertEquals(1, $resEnd->getCountCreated());
        $this->assertEquals(0, $resEnd->getCountError());

        $endUser = $this->getEntityManager()
            ->getRDBRepositoryByClass(User::class)
            ->where(['userName' => 'pwd_end_user'])
            ->findOne();

        $this->assertNotNull($endUser);
        $this->assertEquals('EndLastName', $endUser->get('lastName'));
        $this->assertNull($endUser->get(User::FIELD_PASSWORD));

        // 3. User defaultValues with password / passwordConfirm stripped.
        $resDefPwd = $this->runEntityImport(
            User::ENTITY_TYPE,
            "userName,lastName\npwd_def_user,DefLastName\n",
            ['userName', 'lastName'],
            Params::create()
                ->withHeaderRow()
                ->withSkipDuplicateChecking()
                ->withDefaultValues([
                    User::FIELD_PASSWORD => 'RawDefaultPassword',
                    'passwordConfirm' => 'RawDefaultPassword',
                ])
        );

        $this->assertEquals(1, $resDefPwd->getCountCreated());
        $this->assertEquals(0, $resDefPwd->getCountError());

        $defUser = $this->getEntityManager()
            ->getRDBRepositoryByClass(User::class)
            ->where(['userName' => 'pwd_def_user'])
            ->findOne();

        $this->assertNotNull($defUser);
        $this->assertNull($defUser->get(User::FIELD_PASSWORD));

        // 4. Create Account with deleted=1 in CSV (middle column) and defaultValues -> not deleted, indices preserved.
        $resCreateDel = $this->runAccountImport(
            "name,deleted,description\nCreateNotDeleted,1,PreservedDesc\n",
            ['name', 'deleted', 'description']
        );

        $this->assertEquals(1, $resCreateDel->getCountCreated());
        $this->assertEquals(0, $resCreateDel->getCountError());

        $createdAcc = $this->findAccount('CreateNotDeleted');
        $this->assertNotNull($createdAcc);
        $this->assertFalse((bool) $createdAcc->get('deleted'));
        $this->assertEquals('PreservedDesc', $createdAcc->getDescription());

        $resCreateDefDel = $this->runAccountImport(
            "name\nCreateDefNotDeleted\n",
            ['name'],
            Params::create()
                ->withHeaderRow()
                ->withSkipDuplicateChecking()
                ->withDefaultValues(['deleted' => true, 'versionNumber' => 999])
        );

        $this->assertEquals(1, $resCreateDefDel->getCountCreated());
        $this->assertEquals(0, $resCreateDefDel->getCountError());

        $createdDefAcc = $this->findAccount('CreateDefNotDeleted');
        $this->assertNotNull($createdDefAcc);
        $this->assertFalse((bool) $createdDefAcc->get('deleted'));

        // 5. Update Account with deleted=1 in CSV and defaultValues -> does NOT soft-delete existing record.
        $resUpdateDel = $this->runAccountImport(
            "id,name,deleted\n{$createdAcc->getId()},UpdatedStillAlive,1\n",
            ['id', 'name', 'deleted'],
            Params::create()
                ->withAction(Params::ACTION_UPDATE)
                ->withHeaderRow()
                ->withUpdateBy([0])
        );

        $this->assertEquals(1, $resUpdateDel->getCountUpdated());
        $this->assertEquals(0, $resUpdateDel->getCountError());

        $reloadedAlive = $this->getEntityManager()
            ->getRDBRepositoryByClass(Account::class)
            ->getById($createdAcc->getId());

        $this->assertNotNull($reloadedAlive);
        $this->assertEquals('UpdatedStillAlive', $reloadedAlive->getName());
        $this->assertFalse((bool) $reloadedAlive->get('deleted'));

        $resUpdateDefDel = $this->runAccountImport(
            "id,description\n{$createdAcc->getId()},UpdatedDescAlive\n",
            ['id', 'description'],
            Params::create()
                ->withAction(Params::ACTION_UPDATE)
                ->withHeaderRow()
                ->withUpdateBy([0])
                ->withDefaultValues(['deleted' => true, 'versionNumber' => 999])
        );

        $this->assertEquals(1, $resUpdateDefDel->getCountUpdated());
        $this->assertEquals(0, $resUpdateDefDel->getCountError());

        $reloadedDefAlive = $this->getEntityManager()
            ->getRDBRepositoryByClass(Account::class)
            ->getById($createdAcc->getId());

        $this->assertNotNull($reloadedDefAlive);
        $this->assertEquals('UpdatedDescAlive', $reloadedDefAlive->getDescription());
        $this->assertFalse((bool) $reloadedDefAlive->get('deleted'));
        $this->assertNotEquals(999, $reloadedDefAlive->get('versionNumber'));
    }

    /**
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testSystemRestrictionAndCreateEntityCheckOnImport(): void
    {
        $em = $this->getEntityManager();

        // Part A: Importing system & super-admin users as admin -> both fail with TYPE_NO_ACCESS
        // and consecutive exportRowIndex values (1, 2) proving &$errorIndex fix.
        $resCreateRestricted = $this->runEntityImport(
            User::ENTITY_TYPE,
            "userName,lastName,type\nsys_import_test,SysImport,system\nsup_import_test,SupImport,super-admin\n",
            ['userName', 'lastName', 'type']
        );

        $this->assertEquals(0, $resCreateRestricted->getCountCreated());
        $this->assertEquals(2, $resCreateRestricted->getCountError());

        $this->assertNull(
            $em->getRDBRepositoryByClass(User::class)->where(['userName' => 'sys_import_test'])->findOne()
        );
        $this->assertNull(
            $em->getRDBRepositoryByClass(User::class)->where(['userName' => 'sup_import_test'])->findOne()
        );

        $createErrors = $this->getImportErrors($resCreateRestricted);
        $this->assertCount(2, $createErrors);
        $this->assertEquals(ImportError::TYPE_NO_ACCESS, $createErrors[0]->getType());
        $this->assertEquals(1, $createErrors[0]->getRowIndex());
        $this->assertEquals(1, $createErrors[0]->getExportRowIndex());
        $this->assertEquals(ImportError::TYPE_NO_ACCESS, $createErrors[1]->getType());
        $this->assertEquals(2, $createErrors[1]->getRowIndex());
        $this->assertEquals(2, $createErrors[1]->getExportRowIndex());

        // Also test ACTION_UPDATE attempting to escalate regular users to system and super-admin.
        $regUser1 = $this->createUser(['userName' => 'reg_escalate_1', 'lastName' => 'Reg1']);
        $regUser2 = $this->createUser(['userName' => 'reg_escalate_2', 'lastName' => 'Reg2']);

        $resUpdateRestricted = $this->runEntityImport(
            User::ENTITY_TYPE,
            "id,type\n{$regUser1->getId()},system\n{$regUser2->getId()},super-admin\n",
            ['id', 'type'],
            Params::create()
                ->withAction(Params::ACTION_UPDATE)
                ->withHeaderRow()
                ->withUpdateBy([0])
        );

        $this->assertEquals(0, $resUpdateRestricted->getCountUpdated());
        $this->assertEquals(2, $resUpdateRestricted->getCountError());

        $updateErrors = $this->getImportErrors($resUpdateRestricted);
        $this->assertCount(2, $updateErrors);
        $this->assertEquals(ImportError::TYPE_NO_ACCESS, $updateErrors[0]->getType());
        $this->assertEquals(1, $updateErrors[0]->getExportRowIndex());
        $this->assertEquals(ImportError::TYPE_NO_ACCESS, $updateErrors[1]->getType());
        $this->assertEquals(2, $updateErrors[1]->getExportRowIndex());

        $this->assertEquals(
            User::TYPE_REGULAR,
            $em->getRDBRepositoryByClass(User::class)->getById($regUser1->getId())?->getType()
        );
        $this->assertEquals(
            User::TYPE_REGULAR,
            $em->getRDBRepositoryByClass(User::class)->getById($regUser2->getId())?->getType()
        );

        // Part B: Entity-level checkEntityCreate on Note (Account read=all, stream=no -> Note create denied).
        $account = $em->createEntity(Account::ENTITY_TYPE, ['name' => 'NoStreamParent']);

        $this->createUser('note_no_stream', [
            Role::FIELD_DATA => [
                'Import' => true,
                Account::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_STREAM => Table::LEVEL_NO,
                ],
            ],
        ]);

        $this->createUser('note_with_stream', [
            Role::FIELD_DATA => [
                'Import' => true,
                Account::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_STREAM => Table::LEVEL_ALL,
                ],
            ],
        ]);

        $this->authenticate('note_no_stream');

        $resDeniedNote = $this->runEntityImport(
            Note::ENTITY_TYPE,
            "post,parentType,parentId\nBlocked Note,Account,{$account->getId()}\n",
            ['post', 'parentType', 'parentId']
        );

        $this->assertEquals(0, $resDeniedNote->getCountCreated());
        $this->assertEquals(1, $resDeniedNote->getCountError());
        $this->assertSingleImportErrorType($resDeniedNote, ImportError::TYPE_NO_ACCESS);
        $this->assertNull(
            $this->getEntityManager()->getRDBRepositoryByClass(Note::class)->where(['post' => 'Blocked Note'])->findOne()
        );

        // Positive control: user with Account stream=all succeeds.
        $this->authenticate('note_with_stream');

        $resAllowedNote = $this->runEntityImport(
            Note::ENTITY_TYPE,
            "post,parentType,parentId\nAllowed Note,Account,{$account->getId()}\n",
            ['post', 'parentType', 'parentId']
        );

        $this->assertEquals(1, $resAllowedNote->getCountCreated());
        $this->assertEquals(0, $resAllowedNote->getCountError());
        $this->assertNotNull(
            $this->getEntityManager()->getRDBRepositoryByClass(Note::class)->where(['post' => 'Allowed Note'])->findOne()
        );
    }

    /**
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testRunIdleUsesBoundUserAcl(): void
    {
        // Authenticated as admin (simulating background job / RunIdle context).
        $em = $this->getEntityManager();
        $adminUser = $this->getContainer()->getByClass(User::class);

        $team1 = $em->createEntity(Team::ENTITY_TYPE, ['name' => 'Idle Team 1']);
        $team2 = $em->createEntity(Team::ENTITY_TYPE, ['name' => 'Idle Team 2']);

        $otherUser = $this->createUser([
            'userName' => 'idle_other_user',
            'firstName' => 'Idle',
            'lastName' => 'Other',
            'teamsIds' => [$team2->getId()],
            'defaultTeamId' => $team2->getId(),
        ]);

        $restrictedUser = $this->createUser([
            'userName' => 'idle_restricted_user',
            'firstName' => 'Idle',
            'lastName' => 'Restricted',
            'teamsIds' => [$team1->getId()],
            'defaultTeamId' => $team1->getId(),
        ], [
            Role::FIELD_DATA => [
                'Import' => true,
                Account::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_NO,
                ],
                Contact::ENTITY_TYPE => [
                    Table::ACTION_CREATE => Table::LEVEL_YES,
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_EDIT => Table::LEVEL_ALL,
                ],
            ],
            'assignmentPermission' => Table::LEVEL_NO,
        ]);

        $secretAccount = $em->createEntity(Account::ENTITY_TYPE, [
            'name' => 'SecretIdleCorp',
            'assignedUserId' => $adminUser->getId(),
        ]);

        // Create ONE Import instance while authenticated as admin and run an admin import first
        // to ensure any cached LinkCheck for admin is invalidated when setUser() is called.
        $import = $this->getInjectableFactory()->create(Import::class);

        $adminWarmupAtt = $this->createImportAttachment("lastName,accountId\nAdminWarmup,{$secretAccount->getId()}\n");

        $adminWarmupResult = $import
            ->setEntityType(Contact::ENTITY_TYPE)
            ->setParams(Params::create()->withHeaderRow()->withSkipDuplicateChecking())
            ->setAttachmentId($adminWarmupAtt->getId())
            ->setAttributeList(['lastName', 'accountId'])
            ->run();

        $this->assertEquals(1, $adminWarmupResult->getCountCreated());

        // Reload restrictedUser from DB (matching RunIdle::getUser) so isFetched() is true.
        $restrictedUserFetched = $em->getRDBRepositoryByClass(User::class)->getById($restrictedUser->getId());
        $this->assertNotNull($restrictedUserFetched);

        // Now switch the SAME Import instance to the restricted non-admin user (as RunIdle does).
        $import->setUser($restrictedUserFetched);

        // 1. LinkCheck must enforce restrictedUser's Account.read = no (NOT admin's cached LinkCheck).
        $attLink = $this->createImportAttachment(
            "lastName,accountId\nIdleLinkBlocked,{$secretAccount->getId()}\n",
            $restrictedUser->getId()
        );

        $resLink = $import
            ->setEntityType(Contact::ENTITY_TYPE)
            ->setParams(Params::create()->withHeaderRow()->withSkipDuplicateChecking())
            ->setAttachmentId($attLink->getId())
            ->setAttributeList(['lastName', 'accountId'])
            ->run();

        $this->assertEquals(0, $resLink->getCountCreated());
        $this->assertEquals(1, $resLink->getCountError());
        $this->assertSingleImportErrorType($resLink, ImportError::TYPE_NO_ACCESS);
        $this->assertNull(
            $em->getRDBRepositoryByClass(Contact::class)->where(['lastName' => 'IdleLinkBlocked'])->findOne()
        );

        // 2. AssignmentChecker must enforce restrictedUser's assignmentPermission = no.
        $attAssign = $this->createImportAttachment(
            "lastName,assignedUserId\nIdleAssignBlocked,{$otherUser->getId()}\n",
            $restrictedUser->getId()
        );

        $resAssign = $import
            ->setEntityType(Contact::ENTITY_TYPE)
            ->setParams(Params::create()->withHeaderRow()->withSkipDuplicateChecking())
            ->setAttachmentId($attAssign->getId())
            ->setAttributeList(['lastName', 'assignedUserId'])
            ->run();

        $this->assertEquals(0, $resAssign->getCountCreated());
        $this->assertEquals(1, $resAssign->getCountError());
        $this->assertSingleImportErrorType($resAssign, ImportError::TYPE_NO_ACCESS);
        $this->assertNull(
            $em->getRDBRepositoryByClass(Contact::class)->where(['lastName' => 'IdleAssignBlocked'])->findOne()
        );

        // 3. processForeignAttribute must enforce restrictedUser's Account.read = no.
        $attForeign = $this->createImportAttachment(
            "lastName,accountName\nIdleForeignBlocked,SecretIdleCorp\n",
            $restrictedUser->getId()
        );

        $resForeign = $import
            ->setEntityType(Contact::ENTITY_TYPE)
            ->setParams(Params::create()->withHeaderRow()->withSkipDuplicateChecking())
            ->setAttachmentId($attForeign->getId())
            ->setAttributeList(['lastName', 'accountName'])
            ->run();

        $this->assertEquals(1, $resForeign->getCountCreated());
        $this->assertEquals(0, $resForeign->getCountError());

        $foreignContact = $em->getRDBRepositoryByClass(Contact::class)
            ->where(['lastName' => 'IdleForeignBlocked'])
            ->findOne();

        $this->assertNotNull($foreignContact);
        $this->assertNull($foreignContact->getAccount()?->getId());
        $this->assertEquals($restrictedUser->getId(), $foreignContact->get('assignedUserId'));
    }

    /**
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testDefaultValuesIdCannotHijackUpdateOrSystemUser(): void
    {
        $em = $this->getEntityManager();
        $adminUser = $this->getContainer()->getByClass(User::class);

        $victimAccount = $em->createEntity(Account::ENTITY_TYPE, [
            'name' => 'AdminVictimAcc',
            'description' => 'AdminSecretDesc',
            'assignedUserId' => $adminUser->getId(),
        ]);

        $attacker = $this->createUser('idor_attacker', [
            Role::FIELD_DATA => [
                'Import' => true,
                Account::ENTITY_TYPE => [
                    Table::ACTION_CREATE => Table::LEVEL_YES,
                    Table::ACTION_READ => Table::LEVEL_OWN,
                    Table::ACTION_EDIT => Table::LEVEL_OWN,
                ],
            ],
            'assignmentPermission' => Table::LEVEL_NO,
        ]);

        $ownAccount = $em->createEntity(Account::ENTITY_TYPE, [
            'name' => 'OwnRecForIdor',
            'description' => 'OwnOrigDesc',
            'assignedUserId' => $attacker->getId(),
        ]);

        $adminTester = $this->createUser([
            'type' => User::TYPE_ADMIN,
            'userName' => 'admin_idor_tester',
            'lastName' => 'AdminTester',
        ]);

        $regUser = $this->createUser([
            'userName' => 'reg_idor_target',
            'lastName' => 'OrigRegLast',
        ]);

        $deletedAcc = $em->createEntity(Account::ENTITY_TYPE, [
            'name' => 'SoftDeletedKeep',
        ]);
        $deletedAccId = $deletedAcc->getId();
        $em->removeEntity($deletedAcc);

        $this->authenticate('idor_attacker');

        // 1. Non-admin ACTION_UPDATE matching own record with defaultValues['id'] = admin's account ID.
        $resIdor = $this->runAccountImport(
            "name,description\nOwnRecForIdor,PWNED_BY_IDOR\n",
            ['name', 'description'],
            Params::create()
                ->withAction(Params::ACTION_UPDATE)
                ->withHeaderRow()
                ->withUpdateBy([0])
                ->withDefaultValues(['id' => $victimAccount->getId()])
        );

        $this->assertEquals(1, $resIdor->getCountUpdated());
        $this->assertEquals(0, $resIdor->getCountError());

        $reloadedVictim = $this->getEntityManager()
            ->getRDBRepositoryByClass(Account::class)
            ->getById($victimAccount->getId());
        $reloadedOwn = $this->getEntityManager()
            ->getRDBRepositoryByClass(Account::class)
            ->getById($ownAccount->getId());

        $this->assertNotNull($reloadedVictim);
        $this->assertEquals('AdminSecretDesc', $reloadedVictim->getDescription());
        $this->assertNotNull($reloadedOwn);
        $this->assertEquals('PWNED_BY_IDOR', $reloadedOwn->getDescription());

        // 2. Admin ACTION_UPDATE on a regular user with defaultValues['id'] = 'system' must not hijack system user.
        $this->authenticate($adminTester->getUserName() ?? 'admin_idor_tester');

        $systemUser = $this->getEntityManager()
            ->getRDBRepositoryByClass(User::class)
            ->getById('system');
        $this->assertNotNull($systemUser);
        $originalSystemLastName = $systemUser->get('lastName');

        $resSysHijack = $this->runEntityImport(
            User::ENTITY_TYPE,
            "userName,lastName\nreg_idor_target,PwnedSystemLast\n",
            ['userName', 'lastName'],
            Params::create()
                ->withAction(Params::ACTION_UPDATE)
                ->withHeaderRow()
                ->withUpdateBy([0])
                ->withDefaultValues(['id' => 'system'])
        );

        $this->assertEquals(1, $resSysHijack->getCountUpdated());
        $this->assertEquals(0, $resSysHijack->getCountError());

        $reloadedSystem = $this->getEntityManager()
            ->getRDBRepositoryByClass(User::class)
            ->getById('system');
        $reloadedReg = $this->getEntityManager()
            ->getRDBRepositoryByClass(User::class)
            ->getById($regUser->getId());

        $this->assertNotNull($reloadedSystem);
        $this->assertEquals($originalSystemLastName, $reloadedSystem->get('lastName'));
        $this->assertNotNull($reloadedReg);
        $this->assertEquals('PwnedSystemLast', $reloadedReg->get('lastName'));

        // 3. ACTION_CREATE with defaultValues['id'] pointing to a soft-deleted account must not reuse/purge it.
        $resCreateDefId = $this->runAccountImport(
            "name\nFreshCreateNoDefId\n",
            ['name'],
            Params::create()
                ->withHeaderRow()
                ->withSkipDuplicateChecking()
                ->withDefaultValues(['id' => $deletedAccId])
        );

        $this->assertEquals(1, $resCreateDefId->getCountCreated());
        $this->assertEquals(0, $resCreateDefId->getCountError());

        $freshAcc = $this->findAccount('FreshCreateNoDefId');
        $this->assertNotNull($freshAcc);
        $this->assertNotEquals($deletedAccId, $freshAcc->getId());

        $stillSoftDeleted = $this->getEntityManager()
            ->getRDBRepositoryByClass(Account::class)
            ->clone(
                OrmSelectBuilder::create()
                    ->from(Account::ENTITY_TYPE)
                    ->where(['id' => $deletedAccId])
                    ->withDeleted()
                    ->build()
            )
            ->findOne();
        $this->assertNotNull($stillSoftDeleted);
        $this->assertTrue((bool) $stillSoftDeleted->get('deleted'));
    }

    /**
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testIdleAndManualModeWithStrippedMiddleColumn(): void
    {
        $em = $this->getEntityManager();

        // 1. Idle mode (RunIdle::run) with stripped middle column ('password' on User).
        $idleResult = $this->runEntityImport(
            User::ENTITY_TYPE,
            "userName,password,lastName\nidle_mid_user,RawIdlePwd,IdleMidLast\n",
            ['userName', 'password', 'lastName'],
            Params::create()
                ->withHeaderRow()
                ->withSkipDuplicateChecking()
                ->withIdleMode()
        );

        $this->assertNotNull($idleResult->getId());

        $job = $em->getRDBRepositoryByClass(Job::class)
            ->where(['className' => RunIdle::class])
            ->order('createdAt', 'DESC')
            ->findOne();

        $this->assertNotNull($job);

        $runIdle = $this->getInjectableFactory()->create(RunIdle::class);
        $runIdle->run(JobData::create($job->getData()));

        $idleUser = $em->getRDBRepositoryByClass(User::class)
            ->where(['userName' => 'idle_mid_user'])
            ->findOne();

        $this->assertNotNull($idleUser);
        $this->assertEquals('IdleMidLast', $idleUser->get('lastName'));
        $this->assertNull($idleUser->get(User::FIELD_PASSWORD));

        // 2. Manual mode (ImportService::importById) with stripped middle column ('deleted' on Account).
        $manualResult = $this->runAccountImport(
            "name,deleted,description\nManualMidAcc,1,ManualMidDesc\n",
            ['name', 'deleted', 'description'],
            Params::create()
                ->withHeaderRow()
                ->withSkipDuplicateChecking()
                ->withManualMode()
        );

        $manualImportId = $manualResult->getId();
        $this->assertNotNull($manualImportId);

        $importService = $this->getInjectableFactory()->create(ImportService::class);
        $executedResult = $importService->importById($manualImportId);

        $this->assertEquals(1, $executedResult->getCountCreated());
        $this->assertEquals(0, $executedResult->getCountError());

        $manualAcc = $this->findAccount('ManualMidAcc');
        $this->assertNotNull($manualAcc);
        $this->assertEquals('ManualMidDesc', $manualAcc->getDescription());
        $this->assertFalse((bool) $manualAcc->get('deleted'));

        // 3. updateBy targeting a stripped column ('deleted') must not trigger SQL error or update records.
        $resStrippedUpdateBy = $this->runAccountImport(
            "deleted,name\n0,ShouldNotMatch\n",
            ['deleted', 'name'],
            Params::create()
                ->withAction(Params::ACTION_UPDATE)
                ->withHeaderRow()
                ->withUpdateBy([0])
        );

        $this->assertEquals(0, $resStrippedUpdateBy->getCountUpdated());
        $this->assertEquals(0, $resStrippedUpdateBy->getCountError());

        // 4. All columns stripped (['deleted']) must not create blank records.
        $countBefore = $em->getRDBRepositoryByClass(Account::class)->count();

        $resAllStripped = $this->runAccountImport(
            "deleted\n1\n",
            ['deleted']
        );

        $this->assertEquals(0, $resAllStripped->getCountCreated());
        $this->assertEquals(0, $resAllStripped->getCountError());
        $this->assertEquals($countBefore, $em->getRDBRepositoryByClass(Account::class)->count());
    }

    /**
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testMalformedDefaultValuesDoNotCrashImport(): void
    {
        $em = $this->getEntityManager();
        $adminUser = $this->getContainer()->getByClass(User::class);

        $team1 = $em->createEntity(Team::ENTITY_TYPE, ['name' => 'Malformed Default Team']);

        $forbiddenAccount = $em->createEntity(Account::ENTITY_TYPE, [
            'name' => 'ForbiddenParentAcc',
            'assignedUserId' => $adminUser->getId(),
        ]);

        $user = $this->createUser([
            'userName' => 'malformed_def_user',
            'lastName' => 'Malformed',
            'teamsIds' => [$team1->getId()],
            'defaultTeamId' => $team1->getId(),
        ], [
            Role::FIELD_DATA => [
                'Import' => true,
                Account::ENTITY_TYPE => [
                    Table::ACTION_CREATE => Table::LEVEL_YES,
                    Table::ACTION_READ => Table::LEVEL_OWN,
                    Table::ACTION_EDIT => Table::LEVEL_OWN,
                ],
                Contact::ENTITY_TYPE => [
                    Table::ACTION_CREATE => Table::LEVEL_YES,
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_EDIT => Table::LEVEL_ALL,
                ],
                Task::ENTITY_TYPE => [
                    Table::ACTION_CREATE => Table::LEVEL_YES,
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_EDIT => Table::LEVEL_ALL,
                ],
                Team::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_TEAM,
                ],
            ],
            'assignmentPermission' => Table::LEVEL_NO,
        ]);

        $this->authenticate('malformed_def_user');

        // 1. defaultValues['teamsIds'] = null must NOT throw LogicException("Null value set in teamsIds.").
        $resNullTeams = $this->runAccountImport(
            "name\nNullTeamsDefaultAcc\n",
            ['name'],
            Params::create()
                ->withHeaderRow()
                ->withSkipDuplicateChecking()
                ->withDefaultValues(['teamsIds' => null])
        );

        $this->assertEquals(1, $resNullTeams->getCountCreated());
        $this->assertEquals(0, $resNullTeams->getCountError());

        $nullTeamsImport = $this->getEntityManager()
            ->getRDBRepositoryByClass(ImportEntity::class)
            ->getById((string) $resNullTeams->getId());
        $this->assertEquals(ImportEntity::STATUS_COMPLETE, $nullTeamsImport?->getStatus());

        $nullTeamsAcc = $this->findAccount('NullTeamsDefaultAcc');
        $this->assertNotNull($nullTeamsAcc);
        $this->assertEquals($user->getId(), $nullTeamsAcc->get('assignedUserId'));
        $this->assertEquals([$team1->getId()], $nullTeamsAcc->getLinkMultipleIdList(Field::TEAMS));

        // 2. defaultValues['teamsIds'] = 'not-an-array' must NOT throw LogicException.
        $resStringTeams = $this->runAccountImport(
            "name\nStringTeamsDefaultAcc\n",
            ['name'],
            Params::create()
                ->withHeaderRow()
                ->withSkipDuplicateChecking()
                ->withDefaultValues(['teamsIds' => 'not-an-array'])
        );

        $this->assertEquals(1, $resStringTeams->getCountCreated());
        $this->assertEquals(0, $resStringTeams->getCountError());

        // 3. defaultValues['accountId'] = ['not-a-string'] must record TYPE_VALIDATION, not crash with TypeError.
        $resBadAccountId = $this->runEntityImport(
            Contact::ENTITY_TYPE,
            "lastName\nBadAccountIdType\n",
            ['lastName'],
            Params::create()
                ->withHeaderRow()
                ->withSkipDuplicateChecking()
                ->withDefaultValues(['accountId' => ['not-a-string']])
        );

        $this->assertEquals(0, $resBadAccountId->getCountCreated());
        $this->assertEquals(1, $resBadAccountId->getCountError());
        $this->assertSingleImportErrorType($resBadAccountId, ImportError::TYPE_VALIDATION);

        // 4. defaultValues['parentType'] = ['Account'] must record TYPE_VALIDATION, not crash with TypeError.
        $resBadParentType = $this->runEntityImport(
            Task::ENTITY_TYPE,
            "name\nBadParentTypeTask\n",
            ['name'],
            Params::create()
                ->withHeaderRow()
                ->withSkipDuplicateChecking()
                ->withDefaultValues(['parentType' => ['Account'], 'parentId' => $forbiddenAccount->getId()])
        );

        $this->assertEquals(0, $resBadParentType->getCountCreated());
        $this->assertEquals(1, $resBadParentType->getCountError());
        $this->assertSingleImportErrorType($resBadParentType, ImportError::TYPE_VALIDATION);

        // 5. defaultValues['parentId'] = ['not-a-string'] must record TYPE_VALIDATION, not crash with TypeError.
        $resBadParentId = $this->runEntityImport(
            Task::ENTITY_TYPE,
            "name\nBadParentIdTask\n",
            ['name'],
            Params::create()
                ->withHeaderRow()
                ->withSkipDuplicateChecking()
                ->withDefaultValues(['parentType' => Account::ENTITY_TYPE, 'parentId' => ['not-a-string']])
        );

        $this->assertEquals(0, $resBadParentId->getCountCreated());
        $this->assertEquals(1, $resBadParentId->getCountError());
        $this->assertSingleImportErrorType($resBadParentId, ImportError::TYPE_VALIDATION);

        // 6. defaultValues with forbidden parentType/parentId on Task -> TYPE_NO_ACCESS.
        $resForbiddenParent = $this->runEntityImport(
            Task::ENTITY_TYPE,
            "name\nForbiddenParentTask\n",
            ['name'],
            Params::create()
                ->withHeaderRow()
                ->withSkipDuplicateChecking()
                ->withDefaultValues([
                    'parentType' => Account::ENTITY_TYPE,
                    'parentId' => $forbiddenAccount->getId(),
                ])
        );

        $this->assertEquals(0, $resForbiddenParent->getCountCreated());
        $this->assertEquals(1, $resForbiddenParent->getCountError());
        $this->assertSingleImportErrorType($resForbiddenParent, ImportError::TYPE_NO_ACCESS);
    }

    /**
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testRunIdleMeetingAssignmentAndWysiwygCheckEnforceBoundUserAcl(): void
    {
        // Authenticated as admin (simulating RunIdle container context).
        $em = $this->getEntityManager();
        $adminUser = $this->getContainer()->getByClass(User::class);

        $team1 = $em->createEntity(Team::ENTITY_TYPE, ['name' => 'Meeting Idle Team 1']);
        $team2 = $em->createEntity(Team::ENTITY_TYPE, ['name' => 'Meeting Idle Team 2']);

        $otherUser = $this->createUser([
            'userName' => 'meeting_other_user',
            'lastName' => 'OtherAttendee',
            'teamsIds' => [$team2->getId()],
            'defaultTeamId' => $team2->getId(),
        ]);

        // Restricted user CAN read all Users (so LinkCheck allows reading otherUser),
        // but has assignmentPermission = 'no' (so Meeting\AssignmentChecker MUST reject otherUser in usersIds!).
        $restrictedUser = $this->createUser([
            'userName' => 'meeting_restricted_user',
            'lastName' => 'RestrictedHost',
            'teamsIds' => [$team1->getId()],
            'defaultTeamId' => $team1->getId(),
        ], [
            Role::FIELD_DATA => [
                'Import' => true,
                Meeting::ENTITY_TYPE => [
                    Table::ACTION_CREATE => Table::LEVEL_YES,
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_EDIT => Table::LEVEL_ALL,
                ],
                KnowledgeBaseArticle::ENTITY_TYPE => [
                    Table::ACTION_CREATE => Table::LEVEL_YES,
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_EDIT => Table::LEVEL_ALL,
                ],
                User::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                ],
                Team::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                ],
            ],
            'assignmentPermission' => Table::LEVEL_NO,
        ]);

        $adminInlineAtt = $em->getRDBRepositoryByClass(Attachment::class)->getNew();
        $adminInlineAtt
            ->setName('secret-inline.png')
            ->setType('image/png')
            ->setRole(Attachment::ROLE_INLINE_ATTACHMENT)
            ->setContents('fake-png-bytes');
        $em->saveEntity($adminInlineAtt, [SaveOption::CREATED_BY_ID => $adminUser->getId()]);

        // Warm up ONE Import instance as admin on Meeting first to populate any cached checkers.
        $import = $this->getInjectableFactory()->create(Import::class);

        $adminMeetingAtt = $this->createImportAttachment(
            "name,dateStart,dateEnd,assignedUserId,usersIds\nAdminWarmupMeeting,2026-01-10 10:00,2026-01-10 11:00,{$otherUser->getId()},{$otherUser->getId()}\n"
        );

        $adminRes = $import
            ->setEntityType(Meeting::ENTITY_TYPE)
            ->setParams(Params::create()->withHeaderRow()->withSkipDuplicateChecking())
            ->setAttachmentId($adminMeetingAtt->getId())
            ->setAttributeList(['name', 'dateStart', 'dateEnd', 'assignedUserId', 'usersIds'])
            ->run();

        $this->assertEquals(1, $adminRes->getCountCreated());

        // Now switch the SAME Import instance to restrictedUser (RunIdle pattern).
        $restrictedUserFetched = $em->getRDBRepositoryByClass(User::class)->getById($restrictedUser->getId());
        $this->assertNotNull($restrictedUserFetched);
        $import->setUser($restrictedUserFetched);

        // 1. Meeting with otherUser in usersIds must be rejected by Meeting\AssignmentChecker under restrictedUser's Acl.
        $attBadMeeting = $this->createImportAttachment(
            "name,dateStart,dateEnd,assignedUserId,usersIds\nForbiddenAttendeeMeeting,2026-01-11 10:00,2026-01-11 11:00,{$restrictedUser->getId()},{$otherUser->getId()}\n",
            $restrictedUser->getId()
        );

        $resBadMeeting = $import
            ->setEntityType(Meeting::ENTITY_TYPE)
            ->setParams(Params::create()->withHeaderRow()->withSkipDuplicateChecking())
            ->setAttachmentId($attBadMeeting->getId())
            ->setAttributeList(['name', 'dateStart', 'dateEnd', 'assignedUserId', 'usersIds'])
            ->run();

        $this->assertEquals(0, $resBadMeeting->getCountCreated());
        $this->assertEquals(1, $resBadMeeting->getCountError());
        $this->assertSingleImportErrorType($resBadMeeting, ImportError::TYPE_NO_ACCESS);
        $this->assertNull(
            $em->getRDBRepositoryByClass(Meeting::class)->where(['name' => 'ForbiddenAttendeeMeeting'])->findOne()
        );

        // Positive control: Meeting with self in usersIds succeeds.
        $attGoodMeeting = $this->createImportAttachment(
            "name,dateStart,dateEnd,assignedUserId,usersIds\nSelfAttendeeMeeting,2026-01-12 10:00,2026-01-12 11:00,{$restrictedUser->getId()},{$restrictedUser->getId()}\n",
            $restrictedUser->getId()
        );

        $resGoodMeeting = $import
            ->setEntityType(Meeting::ENTITY_TYPE)
            ->setParams(Params::create()->withHeaderRow()->withSkipDuplicateChecking())
            ->setAttachmentId($attGoodMeeting->getId())
            ->setAttributeList(['name', 'dateStart', 'dateEnd', 'assignedUserId', 'usersIds'])
            ->run();

        $this->assertEquals(1, $resGoodMeeting->getCountCreated());
        $this->assertEquals(0, $resGoodMeeting->getCountError());

        // 2. WysiwygCheck must reject KnowledgeBaseArticle referencing admin's inline attachment under restrictedUser.
        $bodyHtml = '<p><img src="?entryPoint=attachment&amp;id=' . $adminInlineAtt->getId() . '"></p>';
        $attWysiwyg = $this->createImportAttachment(
            "name,body\nBlockedInlineKb,\"{$bodyHtml}\"\n",
            $restrictedUser->getId()
        );

        $resWysiwyg = $import
            ->setEntityType(KnowledgeBaseArticle::ENTITY_TYPE)
            ->setParams(Params::create()->withHeaderRow()->withSkipDuplicateChecking())
            ->setAttachmentId($attWysiwyg->getId())
            ->setAttributeList(['name', 'body'])
            ->run();

        $this->assertEquals(0, $resWysiwyg->getCountCreated());
        $this->assertEquals(1, $resWysiwyg->getCountError());
        $this->assertSingleImportErrorType($resWysiwyg, ImportError::TYPE_NO_ACCESS);
        $this->assertNull(
            $em->getRDBRepositoryByClass(KnowledgeBaseArticle::class)->where(['name' => 'BlockedInlineKb'])->findOne()
        );
    }

    /**
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testUpdateRetainingPreExistingLinkMultipleAndRelateOnImportFieldAcl(): void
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

        $em = $this->getEntityManager();
        $adminUser = $this->getContainer()->getByClass(User::class);

        $team1 = $em->createEntity(Team::ENTITY_TYPE, ['name' => 'Retain Team 1']);
        $team1b = $em->createEntity(Team::ENTITY_TYPE, ['name' => 'Retain Team 1B']);
        $adminTeam = $em->createEntity(Team::ENTITY_TYPE, ['name' => 'Retain Admin Team']);
        $adminTeam2 = $em->createEntity(Team::ENTITY_TYPE, ['name' => 'Retain Admin Team 2']);

        $userTeam = $this->createUser([
            'userName' => 'retain_team_user',
            'lastName' => 'Retainer',
            'teamsIds' => [$team1->getId(), $team1b->getId()],
            'defaultTeamId' => $team1->getId(),
        ], [
            Role::FIELD_DATA => [
                'Import' => true,
                Account::ENTITY_TYPE => [
                    Table::ACTION_CREATE => Table::LEVEL_YES,
                    Table::ACTION_READ => Table::LEVEL_OWN,
                    Table::ACTION_EDIT => Table::LEVEL_OWN,
                ],
                Team::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_TEAM,
                ],
            ],
            'assignmentPermission' => Table::LEVEL_TEAM,
        ]);

        // Admin creates an Account owned by userTeam that already has adminTeam attached.
        $existingAcc = $em->createEntity(Account::ENTITY_TYPE, [
            'name' => 'PreExistingAdminTeamAcc',
            'assignedUserId' => $userTeam->getId(),
            'teamsIds' => [$team1->getId(), $adminTeam->getId()],
        ]);

        // Admin also creates an Account owned by admin (not editable by userTeam) and a soft-deleted Account.
        $adminOwnedAcc = $em->createEntity(Account::ENTITY_TYPE, [
            'name' => 'AdminOnlyCreateAndUpdate',
            'description' => 'UntouchedAdminDesc',
            'assignedUserId' => $adminUser->getId(),
        ]);

        $softDelAcc = $em->createEntity(Account::ENTITY_TYPE, [
            'name' => 'SoftDelNoPurge',
            'assignedUserId' => $adminUser->getId(),
        ]);
        $softDelId = $softDelAcc->getId();
        $em->removeEntity($softDelAcc);

        $partnerAcc = $em->createEntity(Account::ENTITY_TYPE, [
            'name' => 'PartnerFieldAclAcc',
            'type' => Account::TYPE_PARTNER,
        ]);

        $this->createUser('relate_foreign_field_no', [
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
                Account::ENTITY_TYPE => [
                    'type' => [
                        Table::ACTION_READ => Table::LEVEL_NO,
                        Table::ACTION_EDIT => Table::LEVEL_NO,
                    ],
                ],
            ],
        ]);

        $this->createUser('relate_link_edit_no', [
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

        // Part A: ACTION_UPDATE retaining pre-existing unreadable adminTeam while adding readable team1b succeeds,
        // while adding a NEW unreadable adminTeam2 fails with TYPE_NO_ACCESS.
        $this->authenticate('retain_team_user');

        $resRetainOk = $this->runAccountImport(
            "id,teamsIds\n{$existingAcc->getId()},\"{$team1->getId()},{$team1b->getId()},{$adminTeam->getId()}\"\n",
            ['id', 'teamsIds'],
            Params::create()
                ->withAction(Params::ACTION_UPDATE)
                ->withHeaderRow()
                ->withUpdateBy([0])
        );

        $this->assertEquals(1, $resRetainOk->getCountUpdated());
        $this->assertEquals(0, $resRetainOk->getCountError());

        $reloadedExisting = $this->getEntityManager()
            ->getRDBRepositoryByClass(Account::class)
            ->getById($existingAcc->getId());
        $this->assertNotNull($reloadedExisting);
        $this->assertEqualsCanonicalizing(
            [$team1->getId(), $team1b->getId(), $adminTeam->getId()],
            $reloadedExisting->getLinkMultipleIdList(Field::TEAMS)
        );

        $resAddForbiddenTeam = $this->runAccountImport(
            "id,teamsIds\n{$existingAcc->getId()},\"{$team1->getId()},{$adminTeam->getId()},{$adminTeam2->getId()}\"\n",
            ['id', 'teamsIds'],
            Params::create()
                ->withAction(Params::ACTION_UPDATE)
                ->withHeaderRow()
                ->withUpdateBy([0])
        );

        $this->assertEquals(0, $resAddForbiddenTeam->getCountUpdated());
        $this->assertEquals(1, $resAddForbiddenTeam->getCountError());
        $this->assertSingleImportErrorType($resAddForbiddenTeam, ImportError::TYPE_NO_ACCESS);

        // Part B: ACTION_CREATE_AND_UPDATE must reject forbidden existing record and never purge soft-deleted row on rejected create.
        $resUpsertSafety = $this->runAccountImport(
            "id,name,description,assignedUserId\n"
            . "{$adminOwnedAcc->getId()},AdminOnlyCreateAndUpdate,HackedDesc,{$userTeam->getId()}\n"
            . "{$softDelId},RejectedCreateOverSoftDel,BadDesc,{$adminUser->getId()}\n",
            ['id', 'name', 'description', 'assignedUserId'],
            Params::create()
                ->withAction(Params::ACTION_CREATE_AND_UPDATE)
                ->withHeaderRow()
                ->withSkipDuplicateChecking()
                ->withUpdateBy([0])
        );

        $this->assertEquals(0, $resUpsertSafety->getCountCreated());
        $this->assertEquals(0, $resUpsertSafety->getCountUpdated());
        $this->assertEquals(2, $resUpsertSafety->getCountError());

        $reloadedAdminOwned = $this->getEntityManager()
            ->getRDBRepositoryByClass(Account::class)
            ->getById($adminOwnedAcc->getId());
        $this->assertEquals('UntouchedAdminDesc', $reloadedAdminOwned?->getDescription());

        $stillDeleted = $this->getEntityManager()
            ->getRDBRepositoryByClass(Account::class)
            ->clone(
                OrmSelectBuilder::create()
                    ->from(Account::ENTITY_TYPE)
                    ->where(['id' => $softDelId])
                    ->withDeleted()
                    ->build()
            )
            ->findOne();
        $this->assertNotNull($stillDeleted);
        $this->assertTrue((bool) $stillDeleted->get('deleted'));

        // Part C: relateOnImport field-level ACL (Account.type read=no AND Contact.account edit=no).
        $this->authenticate('relate_foreign_field_no');

        $resForeignFieldNo = $this->runEntityImport(
            Contact::ENTITY_TYPE,
            "lastName,accountType\nNoForeignTypeRead,Partner\n",
            ['lastName', 'accountType']
        );

        $this->assertEquals(1, $resForeignFieldNo->getCountCreated());
        $contact1 = $this->getEntityManager()
            ->getRDBRepositoryByClass(Contact::class)
            ->where(['lastName' => 'NoForeignTypeRead'])
            ->findOne();
        $this->assertNotNull($contact1);
        $this->assertNull($contact1->getAccount()?->getId());

        $this->authenticate('relate_link_edit_no');

        $resLinkEditNo = $this->runEntityImport(
            Contact::ENTITY_TYPE,
            "lastName,accountType\nNoAccountEditLink,Partner\n",
            ['lastName', 'accountType']
        );

        $this->assertEquals(1, $resLinkEditNo->getCountCreated());
        $contact2 = $this->getEntityManager()
            ->getRDBRepositoryByClass(Contact::class)
            ->where(['lastName' => 'NoAccountEditLink'])
            ->findOne();
        $this->assertNotNull($contact2);
        $this->assertNotEquals($partnerAcc->getId(), $contact2->getAccount()?->getId());
        $this->assertNull($contact2->getAccount()?->getId());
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
    private function runAccountImport(string $contents, array $attributeList, ?Params $params = null): Result
    {
        return $this->runEntityImport(Account::ENTITY_TYPE, $contents, $attributeList, $params);
    }

    /**
     * @param string[] $attributeList
     * @noinspection PhpUnhandledExceptionInspection
     */
    private function runEntityImport(
        string $entityType,
        string $contents,
        array $attributeList,
        ?Params $params = null,
    ): Result {

        $attachment = $this->createImportAttachment($contents);

        $import = $this->getInjectableFactory()->create(Import::class);

        $params ??= Params::create()
            ->withHeaderRow()
            ->withSkipDuplicateChecking();

        return $import
            ->setEntityType($entityType)
            ->setParams($params)
            ->setAttachmentId($attachment->getId())
            ->setAttributeList($attributeList)
            ->run();
    }

    private function createImportAttachment(string $contents, ?string $createdById = null): Attachment
    {
        $em = $this->getEntityManager();

        $attachment = $em->getRDBRepositoryByClass(Attachment::class)->getNew();
        $attachment
            ->setName('test.csv')
            ->setType('text/csv')
            ->setRole(Import::FILE_ROLE)
            ->setContents($contents);

        $options = [];

        if ($createdById !== null) {
            $options[SaveOption::CREATED_BY_ID] = $createdById;
        }

        $em->saveEntity($attachment, $options);

        return $attachment;
    }

    /**
     * @return ImportError[]
     */
    private function getImportErrors(Result $result): array
    {
        $importId = $result->getId();
        $this->assertNotNull($importId);

        $collection = $this->getEntityManager()
            ->getRDBRepositoryByClass(ImportError::class)
            ->where(['importId' => $importId])
            ->order('rowIndex', 'ASC')
            ->find();

        return iterator_to_array($collection, false);
    }

    private function assertSingleImportErrorType(Result $result, string $expectedType): void
    {
        $errors = $this->getImportErrors($result);

        $this->assertCount(1, $errors);
        $this->assertEquals($expectedType, $errors[0]->getType());
    }

    /**
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testLinkMultipleColumnsEnforceLinkCheckAndAssignmentChecker(): void
    {
        $em = $this->getEntityManager();

        $adminAccount = $em->getRDBRepositoryByClass(Account::class)->getNew();
        $adminAccount->set('name', 'SecretColumnsAccount');
        $em->saveEntity($adminAccount);

        $otherUser = $this->createUser('other_cols_user', [
            Role::FIELD_DATA => [
                Meeting::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                ],
            ],
        ]);

        $restrictedUser = $this->createUser('cols_restricted_user', [
            Role::FIELD_DATA => [
                'Import' => true,
                Contact::ENTITY_TYPE => [
                    Table::ACTION_CREATE => Table::LEVEL_YES,
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_EDIT => Table::LEVEL_ALL,
                ],
                Account::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_NO,
                ],
                Meeting::ENTITY_TYPE => [
                    Table::ACTION_CREATE => Table::LEVEL_YES,
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_EDIT => Table::LEVEL_ALL,
                ],
                User::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                ],
            ],
            'assignmentPermission' => Table::LEVEL_NO,
        ]);

        $this->authenticate('cols_restricted_user');

        // 1. Contact.accountsColumns via CSV without accountsIds must be blocked by LinkCheck.
        $columnsJson = json_encode([$adminAccount->getId() => ['role' => 'CEO']], JSON_THROW_ON_ERROR);
        $csvEscaped = '"' . str_replace('"', '""', $columnsJson) . '"';

        $resContactCsv = $this->runEntityImport(
            Contact::ENTITY_TYPE,
            "lastName,accountsColumns\nBypassContactCsv,{$csvEscaped}\n",
            ['lastName', 'accountsColumns']
        );

        $this->assertEquals(0, $resContactCsv->getCountCreated());
        $this->assertEquals(1, $resContactCsv->getCountError());
        $this->assertSingleImportErrorType($resContactCsv, ImportError::TYPE_NO_ACCESS);

        // 2. Contact.accountsColumns via defaultValues without accountsIds must also be blocked.
        $resContactDef = $this->runEntityImport(
            Contact::ENTITY_TYPE,
            "lastName\nBypassContactDef\n",
            ['lastName'],
            Params::create()
                ->withHeaderRow()
                ->withSkipDuplicateChecking()
                ->withDefaultValues([
                    'accountsColumns' => (object) [
                        $adminAccount->getId() => (object) ['role' => 'CEO'],
                    ],
                ])
        );

        $this->assertEquals(0, $resContactDef->getCountCreated());
        $this->assertEquals(1, $resContactDef->getCountError());
        $this->assertSingleImportErrorType($resContactDef, ImportError::TYPE_NO_ACCESS);

        // 3. Meeting.usersColumns without usersIds must be blocked by Meeting\AssignmentChecker.
        $usersColsJson = json_encode([$otherUser->getId() => ['status' => 'None']], JSON_THROW_ON_ERROR);
        $usersColsCsv = '"' . str_replace('"', '""', $usersColsJson) . '"';

        $resMeeting = $this->runEntityImport(
            Meeting::ENTITY_TYPE,
            "name,dateStart,dateEnd,assignedUserId,usersColumns\n" .
            "EvilColsMeeting,2026-01-10 10:00,2026-01-10 11:00,{$restrictedUser->getId()},{$usersColsCsv}\n",
            ['name', 'dateStart', 'dateEnd', 'assignedUserId', 'usersColumns']
        );

        $this->assertEquals(0, $resMeeting->getCountCreated());
        $this->assertEquals(1, $resMeeting->getCountError());
        $this->assertSingleImportErrorType($resMeeting, ImportError::TYPE_NO_ACCESS);

        $createdMeeting = $em->getRDBRepositoryByClass(Meeting::class)
            ->where(['name' => 'EvilColsMeeting'])
            ->findOne();
        $this->assertNull($createdMeeting);
    }

    /**
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testTargetListIdAndSourceEmailIdEnforceAclOnImport(): void
    {
        $em = $this->getEntityManager();

        $adminTargetList = $em->getRDBRepositoryByClass(TargetList::class)->getNew();
        $adminTargetList->set('name', 'AdminOnlyTargetList');
        $em->saveEntity($adminTargetList);

        $adminEmail = $em->getRDBRepositoryByClass(Email::class)->getNew();
        $adminEmail->setMultiple([
            'name' => 'AdminIcsEmail',
            'status' => Email::STATUS_ARCHIVED,
            'icsContents' => "BEGIN:VCALENDAR\r\nBEGIN:VEVENT\r\nUID:admin-ics-uid\r\nEND:VEVENT\r\nEND:VCALENDAR",
        ]);
        $em->saveEntity($adminEmail);

        $user1 = $this->createUser('nonrel_link_user', [
            Role::FIELD_DATA => [
                'Import' => true,
                Account::ENTITY_TYPE => [
                    Table::ACTION_CREATE => Table::LEVEL_YES,
                    Table::ACTION_READ => Table::LEVEL_OWN,
                    Table::ACTION_EDIT => Table::LEVEL_OWN,
                ],
                Meeting::ENTITY_TYPE => [
                    Table::ACTION_CREATE => Table::LEVEL_YES,
                    Table::ACTION_READ => Table::LEVEL_OWN,
                    Table::ACTION_EDIT => Table::LEVEL_OWN,
                ],
                TargetList::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_NO,
                ],
                Email::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_NO,
                    Table::ACTION_EDIT => Table::LEVEL_NO,
                ],
            ],
            'assignmentPermission' => Table::LEVEL_NO,
        ]);

        $this->createUser('targetlist_allowed_user', [
            Role::FIELD_DATA => [
                'Import' => true,
                Account::ENTITY_TYPE => [
                    Table::ACTION_CREATE => Table::LEVEL_YES,
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_EDIT => Table::LEVEL_ALL,
                ],
                TargetList::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                ],
            ],
        ]);

        $this->createUser('targetlists_field_no_user', [
            Role::FIELD_DATA => [
                'Import' => true,
                Account::ENTITY_TYPE => [
                    Table::ACTION_CREATE => Table::LEVEL_YES,
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_EDIT => Table::LEVEL_ALL,
                ],
                TargetList::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                ],
            ],
            Role::FIELD_FIELD_DATA => [
                Account::ENTITY_TYPE => [
                    'targetLists' => [
                        Table::ACTION_READ => Table::LEVEL_YES,
                        Table::ACTION_EDIT => Table::LEVEL_NO,
                    ],
                ],
            ],
        ]);

        $this->authenticate('nonrel_link_user');

        // 1. Account.targetListId (CSV and defaultValues) targeting unreadable TargetList must be blocked.
        $resTargetCsv = $this->runAccountImport(
            "name,targetListId\nBypassTargetCsv,{$adminTargetList->getId()}\n",
            ['name', 'targetListId']
        );

        $this->assertEquals(0, $resTargetCsv->getCountCreated());
        $this->assertEquals(1, $resTargetCsv->getCountError());
        $this->assertSingleImportErrorType($resTargetCsv, ImportError::TYPE_NO_ACCESS);

        $resTargetDef = $this->runAccountImport(
            "name\nBypassTargetDef\n",
            ['name'],
            Params::create()
                ->withHeaderRow()
                ->withSkipDuplicateChecking()
                ->withDefaultValues(['targetListId' => $adminTargetList->getId()])
        );

        $this->assertEquals(0, $resTargetDef->getCountCreated());
        $this->assertEquals(1, $resTargetDef->getCountError());
        $this->assertSingleImportErrorType($resTargetDef, ImportError::TYPE_NO_ACCESS);

        $linkedCount = $em->getRDBRepositoryByClass(TargetList::class)
            ->getRelation($adminTargetList, 'accounts')
            ->count();
        $this->assertEquals(0, $linkedCount);

        // 2. Meeting.sourceEmailId (CSV and defaultValues) must NOT mutate Admin's unreadable Email.
        $resSourceCsv = $this->runEntityImport(
            Meeting::ENTITY_TYPE,
            "name,dateStart,dateEnd,assignedUserId,sourceEmailId\n" .
            "MeetingSourceCsv,2026-01-12 10:00,2026-01-12 11:00,{$user1->getId()},{$adminEmail->getId()}\n",
            ['name', 'dateStart', 'dateEnd', 'assignedUserId', 'sourceEmailId']
        );

        $this->assertEquals(1, $resSourceCsv->getCountCreated());

        $resSourceDef = $this->runEntityImport(
            Meeting::ENTITY_TYPE,
            "name,dateStart,dateEnd,assignedUserId\n" .
            "MeetingSourceDef,2026-01-13 10:00,2026-01-13 11:00,{$user1->getId()}\n",
            ['name', 'dateStart', 'dateEnd', 'assignedUserId'],
            Params::create()
                ->withHeaderRow()
                ->withSkipDuplicateChecking()
                ->withDefaultValues(['sourceEmailId' => $adminEmail->getId()])
        );

        $this->assertEquals(1, $resSourceDef->getCountCreated());

        $reloadedEmail = $em->getRDBRepositoryByClass(Email::class)->getById($adminEmail->getId());
        $this->assertNotNull($reloadedEmail);
        $this->assertNull($reloadedEmail->get('createdEventId'));
        $this->assertNull($reloadedEmail->get('createdEventType'));

        // 3. Positive control: user with TargetList read access CAN import with targetListId.
        $this->authenticate('targetlist_allowed_user');

        $resAllowed = $this->runAccountImport(
            "name,targetListId\nAllowedTargetAcc,{$adminTargetList->getId()}\n",
            ['name', 'targetListId']
        );

        $this->assertEquals(1, $resAllowed->getCountCreated());
        $this->assertEquals(0, $resAllowed->getCountError());

        $allowedAcc = $this->findAccount('AllowedTargetAcc');
        $this->assertNotNull($allowedAcc);
        $this->assertTrue(
            $em->getRDBRepositoryByClass(TargetList::class)
                ->getRelation($adminTargetList, 'accounts')
                ->isRelated($allowedAcc)
        );

        // 4. Even with TargetList.read = all, if Account.targetLists field ACL is edit = no, targetListId must be blocked.
        $this->authenticate('targetlists_field_no_user');

        $resTargetFieldNo = $this->runAccountImport(
            "name,targetListId\nBlockedFieldTargetAcc,{$adminTargetList->getId()}\n",
            ['name', 'targetListId']
        );

        $this->assertEquals(0, $resTargetFieldNo->getCountCreated());
        $this->assertEquals(1, $resTargetFieldNo->getCountError());
        $this->assertSingleImportErrorType($resTargetFieldNo, ImportError::TYPE_NO_ACCESS);
    }

    /**
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testFieldEditAclEnforcedForSyntheticEmailPhoneAndPersonNameParts(): void
    {
        $em = $this->getEntityManager();

        $this->createUser('field_acl_synth_user', [
            Role::FIELD_DATA => [
                'Import' => true,
                Account::ENTITY_TYPE => [
                    Table::ACTION_CREATE => Table::LEVEL_YES,
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_EDIT => Table::LEVEL_ALL,
                ],
                Contact::ENTITY_TYPE => [
                    Table::ACTION_CREATE => Table::LEVEL_YES,
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_EDIT => Table::LEVEL_ALL,
                ],
            ],
            Role::FIELD_FIELD_DATA => [
                Account::ENTITY_TYPE => [
                    'emailAddress' => [
                        Table::ACTION_READ => Table::LEVEL_YES,
                        Table::ACTION_EDIT => Table::LEVEL_NO,
                    ],
                    'phoneNumber' => [
                        Table::ACTION_READ => Table::LEVEL_YES,
                        Table::ACTION_EDIT => Table::LEVEL_NO,
                    ],
                ],
                Contact::ENTITY_TYPE => [
                    'firstName' => [
                        Table::ACTION_READ => Table::LEVEL_YES,
                        Table::ACTION_EDIT => Table::LEVEL_NO,
                    ],
                ],
            ],
        ]);

        $this->authenticate('field_acl_synth_user');

        // 1. Synthetic emailAddress2 and phoneNumberOffice must be blocked when emailAddress/phoneNumber edit=no.
        $resAcc = $this->runAccountImport(
            "name,emailAddress2,phoneNumberOffice\nSynthFieldAclAcc,evil@example.com,+15551234567\n",
            ['name', 'emailAddress2', 'phoneNumberOffice']
        );

        $this->assertEquals(1, $resAcc->getCountCreated());
        $this->assertEquals(0, $resAcc->getCountError());

        $acc = $this->findAccount('SynthFieldAclAcc');
        $this->assertNotNull($acc);
        $this->assertNull($acc->get('emailAddress'));
        $this->assertNull($acc->get('phoneNumber'));

        // 2. Contact.name splitting must NOT write firstName when firstName edit=no, while lastName is still saved.
        $resContact = $this->runEntityImport(
            Contact::ENTITY_TYPE,
            "name\nInjectedFirst ValidLast\n",
            ['name'],
            Params::create()
                ->withHeaderRow()
                ->withSkipDuplicateChecking()
                ->withPersonNameFormat('f l')
        );

        $this->assertEquals(1, $resContact->getCountCreated());
        $this->assertEquals(0, $resContact->getCountError());

        $contact = $em->getRDBRepositoryByClass(Contact::class)
            ->where(['lastName' => 'ValidLast'])
            ->findOne();

        $this->assertNotNull($contact);
        $this->assertNull($contact->getFirstName());
        $this->assertEquals('ValidLast', $contact->getLastName());

        // 3. Non-string attributeList elements must not throw TypeError.
        /** @var string[] $mixedAttributeList */
        $mixedAttributeList = ['name', null];
        $resNonString = $this->runAccountImport(
            "name,ignored\nNonStringAttrAcc,IgnoredVal\n",
            $mixedAttributeList
        );

        $this->assertEquals(1, $resNonString->getCountCreated());
        $this->assertEquals(0, $resNonString->getCountError());
        $this->assertNotNull($this->findAccount('NonStringAttrAcc'));
    }

    /**
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testExportErrorsPreservesLogicalRowsAcrossMultilineAndCrEndings(): void
    {
        $this->createImportUser();

        /** @var FileStorageManager $fileStorageManager */
        $fileStorageManager = $this->getContainer()->get('fileStorageManager');
        $service = $this->getInjectableFactory()->create(ImportService::class);
        $em = $this->getEntityManager();

        $exportErrorsContent = function (Result $result) use ($service, $em, $fileStorageManager): string {
            $importId = $result->getId();
            $this->assertNotNull($importId);

            $exportAttachmentId = $service->exportErrors($importId);
            $this->assertNotNull($exportAttachmentId);

            $exportAttachment = $em->getRDBRepositoryByClass(Attachment::class)->getById($exportAttachmentId);
            $this->assertNotNull($exportAttachment);

            return $fileStorageManager->getContents($exportAttachment);
        };

        // 1. Multi-line quoted cell BEFORE an error row must not shift seek or leak prior valid record.
        $csvMultilineCell =
            "name,description,website\n" .
            "\"Acme\",\"Line 1\nLine 2\",https://example.com\n" .
            "Bad Row,Desc,not a url\n";

        $res1 = $this->runAccountImport($csvMultilineCell, ['name', 'description', 'website']);
        $this->assertEquals(1, $res1->getCountCreated());
        $this->assertEquals(1, $res1->getCountError());
        $this->assertEquals(
            "name,description,website\nBad Row,Desc,not a url\n",
            $exportErrorsContent($res1)
        );

        // 2. Multi-line quoted header must be exported intact along with the failed row.
        $csvMultilineHeader =
            "\"Account\nName\",website\n" .
            "Bad Header Row,not a url\n";

        $res2 = $this->runAccountImport($csvMultilineHeader, ['name', 'website']);
        $this->assertEquals(0, $res2->getCountCreated());
        $this->assertEquals(1, $res2->getCountError());
        $this->assertEquals(
            "\"Account\nName\",website\nBad Header Row,not a url\n",
            $exportErrorsContent($res2)
        );

        // 3. Classic CR (\r) line endings must export ONLY header + failed row (never leak valid rows).
        $csvCr =
            "name,website\r" .
            "GoodCr,https://example.com\r" .
            "BadCr,not a url\r";

        $res3 = $this->runAccountImport($csvCr, ['name', 'website']);
        $this->assertEquals(1, $res3->getCountCreated());
        $this->assertEquals(1, $res3->getCountError());
        $this->assertEquals(
            "name,website\nBadCr,not a url\n",
            $exportErrorsContent($res3)
        );

        // 4. Error row itself containing a newline inside a quoted field must be exported complete.
        $csvMultilineErrorRow =
            "name,description,website\n" .
            "\"Bad\nName\",\"Error\nDetail\",not a url";

        $res4 = $this->runAccountImport($csvMultilineErrorRow, ['name', 'description', 'website']);
        $this->assertEquals(0, $res4->getCountCreated());
        $this->assertEquals(1, $res4->getCountError());
        $this->assertEquals(
            "name,description,website\n\"Bad\nName\",\"Error\nDetail\",not a url\n",
            $exportErrorsContent($res4)
        );
    }

    /**
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testCsvExportAndReimportRoundTripWithNulBeforeQuote(): void
    {
        $em = $this->getEntityManager();

        $source = $em->getRDBRepositoryByClass(Account::class)->getNew();
        $source->setMultiple([
            'name' => "Acme\0\",Injected",
            'billingAddressCity' => 'Berlin',
        ]);
        $em->saveEntity($source);

        $exportResult = $this->getInjectableFactory()
            ->create(ExportFactory::class)
            ->create()
            ->setParams(
                ExportParams::create(Account::ENTITY_TYPE)
                    ->withFormat('csv')
                    ->withAttributeList(['name', 'billingAddressCity'])
            )
            ->run();

        $exportAttachment = $em->getRDBRepositoryByClass(Attachment::class)
            ->getById($exportResult->getAttachmentId());
        $this->assertNotNull($exportAttachment);

        /** @var FileStorageManager $fileStorageManager */
        $fileStorageManager = $this->getContainer()->get('fileStorageManager');
        $exportedCsv = $fileStorageManager->getContents($exportAttachment);

        $this->assertSame(
            "name,billingAddressCity\n\"Acme\0\"\",Injected\",Berlin\n",
            $exportedCsv
        );

        $em->removeEntity($source);

        $this->createImportUser();

        $importResult = $this->runAccountImport($exportedCsv, ['name', 'billingAddressCity']);
        $this->assertEquals(1, $importResult->getCountCreated());
        $this->assertEquals(0, $importResult->getCountError());

        $reimported = $this->findAccount("Acme\0\",Injected");
        $this->assertNotNull($reimported);
        $this->assertEquals('Berlin', $reimported->get('billingAddressCity'));
    }

    /**
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testRunIdleMarksFailedOnRevokedScopeOrPortalAndEnforcesDynamicLogicRequired(): void
    {
        $em = $this->getEntityManager();

        $userNoImport = $this->createUser('idle_revoked_import', [
            Role::FIELD_DATA => [
                'Import' => false,
                Account::ENTITY_TYPE => [
                    Table::ACTION_CREATE => Table::LEVEL_YES,
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_EDIT => Table::LEVEL_ALL,
                ],
            ],
        ]);

        $portalUser = $this->createUser([
            'userName' => 'idle_portal_user',
            'type' => User::TYPE_PORTAL,
        ]);

        $dynUser = $this->createUser('idle_dynlogic_user', [
            Role::FIELD_DATA => [
                'Import' => true,
                Account::ENTITY_TYPE => [
                    Table::ACTION_CREATE => Table::LEVEL_YES,
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_EDIT => Table::LEVEL_ALL,
                ],
            ],
        ]);
        $adminUser = $this->createUser(['userName' => 'idle_dynlogic_admin', 'type' => User::TYPE_ADMIN]);

        // Dynamic logic: description is required ONLY for $dynUser (NOT system, NOT admin).
        $metadata = $this->getContainer()->get('metadata');
        $metadata->set('logicDefs', Account::ENTITY_TYPE, [
            'fields' => [
                'description' => [
                    'required' => [
                        'conditionGroup' => [
                            (object) [
                                'type' => 'equals',
                                'attribute' => '$user.id',
                                'value' => $dynUser->getId(),
                            ],
                        ],
                    ],
                ],
            ],
        ]);
        $metadata->save();

        $this->getContainer()->get('dataManager')->clearCache();
        $this->getContainer()->get('dataManager')->rebuildMetadata();
        $this->reCreateApplication(reuse: false);

        $em = $this->getEntityManager();
        $csvAtt1 = $this->createImportAttachment("name\nRevokedScopeAcc\n");
        $csvAtt2 = $this->createImportAttachment("name\nPortalAcc\n");
        $csvAtt3 = $this->createImportAttachment("name\nDynUserMissingDesc\n");
        $csvAtt3->set('createdById', $dynUser->getId());
        $em->saveEntity($csvAtt3);
        $csvAtt4 = $this->createImportAttachment("name\nDynAdminMissingDesc\n");

        $importRevoked = $em->createEntity(ImportEntity::ENTITY_TYPE, [
            'entityType' => Account::ENTITY_TYPE,
            'status' => ImportEntity::STATUS_PENDING,
            'fileId' => $csvAtt1->getId(),
        ]);
        $importPortal = $em->createEntity(ImportEntity::ENTITY_TYPE, [
            'entityType' => Account::ENTITY_TYPE,
            'status' => ImportEntity::STATUS_PENDING,
            'fileId' => $csvAtt2->getId(),
        ]);
        $importDynUser = $em->createEntity(ImportEntity::ENTITY_TYPE, [
            'entityType' => Account::ENTITY_TYPE,
            'status' => ImportEntity::STATUS_PENDING,
            'fileId' => $csvAtt3->getId(),
        ]);
        $importDynAdmin = $em->createEntity(ImportEntity::ENTITY_TYPE, [
            'entityType' => Account::ENTITY_TYPE,
            'status' => ImportEntity::STATUS_PENDING,
            'fileId' => $csvAtt4->getId(),
        ]);

        // Run under genuine 'system' container user (background job context).
        $this->authenticate(null);
        $this->assertSame('system', $this->getContainer()->getByClass(User::class)->getId());

        $job = $this->getInjectableFactory()->create(RunIdle::class);
        $rawParams = Params::create()->withHeaderRow()->withSkipDuplicateChecking()->getRaw();

        // 1. Revoked Import scope -> RunIdle throws AND marks Import record Failed (not stuck Pending).
        $threwRevoked = false;
        try {
            $job->run(\Espo\Core\Job\Job\Data::create((object) [
                'entityType' => Account::ENTITY_TYPE,
                'attachmentId' => $csvAtt1->getId(),
                'importId' => $importRevoked->getId(),
                'importAttributeList' => ['name'],
                'userId' => $userNoImport->getId(),
                'params' => $rawParams,
            ]));
        } catch (\RuntimeException) {
            $threwRevoked = true;
        }
        $this->assertTrue($threwRevoked, 'RunIdle must reject user without Import scope.');
        $em->refreshEntity($importRevoked);
        $this->assertSame(ImportEntity::STATUS_FAILED, $importRevoked->get('status'));
        $this->assertNull($this->findAccount('RevokedScopeAcc'));

        // 2. Portal user -> RunIdle throws AND marks Import record Failed.
        $threwPortal = false;
        try {
            $job->run(\Espo\Core\Job\Job\Data::create((object) [
                'entityType' => Account::ENTITY_TYPE,
                'attachmentId' => $csvAtt2->getId(),
                'importId' => $importPortal->getId(),
                'importAttributeList' => ['name'],
                'userId' => $portalUser->getId(),
                'params' => $rawParams,
            ]));
        } catch (\RuntimeException) {
            $threwPortal = true;
        }
        $this->assertTrue($threwPortal, 'RunIdle must reject portal users.');
        $em->refreshEntity($importPortal);
        $this->assertSame(ImportEntity::STATUS_FAILED, $importPortal->get('status'));

        // 3. Dynamic logic required on $user.id: dynUser row fails validation; adminUser positive control succeeds.
        $job->run(\Espo\Core\Job\Job\Data::create((object) [
            'entityType' => Account::ENTITY_TYPE,
            'attachmentId' => $csvAtt3->getId(),
            'importId' => $importDynUser->getId(),
            'importAttributeList' => ['name'],
            'userId' => $dynUser->getId(),
            'params' => $rawParams,
        ]));
        $this->assertNull(
            $this->findAccount('DynUserMissingDesc'),
            'Idle import must evaluate dynamic-logic required against importing user, not system.'
        );

        $job->run(\Espo\Core\Job\Job\Data::create((object) [
            'entityType' => Account::ENTITY_TYPE,
            'attachmentId' => $csvAtt4->getId(),
            'importId' => $importDynAdmin->getId(),
            'importAttributeList' => ['name'],
            'userId' => $adminUser->getId(),
            'params' => $rawParams,
        ]));
        $this->assertNotNull($this->findAccount('DynAdminMissingDesc'));
    }

    /**
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testRunIdleSetsCreatedByToImportingUserAndPreservesUnchangedUpdateMetadata(): void
    {
        $em = $this->getEntityManager();

        $ownUser = $this->createUser('idle_own_importer', [
            Role::FIELD_DATA => [
                'Import' => true,
                Account::ENTITY_TYPE => [
                    Table::ACTION_CREATE => Table::LEVEL_YES,
                    Table::ACTION_READ => Table::LEVEL_OWN,
                    Table::ACTION_EDIT => Table::LEVEL_OWN,
                ],
            ],
        ]);
        $adminUser = $this->createUser([
            'userName' => 'idle_admin_importer',
            'type' => User::TYPE_ADMIN,
        ]);
        $explicitOwner = $this->createUser('idle_explicit_owner', []);

        $ownCsvAtt = $this->createImportAttachment("name\nIdleOwnCreatedAcc\n", $ownUser->getId());
        $importOwn = $em->createEntity(ImportEntity::ENTITY_TYPE, [
            'entityType' => Account::ENTITY_TYPE,
            'status' => ImportEntity::STATUS_PENDING,
            'fileId' => $ownCsvAtt->getId(),
        ]);

        $adminCsvAtt = $this->createImportAttachment(
            "name,assignedUserId\nIdleAdminImportAcc,{$explicitOwner->getId()}\n",
            $adminUser->getId()
        );
        $importAdmin = $em->createEntity(ImportEntity::ENTITY_TYPE, [
            'entityType' => Account::ENTITY_TYPE,
            'status' => ImportEntity::STATUS_PENDING,
            'fileId' => $adminCsvAtt->getId(),
        ]);

        // Run under genuine background 'system' container user.
        $this->authenticate(null);
        $this->assertSame('system', $this->getContainer()->getByClass(User::class)->getId());

        $job = $this->getInjectableFactory()->create(RunIdle::class);
        $rawParams = Params::create()->withHeaderRow()->withSkipDuplicateChecking()->getRaw();

        $job->run(JobData::create((object) [
            'entityType' => Account::ENTITY_TYPE,
            'attachmentId' => $ownCsvAtt->getId(),
            'importId' => $importOwn->getId(),
            'importAttributeList' => ['name'],
            'userId' => $ownUser->getId(),
            'params' => $rawParams,
        ]));

        $ownAccount = $this->findAccount('IdleOwnCreatedAcc');
        $this->assertNotNull($ownAccount);
        $this->assertSame(
            $ownUser->getId(),
            $ownAccount->get('createdById'),
            'RunIdle must stamp createdById with importing user, not system.'
        );

        // Positive read=own check: importing user must be able to read their newly imported record.
        $this->authenticate('idle_own_importer');
        $recordService = $this->getInjectableFactory()->create(RecordServiceFactory::class)
            ->create(Account::ENTITY_TYPE);
        $fetchedOwn = $recordService->getEntity($ownAccount->getId());
        $this->assertNotNull($fetchedOwn);
        $this->assertSame('IdleOwnCreatedAcc', $fetchedOwn->get('name'));

        // Background update import must stamp modifiedById with importing user, not system.
        $updateCsvAtt = $this->createImportAttachment(
            "id,description\n{$ownAccount->getId()},UpdatedByIdleOwn\n",
            $ownUser->getId()
        );
        $importOwnUpdate = $em->createEntity(ImportEntity::ENTITY_TYPE, [
            'entityType' => Account::ENTITY_TYPE,
            'status' => ImportEntity::STATUS_PENDING,
            'fileId' => $updateCsvAtt->getId(),
        ]);

        $this->authenticate(null);
        $job = $this->getInjectableFactory()->create(RunIdle::class);
        $job->run(JobData::create((object) [
            'entityType' => Account::ENTITY_TYPE,
            'attachmentId' => $updateCsvAtt->getId(),
            'importId' => $importOwnUpdate->getId(),
            'importAttributeList' => ['id', 'description'],
            'userId' => $ownUser->getId(),
            'params' => Params::create()
                ->withAction(Params::ACTION_UPDATE)
                ->withHeaderRow()
                ->withUpdateBy([0])
                ->getRaw(),
        ]));

        $em->refreshEntity($ownAccount);
        $this->assertSame('UpdatedByIdleOwn', $ownAccount->getDescription());
        $this->assertSame($ownUser->getId(), $ownAccount->get('modifiedById'));

        // Unchanged ACTION_UPDATE import row must NOT spuriously bump modifiedAt / modifiedById.
        $sentinelModifiedAt = '2024-01-02 03:04:05';
        $em->getQueryExecutor()->execute(
            $em->getQueryBuilder()
                ->update()
                ->in(Account::ENTITY_TYPE)
                ->set([
                    'modifiedAt' => $sentinelModifiedAt,
                    'modifiedById' => $adminUser->getId(),
                ])
                ->where(['id' => $ownAccount->getId()])
                ->build()
        );

        $noopUpdateAtt = $this->createImportAttachment(
            "id,description\n{$ownAccount->getId()},UpdatedByIdleOwn\n",
            $ownUser->getId()
        );
        $importNoopUpdate = $em->createEntity(ImportEntity::ENTITY_TYPE, [
            'entityType' => Account::ENTITY_TYPE,
            'status' => ImportEntity::STATUS_PENDING,
            'fileId' => $noopUpdateAtt->getId(),
        ]);

        $job->run(JobData::create((object) [
            'entityType' => Account::ENTITY_TYPE,
            'attachmentId' => $noopUpdateAtt->getId(),
            'importId' => $importNoopUpdate->getId(),
            'importAttributeList' => ['id', 'description'],
            'userId' => $ownUser->getId(),
            'params' => Params::create()
                ->withAction(Params::ACTION_UPDATE)
                ->withHeaderRow()
                ->withUpdateBy([0])
                ->getRaw(),
        ]));

        $em->refreshEntity($ownAccount);
        $this->assertSame(
            $sentinelModifiedAt,
            $ownAccount->get('modifiedAt'),
            'Unchanged update import row must not spuriously overwrite modifiedAt.'
        );
        $this->assertSame(
            $adminUser->getId(),
            $ownAccount->get('modifiedById'),
            'Unchanged update import row must not spuriously overwrite modifiedById.'
        );

        // Admin background import stamps createdById with adminUser (not system) while preserving imported assignedUserId.
        $job->run(JobData::create((object) [
            'entityType' => Account::ENTITY_TYPE,
            'attachmentId' => $adminCsvAtt->getId(),
            'importId' => $importAdmin->getId(),
            'importAttributeList' => ['name', 'assignedUserId'],
            'userId' => $adminUser->getId(),
            'params' => $rawParams,
        ]));

        $adminImportedAccount = $this->findAccount('IdleAdminImportAcc');
        $this->assertNotNull($adminImportedAccount);
        $this->assertSame($adminUser->getId(), $adminImportedAccount->get('createdById'));
        $this->assertSame($explicitOwner->getId(), $adminImportedAccount->get('assignedUserId'));
    }

    /**
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testRevertAndRemoveDuplicatesEnforceTargetDeleteAcl(): void
    {
        $em = $this->getEntityManager();

        $noDeleteUser = $this->createUser('import_revert_nodelete', [
            Role::FIELD_DATA => [
                'Import' => true,
                Contact::ENTITY_TYPE => [
                    Table::ACTION_CREATE => Table::LEVEL_YES,
                    Table::ACTION_READ => Table::LEVEL_OWN,
                    Table::ACTION_EDIT => Table::LEVEL_OWN,
                    Table::ACTION_DELETE => Table::LEVEL_NO,
                ],
            ],
        ]);
        $ownDeleteUser = $this->createUser('import_revert_owndelete', [
            Role::FIELD_DATA => [
                'Import' => true,
                Contact::ENTITY_TYPE => [
                    Table::ACTION_CREATE => Table::LEVEL_YES,
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_EDIT => Table::LEVEL_ALL,
                    Table::ACTION_DELETE => Table::LEVEL_OWN,
                ],
            ],
        ]);
        $adminUser = $this->createUser([
            'userName' => 'import_revert_admin',
            'type' => User::TYPE_ADMIN,
        ]);

        // Seed an existing Contact so a duplicate import flags a duplicate record.
        $seedContact = $em->createEntity(Contact::ENTITY_TYPE, [
            'firstName' => 'DupFirst',
            'lastName' => 'DupLast',
        ]);

        // 1. User with Contact delete=no imports a duplicate Contact, then attempts revert() & removeDuplicates().
        $this->authenticate('import_revert_nodelete');
        $csvNoDelAtt = $this->createImportAttachment("firstName,lastName\nDupFirst,DupLast\n", $noDeleteUser->getId());
        $importNoDel = $this->getInjectableFactory()->create(Import::class)
            ->setUser($this->getContainer()->getByClass(User::class))
            ->setEntityType(Contact::ENTITY_TYPE)
            ->setParams(Params::create()->withHeaderRow())
            ->setAttachmentId($csvNoDelAtt->getId())
            ->setAttributeList(['firstName', 'lastName'])
            ->run();

        $noDelImportId = $importNoDel->getId();
        $this->assertNotNull($noDelImportId);
        $this->assertSame(1, $importNoDel->getCountCreated());
        $this->assertSame(1, $importNoDel->getCountDuplicate());

        $noDelContact = $em->getRDBRepositoryByClass(Contact::class)
            ->where([
                'firstName' => 'DupFirst',
                'lastName' => 'DupLast',
                'id!=' => $seedContact->getId(),
            ])
            ->findOne();
        $this->assertNotNull($noDelContact);
        $noDelContactId = $noDelContact->getId();

        $importService = $this->getInjectableFactory()->create(ImportService::class);

        $threwRevert = false;
        try {
            $importService->revert($noDelImportId);
        } catch (Forbidden) {
            $threwRevert = true;
        }
        $this->assertTrue($threwRevert, 'revert() must throw Forbidden when user has Contact delete=no.');
        $this->assertNotNull(
            $em->getEntityById(Contact::ENTITY_TYPE, $noDelContactId),
            'Imported Contact must survive blocked revert().'
        );
        $this->assertNotNull(
            $em->getEntityById(ImportEntity::ENTITY_TYPE, $noDelImportId),
            'Import record must survive blocked revert().'
        );

        $threwRemoveDup = false;
        try {
            $importService->removeDuplicates($noDelImportId);
        } catch (Forbidden) {
            $threwRemoveDup = true;
        }
        $this->assertTrue($threwRemoveDup, 'removeDuplicates() must throw Forbidden when user has Contact delete=no.');
        $this->assertNotNull(
            $em->getEntityById(Contact::ENTITY_TYPE, $noDelContactId),
            'Duplicate Contact must survive blocked removeDuplicates().'
        );

        // 2. User with Contact delete=own imports 2 Contacts; Admin reassigns 1 to Admin.
        $this->authenticate('import_revert_owndelete');
        $csvOwnAtt = $this->createImportAttachment(
            "firstName,lastName\nOwnKeep,ContactOne\nReassigned,ContactTwo\n",
            $ownDeleteUser->getId()
        );
        $importOwn = $this->getInjectableFactory()->create(Import::class)
            ->setUser($this->getContainer()->getByClass(User::class))
            ->setEntityType(Contact::ENTITY_TYPE)
            ->setParams(Params::create()->withHeaderRow()->withSkipDuplicateChecking())
            ->setAttachmentId($csvOwnAtt->getId())
            ->setAttributeList(['firstName', 'lastName'])
            ->run();

        $ownImportId = $importOwn->getId();
        $this->assertNotNull($ownImportId);
        $this->assertSame(2, $importOwn->getCountCreated());

        $ownContact = $em->getRDBRepositoryByClass(Contact::class)
            ->where(['lastName' => 'ContactOne'])
            ->findOne();
        $reassignedContact = $em->getRDBRepositoryByClass(Contact::class)
            ->where(['lastName' => 'ContactTwo'])
            ->findOne();
        $this->assertNotNull($ownContact);
        $this->assertNotNull($reassignedContact);

        // Admin takes ownership of ContactTwo so ownDeleteUser no longer has delete access on it.
        $reassignedContact->set([
            'assignedUserId' => $adminUser->getId(),
            'createdById' => $adminUser->getId(),
        ]);
        $em->saveEntity($reassignedContact);

        // Partial revert: deletes ContactOne (owned), skips ContactTwo (not owned), keeps Import record.
        $ownImportService = $this->getInjectableFactory()->create(ImportService::class);
        $ownImportService->revert($ownImportId);

        $this->assertNull($em->getEntityById(Contact::ENTITY_TYPE, $ownContact->getId()));
        $this->assertNotNull(
            $em->getEntityById(Contact::ENTITY_TYPE, $reassignedContact->getId()),
            'Contact reassigned to Admin must not be deleted by delete=own user during revert().'
        );
        $this->assertNotNull(
            $em->getEntityById(ImportEntity::ENTITY_TYPE, $ownImportId),
            'Import record must remain when some records were skipped due to ACL.'
        );
        $this->assertNull(
            $em->getRDBRepositoryByClass(ImportEntityEntity::class)
                ->where([
                    'importId' => $ownImportId,
                    'entityType' => Contact::ENTITY_TYPE,
                    'entityId' => $ownContact->getId(),
                ])
                ->findOne(),
            'Partial revert() must remove ImportEntity row for deleted record.'
        );
        $this->assertNotNull(
            $em->getRDBRepositoryByClass(ImportEntityEntity::class)
                ->where([
                    'importId' => $ownImportId,
                    'entityType' => Contact::ENTITY_TYPE,
                    'entityId' => $reassignedContact->getId(),
                ])
                ->findOne(),
            'Partial revert() must keep ImportEntity row for skipped record.'
        );

        // Second revert when only un-deletable ContactTwo remains must throw Forbidden.
        $threwAllSkipped = false;
        try {
            $ownImportService->revert($ownImportId);
        } catch (Forbidden) {
            $threwAllSkipped = true;
        }
        $this->assertTrue($threwAllSkipped, 'revert() must throw Forbidden when all remaining records are forbidden.');
        $this->assertNotNull($em->getEntityById(Contact::ENTITY_TYPE, $reassignedContact->getId()));

        // Positive control: Admin revert deletes remaining ContactTwo and removes Import record.
        $this->authenticate('import_revert_admin');
        $adminImportService = $this->getInjectableFactory()->create(ImportService::class);
        $adminImportService->revert($ownImportId);

        $this->assertNull($em->getEntityById(Contact::ENTITY_TYPE, $reassignedContact->getId()));
        $this->assertNull($em->getEntityById(ImportEntity::ENTITY_TYPE, $ownImportId));
    }

    private function findAccount(string $name): ?Account
    {
        return $this->getEntityManager()
            ->getRDBRepositoryByClass(Account::class)
            ->where([Field::NAME => $name])
            ->findOne();
    }
}
