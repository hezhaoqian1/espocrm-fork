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
use Espo\Core\FileStorage\Manager as FileStorageManager;
use Espo\Core\Name\Field;
use Espo\Core\ORM\Type\FieldType;
use Espo\Entities\Attachment;
use Espo\Entities\Import as ImportEntity;
use Espo\Entities\Role;
use Espo\Entities\User;
use Espo\Modules\Crm\Entities\Account;
use Espo\Modules\Crm\Entities\Contact;
use Espo\Tools\Export\Factory as ExportFactory;
use Espo\Tools\Export\Params as ExportParams;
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
        $em = $this->getEntityManager();

        $attachment = $em->getRDBRepositoryByClass(Attachment::class)->getNew();
        $attachment
            ->setName('test.csv')
            ->setType('text/csv')
            ->setRole(Import::FILE_ROLE)
            ->setContents($contents);
        $em->saveEntity($attachment);

        $import = $this->getInjectableFactory()->create(Import::class);

        $params ??= Params::create()
            ->withHeaderRow()
            ->withSkipDuplicateChecking();

        return $import
            ->setEntityType(Account::ENTITY_TYPE)
            ->setParams($params)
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
