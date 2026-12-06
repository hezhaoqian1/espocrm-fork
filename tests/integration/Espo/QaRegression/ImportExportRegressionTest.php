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
use Espo\Core\Api\AuthBuilderFactory;
use Espo\Core\Api\Method;
use Espo\Core\Authentication\Authentication;
use Espo\Core\Authentication\Oidc\PkceUtil;
use Espo\Core\Binding\Binder;
use Espo\Core\Binding\BindingContainer;
use Espo\Core\Binding\BindingContainerBuilder;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Field\Date;
use Espo\Core\FileStorage\Manager as FileStorageManager;
use Espo\Core\InjectableFactory;
use Espo\Core\Job\Job as JobInterface;
use Espo\Core\Job\Job\Status as JobStatus;
use Espo\Core\Job\JobDataLess as JobDataLessInterface;
use Espo\Core\Job\JobFactory;
use Espo\Core\Job\JobRunner;
use Espo\Core\Name\Field;
use Espo\Core\Name\Link;
use Espo\Core\Portal\Acl\Table as PortalTable;
use Espo\Core\Select\SearchParams;
use Espo\Core\Select\Where\Item as WhereItem;
use Espo\Core\Select\Where\Item\Type as WhereType;
use Espo\Core\Session\Session;
use Espo\Core\Utils\Json;
use Espo\Core\Utils\Log;
use Espo\Entities\Attachment;
use Espo\Entities\EmailAddress;
use Espo\Entities\Export as ExportEntity;
use Espo\Entities\Import as ImportEntity;
use Espo\Entities\ImportError;
use Espo\Entities\Job as JobEntity;
use Espo\Entities\Notification;
use Espo\Entities\Portal;
use Espo\Entities\Role;
use Espo\Entities\User;
use Espo\Modules\Crm\Entities\Account;
use Espo\Modules\Crm\Entities\Contact;
use Espo\Modules\Crm\Entities\Task;
use Espo\ORM\Collection as OrmCollection;
use Espo\ORM\Entity;
use Espo\Tools\Export\Export as ExportTool;
use integration\Core\NoTransaction;
use Espo\Tools\Export\Factory as ExportFactory;
use Espo\Tools\Export\Jobs\Process as ExportProcessJob;
use Espo\Tools\Export\Params as ExportParams;
use Espo\Tools\Export\Result as ExportResult;
use Espo\Tools\Export\Service as ExportService;
use Espo\Tools\Export\ServiceParams as ExportServiceParams;
use Espo\Tools\Import\Import;
use Espo\Tools\Import\Params as ImportParams;
use Espo\Tools\Import\Service as ImportService;
use Espo\Tools\OAuthServer\ClientType;
use Espo\Tools\OAuthServer\Entities\Client as OAuthClient;
use Espo\Tools\OAuthServer\Entities\ClientSecret as OAuthClientSecret;
use Espo\Tools\OAuthServer\EntryPoints\Authorize as OAuthAuthorize;
use Espo\Tools\OAuthServer\EntryPoints\AuthorizeComplete as OAuthAuthorizeComplete;
use Espo\Tools\OAuthServer\EntryPoints\Token as OAuthToken;
use Monolog\Handler\AbstractProcessingHandler;
use Monolog\Level;
use Monolog\LogRecord;
use RuntimeException;
use stdClass;
use Throwable;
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
     * Authenticated CSV export ACL verification:
     * 1. A user with `exportPermission = no` MUST receive Forbidden from `Export\Service::process()`
     *    and leave zero newly created Attachment rows in MariaDB.
     * 2. A user with `exportPermission = yes`, `Task read = own`, and `fieldData.Task.description.read = no`
     *    MUST export ONLY their own Task (never another user's Task), omit/redact the forbidden
     *    `description` field, and still sanitize leading-whitespace formula payloads in CSV output.
     *
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testAuthenticatedCsvExportEnforcesExportPermissionRecordAclAndFieldAcl(): void
    {
        $em = $this->getEntityManager();

        $this->createUser('export-denied-user', [
            Role::FIELD_DATA => [
                Task::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                ],
            ],
            'exportPermission' => Table::LEVEL_NO,
        ]);

        $limitedUser = $this->createUser('export-limited-user', [
            Role::FIELD_DATA => [
                Task::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_OWN,
                ],
            ],
            Role::FIELD_FIELD_DATA => [
                Task::ENTITY_TYPE => [
                    Field::DESCRIPTION => [
                        Table::ACTION_READ => Table::LEVEL_NO,
                        Table::ACTION_EDIT => Table::LEVEL_NO,
                    ],
                ],
            ],
            'exportPermission' => Table::LEVEL_YES,
        ]);

        $ownTask = $em->createEntity(Task::ENTITY_TYPE, [
            Field::NAME => ' =1+1 Own Formula Task',
            Field::DESCRIPTION => 'secret-own-task-desc-8821',
            'assignedUserId' => $limitedUser->getId(),
        ]);

        $otherTask = $em->createEntity(Task::ENTITY_TYPE, [
            Field::NAME => 'Admin Private Foreign Task',
            Field::DESCRIPTION => 'secret-admin-task-desc-9932',
            'assignedUserId' => '1',
        ]);

        // 1. Denied user (exportPermission = no) -> Forbidden and zero Attachment rows persisted.
        $attachmentCountBefore = (int) $em->getSqlExecutor()
            ->execute('SELECT COUNT(*) FROM attachment')
            ->fetchColumn();

        $this->authenticate('export-denied-user');

        $deniedExportService = $this->getInjectableFactory()->create(ExportService::class);
        $caughtDenied = null;

        try {
            $deniedExportService->process(
                ExportParams::create(Task::ENTITY_TYPE)
                    ->withFormat('csv')
                    ->withFieldList([Field::NAME, Field::DESCRIPTION])
                    ->withAccessControl(true),
                ExportServiceParams::create()
            );
        } catch (Forbidden $e) {
            $caughtDenied = $e;
        }

        $this->assertInstanceOf(
            Forbidden::class,
            $caughtDenied,
            'User with exportPermission=no must receive Forbidden from Export\Service::process().'
        );
        $this->assertSame(403, $caughtDenied->getCode());

        $attachmentCountAfterDenied = (int) $this->getEntityManager()
            ->getSqlExecutor()
            ->execute('SELECT COUNT(*) FROM attachment')
            ->fetchColumn();
        $this->assertSame(
            $attachmentCountBefore,
            $attachmentCountAfterDenied,
            'Denied export must not persist any Attachment row in MariaDB.'
        );

        // 2. Limited user (exportPermission = yes, Task read = own, description read = no):
        //    only own Task exported, forbidden description omitted, formula sanitized.
        $this->authenticate('export-limited-user');

        $limitedExportService = $this->getInjectableFactory()->create(ExportService::class);
        $exportResult = $limitedExportService->process(
            ExportParams::create(Task::ENTITY_TYPE)
                ->withFormat('csv')
                ->withFieldList([Field::NAME, Field::DESCRIPTION])
                ->withAccessControl(true),
            ExportServiceParams::create()
        );

        $syncResult = $exportResult->getResult();
        $this->assertNotNull($syncResult);
        $attachmentId = $syncResult->getAttachmentId();
        $this->assertNotNull($attachmentId);

        $attachment = $this->getEntityManager()
            ->getRDBRepositoryByClass(Attachment::class)
            ->getById($attachmentId);
        $this->assertNotNull($attachment);

        $csvContents = $this->getFileStorageManager()->getContents($attachment);

        $this->assertStringNotContainsString('Admin Private Foreign Task', $csvContents);
        $this->assertStringNotContainsString($otherTask->getId(), $csvContents);
        $this->assertStringNotContainsString('secret-own-task-desc-8821', $csvContents);
        $this->assertStringNotContainsString('secret-admin-task-desc-9932', $csvContents);

        $rows = $this->parseCsv($csvContents);
        $this->assertCount(2, $rows, 'CSV export with Task read=own must contain header + only the caller own Task.');
        $this->assertSame([Field::NAME], $rows[0] ?? null);
        $this->assertSame(["' =1+1 Own Formula Task"], $rows[1] ?? null);

        // Positive control: both tasks and their descriptions remain intact in MariaDB.
        $reloadedOwn = $this->getEntityManager()->getRDBRepositoryByClass(Task::class)->getById($ownTask->getId());
        $reloadedOther = $this->getEntityManager()->getRDBRepositoryByClass(Task::class)->getById($otherTask->getId());
        $this->assertNotNull($reloadedOwn);
        $this->assertNotNull($reloadedOther);
        $this->assertSame('secret-own-task-desc-8821', $reloadedOwn->get(Field::DESCRIPTION));
        $this->assertSame('secret-admin-task-desc-9932', $reloadedOther->get(Field::DESCRIPTION));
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
    /** @phpstan-ignore attribute.notFound */
    #[NoTransaction]
    public function testImportSkipsRelateOnImportForeignFieldWithoutReadAcl(): void
    {
        $metadataSaved = false;
        try {
            $metadata = $this->getMetadata();

            $metadata->set('entityDefs', Contact::ENTITY_TYPE, [
                'fields' => [
                    'accountType' => [
                        'relateOnImport' => true,
                    ],
                ],
            ]);
            $metadataSaved = true;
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
        } finally {
            if ($metadataSaved) {
                $this->authenticate();
                $cleanupMeta = $this->getMetadata();
                $cleanupMeta->clearChanges();
                $cleanupMeta->delete('entityDefs', Contact::ENTITY_TYPE, ['fields.accountType.relateOnImport']);
                $cleanupMeta->save();
                $this->getDataManager()->clearCache();
            }
        }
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
     * Negative & mixed-action import-update coverage:
     * 1. ACTION_UPDATE under edit=own rejects other users' records with ImportError::TYPE_NO_ACCESS
     *    (leaving DB row & linked emails untouched) and unmatched rows with ImportError::TYPE_NOT_FOUND
     *    (creating zero new records), while updating owned rows cleanly.
     * 2. ACTION_CREATE_AND_UPDATE updates owned matches without wiping secondary emails, rejects
     *    uneditable matches with TYPE_NO_ACCESS, and creates unmatched rows.
     *
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testImportUpdateEnforcesNotFoundNoAccessAndMixedCreateUpdate(): void
    {
        $otherOwner = $this->createUser('import-other-owner', [
            Role::FIELD_DATA => [
                Contact::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_OWN,
                ],
            ],
        ]);

        $ownUpdater = $this->createUser('import-own-updater', [
            Role::FIELD_DATA => [
                'Import' => true,
                Contact::ENTITY_TYPE => [
                    Table::ACTION_CREATE => Table::LEVEL_YES,
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_EDIT => Table::LEVEL_OWN,
                ],
            ],
        ]);

        $em = $this->getEntityManager();

        $ownContact = $em->createEntity(Contact::ENTITY_TYPE, [
            'lastName' => 'OwnImportTarget',
            Field::DESCRIPTION => 'Own Before',
            'assignedUserId' => $ownUpdater->getId(),
            'emailAddressData' => [
                (object) [
                    'emailAddress' => 'own-import-primary@example.com',
                    'primary' => true,
                ],
                (object) [
                    'emailAddress' => 'own-import-secondary@example.com',
                    'primary' => false,
                ],
            ],
        ]);

        $protectedContact = $em->createEntity(Contact::ENTITY_TYPE, [
            'lastName' => 'ProtectedImportTarget',
            Field::DESCRIPTION => 'Protected Before',
            'assignedUserId' => $otherOwner->getId(),
            'emailAddressData' => [
                (object) [
                    'emailAddress' => 'protected-import-primary@example.com',
                    'primary' => true,
                ],
                (object) [
                    'emailAddress' => 'protected-import-secondary@example.com',
                    'primary' => false,
                ],
            ],
        ]);

        $this->authenticate('import-own-updater');

        // 1. ACTION_UPDATE: 1 own update + 1 TYPE_NO_ACCESS + 1 TYPE_NOT_FOUND
        $updateCsv = <<<'CSV'
        emailAddress,description
        own-import-primary@example.com,Own Updated Via Update
        protected-import-primary@example.com,Tampered Protected
        missing-import-row@example.com,Should Not Create
        CSV;

        $updateAttachment = $this->createImportAttachment($updateCsv);

        $updateResult = $this->getInjectableFactory()->create(Import::class)
            ->setUser($this->getContainer()->getByClass(User::class))
            ->setEntityType(Contact::ENTITY_TYPE)
            ->setParams(
                ImportParams::create()
                    ->withAction(ImportParams::ACTION_UPDATE)
                    ->withUpdateBy([0])
                    ->withHeaderRow(true)
            )
            ->setAttachmentId($updateAttachment->getId())
            ->setAttributeList(['emailAddress', Field::DESCRIPTION])
            ->run();

        $this->assertSame(0, $updateResult->getCountCreated());
        $this->assertSame(1, $updateResult->getCountUpdated());
        $this->assertSame(2, $updateResult->getCountError());

        $em = $this->getEntityManager();

        /** @var iterable<ImportError> $updateErrors */
        $updateErrors = $em->getRDBRepositoryByClass(ImportError::class)
            ->where(['importId' => $updateResult->getId()])
            ->order('rowIndex', 'ASC')
            ->find();

        $updateErrorPairs = [];
        foreach ($updateErrors as $err) {
            $updateErrorPairs[] = [$err->getRowIndex(), $err->getType()];
        }

        $this->assertSame(
            [
                [2, ImportError::TYPE_NO_ACCESS],
                [3, ImportError::TYPE_NOT_FOUND],
            ],
            $updateErrorPairs
        );

        $reloadedOwn = $em->getRDBRepositoryByClass(Contact::class)->getById($ownContact->getId());
        $reloadedProtected = $em->getRDBRepositoryByClass(Contact::class)->getById($protectedContact->getId());
        $missingCreated = $em->getRDBRepositoryByClass(Contact::class)
            ->where(['emailAddress' => 'missing-import-row@example.com'])
            ->findOne();

        $this->assertNotNull($reloadedOwn);
        $this->assertSame('Own Updated Via Update', $reloadedOwn->get(Field::DESCRIPTION));
        $this->assertSame('own-import-primary@example.com', $reloadedOwn->get('emailAddress'));
        $this->assertEqualsCanonicalizing(
            ['own-import-primary@example.com', 'own-import-secondary@example.com'],
            $this->getLinkedEmailAddressList($reloadedOwn)
        );

        $this->assertNotNull($reloadedProtected);
        $this->assertSame('Protected Before', $reloadedProtected->get(Field::DESCRIPTION));
        $this->assertSame('protected-import-primary@example.com', $reloadedProtected->get('emailAddress'));
        $this->assertEqualsCanonicalizing(
            ['protected-import-primary@example.com', 'protected-import-secondary@example.com'],
            $this->getLinkedEmailAddressList($reloadedProtected)
        );
        $this->assertNull($missingCreated, 'ACTION_UPDATE must not create unmatched rows.');

        // 2. ACTION_CREATE_AND_UPDATE: updates owned secondary match, rejects protected, creates new row.
        $mixedCsv = <<<'CSV'
        emailAddress,lastName,description
        own-import-secondary@example.com,OwnImportTarget,Mixed Updated Own
        protected-import-primary@example.com,ProtectedImportTarget,Mixed Tamper Denied
        brand-new-mixed@example.com,BrandNewMixed,Mixed Created Row
        CSV;

        $mixedAttachment = $this->createImportAttachment($mixedCsv);

        $mixedResult = $this->getInjectableFactory()->create(Import::class)
            ->setUser($this->getContainer()->getByClass(User::class))
            ->setEntityType(Contact::ENTITY_TYPE)
            ->setParams(
                ImportParams::create()
                    ->withAction(ImportParams::ACTION_CREATE_AND_UPDATE)
                    ->withUpdateBy([0])
                    ->withHeaderRow(true)
            )
            ->setAttachmentId($mixedAttachment->getId())
            ->setAttributeList(['emailAddress', 'lastName', Field::DESCRIPTION])
            ->run();

        $this->assertSame(1, $mixedResult->getCountCreated());
        $this->assertSame(1, $mixedResult->getCountUpdated());
        $this->assertSame(1, $mixedResult->getCountError());

        /** @var iterable<ImportError> $mixedErrors */
        $mixedErrors = $em->getRDBRepositoryByClass(ImportError::class)
            ->where(['importId' => $mixedResult->getId()])
            ->order('rowIndex', 'ASC')
            ->find();

        $mixedErrorPairs = [];
        foreach ($mixedErrors as $err) {
            $mixedErrorPairs[] = [$err->getRowIndex(), $err->getType()];
        }

        $this->assertSame([[2, ImportError::TYPE_NO_ACCESS]], $mixedErrorPairs);

        $reloadedOwnAfterMixed = $em->getRDBRepositoryByClass(Contact::class)->getById($ownContact->getId());
        $reloadedProtectedAfterMixed = $em->getRDBRepositoryByClass(Contact::class)->getById($protectedContact->getId());
        $createdMixed = $em->getRDBRepositoryByClass(Contact::class)
            ->where(['emailAddress' => 'brand-new-mixed@example.com'])
            ->findOne();

        $this->assertNotNull($reloadedOwnAfterMixed);
        $this->assertSame('Mixed Updated Own', $reloadedOwnAfterMixed->get(Field::DESCRIPTION));
        $this->assertSame('own-import-primary@example.com', $reloadedOwnAfterMixed->get('emailAddress'));
        $this->assertEqualsCanonicalizing(
            ['own-import-primary@example.com', 'own-import-secondary@example.com'],
            $this->getLinkedEmailAddressList($reloadedOwnAfterMixed)
        );

        $this->assertNotNull($reloadedProtectedAfterMixed);
        $this->assertSame('Protected Before', $reloadedProtectedAfterMixed->get(Field::DESCRIPTION));

        $this->assertNotNull($createdMixed);
        $this->assertSame('BrandNewMixed', $createdMixed->get('lastName'));
        $this->assertSame('Mixed Created Row', $createdMixed->get(Field::DESCRIPTION));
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
        $caughtForbidden = null;

        try {
            $serviceForB->exportErrors($importId);
        } catch (Forbidden $e) {
            $caughtForbidden = $e;
        }

        $this->assertInstanceOf(Forbidden::class, $caughtForbidden, 'Expected Forbidden (403) when non-owner calls exportErrors().');
        $this->assertSame(403, $caughtForbidden->getCode());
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

    /**
     * Real Import\Service entrypoint & IDOR boundary regression test:
     * - User with `Account: create=yes` but NO `Import` scope is denied both `uploadFile()` and
     *   `import()` with `Forbidden` (403) and zero created Attachment/Import/Account rows.
     * - User A with `Import = true` uploads CSV via `Import\Service::uploadFile()` and executes
     *   `Import\Service::import()` creating records and recording duplicates.
     * - User B (also `Import = true`) is denied with `Forbidden` (403) when passing User A's
     *   `Import File` attachment to `import()`, or calling `revert()` / `removeDuplicates()` on
     *   User A's Import ID, leaving User A's imported records untouched in MariaDB.
     * - Positive controls: User A can `removeDuplicates()` (pruning only the duplicate row) and
     *   `revert()` their own import cleanly.
     *
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testImportServiceEntrypointEnforcesImportScopeAndCrossUserIdorBoundaries(): void
    {
        $em = $this->getEntityManager();

        $this->createUser([
            'userName' => 'import-no-scope',
            'lastName' => 'NoImportScope',
        ], [
            Role::FIELD_DATA => [
                ImportEntity::ENTITY_TYPE => false,
                Account::ENTITY_TYPE => [
                    Table::ACTION_CREATE => Table::LEVEL_YES,
                    Table::ACTION_READ => Table::LEVEL_ALL,
                ],
            ],
        ]);

        $this->createUser([
            'userName' => 'import-svc-owner-a',
            'lastName' => 'ImportSvcOwnerA',
        ], [
            Role::FIELD_DATA => [
                ImportEntity::ENTITY_TYPE => true,
                Account::ENTITY_TYPE => [
                    Table::ACTION_CREATE => Table::LEVEL_YES,
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_EDIT => Table::LEVEL_ALL,
                    Table::ACTION_DELETE => Table::LEVEL_ALL,
                ],
            ],
        ]);

        $this->createUser([
            'userName' => 'import-svc-other-b',
            'lastName' => 'ImportSvcOtherB',
        ], [
            Role::FIELD_DATA => [
                ImportEntity::ENTITY_TYPE => true,
                Account::ENTITY_TYPE => [
                    Table::ACTION_CREATE => Table::LEVEL_YES,
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_EDIT => Table::LEVEL_ALL,
                    Table::ACTION_DELETE => Table::LEVEL_ALL,
                ],
            ],
        ]);

        $dupSeedAccount = $em->createEntity(Account::ENTITY_TYPE, [
            Field::NAME => 'QA Import Svc Dup Seed Corp',
        ]);
        $dupSeedId = $dupSeedAccount->getId();

        // 1. User A uploads a real CSV through Import\Service::uploadFile() and runs Import\Service::import().
        $this->authenticate('import-svc-owner-a');
        $serviceA = $this->getInjectableFactory()->create(ImportService::class);

        $csvA = "name\nQA Service Imported Alpha\nQA Import Svc Dup Seed Corp\n";
        $ownerAttachmentId = $serviceA->uploadFile($csvA);
        $this->assertNotSame('', $ownerAttachmentId);

        $uploadedAtt = $this->getEntityManager()->getRDBRepositoryByClass(Attachment::class)->getById($ownerAttachmentId);
        $this->assertNotNull($uploadedAtt);
        $this->assertSame(Import::FILE_ROLE, $uploadedAtt->getRole());

        $importResultA = $serviceA->import(
            Account::ENTITY_TYPE,
            [Field::NAME],
            $ownerAttachmentId,
            ImportParams::create()->withHeaderRow(true)->withSkipDuplicateChecking(false),
        );
        $importAId = $importResultA->getId();
        $this->assertIsString($importAId);
        $this->assertNotSame('', $importAId);
        $this->assertSame(2, $importResultA->getCountCreated());
        $this->assertSame(1, $importResultA->getCountDuplicate());

        $importedAlpha = $this->getEntityManager()
            ->getRDBRepositoryByClass(Account::class)
            ->where([Field::NAME => 'QA Service Imported Alpha'])
            ->findOne();
        $this->assertNotNull($importedAlpha);
        $importedAlphaId = $importedAlpha->getId();
        $this->assertSame(
            2,
            $this->getEntityManager()
                ->getRDBRepositoryByClass(Account::class)
                ->where([Field::NAME => 'QA Import Svc Dup Seed Corp'])
                ->count(),
            'Import with duplicate detection creates the duplicate row and flags it for removeDuplicates().'
        );

        // 2. User without Import scope (despite Account: create=yes) MUST be denied uploadFile() & import().
        $this->authenticate('import-no-scope');
        $serviceNoScope = $this->getInjectableFactory()->create(ImportService::class);

        $attCountBefore = $this->getEntityManager()->getRDBRepositoryByClass(Attachment::class)->count();
        $impCountBefore = $this->getEntityManager()->getRDBRepository(ImportEntity::ENTITY_TYPE)->count();
        $acctCountBefore = $this->getEntityManager()->getRDBRepositoryByClass(Account::class)->count();

        $noScopeUploadEx = null;
        try {
            $serviceNoScope->uploadFile("name\nNoScope Upload Blocked\n");
        } catch (Forbidden $e) {
            $noScopeUploadEx = $e;
        }
        $this->assertInstanceOf(Forbidden::class, $noScopeUploadEx, 'uploadFile() must reject user without Import scope with 403.');
        $this->assertSame(403, $noScopeUploadEx->getCode());
        $this->assertSame('No access to Import scope.', $noScopeUploadEx->getMessage());
        $this->assertSame($attCountBefore, $this->getEntityManager()->getRDBRepositoryByClass(Attachment::class)->count());

        // Seed an Import File attachment owned by import-no-scope so import() cannot fail on attachment ownership
        // and MUST fail specifically at Import\Service::import()'s Import-scope check.
        $noScopeOwnAttachment = $this->createImportAttachment("name\nNoScope Own Attachment Blocked\n");
        $noScopeImportEx = null;
        try {
            $serviceNoScope->import(
                Account::ENTITY_TYPE,
                [Field::NAME],
                $noScopeOwnAttachment->getId(),
                ImportParams::create()->withHeaderRow(true),
            );
        } catch (Forbidden $e) {
            $noScopeImportEx = $e;
        }
        $this->assertInstanceOf(Forbidden::class, $noScopeImportEx, 'import() must reject user without Import scope with 403.');
        $this->assertSame(403, $noScopeImportEx->getCode());
        $this->assertSame('No access to Import scope.', $noScopeImportEx->getMessage());
        $this->assertSame($impCountBefore, $this->getEntityManager()->getRDBRepository(ImportEntity::ENTITY_TYPE)->count());
        $this->assertSame($acctCountBefore, $this->getEntityManager()->getRDBRepositoryByClass(Account::class)->count());

        // 3. Cross-user IDOR: User B (with Import=true) MUST be denied stealing User A's attachment,
        //    reverting User A's import, or removing User A's import duplicates.
        $this->authenticate('import-svc-other-b');
        $serviceB = $this->getInjectableFactory()->create(ImportService::class);

        $crossAttEx = null;
        try {
            $serviceB->import(
                Account::ENTITY_TYPE,
                [Field::NAME],
                $ownerAttachmentId,
                ImportParams::create()->withHeaderRow(true),
            );
        } catch (Forbidden $e) {
            $crossAttEx = $e;
        }
        $this->assertInstanceOf(Forbidden::class, $crossAttEx, 'Cross-user Import::import() with another user attachment must throw 403.');
        $this->assertSame(403, $crossAttEx->getCode());
        $this->assertSame('No access to attachment.', $crossAttEx->getMessage());

        $crossRevertEx = null;
        try {
            $serviceB->revert($importAId);
        } catch (Forbidden $e) {
            $crossRevertEx = $e;
        }
        $this->assertInstanceOf(Forbidden::class, $crossRevertEx, 'Cross-user ImportService::revert() must throw 403.');
        $this->assertSame(403, $crossRevertEx->getCode());
        $this->assertSame('No access to import record.', $crossRevertEx->getMessage());

        $crossRemoveDupEx = null;
        try {
            $serviceB->removeDuplicates($importAId);
        } catch (Forbidden $e) {
            $crossRemoveDupEx = $e;
        }
        $this->assertInstanceOf(Forbidden::class, $crossRemoveDupEx, 'Cross-user ImportService::removeDuplicates() must throw 403.');
        $this->assertSame(403, $crossRemoveDupEx->getCode());
        $this->assertSame('No delete access.', $crossRemoveDupEx->getMessage());

        $this->assertSame($impCountBefore, $this->getEntityManager()->getRDBRepository(ImportEntity::ENTITY_TYPE)->count());
        $this->assertNotNull(
            $this->getEntityManager()->getRDBRepositoryByClass(Account::class)->getById($importedAlphaId),
            'Denied cross-user revert/removeDuplicates must leave User A imported Account intact.'
        );
        $this->assertNotNull(
            $this->getEntityManager()->getRDBRepositoryByClass(Account::class)->getById($dupSeedId),
            'Denied cross-user removeDuplicates must leave seed Account intact.'
        );
        $this->assertSame(
            2,
            $this->getEntityManager()
                ->getRDBRepositoryByClass(Account::class)
                ->where([Field::NAME => 'QA Import Svc Dup Seed Corp'])
                ->count(),
            'Denied cross-user removeDuplicates must leave the imported duplicate row intact.'
        );

        // 4. Positive controls: Owner A can removeDuplicates() (pruning only the duplicate row)
        //    and revert() (removing the remaining imported Account).
        $this->authenticate('import-svc-owner-a');
        $ownerServiceFinal = $this->getInjectableFactory()->create(ImportService::class);
        $ownerServiceFinal->removeDuplicates($importAId);
        $this->assertSame(
            1,
            $this->getEntityManager()
                ->getRDBRepositoryByClass(Account::class)
                ->where([Field::NAME => 'QA Import Svc Dup Seed Corp'])
                ->count(),
            'Owner removeDuplicates() must remove the flagged duplicate row while preserving the original seed.'
        );
        $this->assertNotNull(
            $this->getEntityManager()->getRDBRepositoryByClass(Account::class)->getById($dupSeedId)
        );

        $ownerServiceFinal->revert($importAId);
        $this->assertNull(
            $this->getEntityManager()->getRDBRepositoryByClass(Account::class)->getById($importedAlphaId),
            'Owner revert() must remove the Account created by that import.'
        );
    }

    /**
     * Real idle Export\Service -> Export\Jobs\Process -> getStatusData() / subscribeToNotificationOnSuccess()
     * lifecycle and security boundary regression test:
     * - Idle export schedules Export entity + Export\Jobs\Process job for an owner with `Task: read=own`
     *   and `Task.description: read=no`.
     * - Cross-user `getStatusData()` and `subscribeToNotificationOnSuccess()` throw `Forbidden` (403)
     *   with `notify_on_finish` unchanged, both before and after job completion.
     * - Running `Export\Jobs\Process::run()` as `system` impersonates the owning user via `createForUser()`
     *   so the output CSV includes only the owner's Task, excludes foreign Tasks, strips forbidden
     *   `description`, and creates a finish Notification for the owner.
     * - `exportDisabled = true` blocks non-admin `Export\Service::process()` (403, restored in `finally`),
     *   and Portal users are denied idle export (`isIdle: true`) with `Forbidden` (403).
     *
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testIdleExportServiceLifecycleEnforcesOwnerIdorFieldAclExportDisabledAndPortalGuards(): void
    {
        $em = $this->getEntityManager();

        $ownerA = $this->createUser([
            'userName' => 'export-idle-owner-a',
            'lastName' => 'ExportIdleOwnerA',
        ], [
            'exportPermission' => Table::LEVEL_YES,
            Role::FIELD_DATA => [
                Task::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_OWN,
                ],
            ],
            'fieldData' => [
                Task::ENTITY_TYPE => [
                    Field::DESCRIPTION => [
                        Table::ACTION_READ => Table::LEVEL_NO,
                    ],
                ],
            ],
        ]);

        $otherB = $this->createUser([
            'userName' => 'export-idle-other-b',
            'lastName' => 'ExportIdleOtherB',
        ], [
            'exportPermission' => Table::LEVEL_YES,
            Role::FIELD_DATA => [
                Task::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                ],
            ],
        ]);

        $portalContact = $em->createEntity(Contact::ENTITY_TYPE, [
            'firstName' => 'QA',
            'lastName' => 'IdleExportPortalContact',
        ]);
        $portal = $em->createEntity(Portal::ENTITY_TYPE, [
            Field::NAME => 'QA Idle Export Portal',
            'isActive' => true,
        ]);
        $portalId = $portal->getId();
        $this->createUser([
            'userName' => 'export-idle-portal',
            'lastName' => 'ExportIdlePortal',
            'portalsIds' => [$portalId],
            'contactId' => $portalContact->getId(),
        ], [
            'exportPermission' => PortalTable::LEVEL_YES,
            Role::FIELD_DATA => [
                Task::ENTITY_TYPE => [
                    Table::ACTION_READ => PortalTable::LEVEL_ALL,
                ],
            ],
        ], true);

        $em->createEntity(Task::ENTITY_TYPE, [
            Field::NAME => 'Idle Export Own Task',
            Field::DESCRIPTION => 'SECRET-OWN-DESC-DO-NOT-EXPORT',
            'assignedUserId' => $ownerA->getId(),
        ]);
        $em->createEntity(Task::ENTITY_TYPE, [
            Field::NAME => 'Idle Export Foreign Task',
            Field::DESCRIPTION => 'SECRET-FOREIGN-DESC-DO-NOT-EXPORT',
            'assignedUserId' => $otherB->getId(),
        ]);

        // 1. Owner A schedules an idle export via real Export\Service::process(isIdle: true).
        $this->authenticate('export-idle-owner-a');
        $exportServiceA = $this->getInjectableFactory()->create(ExportService::class);
        $idleResult = $exportServiceA->process(
            ExportParams::create(Task::ENTITY_TYPE)
                ->withFormat('csv')
                ->withFieldList([Field::NAME, Field::DESCRIPTION]),
            ExportServiceParams::create()->withIsIdle(true),
        );

        $exportId = $idleResult->getId();
        $this->assertIsString($exportId);
        $this->assertNotSame('', $exportId);
        $this->assertNull($idleResult->getResult(), 'Idle export must schedule asynchronously without inline result.');

        $queuedJob = $this->getEntityManager()
            ->getRDBRepositoryByClass(JobEntity::class)
            ->where([
                'targetId' => $exportId,
                'targetType' => ExportEntity::ENTITY_TYPE,
                'className' => ExportProcessJob::class,
            ])
            ->findOne();
        $this->assertInstanceOf(JobEntity::class, $queuedJob, 'Idle export must enqueue Export\Jobs\Process.');

        // 2. Cross-user IDOR: User B MUST be denied getStatusData() & subscribeToNotificationOnSuccess().
        $this->authenticate('export-idle-other-b');
        $exportServiceB = $this->getInjectableFactory()->create(ExportService::class);

        $crossStatusDenied = false;
        try {
            $exportServiceB->getStatusData($exportId);
        } catch (Forbidden $e) {
            $crossStatusDenied = $e->getCode() === 403;
        }
        $this->assertTrue($crossStatusDenied, 'Cross-user ExportService::getStatusData() must throw 403.');

        $crossSubscribeDenied = false;
        try {
            $exportServiceB->subscribeToNotificationOnSuccess($exportId);
        } catch (Forbidden $e) {
            $crossSubscribeDenied = $e->getCode() === 403;
        }
        $this->assertTrue($crossSubscribeDenied, 'Cross-user subscribeToNotificationOnSuccess() must throw 403.');

        $exportRowAfterCrossSub = $this->getEntityManager()
            ->getRDBRepositoryByClass(ExportEntity::class)
            ->getById($exportId);
        $this->assertInstanceOf(ExportEntity::class, $exportRowAfterCrossSub);
        $this->assertFalse(
            $exportRowAfterCrossSub->notifyOnFinish(),
            'Denied cross-user subscribeToNotificationOnSuccess() must leave notify_on_finish = 0.'
        );

        // 3. Owner subscribes, then real JobRunner::runThrowingException($queuedJob) executes the persisted Job row
        // end-to-end as system, enforcing owner ACL & field ACL and transitioning Job -> Success.
        $this->authenticate('export-idle-owner-a');
        $ownerSvcA2 = $this->getInjectableFactory()->create(ExportService::class);
        $pendingStatus = $ownerSvcA2->getStatusData($exportId);
        $this->assertSame(ExportEntity::STATUS_PENDING, $pendingStatus->status ?? null);
        $this->assertNull($pendingStatus->attachmentId ?? null);

        $ownerSvcA2->subscribeToNotificationOnSuccess($exportId);

        $this->authenticate();
        $this->getInjectableFactory()->create(JobRunner::class)->runThrowingException($queuedJob);

        $reloadedQueuedJob = $this->getEntityManager()
            ->getRDBRepositoryByClass(JobEntity::class)
            ->getById($queuedJob->getId());
        $this->assertInstanceOf(JobEntity::class, $reloadedQueuedJob);
        $this->assertSame(JobStatus::SUCCESS, $reloadedQueuedJob->getStatus());
        $this->assertNotNull($reloadedQueuedJob->get('executedAt'));

        $this->authenticate('export-idle-owner-a');
        $completedStatus = $this->getInjectableFactory()->create(ExportService::class)->getStatusData($exportId);
        $this->assertSame(ExportEntity::STATUS_SUCCESS, $completedStatus->status ?? null);
        $attachmentId = $completedStatus->attachmentId ?? null;
        $this->assertIsString($attachmentId);
        $this->assertNotSame('', $attachmentId);

        $csvAttachment = $this->getEntityManager()->getRDBRepositoryByClass(Attachment::class)->getById($attachmentId);
        $this->assertInstanceOf(Attachment::class, $csvAttachment);
        $csvContents = $this->getFileStorageManager()->getContents($csvAttachment);
        $csvRows = $this->parseCsv($csvContents);

        $this->assertSame(
            [
                [Field::NAME],
                ['Idle Export Own Task'],
            ],
            $csvRows,
            'Idle Export job must enforce read=own ACL via createForUser($user) and strip the read=no description column entirely.'
        );
        $this->assertStringNotContainsString('SECRET-OWN-DESC-DO-NOT-EXPORT', $csvContents);
        $this->assertStringNotContainsString('SECRET-FOREIGN-DESC-DO-NOT-EXPORT', $csvContents);

        $finishNotifCount = $this->getEntityManager()
            ->getRDBRepositoryByClass(Notification::class)
            ->where([
                'userId' => $ownerA->getId(),
                'type' => Notification::TYPE_MESSAGE,
                'message*' => '%' . $attachmentId . '%',
            ])
            ->count();
        $this->assertSame(1, $finishNotifCount, 'Idle export with notifyOnFinish must notify the owner with attachment URL.');

        // 3b. Real OAuth2 Bearer PARAM_USER_SCOPES persistence & enforcement via JobRunner + STATUS_FAILED failure path.
        $this->authenticate();
        $oauthRedirectUri = 'http://localhost/qa-export-oauth/callback';
        $oauthClient = $this->getEntityManager()->getRDBRepositoryByClass(OAuthClient::class)->getNew();
        $oauthClient
            ->setName('QA Idle Export Scoped Client')
            ->setScopes([Task::ENTITY_TYPE])
            ->setClientType(ClientType::Confidential)
            ->setRedirectUris([$oauthRedirectUri])
            ->setActive();
        $this->getEntityManager()->saveEntity($oauthClient);
        $oauthClientId = $oauthClient->getIdentifier();
        $this->assertIsString($oauthClientId);

        $oauthSecret = $this->getEntityManager()->getRDBRepositoryByClass(OAuthClientSecret::class)->getNew();
        $oauthSecret
            ->setClient($oauthClient)
            ->setExpirationDate(Date::createToday()->addYears(1));
        $this->getEntityManager()->saveEntity($oauthSecret);
        $oauthSecretVal = $oauthSecret->getValue();
        $this->assertNotSame('', $oauthSecretVal);

        $oauthSession = new class () implements Session {
            /** @var array<string, mixed> */
            private array $store = [];

            public function start(): void {}

            public function isStarted(): bool
            {
                return true;
            }

            public function commit(): void {}

            public function destroy(): void
            {
                $this->store = [];
            }

            public function get(string $key): mixed
            {
                return $this->store[$key] ?? null;
            }

            public function set(string $key, mixed $value): self
            {
                $this->store[$key] = $value;

                return $this;
            }

            public function clear(string $key): void
            {
                unset($this->store[$key]);
            }

            public function clearAll(): void
            {
                $this->store = [];
            }

            public function has(string $key): bool
            {
                return array_key_exists($key, $this->store);
            }

            public function countKeys(): int
            {
                return count($this->store);
            }
        };
        $bindOAuthSession = $this->prepareBinding(static function (Binder $binder) use ($oauthSession): void {
            $binder->bindInstance(Session::class, $oauthSession);
        });

        $pkceVerifier = PkceUtil::generateCodeVerifier();
        $pkceChallenge = PkceUtil::hashAndEncodeCodeVerifier($pkceVerifier);

        $this->reCreateApplication(reuse: false, noUser: true, binding: $bindOAuthSession);
        $oauthAuthResp = $this->createResponse();
        $this->getInjectableFactory()->create(OAuthAuthorize::class)->run(
            $this->createRequest(
                method: Method::GET,
                queryParams: [
                    'response_type' => 'code',
                    'client_id' => $oauthClientId,
                    'redirect_uri' => $oauthRedirectUri,
                    'scope' => Task::ENTITY_TYPE,
                    'state' => 'qa-idle-export-oauth',
                    'code_challenge' => $pkceChallenge,
                    'code_challenge_method' => 'S256',
                ],
                resourcePath: '/oauth/authorize',
            ),
            $oauthAuthResp,
        );
        $this->assertSame(200, $oauthAuthResp->getStatusCode());
        $this->assertSame(1, $oauthSession->countKeys());

        $this->auth('export-idle-owner-a');
        $this->reCreateApplication(reuse: false, binding: $bindOAuthSession);
        $oauthCompleteResp = $this->createResponse();
        $this->getInjectableFactory()->create(OAuthAuthorizeComplete::class)->run(
            $this->createRequest(
                method: Method::POST,
                headers: ['Content-Type' => 'application/x-www-form-urlencoded'],
                body: http_build_query([
                    'clientId' => $oauthClientId,
                    'approved' => 'true',
                    'scopes' => Task::ENTITY_TYPE,
                ]),
                resourcePath: '?entryPoint=oAuthAuthorizeComplete',
            ),
            $oauthCompleteResp,
        );
        $this->assertSame(302, $oauthCompleteResp->getStatusCode());
        $this->assertSame(0, $oauthSession->countKeys());
        $oauthLoc = $oauthCompleteResp->getHeader('Location');
        $this->assertIsString($oauthLoc);
        $oauthQuery = [];
        parse_str((string) parse_url($oauthLoc, PHP_URL_QUERY), $oauthQuery);
        $oauthCode = $oauthQuery['code'] ?? null;
        $this->assertIsString($oauthCode);
        $this->assertNotSame('', $oauthCode);

        $this->auth(null);
        $this->reCreateApplication(reuse: false);
        $oauthTokenResp = $this->createResponse();
        $this->getInjectableFactory()->create(OAuthToken::class)->run(
            $this->createRequest(
                method: Method::POST,
                headers: ['Content-Type' => 'application/x-www-form-urlencoded'],
                body: http_build_query([
                    'grant_type' => 'authorization_code',
                    'code' => $oauthCode,
                    'client_id' => $oauthClientId,
                    'client_secret' => $oauthSecretVal,
                    'redirect_uri' => $oauthRedirectUri,
                    'code_verifier' => $pkceVerifier,
                ]),
                resourcePath: '/oauth/token',
            ),
            $oauthTokenResp,
        );
        $this->assertSame(200, $oauthTokenResp->getStatusCode());
        $oauthTokenBody = Json::decode((string) $oauthTokenResp->getBody());
        $this->assertInstanceOf(stdClass::class, $oauthTokenBody);
        $oauthAccessToken = $oauthTokenBody->access_token ?? null;
        $this->assertIsString($oauthAccessToken);
        $this->assertNotSame('', $oauthAccessToken);

        $this->auth(null);
        $this->reCreateApplication(reuse: false, noUser: true);
        $bearerAuth = $this->getInjectableFactory()
            ->create(AuthBuilderFactory::class)
            ->create()
            ->setAuthentication($this->getInjectableFactory()->create(Authentication::class))
            ->setAuthRequired(true)
            ->build();
        $bearerRes = $bearerAuth->process(
            $this->createRequest(
                method: Method::GET,
                headers: ['Authorization' => 'Bearer ' . $oauthAccessToken],
            ),
            $this->createResponse(),
        );
        $this->assertTrue($bearerRes->isResolved(), 'Real OAuth2 Bearer token must authenticate owner A.');

        $scopedIdleRes = $this->getInjectableFactory()->create(ExportService::class)->process(
            ExportParams::create(Task::ENTITY_TYPE)
                ->withFormat('csv')
                ->withFieldList([Field::NAME]),
            ExportServiceParams::create()->withIsIdle(true),
        );
        $scopedExportId = $scopedIdleRes->getId();
        $this->assertIsString($scopedExportId);

        $this->auth(null);
        $this->reCreateApplication(reuse: false);
        $scopedJob = $this->getEntityManager()
            ->getRDBRepositoryByClass(JobEntity::class)
            ->where([
                'targetId' => $scopedExportId,
                'targetType' => ExportEntity::ENTITY_TYPE,
                'className' => ExportProcessJob::class,
            ])
            ->findOne();
        $this->assertInstanceOf(JobEntity::class, $scopedJob);
        $scopedJobData = $scopedJob->getData();
        $this->assertSame(
            [Task::ENTITY_TYPE],
            $scopedJobData->{ExportProcessJob::PARAM_USER_SCOPES} ?? null,
            'Export\Service::schedule() must persist OAuth PARAM_USER_SCOPES into Job.data.'
        );

        // Positive control: matching OAuth scope [Task] succeeds through JobRunner, belongs to owner A,
        // and exports owner A's own Task row.
        $this->getInjectableFactory()->create(JobRunner::class)->runThrowingException($scopedJob);
        $reloadedScopedJob = $this->getEntityManager()->getRDBRepositoryByClass(JobEntity::class)->getById($scopedJob->getId());
        $this->assertInstanceOf(JobEntity::class, $reloadedScopedJob);
        $this->assertSame(JobStatus::SUCCESS, $reloadedScopedJob->getStatus());
        $reloadedScopedExport = $this->getEntityManager()->getRDBRepositoryByClass(ExportEntity::class)->getById($scopedExportId);
        $this->assertInstanceOf(ExportEntity::class, $reloadedScopedExport);
        $this->assertSame($ownerA->getId(), $reloadedScopedExport->getCreatedBy()->getId());
        $this->assertSame(ExportEntity::STATUS_SUCCESS, $reloadedScopedExport->getStatus());
        $scopedAttId = $reloadedScopedExport->getAttachmentId();
        $this->assertIsString($scopedAttId);
        $scopedAtt = $this->getEntityManager()->getRDBRepositoryByClass(Attachment::class)->getById($scopedAttId);
        $this->assertInstanceOf(Attachment::class, $scopedAtt);
        $this->assertSame(
            [
                [Field::NAME],
                ['Idle Export Own Task'],
            ],
            $this->parseCsv($this->getFileStorageManager()->getContents($scopedAtt)),
            'Positive control: OAuth scope [Task] must export owner A own Task via JobRunner.'
        );

        // Anti-escalation control: Job.data with PARAM_USER_SCOPES = [Account] (excluding Task)
        // MUST be applied by Export\Jobs\Process::getUser():
        //   - On hardened builds, Export\Jobs\Process fails closed (RuntimeException + Job/Export FAILED + null attachmentId).
        //   - On baseline 10.1.4 HEAD, SelectBuilder::withStrictAccessControl() filters out all Task rows (0 data rows exported).
        // In BOTH cases, owner A's Task row MUST NEVER be exported.
        $this->auth('export-idle-owner-a');
        $this->reCreateApplication(reuse: false);
        $narrowSvc = $this->getInjectableFactory()->create(ExportService::class);
        $narrowRes = $narrowSvc->process(
            ExportParams::create(Task::ENTITY_TYPE)
                ->withFormat('csv')
                ->withFieldList([Field::NAME]),
            ExportServiceParams::create()->withIsIdle(true),
        );
        $narrowExportId = $narrowRes->getId();
        $this->assertIsString($narrowExportId);

        $this->auth(null);
        $this->reCreateApplication(reuse: false);
        $narrowJob = $this->getEntityManager()
            ->getRDBRepositoryByClass(JobEntity::class)
            ->where([
                'targetId' => $narrowExportId,
                'targetType' => ExportEntity::ENTITY_TYPE,
                'className' => ExportProcessJob::class,
            ])
            ->findOne();
        $this->assertInstanceOf(JobEntity::class, $narrowJob);
        $narrowJob->set('data', (object) [ExportProcessJob::PARAM_USER_SCOPES => [Account::ENTITY_TYPE]]);
        $this->getEntityManager()->saveEntity($narrowJob);

        $crashErrorPattern = '/(?:TypeError|ArgumentCountError|Undefined|Call to|SQLSTATE|PDOException|Fatal|ParseError|must be of type|Too few arguments|Cannot access|Cannot instantiate|Class .* not found|Division by zero)/i';

        $narrowJobFailedClosed = false;
        $logCaptureHandler = new class () extends AbstractProcessingHandler {
            public ?Throwable $captured = null;
            public bool $active = true;

            public function __construct()
            {
                parent::__construct(Level::Debug, true);
            }

            protected function write(LogRecord $record): void
            {
                if ($this->active && ($record->context['exception'] ?? null) instanceof Throwable) {
                    $this->captured = $record->context['exception'];
                }
            }
        };
        $this->getContainer()->getByClass(Log::class)->pushHandler($logCaptureHandler);

        // Transparently observe any Throwable thrown inside Export\Factory / Export::run() BEFORE
        // Export\Jobs\Process::run() rethrows `new RuntimeException("Export job error: " . $e->getMessage())`
        // without $previous (zero production logic mocked).
        /** @var ?Throwable $capturedExportInner */
        $capturedExportInner = null;
        $recordExportInner = static function (Throwable $e) use (&$capturedExportInner): void {
            $capturedExportInner = $e;
        };
        $injectableFactory = $this->getInjectableFactory();
        $realExportFactory = $injectableFactory->create(ExportFactory::class);
        $spyExportFactory = new class ($realExportFactory, $recordExportInner) extends ExportFactory {
            /**
             * @param \Closure(Throwable): void $recordInner
             */
            public function __construct(
                private ExportFactory $delegate,
                private \Closure $recordInner,
            ) {}

            public function create(): ExportTool
            {
                try {
                    $realExport = $this->delegate->create();
                } catch (Throwable $e) {
                    ($this->recordInner)($e);
                    throw $e;
                }

                return $this->wrapExport($realExport);
            }

            public function createForUser(User $user): ExportTool
            {
                try {
                    $realExport = $this->delegate->createForUser($user);
                } catch (Throwable $e) {
                    ($this->recordInner)($e);
                    throw $e;
                }

                return $this->wrapExport($realExport);
            }

            private function wrapExport(ExportTool $realExport): ExportTool
            {
                return new class ($realExport, $this->recordInner) extends ExportTool {
                    /**
                     * @param \Closure(Throwable): void $recordInner
                     */
                    public function __construct(
                        private ExportTool $delegate,
                        private \Closure $recordInner,
                    ) {}

                    public function setParams(ExportParams $params): self
                    {
                        $this->delegate->setParams($params);

                        return $this;
                    }

                    /**
                     * @param OrmCollection<Entity> $collection
                     */
                    public function setCollection(OrmCollection $collection): self
                    {
                        $this->delegate->setCollection($collection);

                        return $this;
                    }

                    public function run(): ExportResult
                    {
                        try {
                            return $this->delegate->run();
                        } catch (Throwable $e) {
                            ($this->recordInner)($e);
                            throw $e;
                        }
                    }
                };
            }
        };
        $exportJobBinding = BindingContainerBuilder::create()
            ->bindInstance(ExportFactory::class, $spyExportFactory)
            ->build();
        $realJobFactory = $injectableFactory->create(JobFactory::class);
        $spyJobFactory = new class ($realJobFactory, $injectableFactory, $exportJobBinding) extends JobFactory {
            public function __construct(
                private JobFactory $delegate,
                private InjectableFactory $factory,
                private BindingContainer $binding,
            ) {}

            public function create(string $name): JobInterface|JobDataLessInterface
            {
                return $this->delegate->create($name);
            }

            public function createByClassName(string $className): JobInterface|JobDataLessInterface
            {
                return $this->factory->createWithBinding($className, $this->binding);
            }
        };
        $runnerBinding = BindingContainerBuilder::create()
            ->bindInstance(JobFactory::class, $spyJobFactory)
            ->build();

        try {
            $injectableFactory->createWithBinding(JobRunner::class, $runnerBinding)->runThrowingException($narrowJob);
        } catch (Forbidden $e) {
            $this->assertSame(403, $e->getCode());
            $narrowJobFailedClosed = true;
        } catch (RuntimeException $e) {
            $narrowErrMsg = $e->getMessage();
            $this->assertStringContainsString('Export job error:', $narrowErrMsg);
            $this->assertDoesNotMatchRegularExpression(
                $crashErrorPattern,
                $narrowErrMsg,
                'Narrowed OAuth scope export failure must be a genuine ACL/scope denial, not a PHP/DB crash: ' . $narrowErrMsg
            );
            $hasForbiddenInChain = static function (?Throwable $ex): bool {
                $cursor = $ex;
                for ($hop = 0; $cursor !== null && $hop < 6; $hop++) {
                    if ($cursor instanceof Forbidden) {
                        return true;
                    }
                    $cursor = $cursor->getPrevious();
                }

                return false;
            };
            // When the transparent ExportFactory spy captured an inner exception, require Forbidden in its chain
            // so a non-ACL RuntimeException/LogicException inside Export::run() can NEVER false-pass via regex.
            // Only fall back to logged-exception / tightened message regex when thrown outside the spied boundary.
            if ($capturedExportInner !== null) {
                $isAclDenial = $hasForbiddenInChain($capturedExportInner);
            } else {
                $isAclDenial = $hasForbiddenInChain($logCaptureHandler->captured)
                    || preg_match(
                        "/\b(forbidden|no\s+(?:'read'\s+)?access|access\s+denied|not\s+allowed|(?:oauth\s+)?scope\s+(?:denied|forbidden|not\s+allowed|restricted|insufficient)|export\s+permission)\b/i",
                        $narrowErrMsg
                    ) === 1;
            }
            $this->assertTrue(
                $isAclDenial,
                'Narrowed OAuth scope export RuntimeException must indicate an ACL/scope denial, got: ' . $narrowErrMsg
            );
            $narrowJobFailedClosed = true;
        } finally {
            $logCaptureHandler->active = false;
        }

        $reloadedNarrowJob = $this->getEntityManager()->getRDBRepositoryByClass(JobEntity::class)->getById($narrowJob->getId());
        $this->assertInstanceOf(JobEntity::class, $reloadedNarrowJob);
        $reloadedNarrowExport = $this->getEntityManager()->getRDBRepositoryByClass(ExportEntity::class)->getById($narrowExportId);
        $this->assertInstanceOf(ExportEntity::class, $reloadedNarrowExport);
        $this->assertSame($ownerA->getId(), $reloadedNarrowExport->getCreatedBy()->getId());

        if ($narrowJobFailedClosed) {
            $this->assertSame(JobStatus::FAILED, $reloadedNarrowJob->getStatus());
            $this->assertSame(ExportEntity::STATUS_FAILED, $reloadedNarrowExport->getStatus());
            $this->assertNull(
                $reloadedNarrowExport->getAttachmentId(),
                'Fail-closed narrowed OAuth scope export must not create an Attachment.'
            );
        } else {
            $this->assertSame(JobStatus::SUCCESS, $reloadedNarrowJob->getStatus());
            $this->assertSame(ExportEntity::STATUS_SUCCESS, $reloadedNarrowExport->getStatus());
            $narrowAttId = $reloadedNarrowExport->getAttachmentId();
            $this->assertIsString($narrowAttId);
            $narrowAtt = $this->getEntityManager()->getRDBRepositoryByClass(Attachment::class)->getById($narrowAttId);
            $this->assertInstanceOf(Attachment::class, $narrowAtt);
            $narrowCsv = $this->getFileStorageManager()->getContents($narrowAtt);
            $this->assertSame(
                [[Field::NAME]],
                $this->parseCsv($narrowCsv),
                'Job.data PARAM_USER_SCOPES=[Account] must enforce OAuth scope filtering in Export\\Jobs\\Process::getUser() and export 0 Task rows.'
            );
            $this->assertStringNotContainsString('Idle Export Own Task', $narrowCsv);
        }

        // Failure lifecycle: when Export::run() fails inside JobRunner (e.g., unsupported export format),
        // Export\Jobs\Process must transition Export.status -> STATUS_FAILED with attachmentId=null,
        // JobRunner must mark Job -> STATUS_FAILED, and 0 finish notifications must be sent.
        $this->auth('export-idle-owner-a');
        $this->reCreateApplication(reuse: false);
        $failIdleSvc = $this->getInjectableFactory()->create(ExportService::class);
        $failIdleRes = $failIdleSvc->process(
            ExportParams::create(Task::ENTITY_TYPE)
                ->withFormat('csv')
                ->withFieldList([Field::NAME]),
            ExportServiceParams::create()->withIsIdle(true),
        );
        $failExportId = $failIdleRes->getId();
        $this->assertIsString($failExportId);
        $failIdleSvc->subscribeToNotificationOnSuccess($failExportId);

        $this->auth(null);
        $this->reCreateApplication(reuse: false);
        $notifCountBeforeFailJob = $this->getEntityManager()
            ->getRDBRepositoryByClass(Notification::class)
            ->where([
                'userId' => $ownerA->getId(),
                'type' => Notification::TYPE_MESSAGE,
            ])
            ->count();

        $failExportRow = $this->getEntityManager()->getRDBRepositoryByClass(ExportEntity::class)->getById($failExportId);
        $this->assertInstanceOf(ExportEntity::class, $failExportRow);
        $failExportRow->set(
            'params',
            base64_encode(serialize(
                ExportParams::create(Task::ENTITY_TYPE)
                    ->withFormat('nonexistent_qa_format')
                    ->withFieldList([Field::NAME])
            ))
        );
        $this->getEntityManager()->saveEntity($failExportRow);

        $failJob = $this->getEntityManager()
            ->getRDBRepositoryByClass(JobEntity::class)
            ->where([
                'targetId' => $failExportId,
                'targetType' => ExportEntity::ENTITY_TYPE,
                'className' => ExportProcessJob::class,
            ])
            ->findOne();
        $this->assertInstanceOf(JobEntity::class, $failJob);

        $failJobException = null;
        try {
            $this->getInjectableFactory()->create(JobRunner::class)->runThrowingException($failJob);
        } catch (RuntimeException $e) {
            $failJobException = $e;
        }
        $this->assertInstanceOf(
            RuntimeException::class,
            $failJobException,
            'JobRunner executing a failing Export job must propagate RuntimeException.'
        );
        $failErrMsg = $failJobException->getMessage();
        $this->assertStringContainsString('Export job error:', $failErrMsg);
        $this->assertDoesNotMatchRegularExpression(
            $crashErrorPattern,
            $failErrMsg,
            'Unsupported-format Export failure must not pass vacuously on a PHP/DB crash: ' . $failErrMsg
        );
        $this->assertStringContainsString(
            'nonexistent_qa_format',
            $failErrMsg,
            'Unsupported-format Export RuntimeException must specifically reflect the unsupported format error.'
        );

        $reloadedFailJob = $this->getEntityManager()->getRDBRepositoryByClass(JobEntity::class)->getById($failJob->getId());
        $this->assertInstanceOf(JobEntity::class, $reloadedFailJob);
        $this->assertSame(JobStatus::FAILED, $reloadedFailJob->getStatus());

        $reloadedFailExport = $this->getEntityManager()->getRDBRepositoryByClass(ExportEntity::class)->getById($failExportId);
        $this->assertInstanceOf(ExportEntity::class, $reloadedFailExport);
        $this->assertSame($ownerA->getId(), $reloadedFailExport->getCreatedBy()->getId());
        $this->assertSame(ExportEntity::STATUS_FAILED, $reloadedFailExport->getStatus());
        $this->assertNull($reloadedFailExport->getAttachmentId(), 'Failed Export must leave attachmentId null.');

        $notifCountAfterFailJob = $this->getEntityManager()
            ->getRDBRepositoryByClass(Notification::class)
            ->where([
                'userId' => $ownerA->getId(),
                'type' => Notification::TYPE_MESSAGE,
            ])
            ->count();
        $this->assertSame(
            $notifCountBeforeFailJob,
            $notifCountAfterFailJob,
            'Failed Export job must create 0 finish notifications even when notifyOnFinish is enabled.'
        );

        // Cross-user getStatusData() must still deny after completion so attachmentId is never leaked.
        $this->authenticate('export-idle-other-b');
        $crossPostStatusDenied = false;
        try {
            $this->getInjectableFactory()->create(ExportService::class)->getStatusData($exportId);
        } catch (Forbidden $e) {
            $crossPostStatusDenied = $e->getCode() === 403;
        }
        $this->assertTrue($crossPostStatusDenied, 'Cross-user getStatusData() must still throw 403 after export completes.');

        // 4. exportDisabled = true config gate MUST block non-admin Export\Service::process() (with try/finally restore).
        $origExportDisabled = (bool) $this->getConfig()->get('exportDisabled');
        try {
            $this->authenticate();
            $this->setConfigParams(['exportDisabled' => true]);

            $this->authenticate('export-idle-other-b');
            $attCountBeforeDisabled = $this->getEntityManager()->getRDBRepositoryByClass(Attachment::class)->count();
            $disabledEx = null;
            try {
                $this->getInjectableFactory()->create(ExportService::class)->process(
                    ExportParams::create(Task::ENTITY_TYPE)->withFormat('csv')->withFieldList([Field::NAME]),
                    ExportServiceParams::create(),
                );
            } catch (Forbidden $e) {
                $disabledEx = $e;
            }
            $this->assertInstanceOf(Forbidden::class, $disabledEx, 'exportDisabled=true must block non-admin Export\Service::process() with 403.');
            $this->assertSame(403, $disabledEx->getCode());
            $this->assertSame('Export disabled for non-admin users.', $disabledEx->getMessage());
            $this->assertSame(
                $attCountBeforeDisabled,
                $this->getEntityManager()->getRDBRepositoryByClass(Attachment::class)->count(),
                'Blocked exportDisabled=true request must create 0 Attachment rows.'
            );
        } finally {
            $this->authenticate();
            $this->setConfigParams(['exportDisabled' => $origExportDisabled]);
        }

        // 5. Portal user MUST be denied idle export (`isIdle: true`) with exact portal-idle Forbidden message.
        $exportCountBeforePortal = $this->getEntityManager()->getRDBRepositoryByClass(ExportEntity::class)->count();
        $jobCountBeforePortal = $this->getEntityManager()->getRDBRepositoryByClass(JobEntity::class)->count();

        $this->auth(userName: 'export-idle-portal', portalId: $portalId);
        $this->setApplication($this->createApplication(clearCache: false, portalId: $portalId, reuse: true));
        $portalIdleEx = null;
        try {
            $this->getInjectableFactory()->create(ExportService::class)->process(
                ExportParams::create(Task::ENTITY_TYPE)->withFormat('csv')->withFieldList([Field::NAME]),
                ExportServiceParams::create()->withIsIdle(true),
            );
        } catch (Forbidden $e) {
            $portalIdleEx = $e;
        }
        $this->assertInstanceOf(Forbidden::class, $portalIdleEx, 'Portal user must be denied idle Export\Service::process(isIdle: true) with 403.');
        $this->assertSame(403, $portalIdleEx->getCode());
        $this->assertSame('Idle export is not allowed for portal users.', $portalIdleEx->getMessage());
        $this->assertSame(
            $exportCountBeforePortal,
            $this->getEntityManager()->getRDBRepositoryByClass(ExportEntity::class)->count(),
            'Denied portal idle export must create 0 Export rows.'
        );
        $this->assertSame(
            $jobCountBeforePortal,
            $this->getEntityManager()->getRDBRepositoryByClass(JobEntity::class)->count(),
            'Denied portal idle export must enqueue 0 Job rows.'
        );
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
            // Use literal role string (matching Import::FILE_ROLE) for pre-FILE_ROLE unfixed repro commits (e.g. 4473dc9565~1, a782f4443a~1).
            ->setRole('Import File')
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
