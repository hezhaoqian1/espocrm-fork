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

use Espo\Core\Acl\Table;
use Espo\Core\Exceptions\Conflict;
use Espo\Core\Exceptions\ConflictSilent;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Exceptions\NotFound;
use Espo\Core\Name\Field;
use Espo\Core\Record\CreateParams;
use Espo\Core\Record\DeleteParams;
use Espo\Core\Record\ReadParams;
use Espo\Core\Record\Service;
use Espo\Core\Record\ServiceContainer;
use Espo\Core\Record\UpdateParams;
use Espo\Core\Utils\Database\Helper as DatabaseHelper;
use Espo\Entities\Role;
use Espo\Entities\User;
use Espo\Modules\Crm\Entities\Account;
use Espo\ORM\Name\Attribute;
use integration\Core\NoTransaction;
use PDO;
use PDOException;
use tests\integration\Core\BaseTestCase;
use Throwable;

class ConcurrentWriteRegressionTest extends BaseTestCase
{
    /**
     * Optimistic Concurrency Control (`versionNumber`) MUST reject stale overwrites on the same field,
     * preserve User A's committed value in MariaDB, strip spoofed `versionNumber` from update payloads,
     * and allow User B to succeed once refreshed to the current version.
     *
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testOptimisticConcurrencyControlBlocksStaleSameFieldOverwrite(): void
    {
        $this->assertTrue(
            (bool) $this->getMetadata()->get(['entityDefs', Account::ENTITY_TYPE, 'optimisticConcurrencyControl']),
            'Account must have optimisticConcurrencyControl enabled in entityDefs.'
        );

        $userA = $this->createAccountWriterUser('occ-same-writer-a');
        $userB = $this->createAccountWriterUser('occ-same-writer-b');

        // User A creates the Account at version 1.
        $this->authenticate('occ-same-writer-a');

        $created = $this->getAccountService()
            ->create(
                (object) [
                    Field::NAME => 'OCC Same-Field Account',
                    Field::DESCRIPTION => 'Initial description',
                    'website' => 'https://initial.example',
                ],
                CreateParams::create()
            )
            ->getEntity();

        $accountId = $created->getId();
        $this->assertNotSame('', $accountId);

        $v1 = (int) $created->get(Field::VERSION_NUMBER);
        $this->assertSame(1, $v1);

        // User B reads the same record and observes version 1.
        $this->authenticate('occ-same-writer-b');

        $readByB = $this->getAccountService()
            ->read($accountId, ReadParams::create())
            ->getEntity();

        $this->assertSame($v1, (int) $readByB->get(Field::VERSION_NUMBER));

        // User A updates `description` with v1 -> succeeds and increments version to v2.
        $this->authenticate('occ-same-writer-a');

        $updatedByA = $this->getAccountService()
            ->update(
                $accountId,
                (object) [
                    Field::DESCRIPTION => 'User A authoritative edit',
                ],
                UpdateParams::create()->withVersionNumber($v1)
            )
            ->getEntity();

        $v2 = (int) $updatedByA->get(Field::VERSION_NUMBER);
        $this->assertSame(2, $v2);
        $this->assertSame('User A authoritative edit', $updatedByA->getDescription());

        $rowAfterA = $this->fetchAccountRow($accountId);
        $this->assertSame('User A authoritative edit', $rowAfterA['description']);
        $this->assertSame(2, (int) $rowAfterA['version_number']);
        $this->assertSame($userA->getId(), $rowAfterA['modified_by_id']);

        // User B attempts to overwrite the same field with stale v1 (and spoofed body versionNumber).
        $this->authenticate('occ-same-writer-b');

        $caught = null;

        try {
            $this->getAccountService()->update(
                $accountId,
                (object) [
                    Field::DESCRIPTION => 'User B stale overwrite',
                    Field::VERSION_NUMBER => 999,
                ],
                UpdateParams::create()->withVersionNumber($v1)
            );
        } catch (Conflict $e) {
            $caught = $e;
        }

        $this->assertInstanceOf(ConflictSilent::class, $caught);
        $this->assertSame(409, $caught->getCode());
        $this->assertSame('modified', $caught->getMessage());

        $body = $this->decodeConflictBody($caught);
        $this->assertSame($v2, $body->versionNumber ?? null);
        $this->assertIsObject($body->values ?? null);
        $this->assertSame('User A authoritative edit', $body->values->description ?? null);
        $this->assertObjectNotHasProperty('website', $body->values);

        // Persisted MariaDB row MUST remain User A's value (zero silent overwrite).
        $rowAfterConflict = $this->fetchAccountRow($accountId);
        $this->assertSame('User A authoritative edit', $rowAfterConflict['description']);
        $this->assertSame('https://initial.example', $rowAfterConflict['website']);
        $this->assertSame($v2, (int) $rowAfterConflict['version_number']);
        $this->assertSame($userA->getId(), $rowAfterConflict['modified_by_id']);

        // User B refreshes to v2 and retries (also sending spoofed body versionNumber=999)
        // -> succeeds, strips spoofed payload versionNumber, and increments version to v3.
        $refreshedForB = $this->getAccountService()
            ->read($accountId, ReadParams::create())
            ->getEntity();

        $this->assertSame($v2, (int) $refreshedForB->get(Field::VERSION_NUMBER));

        $updatedByB = $this->getAccountService()
            ->update(
                $accountId,
                (object) [
                    Field::DESCRIPTION => 'User B merged after refresh',
                    Field::VERSION_NUMBER => 999,
                ],
                UpdateParams::create()->withVersionNumber((int) $refreshedForB->get(Field::VERSION_NUMBER))
            )
            ->getEntity();

        $this->assertSame(3, (int) $updatedByB->get(Field::VERSION_NUMBER));
        $this->assertSame('User B merged after refresh', $updatedByB->getDescription());

        $rowAfterB = $this->fetchAccountRow($accountId);
        $this->assertSame('User B merged after refresh', $rowAfterB['description']);
        $this->assertSame('https://initial.example', $rowAfterB['website']);
        $this->assertSame(3, (int) $rowAfterB['version_number']);
        $this->assertSame($userB->getId(), $rowAfterB['modified_by_id']);

        // Security boundary: an unauthorized user (edit = own) submitting a stale versionNumber
        // MUST get Forbidden (403) BEFORE OptimisticProcessor runs, never 409 ConflictSilent
        // leaking current field values in the conflict response body.
        $this->createUser(
            [
                User::FIELD_USER_NAME => 'occ-unauthorized-editor',
                'lastName' => 'UnauthorizedEditor',
            ],
            [
                Role::FIELD_DATA => [
                    Account::ENTITY_TYPE => [
                        Table::ACTION_CREATE => Table::LEVEL_YES,
                        Table::ACTION_READ => Table::LEVEL_ALL,
                        Table::ACTION_EDIT => Table::LEVEL_OWN,
                        Table::ACTION_DELETE => Table::LEVEL_NO,
                    ],
                ],
            ]
        );

        $this->authenticate('occ-unauthorized-editor');

        $unauthCaught = null;

        try {
            $this->getAccountService()->update(
                $accountId,
                (object) [
                    Field::DESCRIPTION => 'Unauthorized stale probe',
                ],
                UpdateParams::create()->withVersionNumber($v1)
            );
        } catch (Throwable $e) {
            $unauthCaught = $e;
        }

        $this->assertInstanceOf(
            Forbidden::class,
            $unauthCaught,
            'Unauthorized user submitting stale versionNumber must receive Forbidden (403), not 409 value leak.'
        );
        $this->assertSame(403, $unauthCaught->getCode());
        $this->assertStringNotContainsString(
            'User B merged after refresh',
            (string) ($unauthCaught->getBody() ?? ''),
            'Forbidden (403) response body must not leak current description written by authorized User B.'
        );
        $this->assertSame('User B merged after refresh', $this->fetchAccountRow($accountId)['description']);

        // Boundary: stale-version update targeting a deleted record MUST throw NotFound (404).
        $this->authenticate('occ-same-writer-a');
        $this->getAccountService()->delete($accountId, DeleteParams::create());

        $deletedCaught = null;

        try {
            $this->getAccountService()->update(
                $accountId,
                (object) [
                    Field::DESCRIPTION => 'Write after delete',
                ],
                UpdateParams::create()->withVersionNumber(3)
            );
        } catch (Throwable $e) {
            $deletedCaught = $e;
        }

        $this->assertInstanceOf(
            NotFound::class,
            $deletedCaught,
            'Stale-version update targeting a soft-deleted record must throw NotFound (404).'
        );
        $this->assertSame(404, $deletedCaught->getCode());
    }

    /**
     * Optimistic Concurrency Control MUST also reject stale updates touching a DIFFERENT field,
     * and once refreshed to the current version, a partial payload MUST preserve both writers' columns.
     *
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testOptimisticConcurrencyControlBlocksStaleDifferentFieldAndPreservesColumnsAfterRefresh(): void
    {
        $userA = $this->createAccountWriterUser('occ-diff-writer-a');
        $userB = $this->createAccountWriterUser('occ-diff-writer-b');

        $this->authenticate('occ-diff-writer-a');

        $created = $this->getAccountService()
            ->create(
                (object) [
                    Field::NAME => 'OCC Different-Field Account',
                    'website' => 'https://v1.example',
                    Field::DESCRIPTION => 'Initial account notes',
                    'sicCode' => 'SIC-100',
                ],
                CreateParams::create()
            )
            ->getEntity();

        $accountId = $created->getId();
        $v1 = (int) $created->get(Field::VERSION_NUMBER);
        $this->assertSame(1, $v1);

        // User A updates ONLY `website` (v1 -> v2).
        $afterA = $this->getAccountService()
            ->update(
                $accountId,
                (object) [
                    'website' => 'https://user-a.example',
                ],
                UpdateParams::create()->withVersionNumber($v1)
            )
            ->getEntity();

        $v2 = (int) $afterA->get(Field::VERSION_NUMBER);
        $this->assertSame(2, $v2);

        // User B submits stale v1 changing ONLY `description` -> MUST be rejected with Conflict.
        $this->authenticate('occ-diff-writer-b');

        $caught = null;

        try {
            $this->getAccountService()->update(
                $accountId,
                (object) [
                    Field::DESCRIPTION => 'User B stale notes',
                ],
                UpdateParams::create()->withVersionNumber($v1)
            );
        } catch (Conflict $e) {
            $caught = $e;
        }

        $this->assertInstanceOf(ConflictSilent::class, $caught);
        $this->assertSame(409, $caught->getCode());
        $this->assertSame('modified', $caught->getMessage());

        $body = $this->decodeConflictBody($caught);
        $this->assertSame($v2, $body->versionNumber ?? null);
        $this->assertIsObject($body->values ?? null);
        $this->assertSame('Initial account notes', $body->values->description ?? null);
        $this->assertObjectNotHasProperty('website', $body->values);

        // User A's `website` and untouched columns remain intact in DB.
        $rowAfterConflict = $this->fetchAccountRow($accountId);
        $this->assertSame('https://user-a.example', $rowAfterConflict['website']);
        $this->assertSame('Initial account notes', $rowAfterConflict['description']);
        $this->assertSame('SIC-100', $rowAfterConflict['sic_code']);
        $this->assertSame($v2, (int) $rowAfterConflict['version_number']);
        $this->assertSame($userA->getId(), $rowAfterConflict['modified_by_id']);

        // User B retries with current v2 changing ONLY `description` -> BOTH fields preserved.
        $afterB = $this->getAccountService()
            ->update(
                $accountId,
                (object) [
                    Field::DESCRIPTION => 'User B refreshed notes',
                ],
                UpdateParams::create()->withVersionNumber($v2)
            )
            ->getEntity();

        $this->assertSame(3, (int) $afterB->get(Field::VERSION_NUMBER));

        $rowFinal = $this->fetchAccountRow($accountId);
        $this->assertSame('https://user-a.example', $rowFinal['website']);
        $this->assertSame('User B refreshed notes', $rowFinal['description']);
        $this->assertSame('SIC-100', $rowFinal['sic_code']);
        $this->assertSame(3, (int) $rowFinal['version_number']);
        $this->assertSame($userB->getId(), $rowFinal['modified_by_id']);

        $reloaded = $this->getEntityManager()
            ->getRDBRepositoryByClass(Account::class)
            ->getById($accountId);

        $this->assertNotNull($reloaded);
        $this->assertSame('https://user-a.example', $reloaded->get('website'));
        $this->assertSame('User B refreshed notes', $reloaded->getDescription());
        $this->assertSame('SIC-100', $reloaded->get('sicCode'));
    }

    /**
     * Updates submitted WITHOUT `versionNumber` MUST preserve untouched columns on disjoint partial payloads
     * while incrementing `versionNumber` monotonically, and MUST apply consistent atomic last-write-wins
     * semantics (including `modifiedById`) on overlapping same-field writes.
     *
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testUpdatesWithoutVersionNumberPreservePartialFieldsAndEnforceLastWriteWins(): void
    {
        $userA = $this->createAccountWriterUser('lww-writer-a');
        $userB = $this->createAccountWriterUser('lww-writer-b');

        $this->authenticate('lww-writer-a');

        $created = $this->getAccountService()
            ->create(
                (object) [
                    Field::NAME => 'No-Version Partial & LWW Account',
                    'website' => 'https://origin.example',
                    Field::DESCRIPTION => 'Origin description',
                    'sicCode' => 'KEEP-SIC',
                ],
                CreateParams::create()
            )
            ->getEntity();

        $accountId = $created->getId();
        $this->assertSame(1, (int) $created->get(Field::VERSION_NUMBER));

        // Disjoint partial updates without versionNumber: User A touches `website`, User B touches `description`.
        $afterA = $this->getAccountService()
            ->update(
                $accountId,
                (object) [
                    'website' => 'https://writer-a.example',
                ],
                UpdateParams::create()
            )
            ->getEntity();

        $this->assertSame(2, (int) $afterA->get(Field::VERSION_NUMBER));

        $this->authenticate('lww-writer-b');

        $afterB = $this->getAccountService()
            ->update(
                $accountId,
                (object) [
                    Field::DESCRIPTION => 'Writer B partial description',
                ],
                UpdateParams::create()
            )
            ->getEntity();

        $this->assertSame(3, (int) $afterB->get(Field::VERSION_NUMBER));

        $rowAfterDisjoint = $this->fetchAccountRow($accountId);
        $this->assertSame('https://writer-a.example', $rowAfterDisjoint['website']);
        $this->assertSame('Writer B partial description', $rowAfterDisjoint['description']);
        $this->assertSame('KEEP-SIC', $rowAfterDisjoint['sic_code']);
        $this->assertSame(3, (int) $rowAfterDisjoint['version_number']);
        $this->assertSame($userB->getId(), $rowAfterDisjoint['modified_by_id']);

        // Overlapping same-field updates without versionNumber: final writer wins atomically.
        $this->authenticate('lww-writer-a');

        $afterSameA = $this->getAccountService()
            ->update(
                $accountId,
                (object) [
                    Field::DESCRIPTION => 'Writer A same-field value',
                ],
                UpdateParams::create()
            )
            ->getEntity();

        $this->assertSame(4, (int) $afterSameA->get(Field::VERSION_NUMBER));

        $rowAfterSameA = $this->fetchAccountRow($accountId);
        $this->assertSame('Writer A same-field value', $rowAfterSameA['description']);
        $this->assertSame($userA->getId(), $rowAfterSameA['modified_by_id']);
        $this->assertSame(4, (int) $rowAfterSameA['version_number']);

        $this->authenticate('lww-writer-b');

        $afterSameB = $this->getAccountService()
            ->update(
                $accountId,
                (object) [
                    Field::DESCRIPTION => 'Writer B final winner',
                ],
                UpdateParams::create()
            )
            ->getEntity();

        $this->assertSame(5, (int) $afterSameB->get(Field::VERSION_NUMBER));

        $rowFinal = $this->fetchAccountRow($accountId);
        $this->assertSame('Writer B final winner', $rowFinal['description']);
        $this->assertSame('https://writer-a.example', $rowFinal['website']);
        $this->assertSame('KEEP-SIC', $rowFinal['sic_code']);
        $this->assertSame(5, (int) $rowFinal['version_number']);
        $this->assertSame($userB->getId(), $rowFinal['modified_by_id']);
    }

    /**
     * Real dual-connection MariaDB InnoDB `SELECT ... FOR UPDATE` row-locking semantics via
     * EspoCRM's ORM `RDBRepository::forUpdate()`: Connection 1 holds an exclusive row lock inside a
     * transaction while independent PDO Connection 2 (`innodb_lock_wait_timeout = 1`) MUST block
     * and fail with SQLSTATE HY000 / error 1205 rather than silently racing, and MUST succeed once
     * Connection 1 commits (reloaded cleanly via EntityManager).
     *
     * Scope note: Connection 2 intentionally issues a direct MariaDB UPDATE to isolate InnoDB row-lock
     * serialization of ORM `forUpdate()`; full two-OS-process `Record\Service::update()` concurrency
     * is exercised separately in `MultiProcessConcurrentWriteRegressionTest`.
     *
     * @noinspection PhpUnhandledExceptionInspection
     */
    /** @phpstan-ignore attribute.notFound */
    #[NoTransaction]
    public function testDualConnectionForUpdateRowLockSerializesConcurrentWriters(): void
    {
        $em = $this->getEntityManager();

        // Commit an Account row on Connection 1 so it is visible to Connection 2.
        $account = $em->createEntity(Account::ENTITY_TYPE, [
            Field::NAME => 'Dual-Connection Lock Account',
            Field::DESCRIPTION => 'initial-committed',
        ]);

        $accountId = $account->getId();

        /** @var DatabaseHelper $databaseHelper */
        $databaseHelper = $this->getInjectableFactory()->create(DatabaseHelper::class);
        $pdo2 = $databaseHelper->createPDO();
        $tm = $em->getTransactionManager();

        $conn2Stmt = null;
        $verifyStmt = null;
        $raceStmt = null;
        $readAfterCommit = null;
        $retryStmt = null;
        $rollbackRaceStmt = null;
        $readAfterRollback = null;
        $postRollbackUpdateStmt = null;

        try {
            $conn1Id = (int) $em->getSqlExecutor()->execute('SELECT CONNECTION_ID()')->fetchColumn();
            $conn2Stmt = $pdo2->query('SELECT CONNECTION_ID()');
            $this->assertNotFalse($conn2Stmt);
            $conn2Id = (int) $conn2Stmt->fetchColumn();

            $this->assertNotSame(
                $conn1Id,
                $conn2Id,
                'Second PDO connection must be an independent MariaDB session.'
            );

            $pdo2->exec('SET SESSION innodb_lock_wait_timeout = 1');

            $verifyStmt = $pdo2->prepare('SELECT description FROM account WHERE id = ?');
            $verifyStmt->execute([$accountId]);
            $this->assertSame('initial-committed', $verifyStmt->fetchColumn());

            $tm->start();

            // Connection 1 acquires an InnoDB exclusive row lock via ORM `forUpdate()`.
            $lockedAccount = $em->getRDBRepositoryByClass(Account::class)
                ->forUpdate()
                ->where([Attribute::ID => $accountId])
                ->findOne();

            $this->assertNotNull($lockedAccount);
            $this->assertSame($accountId, $lockedAccount->getId());

            // Connection 2 attempts to update the same locked row -> MUST fail with lock wait timeout (1205).
            $lockException = null;

            try {
                $raceStmt = $pdo2->prepare('UPDATE account SET description = ? WHERE id = ?');
                $raceStmt->execute(['conn2-race', $accountId]);
            } catch (PDOException $e) {
                $lockException = $e;
            }

            $this->assertInstanceOf(
                PDOException::class,
                $lockException,
                'Connection 2 UPDATE must block and time out while Connection 1 holds FOR UPDATE lock.'
            );

            $errorInfo = $lockException->errorInfo;
            $this->assertIsArray($errorInfo);
            $this->assertSame('HY000', $errorInfo[0] ?? null);
            $this->assertSame(1205, (int) ($errorInfo[1] ?? 0));
            $this->assertStringContainsStringIgnoringCase('lock wait timeout', $lockException->getMessage());

            // Connection 2's timed-out write MUST NOT have mutated the locked row.
            $rowWhileLocked = $this->fetchAccountRow($accountId);
            $this->assertSame('initial-committed', $rowWhileLocked['description']);

            // Connection 1 writes its winning value and commits, releasing the row lock.
            $lockedAccount->setDescription('conn1-winner');
            $em->saveEntity($lockedAccount);
            $tm->commit();

            // Connection 2 immediately observes Connection 1's committed value.
            $readAfterCommit = $pdo2->prepare('SELECT description FROM account WHERE id = ?');
            $readAfterCommit->execute([$accountId]);
            $this->assertSame('conn1-winner', $readAfterCommit->fetchColumn());

            // Connection 2 now retries cleanly after lock release (zero deadlocks).
            $retryStmt = $pdo2->prepare('UPDATE account SET description = ? WHERE id = ?');
            $retryStmt->execute(['conn2-after-release', $accountId]);
            $this->assertSame(1, $retryStmt->rowCount());

            $reloadedOnConn1 = $em->getRDBRepositoryByClass(Account::class)->getById($accountId);
            $this->assertNotNull($reloadedOnConn1);
            $this->assertSame('conn2-after-release', $reloadedOnConn1->getDescription());

            // Phase 2 (Rollback path): Connection 1 acquires FOR UPDATE lock, writes an uncommitted
            // value, blocks Connection 2 with 1205 timeout, then rolls back. Both connections MUST
            // observe the pre-transaction committed value and Connection 2 MUST acquire the lock cleanly.
            $tm->start();

            $lockedForRollback = $em->getRDBRepositoryByClass(Account::class)
                ->forUpdate()
                ->where([Attribute::ID => $accountId])
                ->findOne();

            $this->assertNotNull($lockedForRollback);
            $lockedForRollback->setDescription('conn1-rolled-back-uncommitted');
            $em->saveEntity($lockedForRollback);

            $rollbackLockException = null;

            try {
                $rollbackRaceStmt = $pdo2->prepare('UPDATE account SET description = ? WHERE id = ?');
                $rollbackRaceStmt->execute(['conn2-blocked-during-rollback-tx', $accountId]);
            } catch (PDOException $e) {
                $rollbackLockException = $e;
            }

            $this->assertInstanceOf(
                PDOException::class,
                $rollbackLockException,
                'Connection 2 UPDATE must time out while Connection 1 holds FOR UPDATE lock before rollback.'
            );
            $this->assertSame(1205, (int) ($rollbackLockException->errorInfo[1] ?? 0));

            $tm->rollback();

            $readAfterRollback = $pdo2->prepare('SELECT description FROM account WHERE id = ?');
            $readAfterRollback->execute([$accountId]);
            $this->assertSame(
                'conn2-after-release',
                $readAfterRollback->fetchColumn(),
                'Connection 2 must observe the original pre-transaction value after Connection 1 rolls back.'
            );

            $reloadedAfterRollback = $em->getRDBRepositoryByClass(Account::class)->getById($accountId);
            $this->assertNotNull($reloadedAfterRollback);
            $this->assertSame('conn2-after-release', $reloadedAfterRollback->getDescription());

            $postRollbackUpdateStmt = $pdo2->prepare('UPDATE account SET description = ? WHERE id = ?');
            $postRollbackUpdateStmt->execute(['conn2-after-rollback', $accountId]);
            $this->assertSame(1, $postRollbackUpdateStmt->rowCount());

            $reloadedFinal = $em->getRDBRepositoryByClass(Account::class)->getById($accountId);
            $this->assertNotNull($reloadedFinal);
            $this->assertSame('conn2-after-rollback', $reloadedFinal->getDescription());
        } finally {
            if ($tm->isStarted()) {
                try {
                    $tm->rollback();
                } catch (Throwable) {}
            }

            // Release all PDOStatement references first so PHP closes the MariaDB session immediately.
            $conn2Stmt = null;
            $verifyStmt = null;
            $raceStmt = null;
            $readAfterCommit = null;
            $retryStmt = null;
            $rollbackRaceStmt = null;
            $readAfterRollback = null;
            $postRollbackUpdateStmt = null;
            $pdo2 = null;
        }
    }

    private function createAccountWriterUser(string $userName): User
    {
        return $this->createUser(
            [
                User::FIELD_USER_NAME => $userName,
                'lastName' => $userName,
            ],
            [
                Role::FIELD_DATA => [
                    Account::ENTITY_TYPE => [
                        Table::ACTION_CREATE => Table::LEVEL_YES,
                        Table::ACTION_READ => Table::LEVEL_ALL,
                        Table::ACTION_EDIT => Table::LEVEL_ALL,
                        Table::ACTION_DELETE => Table::LEVEL_ALL,
                    ],
                ],
            ]
        );
    }

    /**
     * @return Service<Account>
     */
    private function getAccountService(): Service
    {
        return $this->getContainer()
            ->getByClass(ServiceContainer::class)
            ->getByClass(Account::class);
    }

    /**
     * @return array<string, mixed>
     */
    private function fetchAccountRow(string $accountId): array
    {
        $this->assertMatchesRegularExpression('/^[a-zA-Z0-9_-]+$/', $accountId);

        $row = $this->getEntityManager()
            ->getSqlExecutor()
            ->execute(
                "SELECT id, name, description, website, sic_code, version_number, modified_by_id " .
                "FROM account WHERE id = '$accountId'"
            )
            ->fetch(PDO::FETCH_ASSOC);

        $this->assertIsArray($row, "Expected account row '$accountId' to exist in MariaDB.");

        return $row;
    }

    private function decodeConflictBody(Conflict $exception): object
    {
        $rawBody = $exception->getBody();
        $this->assertNotNull($rawBody, 'Expected Conflict exception to include JSON body.');

        $decoded = json_decode($rawBody);
        $this->assertIsObject($decoded, 'Expected Conflict body to decode into an object.');

        return $decoded;
    }
}
