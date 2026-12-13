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

use Espo\Core\Acl\GlobalRestriction;
use Espo\Core\Acl\Table;
use Espo\Core\AclManager;
use Espo\Core\Currency\ConfigDataProvider as CurrencyConfigDataProvider;
use Espo\Core\Currency\Rates;
use Espo\Core\Exceptions\ConflictSilent;
use Espo\Core\Hook\DataProvider as HookDataProvider;
use Espo\Core\Name\Field;
use Espo\Core\Record\CreateParams;
use Espo\Core\Record\Service;
use Espo\Core\Record\ServiceContainer;
use Espo\Core\Record\UpdateParams;
use Espo\Core\Utils\Config\ConfigWriter;
use Espo\Core\Utils\Currency\DatabasePopulator;
use Espo\Core\Utils\Language;
use Espo\Entities\Attachment;
use Espo\Entities\Import as ImportEntity;
use Espo\Entities\Role;
use Espo\Entities\User;
use Espo\Modules\Crm\Entities\Account;
use Espo\Modules\Crm\Entities\Opportunity;
use Espo\Tools\Currency\RateService;
use Espo\Tools\Currency\SyncManager;
use Espo\Tools\Import\Import;
use Espo\Tools\Import\Params as ImportParams;
use integration\Core\NoTransaction;
use PDO;
use ReflectionClass;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;
use tests\integration\Core\BaseTestCase;
use tests\integration\testClasses\Qa\ConcurrentWorker;

class MultiProcessConcurrentWriteRegressionTest extends BaseTestCase
{
    private const string DEFAULT_TEST_PASSWORD = '1';
    private const int BARRIER_TIMEOUT_SECONDS = 15;
    private const float PROCESS_TIMEOUT_SECONDS = 30.0;
    private const int BARRIER_POLL_INTERVAL_US = 5000;

    /**
     * Two independent OS child `php` processes concurrently updating DISJOINT fields on the
     * same Opportunity (with optimisticConcurrencyControl disabled) MUST preserve BOTH writes
     * in MariaDB without losing either writer's columns across consecutive synchronized rounds.
     *
     * @noinspection PhpUnhandledExceptionInspection
     */
    /** @phpstan-ignore attribute.notFound */
    #[NoTransaction]
    public function testTwoProcessesUpdatingDifferentFieldsConcurrentlyPreserveBothUpdates(): void
    {
        $metadataSaved = false;
        $savedCurrencies = $this->captureCurrencyConfig();
        try {
        // Opportunity enables optimisticConcurrencyControl by default in entityDefs/Opportunity.json.
        // Disable it explicitly for this scenario so both disjoint concurrent updates execute without OCC.
        $metadata = $this->getMetadata();
        $metadata->set('entityDefs', Opportunity::ENTITY_TYPE, [
            'optimisticConcurrencyControl' => false,
        ]);
        $metadataSaved = true;
        $metadata->save();

        $this->getDataManager()->rebuild();
        $this->reCreateApplication();

        $this->assertFalse(
            (bool) $this->getMetadata()->get(['entityDefs', Opportunity::ENTITY_TYPE, 'optimisticConcurrencyControl']),
            'Opportunity optimisticConcurrencyControl must be disabled for disjoint-field scenario.'
        );

        $this->configureUsdAndEurCurrencies();

        $userA = $this->createOpportunityWriterUser('mp-disjoint-writer-a');
        $userB = $this->createOpportunityWriterUser('mp-disjoint-writer-b');

        $this->warmSharedApplicationCaches($userA, $userB);

        $opportunityService = $this->getOpportunityService();

        for ($round = 1; $round <= 3; $round++) {
            $created = $opportunityService
                ->create(
                    (object) [
                        Field::NAME => 'Concurrent Opp',
                        Opportunity::FIELD_AMOUNT => 100.0,
                        'amountCurrency' => 'USD',
                        Opportunity::FIELD_CLOSE_DATE => '2026-12-31',
                        Opportunity::FIELD_STAGE => 'Prospecting',
                        Field::DESCRIPTION => 'initial',
                    ],
                    CreateParams::create()
                )
                ->getEntity();

            $opportunityId = $created->getId();
            $this->assertNotSame('', $opportunityId);

            [$resultA, $resultB] = $this->runConcurrentWorkers(
                [
                    'action' => ConcurrentWorker::ACTION_UPDATE_RECORD,
                    'username' => 'mp-disjoint-writer-a',
                    'password' => self::DEFAULT_TEST_PASSWORD,
                    'entityType' => Opportunity::ENTITY_TYPE,
                    'recordId' => $opportunityId,
                    'payload' => [
                        Opportunity::FIELD_AMOUNT => 2500.0,
                        'amountCurrency' => 'EUR',
                    ],
                    'useObservedVersionNumber' => false,
                ],
                [
                    'action' => ConcurrentWorker::ACTION_UPDATE_RECORD,
                    'username' => 'mp-disjoint-writer-b',
                    'password' => self::DEFAULT_TEST_PASSWORD,
                    'entityType' => Opportunity::ENTITY_TYPE,
                    'recordId' => $opportunityId,
                    'payload' => [
                        Field::DESCRIPTION => 'updated-by-process-b',
                    ],
                    'useObservedVersionNumber' => false,
                ],
            );

            $this->assertSame(
                'ok',
                $resultA['status'] ?? null,
                "Round $round: Process A must succeed cleanly."
            );
            $this->assertSame(
                'ok',
                $resultB['status'] ?? null,
                "Round $round: Process B must succeed cleanly."
            );

            $row = $this->fetchOpportunityRow($opportunityId);

            $this->assertEqualsWithDelta(
                2500.0,
                (float) $row['amount'],
                0.0001,
                "Round $round: Process A's amount update must not be lost."
            );
            $this->assertSame(
                'EUR',
                $row['amount_currency'],
                "Round $round: Process A's amountCurrency update must not be lost."
            );
            $this->assertSame(
                'updated-by-process-b',
                $row['description'],
                "Round $round: Process B's description update must not be lost."
            );
            $this->assertSame(
                'Concurrent Opp',
                $row['name'],
                "Round $round: Untouched name field must remain intact."
            );

            $reloaded = $this->getEntityManager()
                ->getRDBRepositoryByClass(Opportunity::class)
                ->getById($opportunityId);

            $this->assertNotNull($reloaded, "Round $round: Reloaded Opportunity must exist.");
            $this->assertSame('Concurrent Opp', $reloaded->getName());
            $this->assertEqualsWithDelta(2500.0, (float) $reloaded->get(Opportunity::FIELD_AMOUNT), 0.0001);
            $this->assertSame('EUR', $reloaded->get('amountCurrency'));
            $this->assertEqualsWithDelta(3000.0, (float) $reloaded->get('amountConverted'), 0.01);
            $this->assertSame('updated-by-process-b', $reloaded->getDescription());
        }
        } finally {
            $this->authenticate(null);
            try {
                if ($metadataSaved) {
                    $cleanupMeta = $this->getMetadata();
                    $cleanupMeta->clearChanges();
                    $cleanupMeta->delete('entityDefs', Opportunity::ENTITY_TYPE, ['optimisticConcurrencyControl']);
                    $cleanupMeta->save();
                    $this->getDataManager()->clearCache();
                }
            } finally {
                $this->restoreCurrencyConfig($savedCurrencies);
            }
        }
    }

    /**
     * Two independent OS child `php` processes concurrently booted and observing the SAME initial
     * `versionNumber = 1` on an Opportunity with optimisticConcurrencyControl enabled, then released
     * in deterministic cross-process order (Process A commits first, Process B submits stale v1):
     * - Both processes run on distinct OS PIDs and distinct MariaDB CONNECTION_ID() sessions and
     *   both observe `versionNumber === 1` before either writes.
     * - Process A MUST succeed (`versionNumber` 1 -> 2), persisting `(1000.0, 'USD')`.
     * - Process B (already booted with stale `versionNumber = 1`, even with spoofed payload
     *   `versionNumber = 999`) MUST be rejected with `ConflictSilent` (409) carrying authoritative
     *   `versionNumber = 2` and `values` (`amount = 1000.0, amountCurrency = 'USD'`).
     * - Final persisted `(amount, amount_currency)` MUST remain atomically `(1000.0, 'USD')` with
     *   zero torn currency write (`(1000.0, 'EUR')` / `(500.0, 'USD')`), and a refresh+retry with
     *   `versionNumber = 2` MUST cleanly transition MariaDB to `(500.0, 'EUR', version_number = 3)`.
     *
     * Note: Simultaneous barrier release of two OCC writers on HEAD currently reproduces an unfixed
     * upstream TOCTOU torn-write defect (`Service::update()` unlocked read + `BaseMapper::update()`
     * missing `AND version_number = ?`), tracked separately as a live HEAD bug reproduction.
     *
     * @noinspection PhpUnhandledExceptionInspection
     */
    /** @phpstan-ignore attribute.notFound */
    #[NoTransaction]
    public function testTwoProcessesUpdatingSameAmountFieldWithOptimisticLockRejectsStaleOverwrite(): void
    {
        $metadataSaved = false;
        $savedCurrencies = $this->captureCurrencyConfig();
        try {
        if (!$this->getMetadata()->get(['entityDefs', Opportunity::ENTITY_TYPE, 'optimisticConcurrencyControl'])) {
            $metadata = $this->getMetadata();
            $metadata->set('entityDefs', Opportunity::ENTITY_TYPE, [
                'optimisticConcurrencyControl' => true,
            ]);
            $metadataSaved = true;
            $metadata->save();

            $this->getDataManager()->rebuild();
            $this->reCreateApplication();
        }

        $this->assertTrue(
            (bool) $this->getMetadata()->get(['entityDefs', Opportunity::ENTITY_TYPE, 'optimisticConcurrencyControl']),
            'Opportunity must have optimisticConcurrencyControl enabled.'
        );

        $this->configureUsdAndEurCurrencies();

        $userA = $this->createOpportunityWriterUser('mp-occ-writer-a');
        $userB = $this->createOpportunityWriterUser('mp-occ-writer-b');

        $this->warmSharedApplicationCaches($userA, $userB);

        $created = $this->getOpportunityService()
            ->create(
                (object) [
                    Field::NAME => 'OCC Concurrent Opp',
                    Opportunity::FIELD_AMOUNT => 100.0,
                    'amountCurrency' => 'USD',
                    Opportunity::FIELD_CLOSE_DATE => '2026-12-31',
                    Opportunity::FIELD_STAGE => 'Prospecting',
                    Field::DESCRIPTION => 'initial',
                ],
                CreateParams::create()
            )
            ->getEntity();

        $opportunityId = $created->getId();
        $this->assertNotSame('', $opportunityId);

        $initialVersion = (int) $created->get(Field::VERSION_NUMBER);
        $this->assertSame(1, $initialVersion);

        [$resultA, $resultB] = $this->runConcurrentWorkers(
            [
                'action' => ConcurrentWorker::ACTION_UPDATE_RECORD,
                'username' => 'mp-occ-writer-a',
                'password' => self::DEFAULT_TEST_PASSWORD,
                'entityType' => Opportunity::ENTITY_TYPE,
                'recordId' => $opportunityId,
                'payload' => [
                    Opportunity::FIELD_AMOUNT => 1000.0,
                    'amountCurrency' => 'USD',
                ],
                'useObservedVersionNumber' => true,
                'includeVersionNumberInPayload' => true,
            ],
            [
                'action' => ConcurrentWorker::ACTION_UPDATE_RECORD,
                'username' => 'mp-occ-writer-b',
                'password' => self::DEFAULT_TEST_PASSWORD,
                'entityType' => Opportunity::ENTITY_TYPE,
                'recordId' => $opportunityId,
                'payload' => [
                    Opportunity::FIELD_AMOUNT => 500.0,
                    'amountCurrency' => 'EUR',
                    Field::VERSION_NUMBER => 999,
                ],
                'useObservedVersionNumber' => true,
                'includeVersionNumberInPayload' => false,
            ],
            sequentialRelease: true,
        );

        $this->assertSame(1, $resultA['observedVersionNumber'] ?? null);
        $this->assertSame(1, $resultB['observedVersionNumber'] ?? null);

        $this->assertSame('ok', $resultA['status'] ?? null, 'Process A committing first with v1 must succeed.');
        $this->assertSame(2, $resultA['returnedVersionNumber'] ?? null);

        $this->assertSame('conflict', $resultB['status'] ?? null, 'Process B submitting stale v1 must receive ConflictSilent.');
        $this->assertSame(ConflictSilent::class, $resultB['exceptionClass'] ?? null);
        $this->assertSame(409, $resultB['httpCode'] ?? null);
        $this->assertSame('modified', $resultB['message'] ?? null);

        $rawBodyB = $resultB['body'] ?? null;
        $this->assertIsString($rawBodyB, 'Process B conflict must carry JSON body.');
        $decodedBodyB = json_decode($rawBodyB);
        $this->assertIsObject($decodedBodyB);
        $this->assertSame(2, $decodedBodyB->versionNumber ?? null);
        $this->assertIsObject($decodedBodyB->values ?? null);
        $this->assertEqualsWithDelta(1000.0, (float) ($decodedBodyB->values->amount ?? 0.0), 0.0001);
        $this->assertSame('USD', $decodedBodyB->values->amountCurrency ?? null);

        $row = $this->fetchOpportunityRow($opportunityId, includeVersionNumber: true);

        $this->assertSame('OCC Concurrent Opp', $row['name']);
        $this->assertSame('initial', $row['description']);
        $this->assertSame(2, (int) $row['version_number']);
        $this->assertSame($userA->getId(), $row['modified_by_id']);
        $this->assertEqualsWithDelta(1000.0, (float) $row['amount'], 0.0001);
        $this->assertSame('USD', (string) $row['amount_currency']);

        $reloaded = $this->getEntityManager()
            ->getRDBRepositoryByClass(Opportunity::class)
            ->getById($opportunityId);

        $this->assertNotNull($reloaded);
        $this->assertSame(2, (int) $reloaded->get(Field::VERSION_NUMBER));
        $this->assertEqualsWithDelta(1000.0, (float) $reloaded->get(Opportunity::FIELD_AMOUNT), 0.0001);
        $this->assertSame('USD', $reloaded->get('amountCurrency'));
        $this->assertEqualsWithDelta(1000.0, (float) $reloaded->get('amountConverted'), 0.01);

        // User B retries with refreshed v2 (plus spoofed payload versionNumber=999 stripped by service)
        // and cleanly persists (500.0, EUR, version_number = 3).
        $this->authenticate('mp-occ-writer-b');

        $updatedByB = $this->getOpportunityService()
            ->update(
                $opportunityId,
                (object) [
                    Opportunity::FIELD_AMOUNT => 500.0,
                    'amountCurrency' => 'EUR',
                    Field::VERSION_NUMBER => 999,
                ],
                UpdateParams::create()->withVersionNumber(2)
            )
            ->getEntity();

        $this->assertSame(3, (int) $updatedByB->get(Field::VERSION_NUMBER));

        $rowAfterRetry = $this->fetchOpportunityRow($opportunityId, includeVersionNumber: true);
        $this->assertEqualsWithDelta(500.0, (float) $rowAfterRetry['amount'], 0.0001);
        $this->assertSame('EUR', (string) $rowAfterRetry['amount_currency']);
        $this->assertSame(3, (int) $rowAfterRetry['version_number']);
        $this->assertSame($userB->getId(), $rowAfterRetry['modified_by_id']);

        $reloadedAfterRetry = $this->getEntityManager()
            ->getRDBRepositoryByClass(Opportunity::class)
            ->getById($opportunityId);

        $this->assertNotNull($reloadedAfterRetry);
        $this->assertEqualsWithDelta(600.0, (float) $reloadedAfterRetry->get('amountConverted'), 0.01);
        } finally {
            $this->authenticate(null);
            try {
                if ($metadataSaved) {
                    $cleanupMeta = $this->getMetadata();
                    $cleanupMeta->clearChanges();
                    $cleanupMeta->delete('entityDefs', Opportunity::ENTITY_TYPE, ['optimisticConcurrencyControl']);
                    $cleanupMeta->save();
                    $this->getDataManager()->clearCache();
                }
            } finally {
                $this->restoreCurrencyConfig($savedCurrencies);
            }
        }
    }

    /**
     * Negative multi-process ACL race: when an authorized OS worker (`edit=all`) and an
     * unauthorized OS worker (`read=all, edit=own` on another user's Opportunity, and `edit=no`
     * in round 2) race through the barrier against the same Opportunity simultaneously, the
     * unauthorized process MUST receive HTTP 403 `Forbidden` while the authorized writer's commit
     * persists cleanly in MariaDB without interference or data corruption.
     *
     * @noinspection PhpUnhandledExceptionInspection
     */
    /** @phpstan-ignore attribute.notFound */
    #[NoTransaction]
    public function testConcurrentRaceRejectsUnauthorizedProcessWithForbiddenWhileAuthorizedCommitPersists(): void
    {
        $savedCurrencies = $this->captureCurrencyConfig();
        try {
        $this->configureUsdAndEurCurrencies();

        $authorizedUser = $this->createOpportunityWriterUser('mp-acl-auth-writer');

        $editOwnUser = $this->createUser(
            [
                User::FIELD_USER_NAME => 'mp-acl-edit-own',
                'lastName' => 'mp-acl-edit-own',
            ],
            [
                Role::FIELD_DATA => [
                    Opportunity::ENTITY_TYPE => [
                        Table::ACTION_CREATE => Table::LEVEL_NO,
                        Table::ACTION_READ => Table::LEVEL_ALL,
                        Table::ACTION_EDIT => Table::LEVEL_OWN,
                        Table::ACTION_DELETE => Table::LEVEL_NO,
                    ],
                ],
            ]
        );

        $editNoneUser = $this->createUser(
            [
                User::FIELD_USER_NAME => 'mp-acl-edit-none',
                'lastName' => 'mp-acl-edit-none',
            ],
            [
                Role::FIELD_DATA => [
                    Opportunity::ENTITY_TYPE => [
                        Table::ACTION_CREATE => Table::LEVEL_NO,
                        Table::ACTION_READ => Table::LEVEL_ALL,
                        Table::ACTION_EDIT => Table::LEVEL_NO,
                        Table::ACTION_DELETE => Table::LEVEL_NO,
                    ],
                ],
            ]
        );

        $this->warmSharedApplicationCaches($authorizedUser, $editOwnUser);
        $this->warmSharedApplicationCaches($authorizedUser, $editNoneUser);

        $scenarios = [
            ['user' => 'mp-acl-edit-own', 'amount' => 4200.0, 'desc' => 'auth-won-vs-edit-own'],
            ['user' => 'mp-acl-edit-none', 'amount' => 7300.0, 'desc' => 'auth-won-vs-edit-none'],
        ];

        foreach ($scenarios as $scenario) {
            $this->authenticate('mp-acl-auth-writer');

            $created = $this->getOpportunityService()
                ->create(
                    (object) [
                        Field::NAME => 'MP ACL Race Opp ' . $scenario['user'],
                        Opportunity::FIELD_AMOUNT => 100.0,
                        'amountCurrency' => 'USD',
                        Opportunity::FIELD_CLOSE_DATE => '2026-12-31',
                        Opportunity::FIELD_STAGE => 'Prospecting',
                        Field::DESCRIPTION => 'initial-acl-race',
                    ],
                    CreateParams::create()
                )
                ->getEntity();

            $opportunityId = $created->getId();

            [$authResult, $unauthResult] = $this->runConcurrentWorkers(
                [
                    'action' => ConcurrentWorker::ACTION_UPDATE_RECORD,
                    'username' => 'mp-acl-auth-writer',
                    'password' => self::DEFAULT_TEST_PASSWORD,
                    'entityType' => Opportunity::ENTITY_TYPE,
                    'recordId' => $opportunityId,
                    'payload' => [
                        Opportunity::FIELD_AMOUNT => $scenario['amount'],
                        'amountCurrency' => 'USD',
                        Field::DESCRIPTION => $scenario['desc'],
                    ],
                    'useObservedVersionNumber' => true,
                ],
                [
                    'action' => ConcurrentWorker::ACTION_UPDATE_RECORD,
                    'username' => $scenario['user'],
                    'password' => self::DEFAULT_TEST_PASSWORD,
                    'entityType' => Opportunity::ENTITY_TYPE,
                    'recordId' => $opportunityId,
                    'payload' => [
                        Opportunity::FIELD_AMOUNT => 999999.0,
                        'amountCurrency' => 'EUR',
                        Field::DESCRIPTION => 'unauthorized-tamper',
                    ],
                    'useObservedVersionNumber' => true,
                ],
            );

            $this->assertNotSame(
                $authResult['pid'] ?? 0,
                $unauthResult['pid'] ?? 0,
                'Workers must run in distinct OS processes.'
            );
            $this->assertSame(
                'ok',
                $authResult['status'] ?? null,
                "Authorized writer must succeed against {$scenario['user']}."
            );
            $this->assertSame(2, $authResult['returnedVersionNumber'] ?? null);

            $this->assertSame(
                'forbidden',
                $unauthResult['status'] ?? null,
                "Unauthorized writer {$scenario['user']} must fail with status=forbidden."
            );
            $this->assertSame(403, $unauthResult['httpCode'] ?? null);

            $row = $this->fetchOpportunityRow($opportunityId, includeVersionNumber: true);
            $this->assertEqualsWithDelta($scenario['amount'], (float) $row['amount'], 0.0001);
            $this->assertSame('USD', (string) $row['amount_currency']);
            $this->assertSame($scenario['desc'], $row['description']);
            $this->assertSame(2, (int) $row['version_number']);
            $this->assertSame($authorizedUser->getId(), $row['modified_by_id']);
        }
        } finally {
            $this->authenticate(null);
            $this->restoreCurrencyConfig($savedCurrencies);
        }
    }

    /**
     * Two independent OS child `php` processes concurrently executing `Import::run()` with
     * `action = createAndUpdate`, `updateBy = [0]` (`name`), and `skipDuplicateChecking = false`:
     * - Row 1 updates existing Account `Concurrent Import Target` on disjoint columns (`website` vs `description`).
     * - Row 2 creates new Account `Concurrent New Corp` under concurrent duplicate checking.
     *
     * Verifies zero fatal DB errors / unhandled exceptions, complete Import status and `import_entity`
     * accounting, preservation of BOTH disjoint column updates on Row 1 without duplicate creation,
     * and exact consistency between Import result counts and persisted MariaDB rows for Row 2.
     *
     * @noinspection PhpUnhandledExceptionInspection
     */
    /** @phpstan-ignore attribute.notFound */
    #[NoTransaction]
    public function testTwoProcessesImportingSameCsvBatchConcurrentlyWithUpdateByAndDuplicateCheck(): void
    {
        $em = $this->getEntityManager();

        $existingAccount = $em->createEntity(Account::ENTITY_TYPE, [
            Field::NAME => 'Concurrent Import Target',
            'website' => 'https://old.example',
            Field::DESCRIPTION => 'old',
        ]);

        $existingAccountId = $existingAccount->getId();
        $this->assertNotSame('', $existingAccountId);

        $userA = $this->createAccountImporterUser('mp-import-worker-a');
        $userB = $this->createAccountImporterUser('mp-import-worker-b');

        // Each non-admin user must own their CSV Attachment (Import::getAttachment enforces createdById).
        $this->authenticate('mp-import-worker-a');

        $csvA = <<<'CSV'
        name,website
        Concurrent Import Target,https://process-a.example
        Concurrent New Corp,https://new-corp.example
        CSV;

        $attachmentA = $this->createImportAttachment('concurrent-batch-a.csv', $csvA);
        $this->assertSame($userA->getId(), $attachmentA->getCreatedBy()?->getId());

        $this->authenticate('mp-import-worker-b');

        $csvB = <<<'CSV'
        name,description
        Concurrent Import Target,updated-by-import-b
        Concurrent New Corp,created-by-import-b
        CSV;

        $attachmentB = $this->createImportAttachment('concurrent-batch-b.csv', $csvB);
        $this->assertSame($userB->getId(), $attachmentB->getCreatedBy()?->getId());

        $this->authenticate(null);

        $this->warmSharedApplicationCaches($userA, $userB);

        [$resultA, $resultB] = $this->runConcurrentWorkers(
            [
                'action' => ConcurrentWorker::ACTION_RUN_IMPORT,
                'username' => 'mp-import-worker-a',
                'password' => self::DEFAULT_TEST_PASSWORD,
                'entityType' => Account::ENTITY_TYPE,
                'attachmentId' => $attachmentA->getId(),
                'attributeList' => [Field::NAME, 'website'],
                'importAction' => ImportParams::ACTION_CREATE_AND_UPDATE,
                'updateBy' => [0],
                'headerRow' => true,
                'skipDuplicateChecking' => false,
            ],
            [
                'action' => ConcurrentWorker::ACTION_RUN_IMPORT,
                'username' => 'mp-import-worker-b',
                'password' => self::DEFAULT_TEST_PASSWORD,
                'entityType' => Account::ENTITY_TYPE,
                'attachmentId' => $attachmentB->getId(),
                'attributeList' => [Field::NAME, Field::DESCRIPTION],
                'importAction' => ImportParams::ACTION_CREATE_AND_UPDATE,
                'updateBy' => [0],
                'headerRow' => true,
                'skipDuplicateChecking' => false,
            ],
        );

        foreach (['A' => $resultA, 'B' => $resultB] as $label => $workerResult) {
            $this->assertSame('ok', $workerResult['status'] ?? null, "Import worker $label must succeed.");
            $this->assertSame(0, $workerResult['countError'] ?? null, "Import worker $label must have 0 row errors.");

            $importId = $workerResult['importId'] ?? null;
            $this->assertIsString($importId);
            $this->assertNotSame('', $importId);

            $countCreated = $workerResult['countCreated'] ?? null;
            $countUpdated = $workerResult['countUpdated'] ?? null;
            $countDuplicate = $workerResult['countDuplicate'] ?? null;

            $this->assertIsInt($countCreated);
            $this->assertIsInt($countUpdated);
            $this->assertIsInt($countDuplicate);

            $this->assertSame(2, $countCreated + $countUpdated, "Import worker $label must process 2 rows.");
            $this->assertGreaterThanOrEqual(1, $countUpdated);
            $this->assertLessThanOrEqual(2, $countUpdated);
            $this->assertGreaterThanOrEqual(0, $countCreated);
            $this->assertLessThanOrEqual(1, $countCreated);
            $this->assertGreaterThanOrEqual(0, $countDuplicate);
            $this->assertLessThanOrEqual(1, $countDuplicate);

            $importRow = $this->fetchImportRow($importId);
            $this->assertSame(
                ImportEntity::STATUS_COMPLETE,
                $importRow['status'],
                "Import record for worker $label must be Complete in MariaDB."
            );
            $this->assertSame(
                0,
                $this->countImportErrors($importId),
                "Import record for worker $label must record 0 import_error rows in MariaDB."
            );

            $entityCounts = $this->fetchImportEntityCounts($importId);
            $this->assertSame(
                2,
                $entityCounts['total'],
                "Import record for worker $label must record 2 import_entity rows."
            );
            $this->assertSame(
                $countCreated,
                $entityCounts['imported'],
                "Import record for worker $label imported count must match import_entity table."
            );
            $this->assertSame(
                $countUpdated,
                $entityCounts['updated'],
                "Import record for worker $label updated count must match import_entity table."
            );
            $this->assertSame(
                $countDuplicate,
                $entityCounts['duplicate'],
                "Import record for worker $label duplicate count must match import_entity table."
            );
        }

        $totalCreated = (int) $resultA['countCreated'] + (int) $resultB['countCreated'];
        $totalUpdated = (int) $resultA['countUpdated'] + (int) $resultB['countUpdated'];
        $totalDuplicate = (int) $resultA['countDuplicate'] + (int) $resultB['countDuplicate'];

        // Row 2 under concurrent createAndUpdate without DB lock yields either:
        // - totalCreated = 1, totalUpdated = 3 (serialized: second worker matched via updateBy), or
        // - totalCreated = 2, totalUpdated = 2 (TOCTOU race: both missed updateBy lookup and inserted).
        $this->assertGreaterThanOrEqual(1, $totalCreated);
        $this->assertLessThanOrEqual(2, $totalCreated);
        $this->assertSame(4 - $totalCreated, $totalUpdated);

        $this->assertLessThanOrEqual(1, $totalDuplicate);

        if ($totalCreated === 1) {
            $this->assertSame(0, $totalDuplicate);
        }

        // Row 1 verification: existing target updated cleanly on BOTH disjoint columns, zero duplicates.
        $targetRows = $this->fetchAccountRowsByName('Concurrent Import Target');
        $this->assertCount(1, $targetRows, 'Existing updateBy target must remain a single Account row.');

        $targetRow = $targetRows[0];
        $this->assertSame($existingAccountId, $targetRow['id']);
        $this->assertSame('https://process-a.example', $targetRow['website']);
        $this->assertSame('updated-by-import-b', $targetRow['description']);
        $this->assertGreaterThanOrEqual(2, (int) $targetRow['version_number']);
        $this->assertLessThanOrEqual(3, (int) $targetRow['version_number']);

        // Row 2 verification: persisted Account count must match Import accounting exactly,
        // and neither process's payload may be silently dropped.
        $newCorpRows = $this->fetchAccountRowsByName('Concurrent New Corp');
        $this->assertCount(
            $totalCreated,
            $newCorpRows,
            sprintf(
                'Persisted Concurrent New Corp count must match totalCreated=%d (totalDuplicate=%d).',
                $totalCreated,
                $totalDuplicate,
            )
        );

        $hasWebsiteFromA = false;
        $hasDescriptionFromB = false;

        foreach ($newCorpRows as $corpRow) {
            $this->assertSame('Concurrent New Corp', $corpRow['name']);

            if ($corpRow['website'] === 'https://new-corp.example') {
                $hasWebsiteFromA = true;
            }

            if ($corpRow['description'] === 'created-by-import-b') {
                $hasDescriptionFromB = true;
            }
        }

        $this->assertTrue($hasWebsiteFromA, 'Process A website must be persisted on Concurrent New Corp.');
        $this->assertTrue($hasDescriptionFromB, 'Process B description must be persisted on Concurrent New Corp.');

        if (count($newCorpRows) === 1) {
            $this->assertSame('https://new-corp.example', $newCorpRows[0]['website']);
            $this->assertSame('created-by-import-b', $newCorpRows[0]['description']);
        }

        // Phase 2 (deterministic sequential-barrier cross-process contract):
        // Eliminates race ambiguity from Phase 1 so broken `updateBy` matching OR broken
        // `DuplicateFinder` duplicate detection CANNOT pass silently.
        $this->authenticate('mp-import-worker-a');

        $csvDetA = <<<'CSV'
        name,website
        Deterministic Sync Corp,https://det-a.example
        CSV;
        $attachmentDetA = $this->createImportAttachment('deterministic-a.csv', $csvDetA);

        $csvDupA = <<<'CSV'
        name
        Duplicate Probe Corp
        CSV;
        $attachmentDupA = $this->createImportAttachment('dup-probe-a.csv', $csvDupA);

        $this->authenticate('mp-import-worker-b');

        $csvDetB = <<<'CSV'
        name,description
        Deterministic Sync Corp,det-b-updated
        CSV;
        $attachmentDetB = $this->createImportAttachment('deterministic-b.csv', $csvDetB);

        $csvDupB = <<<'CSV'
        name
        Duplicate Probe Corp
        CSV;
        $attachmentDupB = $this->createImportAttachment('dup-probe-b.csv', $csvDupB);

        $this->authenticate(null);

        // 2a: Exact cross-process updateBy match (A creates v1, B updates via updateBy -> v2, 0 duplicates).
        [$detResultA, $detResultB] = $this->runConcurrentWorkers(
            [
                'action' => ConcurrentWorker::ACTION_RUN_IMPORT,
                'username' => 'mp-import-worker-a',
                'password' => self::DEFAULT_TEST_PASSWORD,
                'entityType' => Account::ENTITY_TYPE,
                'attachmentId' => $attachmentDetA->getId(),
                'attributeList' => [Field::NAME, 'website'],
                'importAction' => ImportParams::ACTION_CREATE_AND_UPDATE,
                'updateBy' => [0],
                'headerRow' => true,
                'skipDuplicateChecking' => false,
            ],
            [
                'action' => ConcurrentWorker::ACTION_RUN_IMPORT,
                'username' => 'mp-import-worker-b',
                'password' => self::DEFAULT_TEST_PASSWORD,
                'entityType' => Account::ENTITY_TYPE,
                'attachmentId' => $attachmentDetB->getId(),
                'attributeList' => [Field::NAME, Field::DESCRIPTION],
                'importAction' => ImportParams::ACTION_CREATE_AND_UPDATE,
                'updateBy' => [0],
                'headerRow' => true,
                'skipDuplicateChecking' => false,
            ],
            sequentialRelease: true,
        );

        $this->assertSame('ok', $detResultA['status'] ?? null);
        $this->assertSame('ok', $detResultB['status'] ?? null);
        $this->assertSame(1, $detResultA['countCreated'] ?? null, 'Deterministic worker A must create exactly 1 Account.');
        $this->assertSame(0, $detResultA['countUpdated'] ?? null);
        $this->assertSame(0, $detResultA['countDuplicate'] ?? null);
        $this->assertSame(0, $detResultB['countCreated'] ?? null, 'Deterministic worker B must match via updateBy, never create a duplicate.');
        $this->assertSame(1, $detResultB['countUpdated'] ?? null);
        $this->assertSame(0, $detResultB['countDuplicate'] ?? null);

        $detRows = $this->fetchAccountRowsByName('Deterministic Sync Corp');
        $this->assertCount(1, $detRows, 'Deterministic updateBy must leave exactly 1 Account row.');
        $this->assertSame('https://det-a.example', $detRows[0]['website']);
        $this->assertSame('det-b-updated', $detRows[0]['description']);
        $this->assertSame(2, (int) $detRows[0]['version_number'], 'Sequential create -> updateBy must reach exact version_number = 2.');

        // 2b: Exact cross-process ACTION_CREATE duplicate detection (A creates original, B flags exact duplicate).
        [$dupResultA, $dupResultB] = $this->runConcurrentWorkers(
            [
                'action' => ConcurrentWorker::ACTION_RUN_IMPORT,
                'username' => 'mp-import-worker-a',
                'password' => self::DEFAULT_TEST_PASSWORD,
                'entityType' => Account::ENTITY_TYPE,
                'attachmentId' => $attachmentDupA->getId(),
                'attributeList' => [Field::NAME],
                'importAction' => ImportParams::ACTION_CREATE,
                'updateBy' => [],
                'headerRow' => true,
                'skipDuplicateChecking' => false,
            ],
            [
                'action' => ConcurrentWorker::ACTION_RUN_IMPORT,
                'username' => 'mp-import-worker-b',
                'password' => self::DEFAULT_TEST_PASSWORD,
                'entityType' => Account::ENTITY_TYPE,
                'attachmentId' => $attachmentDupB->getId(),
                'attributeList' => [Field::NAME],
                'importAction' => ImportParams::ACTION_CREATE,
                'updateBy' => [],
                'headerRow' => true,
                'skipDuplicateChecking' => false,
            ],
            sequentialRelease: true,
        );

        $this->assertSame('ok', $dupResultA['status'] ?? null);
        $this->assertSame('ok', $dupResultB['status'] ?? null);
        $this->assertSame(1, $dupResultA['countCreated'] ?? null);
        $this->assertSame(0, $dupResultA['countDuplicate'] ?? null);
        $this->assertSame(1, $dupResultB['countCreated'] ?? null);
        $this->assertSame(
            1,
            $dupResultB['countDuplicate'] ?? null,
            'Cross-process ACTION_CREATE with skipDuplicateChecking=false MUST flag duplicate Account.'
        );

        $dupImportBId = $dupResultB['importId'] ?? null;
        $this->assertIsString($dupImportBId);
        $dupEntityCountsB = $this->fetchImportEntityCounts($dupImportBId);
        $this->assertSame(1, $dupEntityCountsB['duplicate']);
    }

    /**
     * Resolve ConcurrentWorker.php via Composer PSR-4 autoloader (respecting
     * ESPO_QA_OVERRIDE_INTEGRATION_TESTS_DIR overlay when running TargetRef != HEAD).
     */
    public static function resolveWorkerScriptPath(): string|false
    {
        $workerPath = (new ReflectionClass(ConcurrentWorker::class))->getFileName();

        return is_string($workerPath) ? realpath($workerPath) : false;
    }

    /**
     * Build the child PHP command preserving the parent's loaded php.ini (`-c <ini>`) or
     * scanned conf.d directory (omitting `-n` when `php_ini_scanned_files()` is non-empty,
     * as on standard Linux/Docker `php:8.4-cli` containers where `php_ini_loaded_file()` is false)
     * while explicitly disabling CLI OPcache (`-d opcache.enable_cli=0`) so freshly written
     * metadata/config files are never served stale to child workers.
     *
     * @return list<string>
     */
    public static function buildWorkerCommand(
        string $workerScript,
        string $jobFile,
        string|false|null $iniFile = null,
        string|false|null $scannedFiles = null,
        ?string $sysTempDir = null,
    ): array {
        $resolvedIni = $iniFile === null ? php_ini_loaded_file() : $iniFile;
        $resolvedScanned = $scannedFiles === null ? php_ini_scanned_files() : $scannedFiles;
        $resolvedSysTempDir = $sysTempDir === null ? trim(sys_get_temp_dir()) : trim($sysTempDir);
        $hasLoadedIni = is_string($resolvedIni) && $resolvedIni !== '';
        $hasScannedIni = is_string($resolvedScanned) && trim($resolvedScanned) !== '';

        if ($hasLoadedIni) {
            $iniArgs = ['-c', $resolvedIni];
        } elseif ($hasScannedIni) {
            $iniArgs = [];
        } else {
            $iniArgs = ['-n'];
        }

        $sysTempArgs = $resolvedSysTempDir !== ''
            ? [
                '-d',
                'sys_temp_dir=' . $resolvedSysTempDir,
                '-d',
                'session.save_handler=files',
                '-d',
                'session.save_path=' . $resolvedSysTempDir,
            ]
            : [];

        return [
            PHP_BINARY,
            ...$iniArgs,
            ...$sysTempArgs,
            '-d',
            'memory_limit=512M',
            '-d',
            'opcache.enable_cli=0',
            '-d',
            'opcache.restrict_api=',
            '-d',
            'date.timezone=UTC',
            '-d',
            'session.auto_start=0',
            '-d',
            'display_errors=stderr',
            $workerScript,
            $jobFile,
        ];
    }

    /**
     * Spawns two real OS child `php` processes against the active `build/test` install directory,
     * synchronizes them on a filesystem ready/go barrier so both fire their DB operation together,
     * asserts distinct OS PIDs and distinct live MariaDB CONNECTION_ID() sessions, and cleans up
     * all processes and temporary files unconditionally.
     *
     * @param array<string, mixed> $jobA
     * @param array<string, mixed> $jobB
     * @return array{0: array<string, mixed>, 1: array<string, mixed>}
     */
    private function runConcurrentWorkers(array $jobA, array $jobB, bool $sequentialRelease = false): array
    {
        $installDir = getcwd();
        $this->assertIsString($installDir);
        $this->assertFileExists(
            $installDir . DIRECTORY_SEPARATOR . 'bootstrap.php',
            "Expected live EspoCRM test install directory with bootstrap.php at '$installDir'."
        );

        $workerScript = self::resolveWorkerScriptPath();
        $this->assertIsString($workerScript);
        $this->assertFileExists($workerScript);

        $barrierDir = rtrim($installDir, '\\/')
            . DIRECTORY_SEPARATOR
            . 'data'
            . DIRECTORY_SEPARATOR
            . 'espo-mp-'
            . bin2hex(random_bytes(8));

        $createdDir = mkdir($barrierDir, 0777, true);
        $this->assertTrue($createdDir && is_dir($barrierDir), "Failed to create barrier dir '$barrierDir'.");

        $jobFileA = $barrierDir . DIRECTORY_SEPARATOR . 'job-a.json';
        $jobFileB = $barrierDir . DIRECTORY_SEPARATOR . 'job-b.json';
        $readyFileA = $barrierDir . DIRECTORY_SEPARATOR . 'ready-a';
        $readyFileB = $barrierDir . DIRECTORY_SEPARATOR . 'ready-b';
        $goFileA = $barrierDir . DIRECTORY_SEPARATOR . ($sequentialRelease ? 'go-a' : 'go');
        $goFileB = $barrierDir . DIRECTORY_SEPARATOR . ($sequentialRelease ? 'go-b' : 'go');
        $resultFileA = $barrierDir . DIRECTORY_SEPARATOR . 'result-a.json';
        $resultFileB = $barrierDir . DIRECTORY_SEPARATOR . 'result-b.json';

        $procA = null;
        $procB = null;

        try {
            $payloadA = array_merge($jobA, [
                'installDir' => $installDir,
                'readyFile' => $readyFileA,
                'goFile' => $goFileA,
                'resultFile' => $resultFileA,
                'barrierTimeoutSeconds' => self::BARRIER_TIMEOUT_SECONDS,
            ]);

            $payloadB = array_merge($jobB, [
                'installDir' => $installDir,
                'readyFile' => $readyFileB,
                'goFile' => $goFileB,
                'resultFile' => $resultFileB,
                // In sequentialRelease mode Process B stays paused at the barrier while Process A
                // runs to completion (up to BARRIER_TIMEOUT + PROCESS_TIMEOUT); provision Process B's
                // barrier budget above A's full runtime so A cannot starve B under slow CI load.
                'barrierTimeoutSeconds' => $sequentialRelease
                    ? (int) ceil(self::BARRIER_TIMEOUT_SECONDS + self::PROCESS_TIMEOUT_SECONDS + 5)
                    : self::BARRIER_TIMEOUT_SECONDS,
            ]);

            $this->assertNotFalse(
                file_put_contents($jobFileA, json_encode($payloadA, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION))
            );
            $this->assertNotFalse(
                file_put_contents($jobFileB, json_encode($payloadB, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION))
            );

            $procA = new Process(
                self::buildWorkerCommand($workerScript, $jobFileA),
                $installDir
            );
            $procB = new Process(
                self::buildWorkerCommand($workerScript, $jobFileB),
                $installDir
            );

            $procA->setTimeout(self::BARRIER_TIMEOUT_SECONDS + self::PROCESS_TIMEOUT_SECONDS);
            $procB->setTimeout(
                $sequentialRelease
                    ? (self::BARRIER_TIMEOUT_SECONDS + (self::PROCESS_TIMEOUT_SECONDS * 2.0) + 10.0)
                    : (self::BARRIER_TIMEOUT_SECONDS + self::PROCESS_TIMEOUT_SECONDS)
            );

            $procA->start();
            $procB->start();

            $deadlineNs = hrtime(true) + (self::BARRIER_TIMEOUT_SECONDS * 1_000_000_000);
            $bothReady = false;
            $readyA = false;
            $readyB = false;

            while (hrtime(true) < $deadlineNs) {
                clearstatcache(true, $readyFileA);
                clearstatcache(true, $readyFileB);

                $readyA = is_file($readyFileA);
                $readyB = is_file($readyFileB);

                if ($readyA && $readyB) {
                    $bothReady = true;

                    break;
                }

                if (!$procA->isRunning() || !$procB->isRunning()) {
                    break;
                }

                usleep(self::BARRIER_POLL_INTERVAL_US);
            }

            if (!$bothReady) {
                if ($procA->isRunning()) {
                    $procA->stop(1);
                }

                if ($procB->isRunning()) {
                    $procB->stop(1);
                }

                $this->fail(sprintf(
                    "Concurrent workers failed to reach barrier (readyA=%s, readyB=%s).\n%s\n%s",
                    $readyA ? 'true' : 'false',
                    $readyB ? 'true' : 'false',
                    $this->formatProcessDiagnostics('A', $procA, $resultFileA),
                    $this->formatProcessDiagnostics('B', $procB, $resultFileB),
                ));
            }

            if ($sequentialRelease) {
                // Both processes already observed initial state; release A, wait for commit, then release B.
                $this->assertNotFalse(file_put_contents($goFileA, '1'));

                try {
                    $exitCodeA = $procA->wait();
                    $this->assertNotFalse(file_put_contents($goFileB, '1'));
                    $exitCodeB = $procB->wait();
                } catch (ProcessTimedOutException $e) {
                    if ($procA->isRunning()) {
                        $procA->stop(1);
                    }

                    if ($procB->isRunning()) {
                        $procB->stop(1);
                    }

                    $this->fail(sprintf(
                        "Concurrent worker timed out: %s\n%s\n%s",
                        $e->getMessage(),
                        $this->formatProcessDiagnostics('A', $procA, $resultFileA),
                        $this->formatProcessDiagnostics('B', $procB, $resultFileB),
                    ));
                }
            } else {
                // Release both child processes simultaneously and monitor both timeouts jointly.
                $this->assertNotFalse(file_put_contents($goFileA, '1'));

                try {
                    while ($procA->isRunning() || $procB->isRunning()) {
                        if ($procA->isRunning()) {
                            $procA->checkTimeout();
                        }

                        if ($procB->isRunning()) {
                            $procB->checkTimeout();
                        }

                        usleep(self::BARRIER_POLL_INTERVAL_US);
                    }

                    $exitCodeA = $procA->wait();
                    $exitCodeB = $procB->wait();
                } catch (ProcessTimedOutException $e) {
                    if ($procA->isRunning()) {
                        $procA->stop(1);
                    }

                    if ($procB->isRunning()) {
                        $procB->stop(1);
                    }

                    $this->fail(sprintf(
                        "Concurrent worker timed out: %s\n%s\n%s",
                        $e->getMessage(),
                        $this->formatProcessDiagnostics('A', $procA, $resultFileA),
                        $this->formatProcessDiagnostics('B', $procB, $resultFileB),
                    ));
                }
            }

            $this->assertSame(
                0,
                $exitCodeA,
                "Process A exited abnormally.\n" . $this->formatProcessDiagnostics('A', $procA, $resultFileA)
            );
            $this->assertSame(
                0,
                $exitCodeB,
                "Process B exited abnormally.\n" . $this->formatProcessDiagnostics('B', $procB, $resultFileB)
            );

            $resultA = $this->readWorkerResult($resultFileA, $procA, 'A');
            $resultB = $this->readWorkerResult($resultFileB, $procB, 'B');

            // Prove genuine multi-process OS isolation and distinct live MariaDB sessions.
            $parentPid = getmypid();
            $pidA = $resultA['pid'] ?? null;
            $pidB = $resultB['pid'] ?? null;

            $this->assertIsInt($pidA);
            $this->assertIsInt($pidB);
            $this->assertGreaterThan(0, $pidA);
            $this->assertGreaterThan(0, $pidB);
            $this->assertNotSame($pidA, $pidB, 'Child workers must run in distinct OS processes.');
            $this->assertNotSame($parentPid, $pidA, 'Worker A PID must differ from parent PHPUnit PID.');
            $this->assertNotSame($parentPid, $pidB, 'Worker B PID must differ from parent PHPUnit PID.');

            $parentConnId = (int) $this->getEntityManager()
                ->getSqlExecutor()
                ->execute('SELECT CONNECTION_ID()')
                ->fetchColumn();

            $connA = $resultA['connectionId'] ?? null;
            $connB = $resultB['connectionId'] ?? null;

            $this->assertIsInt($connA);
            $this->assertIsInt($connB);
            $this->assertGreaterThan(0, $connA);
            $this->assertGreaterThan(0, $connB);
            $this->assertNotSame($connA, $connB, 'Child workers must hold distinct MariaDB connections.');
            $this->assertNotSame($parentConnId, $connA, 'Worker A DB session must differ from parent session.');
            $this->assertNotSame($parentConnId, $connB, 'Worker B DB session must differ from parent session.');

            // Validate worker timing telemetry (`startedAtUs` / `finishedAtUs`).
            $startedA = $resultA['startedAtUs'] ?? null;
            $finishedA = $resultA['finishedAtUs'] ?? null;
            $startedB = $resultB['startedAtUs'] ?? null;
            $finishedB = $resultB['finishedAtUs'] ?? null;

            $this->assertIsInt($startedA);
            $this->assertIsInt($finishedA);
            $this->assertIsInt($startedB);
            $this->assertIsInt($finishedB);
            $this->assertGreaterThan(0, $startedA);
            $this->assertGreaterThan(0, $startedB);
            $this->assertGreaterThanOrEqual($startedA, $finishedA);
            $this->assertGreaterThanOrEqual($startedB, $finishedB);

            if ($sequentialRelease) {
                $this->assertGreaterThanOrEqual(
                    $finishedA,
                    $startedB,
                    'In sequentialRelease mode, Worker B post-barrier execution must begin after Worker A finishes.'
                );
            }

            return [$resultA, $resultB];
        } finally {
            if ($procA instanceof Process) {
                try {
                    if ($procA->isRunning()) {
                        $procA->stop(1);
                    }
                } catch (\Throwable) {
                }
            }

            if ($procB instanceof Process) {
                try {
                    if ($procB->isRunning()) {
                        $procB->stop(1);
                    }
                } catch (\Throwable) {
                }
            }

            $this->removeDirectory($barrierDir);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function readWorkerResult(string $resultFile, Process $process, string $label): array
    {
        $raw = is_file($resultFile) ? file_get_contents($resultFile) : false;

        if ($raw === false || trim($raw) === '') {
            $raw = trim($process->getOutput());
        }

        $this->assertNotSame(
            '',
            trim($raw),
            "Worker $label produced no JSON result.\n" . $this->formatProcessDiagnostics($label, $process, $resultFile)
        );

        $decoded = json_decode($raw, true);
        $this->assertIsArray(
            $decoded,
            "Worker $label result is not valid JSON: '$raw'."
        );

        /** @var array<string, mixed> $decoded */
        return $decoded;
    }

    private function formatProcessDiagnostics(string $label, Process $process, string $resultFile): string
    {
        $resultRaw = is_file($resultFile) ? (string) file_get_contents($resultFile) : '<missing>';

        return sprintf(
            "[Worker %s] exit=%s\nstdout: %s\nstderr: %s\nresultFile: %s",
            $label,
            var_export($process->getExitCode(), true),
            trim($process->getOutput()),
            trim($process->getErrorOutput()),
            trim($resultRaw),
        );
    }

    private function removeDirectory(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }

        $entries = @scandir($dir);

        if (is_array($entries)) {
            foreach ($entries as $entry) {
                if ($entry === '.' || $entry === '..') {
                    continue;
                }

                $path = $dir . DIRECTORY_SEPARATOR . $entry;

                if (is_dir($path)) {
                    $this->removeDirectory($path);
                } elseif (is_file($path)) {
                    $this->unlinkQuietlyWithRetry($path);
                }
            }
        }

        for ($attempt = 0; $attempt < 5; $attempt++) {
            if (@rmdir($dir)) {
                return;
            }

            clearstatcache(true, $dir);

            if (!file_exists($dir)) {
                return;
            }

            usleep(20_000);
        }
    }

    private function unlinkQuietlyWithRetry(string $path): void
    {
        for ($attempt = 0; $attempt < 5; $attempt++) {
            if (@unlink($path)) {
                return;
            }

            clearstatcache(true, $path);

            if (!file_exists($path)) {
                return;
            }

            usleep(20_000);
        }
    }

    /**
     * @return array{
     *     currencyList: mixed,
     *     defaultCurrency: mixed,
     *     baseCurrency: mixed,
     *     currencyRates: mixed,
     *     currencyRecordRows: list<array<string, mixed>>,
     *     currencyRecordRateRows: list<array<string, mixed>>,
     * }
     */
    private function captureCurrencyConfig(): array
    {
        $config = $this->getConfig();
        $pdo = $this->getEntityManager()->getPdo();

        $recStmt = $pdo->query('SELECT * FROM `currency_record`');
        /** @var list<array<string, mixed>> $currencyRecordRows */
        $currencyRecordRows = $recStmt !== false ? $recStmt->fetchAll(PDO::FETCH_ASSOC) : [];

        $rateStmt = $pdo->query('SELECT * FROM `currency_record_rate`');
        /** @var list<array<string, mixed>> $currencyRecordRateRows */
        $currencyRecordRateRows = $rateStmt !== false ? $rateStmt->fetchAll(PDO::FETCH_ASSOC) : [];

        return [
            'currencyList' => $config->get('currencyList'),
            'defaultCurrency' => $config->get('defaultCurrency'),
            'baseCurrency' => $config->get('baseCurrency'),
            'currencyRates' => $config->get('currencyRates'),
            'currencyRecordRows' => $currencyRecordRows,
            'currencyRecordRateRows' => $currencyRecordRateRows,
        ];
    }

    /**
     * @param list<array<string, mixed>> $rows
     */
    private function restoreCurrencyTableRows(PDO $pdo, string $table, array $rows): void
    {
        foreach ($rows as $row) {
            if ($row === []) {
                continue;
            }
            $cols = [];
            $placeholders = [];
            $values = [];
            foreach ($row as $col => $val) {
                $cols[] = '`' . str_replace('`', '``', (string) $col) . '`';
                $placeholders[] = '?';
                $values[] = $val;
            }
            $sql = sprintf(
                'INSERT INTO `%s` (%s) VALUES (%s)',
                $table,
                implode(', ', $cols),
                implode(', ', $placeholders),
            );
            $stmt = $pdo->prepare($sql);
            $stmt->execute($values);
        }
    }

    /**
     * @param array{
     *     currencyList: mixed,
     *     defaultCurrency: mixed,
     *     baseCurrency: mixed,
     *     currencyRates: mixed,
     *     currencyRecordRows: list<array<string, mixed>>,
     *     currencyRecordRateRows: list<array<string, mixed>>,
     * } $saved
     */
    private function restoreCurrencyConfig(array $saved): void
    {
        $dbErr = null;
        try {
            $pdo = $this->getEntityManager()->getPdo();
            // Restore currency_record_rate (child) and currency_record (parent) atomically BEFORE
            // SyncManager::sync() and DatabasePopulator::process() so test-inserted EUR rows/rates cannot leak.
            $startedTx = false;
            if (!$pdo->inTransaction()) {
                $startedTx = $pdo->beginTransaction();
            }
            try {
                $pdo->exec('DELETE FROM `currency_record_rate`');
                $pdo->exec('DELETE FROM `currency_record`');
                $this->restoreCurrencyTableRows($pdo, 'currency_record', $saved['currencyRecordRows']);
                $this->restoreCurrencyTableRows($pdo, 'currency_record_rate', $saved['currencyRecordRateRows']);
                if ($startedTx) {
                    $pdo->commit();
                }
            } catch (\Throwable $e) {
                if ($startedTx && $pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                throw $e;
            }
        } catch (\Throwable $e) {
            $dbErr = $e;
        } finally {
            $factory = $this->getInjectableFactory();

            $configWriter = $factory->create(ConfigWriter::class);
            $configWriter->set('currencyList', $saved['currencyList']);
            $configWriter->set('defaultCurrency', $saved['defaultCurrency']);
            $configWriter->set('baseCurrency', $saved['baseCurrency']);
            $configWriter->set('currencyRates', $saved['currencyRates']);
            $configWriter->save();

            $this->getConfig()->update();
            // Clear disk cache BEFORE SyncManager::sync() so stale data/cache/application/currencyRates.php
            // never overwrites restored currencyRates in data/config.php.
            $this->getDataManager()->clearCache();
            if ($dbErr === null) {
                $factory->create(SyncManager::class)->sync();

                // Re-assert exact saved currencyRates in case SyncManager::refreshCache() synthesized base rate entries.
                $ratesWriter = $factory->create(ConfigWriter::class);
                $ratesWriter->set('currencyRates', $saved['currencyRates']);
                $ratesWriter->save();

                $this->getConfig()->update();
                $this->getDataManager()->clearCache();
            }
            $this->getDataManager()->rebuildMetadata();
            if ($dbErr === null) {
                $factory->create(DatabasePopulator::class)->process();
            }
        }

        if ($dbErr !== null) {
            throw $dbErr;
        }
    }

    private function configureUsdAndEurCurrencies(): void
    {
        $factory = $this->getInjectableFactory();

        $configWriter = $factory->create(ConfigWriter::class);
        $configWriter->set('currencyList', ['USD', 'EUR']);
        $configWriter->set('defaultCurrency', 'USD');
        $configWriter->set('baseCurrency', 'USD');
        $configWriter->set('currencyRates', ['EUR' => 1.2]);
        $configWriter->save();

        $factory->create(SyncManager::class)->sync();

        $rateService = $factory->create(RateService::class);
        $rateService->set(Rates::fromAssoc(['EUR' => 1.2], 'USD'));

        // Rebuild ORM metadata so currencyConverted SQL expressions include EUR.
        $this->getDataManager()->rebuildMetadata();

        $rates = $factory->create(CurrencyConfigDataProvider::class)->getCurrencyRates();
        $this->assertEqualsWithDelta(1.2, $rates->getRate('EUR'), 0.0001);
    }

    /**
     * Pre-warms shared file caches in the parent process before spawning concurrent child
     * processes so Windows NTFS does not hit concurrent `mkdir()` / `rename()` races inside
     * `data/cache/application/` during child boot or post-barrier execution.
     */
    private function warmSharedApplicationCaches(User ...$users): void
    {
        $container = $this->getContainer();

        $this->getMetadata()->getAll();
        $this->getMetadata()->get();
        $this->getEntityManager()->getMetadata()->getEntityTypeList();

        $container->getByClass(HookDataProvider::class)->get();
        $container->getByClass(Language::class)->get('Global.labels.Save');

        $aclManager = $container->getByClass(AclManager::class);
        $aclManager->getScopeRestrictedAttributeList(Account::ENTITY_TYPE, GlobalRestriction::TYPE_FORBIDDEN);
        $aclManager->getScopeRestrictedAttributeList(Opportunity::ENTITY_TYPE, GlobalRestriction::TYPE_FORBIDDEN);

        $userRepo = $this->getEntityManager()->getRDBRepositoryByClass(User::class);

        foreach ($users as $user) {
            $fetchedUser = $userRepo->getById($user->getId());

            if ($fetchedUser !== null) {
                $aclManager->getMapData($fetchedUser);
            }
        }

        $this->getInjectableFactory()->create(CurrencyConfigDataProvider::class)->getCurrencyRates();
    }

    private function createOpportunityWriterUser(string $userName): User
    {
        return $this->createUser(
            [
                User::FIELD_USER_NAME => $userName,
                'lastName' => $userName,
            ],
            [
                Role::FIELD_DATA => [
                    Opportunity::ENTITY_TYPE => [
                        Table::ACTION_CREATE => Table::LEVEL_YES,
                        Table::ACTION_READ => Table::LEVEL_ALL,
                        Table::ACTION_EDIT => Table::LEVEL_ALL,
                        Table::ACTION_DELETE => Table::LEVEL_ALL,
                    ],
                ],
            ]
        );
    }

    private function createAccountImporterUser(string $userName): User
    {
        return $this->createUser(
            [
                User::FIELD_USER_NAME => $userName,
                'lastName' => $userName,
            ],
            [
                Role::FIELD_DATA => [
                    'Import' => true,
                    Account::ENTITY_TYPE => [
                        Table::ACTION_CREATE => Table::LEVEL_YES,
                        Table::ACTION_READ => Table::LEVEL_ALL,
                        Table::ACTION_EDIT => Table::LEVEL_ALL,
                    ],
                ],
            ]
        );
    }

    private function createImportAttachment(string $fileName, string $contents): Attachment
    {
        $em = $this->getEntityManager();

        $attachment = $em->getRDBRepositoryByClass(Attachment::class)->getNew();
        $attachment
            ->setName($fileName)
            ->setType('text/csv')
            ->setRole(Import::FILE_ROLE)
            ->setContents($contents);

        $em->saveEntity($attachment);

        return $attachment;
    }

    /**
     * @return Service<Opportunity>
     */
    private function getOpportunityService(): Service
    {
        return $this->getContainer()
            ->getByClass(ServiceContainer::class)
            ->getByClass(Opportunity::class);
    }

    /**
     * @return array<string, mixed>
     */
    private function fetchOpportunityRow(string $opportunityId, bool $includeVersionNumber = false): array
    {
        // Note: amountConverted is notStorable (computed SQL expression in ORM), not a physical column.
        $columns = 'id, name, amount, amount_currency, description, modified_by_id, deleted';

        if ($includeVersionNumber) {
            $columns .= ', version_number';
        }

        $stmt = $this->getEntityManager()
            ->getPDO()
            ->prepare("SELECT $columns FROM opportunity WHERE id = ? AND deleted = 0");

        $stmt->execute([$opportunityId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        $this->assertIsArray($row, "Expected Opportunity row '$opportunityId' to exist in MariaDB.");

        /** @var array<string, mixed> $row */
        return $row;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function fetchAccountRowsByName(string $name): array
    {
        $stmt = $this->getEntityManager()
            ->getPDO()
            ->prepare(
                'SELECT id, name, website, description, version_number, modified_by_id ' .
                'FROM account WHERE name = ? AND deleted = 0 ORDER BY id ASC'
            );

        $stmt->execute([$name]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $this->assertIsArray($rows);

        /** @var array<int, array<string, mixed>> $rows */
        return $rows;
    }

    /**
     * @return array<string, mixed>
     */
    private function fetchImportRow(string $importId): array
    {
        $stmt = $this->getEntityManager()
            ->getPDO()
            ->prepare('SELECT id, entity_type, status, deleted FROM import WHERE id = ? AND deleted = 0');

        $stmt->execute([$importId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        $this->assertIsArray($row, "Expected Import row '$importId' to exist in MariaDB.");

        /** @var array<string, mixed> $row */
        return $row;
    }

    /**
     * @return array{total: int, imported: int, updated: int, duplicate: int}
     */
    private function fetchImportEntityCounts(string $importId): array
    {
        $stmt = $this->getEntityManager()
            ->getPDO()
            ->prepare(
                'SELECT COUNT(*) AS total, ' .
                'COALESCE(SUM(CASE WHEN is_imported = 1 THEN 1 ELSE 0 END), 0) AS imported, ' .
                'COALESCE(SUM(CASE WHEN is_updated = 1 THEN 1 ELSE 0 END), 0) AS updated, ' .
                'COALESCE(SUM(CASE WHEN is_duplicate = 1 THEN 1 ELSE 0 END), 0) AS duplicate ' .
                'FROM import_entity WHERE import_id = ? AND deleted = 0'
            );

        $stmt->execute([$importId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        $this->assertIsArray($row, "Expected import_entity aggregate row for '$importId'.");

        return [
            'total' => (int) ($row['total'] ?? 0),
            'imported' => (int) ($row['imported'] ?? 0),
            'updated' => (int) ($row['updated'] ?? 0),
            'duplicate' => (int) ($row['duplicate'] ?? 0),
        ];
    }

    private function countImportErrors(string $importId): int
    {
        $stmt = $this->getEntityManager()
            ->getPDO()
            ->prepare('SELECT COUNT(*) FROM import_error WHERE import_id = ? AND deleted = 0');

        $stmt->execute([$importId]);
        $count = $stmt->fetchColumn();

        return is_int($count) || is_numeric($count) ? (int) $count : 0;
    }
}
