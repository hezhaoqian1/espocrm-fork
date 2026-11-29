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

namespace tests\integration\Espo\QaRegression;

use __PHP_Incomplete_Class;
use DateTimeImmutable;
use Espo\Core\Acl\Table;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\FileStorage\Manager as FileStorageManager;
use Espo\Core\Name\Field;
use Espo\Core\Name\Link;
use Espo\Core\Select\SearchParams;
use Espo\Core\Select\Where\Item as WhereItem;
use Espo\Core\Select\Where\Item\Type as WhereType;
use Espo\Entities\Attachment;
use Espo\Entities\EmailAddress;
use Espo\Entities\Export as ExportEntity;
use Espo\Entities\Role;
use Espo\Entities\User;
use Espo\Modules\Crm\Entities\Account;
use Espo\Modules\Crm\Entities\Contact;
use Espo\Modules\Crm\Entities\Task;
use Espo\Tools\Export\Factory as ExportFactory;
use Espo\Tools\Export\Params as ExportParams;
use Espo\Tools\Import\Import;
use Espo\Tools\Import\Params as ImportParams;
use Espo\Tools\Import\Service as ImportService;
use RuntimeException;
use TypeError;
use tests\integration\Core\BaseTestCase;

class ImportExportRegressionTest extends BaseTestCase
{
    /**
     * Regression test for commit f209248efd: CSV formula injection via leading whitespace.
     *
     * Verifies that CSV export sanitizes cells whose first non-whitespace character is
     * '=', '+', '-', or '@' by prepending a single quote, while preserving valid numeric
     * values (such as negative decimals) and normal text unmodified.
     *
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testCsvExportSanitizesLeadingWhitespaceFormulaPayloads(): void
    {
        $em = $this->getEntityManager();

        $cases = [
            'csv-1' => [" =CMD|' /C calc'!A0", "' =CMD|' /C calc'!A0"],
            'csv-2' => ["\t+1+1", "'\t+1+1"],
            'csv-3' => [' -2+3', "' -2+3"],
            'csv-4' => [' @SUM(A1:A2)', "' @SUM(A1:A2)"],
            'csv-5' => ["\n=1+1", "'\n=1+1"],
            'csv-6' => ['-123.45', '-123.45'],
            'csv-7' => ['Safe Value', 'Safe Value'],
        ];

        foreach ($cases as $id => [$rawName]) {
            $em->createEntity(Task::ENTITY_TYPE, [
                'id' => $id,
                'name' => $rawName,
            ]);
        }

        $searchParams = SearchParams::create()
            ->withOrderBy('id')
            ->withOrder(SearchParams::ORDER_ASC);

        $exportParams = ExportParams::create(Task::ENTITY_TYPE)
            ->withAttributeList(['id', 'name'])
            ->withSearchParams($searchParams)
            ->withAccessControl(false)
            ->withFormat('csv');

        $exportFactory = $this->getInjectableFactory()->create(ExportFactory::class);

        $attachmentId = $exportFactory->create()
            ->setParams($exportParams)
            ->run()
            ->getAttachmentId();

        $attachment = $em->getRDBRepositoryByClass(Attachment::class)->getById($attachmentId);

        $this->assertNotNull($attachment);

        $contents = $this->getFileStorageManager()->getContents($attachment);

        $rows = $this->parseCsv($contents);

        $this->assertSame(['id', 'name'], $rows[0] ?? null);
        $this->assertCount(count($cases) + 1, $rows);

        $actualById = [];

        foreach (array_slice($rows, 1) as $row) {
            $actualById[$row[0]] = $row[1];
        }

        foreach ($cases as $id => [, $expectedExported]) {
            $this->assertArrayHasKey($id, $actualById);
            $this->assertSame($expectedExported, $actualById[$id]);
        }
    }

    /**
     * Regression test for commit a782f4443a: Import foreign field skipped without field read ACL.
     *
     * When a foreign field has relateOnImport enabled (Contact.accountType), a user denied
     * read access on that field must NOT be able to relate imported Contacts to matching
     * Accounts via that column; a user granted read access on the field still relates normally.
     *
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testImportSkipsRelateOnImportForeignFieldWithoutReadAcl(): void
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

        $this->getDataManager()->clearCache();
        $this->getDataManager()->rebuildMetadata();
        $this->reCreateApplication();

        $em = $this->getEntityManager();

        $partnerAccount = $em->getRDBRepositoryByClass(Account::class)->getNew();
        $partnerAccount->setName('Partner Account');
        $partnerAccount->setType(Account::TYPE_PARTNER);
        $em->saveEntity($partnerAccount);

        $this->createUser('import-no-read', [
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
                    'accountType' => [
                        Table::ACTION_READ => Table::LEVEL_NO,
                        Table::ACTION_EDIT => Table::LEVEL_NO,
                    ],
                ],
            ],
        ]);

        $this->createUser('import-with-read', [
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
                    'accountType' => [
                        Table::ACTION_READ => Table::LEVEL_YES,
                        Table::ACTION_EDIT => Table::LEVEL_NO,
                    ],
                ],
            ],
        ]);

        // Denied user: foreign field must be stripped and Contact must NOT be linked.
        $this->authenticate('import-no-read');

        $deniedAttachment = $this->createImportAttachment(
            "lastName,accountType\nDeniedForeign,Partner\n"
        );

        $deniedImport = $this->getInjectableFactory()->create(Import::class);
        $deniedResult = $deniedImport
            ->setUser($this->getContainer()->getByClass(User::class))
            ->setEntityType(Contact::ENTITY_TYPE)
            ->setParams(ImportParams::create()->withHeaderRow(true))
            ->setAttachmentId($deniedAttachment->getId())
            ->setAttributeList(['lastName', 'accountType'])
            ->run();

        $this->assertSame(1, $deniedResult->getCountCreated());
        $this->assertSame(0, $deniedResult->getCountError());

        $deniedContact = $this->getEntityManager()
            ->getRDBRepositoryByClass(Contact::class)
            ->where(['lastName' => 'DeniedForeign'])
            ->findOne();

        $this->assertNotNull($deniedContact);
        $this->assertNull($deniedContact->get(Contact::ATTR_ACCOUNT_ID));
        $this->assertNull($deniedContact->getAccount());

        // Permitted user: foreign field with read ACL still relates the Contact to Partner Account.
        $this->authenticate('import-with-read');

        $allowedAttachment = $this->createImportAttachment(
            "lastName,accountType\nAllowedForeign,Partner\n"
        );

        $allowedImport = $this->getInjectableFactory()->create(Import::class);
        $allowedResult = $allowedImport
            ->setUser($this->getContainer()->getByClass(User::class))
            ->setEntityType(Contact::ENTITY_TYPE)
            ->setParams(ImportParams::create()->withHeaderRow(true))
            ->setAttachmentId($allowedAttachment->getId())
            ->setAttributeList(['lastName', 'accountType'])
            ->run();

        $this->assertSame(1, $allowedResult->getCountCreated());
        $this->assertSame(0, $allowedResult->getCountError());

        $allowedContact = $this->getEntityManager()
            ->getRDBRepositoryByClass(Contact::class)
            ->where(['lastName' => 'AllowedForeign'])
            ->findOne();

        $this->assertNotNull($allowedContact);
        $this->assertSame($partnerAccount->getId(), $allowedContact->getAccount()?->getId());
    }

    /**
     * Regression test for commit 4473dc9565: Import update skips overwriting updateBy lookup attribute.
     *
     * When updating existing Contact records matched by emailAddress (updateBy = [0]),
     * re-applying the lookup attribute would overwrite emailAddressData and wipe secondary
     * email addresses (or replace the primary email with a matched secondary address).
     *
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testImportUpdateSkipsOverwritingUpdateByAttribute(): void
    {
        $em = $this->getEntityManager();

        $contactMatchedByPrimary = $em->createEntity(Contact::ENTITY_TYPE, [
            'lastName' => 'PrimaryMatch',
            'description' => 'Before primary update',
            'emailAddressData' => [
                (object) [
                    'emailAddress' => 'primary-one@example.com',
                    'primary' => true,
                ],
                (object) [
                    'emailAddress' => 'secondary-one@example.com',
                    'primary' => false,
                ],
            ],
        ]);

        $contactMatchedBySecondary = $em->createEntity(Contact::ENTITY_TYPE, [
            'lastName' => 'SecondaryMatch',
            'description' => 'Before secondary update',
            'emailAddressData' => [
                (object) [
                    'emailAddress' => 'primary-two@example.com',
                    'primary' => true,
                ],
                (object) [
                    'emailAddress' => 'secondary-two@example.com',
                    'primary' => false,
                ],
            ],
        ]);

        $this->createUser('import-updater', [
            Role::FIELD_DATA => [
                'Import' => true,
                Contact::ENTITY_TYPE => [
                    Table::ACTION_CREATE => Table::LEVEL_YES,
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_EDIT => Table::LEVEL_ALL,
                ],
            ],
        ]);

        $this->authenticate('import-updater');

        $csv = <<<'CSV'
        emailAddress,description
        primary-one@example.com,Updated via primary
        secondary-two@example.com,Updated via secondary
        CSV;

        $attachment = $this->createImportAttachment($csv);

        $import = $this->getInjectableFactory()->create(Import::class);
        $result = $import
            ->setUser($this->getContainer()->getByClass(User::class))
            ->setEntityType(Contact::ENTITY_TYPE)
            ->setParams(
                ImportParams::create()
                    ->withAction(ImportParams::ACTION_UPDATE)
                    ->withUpdateBy([0])
                    ->withHeaderRow(true)
            )
            ->setAttachmentId($attachment->getId())
            ->setAttributeList(['emailAddress', Field::DESCRIPTION])
            ->run();

        $this->assertSame(0, $result->getCountCreated());
        $this->assertSame(2, $result->getCountUpdated());
        $this->assertSame(0, $result->getCountError());

        $em = $this->getEntityManager();

        $reloaded1 = $em->getRDBRepositoryByClass(Contact::class)->getById($contactMatchedByPrimary->getId());
        $reloaded2 = $em->getRDBRepositoryByClass(Contact::class)->getById($contactMatchedBySecondary->getId());

        $this->assertNotNull($reloaded1);
        $this->assertNotNull($reloaded2);

        $this->assertSame('Updated via primary', $reloaded1->get(Field::DESCRIPTION));
        $this->assertSame('primary-one@example.com', $reloaded1->get('emailAddress'));
        $this->assertEqualsCanonicalizing(
            ['primary-one@example.com', 'secondary-one@example.com'],
            $this->getLinkedEmailAddressList($reloaded1)
        );

        $this->assertSame('Updated via secondary', $reloaded2->get(Field::DESCRIPTION));
        $this->assertSame('primary-two@example.com', $reloaded2->get('emailAddress'));
        $this->assertEqualsCanonicalizing(
            ['primary-two@example.com', 'secondary-two@example.com'],
            $this->getLinkedEmailAddressList($reloaded2)
        );
    }

    /**
     * Regression test for commit 71ad766121: Import::exportErrors enforces ACL read check.
     *
     * Non-admin users may only read and export errors for Import records they created.
     * Another non-admin user (even with Import scope enabled) calling exportErrors() on
     * User A's import must receive Forbidden.
     *
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testImportExportErrorsEnforcesAclReadCheck(): void
    {
        $roleData = [
            Role::FIELD_DATA => [
                'Import' => true,
                Account::ENTITY_TYPE => [
                    Table::ACTION_CREATE => Table::LEVEL_YES,
                    Table::ACTION_READ => Table::LEVEL_ALL,
                ],
            ],
        ];

        $this->createUser('import-owner-a', $roleData);
        $this->createUser('import-other-b', $roleData);

        $this->authenticate('import-owner-a');

        $csv = <<<'CSV'
        name,website
        Valid Account,https://example.com
        Invalid Url Account,not a url
        CSV;

        $attachment = $this->createImportAttachment($csv);

        $import = $this->getInjectableFactory()->create(Import::class);
        $result = $import
            ->setUser($this->getContainer()->getByClass(User::class))
            ->setEntityType(Account::ENTITY_TYPE)
            ->setParams(ImportParams::create()->withHeaderRow(true))
            ->setAttachmentId($attachment->getId())
            ->setAttributeList([Field::NAME, 'website'])
            ->run();

        $importId = $result->getId();

        $this->assertNotNull($importId);
        $this->assertSame(1, $result->getCountCreated());
        $this->assertSame(1, $result->getCountError());

        // User B must be rejected with Forbidden when exporting User A's import errors,
        // and zero new Attachment rows may be created.
        $attachmentCountBeforeUnauthExport = $this->getEntityManager()
            ->getRDBRepositoryByClass(Attachment::class)
            ->count();

        $this->authenticate('import-other-b');

        $serviceForB = $this->getInjectableFactory()->create(ImportService::class);
        $forbiddenThrown = false;

        try {
            $serviceForB->exportErrors($importId);
        } catch (Forbidden) {
            $forbiddenThrown = true;
        }

        $this->assertTrue($forbiddenThrown, 'Expected Forbidden when non-owner calls exportErrors().');
        $this->assertSame(
            $attachmentCountBeforeUnauthExport,
            $this->getEntityManager()->getRDBRepositoryByClass(Attachment::class)->count(),
            'Rejected exportErrors() call must not create any Attachment row in MariaDB.'
        );

        // User A (owner) can still export errors and receives the failing row CSV.
        $this->authenticate('import-owner-a');

        $serviceForA = $this->getInjectableFactory()->create(ImportService::class);
        $errorAttachmentId = $serviceForA->exportErrors($importId);

        $this->assertNotNull($errorAttachmentId);

        $errorAttachment = $this->getEntityManager()
            ->getRDBRepositoryByClass(Attachment::class)
            ->getById($errorAttachmentId);

        $this->assertNotNull($errorAttachment);

        $errorCsv = $this->getFileStorageManager()->getContents($errorAttachment);

        $this->assertStringContainsString('Invalid Url Account,not a url', $errorCsv);
        $this->assertStringNotContainsString('Valid Account', $errorCsv);
    }

    /**
     * Regression test for commit 8c6516aaaa: Export Params::fromSerializedRaw restores SearchParams.
     *
     * Serialized Export\Params stored on an Export entity (as used by idle/background export jobs)
     * must unserialize its SearchParams instance instead of turning it into __PHP_Incomplete_Class,
     * and the restored params must execute cleanly against the database via Export\Factory.
     *
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testExportParamsFromSerializedRawRestoresSearchParamsAndExecutesAgainstDb(): void
    {
        $em = $this->getEntityManager();

        $em->createEntity(Task::ENTITY_TYPE, [
            'id' => 'exp-ser-1',
            'name' => 'Alpha Started',
            'status' => Task::STATUS_STARTED,
        ]);

        $em->createEntity(Task::ENTITY_TYPE, [
            'id' => 'exp-ser-2',
            'name' => 'Beta Started',
            'status' => Task::STATUS_STARTED,
        ]);

        $em->createEntity(Task::ENTITY_TYPE, [
            'id' => 'exp-ser-3',
            'name' => 'Gamma Completed',
            'status' => Task::STATUS_COMPLETED,
        ]);

        $searchParams = SearchParams::create()
            ->withWhere(
                WhereItem::fromRaw([
                    'type' => WhereType::EQUALS,
                    'attribute' => 'status',
                    'value' => Task::STATUS_STARTED,
                ])
            )
            ->withOrderBy(Field::NAME)
            ->withOrder(SearchParams::ORDER_ASC);

        $originalParams = ExportParams::create(Task::ENTITY_TYPE)
            ->withFieldList([Field::NAME])
            ->withSearchParams($searchParams)
            ->withAccessControl(false)
            ->withFormat('csv');

        $serializedRaw = base64_encode(serialize($originalParams));

        $directlyRestored = ExportParams::fromSerializedRaw($serializedRaw);
        $this->assertInstanceOf(SearchParams::class, $directlyRestored->getSearchParams());

        $exportEntity = $em->createEntity(ExportEntity::ENTITY_TYPE, [
            'params' => $serializedRaw,
        ]);

        $reloadedExportEntity = $em->getRDBRepositoryByClass(ExportEntity::class)
            ->getById($exportEntity->getId());

        $this->assertNotNull($reloadedExportEntity);

        $restoredParams = $reloadedExportEntity->getParams();
        $restoredSearchParams = $restoredParams->getSearchParams();

        $this->assertInstanceOf(SearchParams::class, $restoredSearchParams);
        $this->assertNotNull($restoredSearchParams->getWhere());
        $this->assertSame(Field::NAME, $restoredSearchParams->getOrderBy());
        $this->assertSame(SearchParams::ORDER_ASC, $restoredSearchParams->getOrder());

        $exportFactory = $this->getInjectableFactory()->create(ExportFactory::class);

        $attachmentId = $exportFactory->create()
            ->setParams($restoredParams)
            ->run()
            ->getAttachmentId();

        $attachment = $em->getRDBRepositoryByClass(Attachment::class)->getById($attachmentId);

        $this->assertNotNull($attachment);

        $contents = $this->getFileStorageManager()->getContents($attachment);

        $rows = $this->parseCsv($contents);

        $this->assertSame(
            [
                ['name'],
                ['Alpha Started'],
                ['Beta Started'],
            ],
            $rows
        );

        // Security contract: ExportParams::fromSerializedRaw() restricts allowed_classes to
        // [ExportParams::class, SearchParams::class].
        // 1) Embed a disallowed object inside a valid ExportParams instance so `: self` succeeds
        //    and directly proves unserialize() converts disallowed classes to __PHP_Incomplete_Class
        //    instead of instantiating DateTimeImmutable.
        $paramsWithDisallowedObj = ExportParams::create(Task::ENTITY_TYPE)
            ->withParam('disallowedObject', new DateTimeImmutable('2026-01-01'));
        $restoredWithDisallowedObj = ExportParams::fromSerializedRaw(
            base64_encode(serialize($paramsWithDisallowedObj))
        );
        $disallowedValue = $restoredWithDisallowedObj->getParam('disallowedObject');

        $this->assertNotInstanceOf(
            DateTimeImmutable::class,
            $disallowedValue,
            'Disallowed object embedded in ExportParams must never be instantiated as DateTimeImmutable.'
        );
        $this->assertInstanceOf(
            __PHP_Incomplete_Class::class,
            $disallowedValue,
            'Disallowed object embedded in ExportParams must deserialize as __PHP_Incomplete_Class.'
        );

        // 2) Top-level disallowed object must fail with TypeError naming __PHP_Incomplete_Class
        //    (not DateTimeImmutable), proving allowed_classes blocked instantiation before return.
        $topLevelDisallowedPayload = base64_encode(serialize(new DateTimeImmutable('2026-01-01')));
        $caughtTypeError = null;

        try {
            ExportParams::fromSerializedRaw($topLevelDisallowedPayload);
        } catch (TypeError $e) {
            $caughtTypeError = $e;
        }

        $this->assertInstanceOf(
            TypeError::class,
            $caughtTypeError,
            'ExportParams::fromSerializedRaw() must reject top-level disallowed serialized objects.'
        );
        $this->assertStringContainsString('__PHP_Incomplete_Class', $caughtTypeError->getMessage());
        $this->assertStringNotContainsString('DateTimeImmutable', $caughtTypeError->getMessage());
    }

    private function getFileStorageManager(): FileStorageManager
    {
        $manager = $this->getContainer()->get('fileStorageManager');

        $this->assertInstanceOf(FileStorageManager::class, $manager);

        return $manager;
    }

    private function createImportAttachment(string $contents): Attachment
    {
        $em = $this->getEntityManager();

        $attachment = $em->getRDBRepositoryByClass(Attachment::class)->getNew();
        $attachment
            ->setName('qa-import.csv')
            ->setType('text/csv')
            ->setRole(Import::FILE_ROLE)
            ->setContents($contents);

        $em->saveEntity($attachment);

        return $attachment;
    }

    /**
     * @return string[]
     */
    private function getLinkedEmailAddressList(Contact $contact): array
    {
        /** @var iterable<EmailAddress> $collection */
        $collection = $this->getEntityManager()
            ->getRDBRepositoryByClass(Contact::class)
            ->getRelation($contact, Link::EMAIL_ADDRESSES)
            ->find();

        $addresses = [];

        foreach ($collection as $emailAddress) {
            $addresses[] = $emailAddress->getAddress();
        }

        return $addresses;
    }

    /**
     * @return array<int, array<int, ?string>>
     */
    private function parseCsv(string $contents): array
    {
        $fp = fopen('php://temp', 'r+');

        if ($fp === false) {
            throw new RuntimeException('Could not open temporary stream.');
        }

        fwrite($fp, $contents);
        rewind($fp);

        $rows = [];

        while (($row = fgetcsv($fp, null, ',', '"', "\0")) !== false) {
            $rows[] = $row;
        }

        fclose($fp);

        return $rows;
    }
}
