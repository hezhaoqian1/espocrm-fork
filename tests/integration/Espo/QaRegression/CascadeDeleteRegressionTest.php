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
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Exceptions\ForbiddenSilent;
use Espo\Core\Name\Field;
use Espo\Core\Record\DeleteParams;
use Espo\Core\Record\Service;
use Espo\Core\Record\ServiceContainer;
use Espo\Entities\Portal;
use Espo\Entities\PortalRole;
use Espo\Entities\Role;
use Espo\Entities\Team;
use Espo\Modules\Crm\Entities\Account;
use Espo\Modules\Crm\Entities\CaseObj;
use Espo\Modules\Crm\Entities\Contact;
use Espo\Modules\Crm\Entities\Opportunity;
use Espo\Modules\Crm\Entities\Task;
use Espo\ORM\Defs\Params\RelationParam;
use Espo\ORM\Name\Attribute;
use Espo\ORM\Query\SelectBuilder;
use integration\Core\NoTransaction;
use PDO;
use tests\integration\Core\BaseTestCase;

class CascadeDeleteRegressionTest extends BaseTestCase
{
    /**
     * Regression test for commit 0780a16237: Referenced Role deletion protection.
     *
     * Deleting a Role referenced by a User, a Team, or configured as baselineRoleId
     * must throw Conflict and keep the Role intact in DB; once all references are
     * removed, deletion must succeed.
     *
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testReferencedRoleDeletionBlockedUntilUnreferenced(): void
    {
        $em = $this->getEntityManager();

        $roleService = $this->getContainer()
            ->getByClass(ServiceContainer::class)
            ->getByClass(Role::class);

        $role = $em->createEntity(Role::ENTITY_TYPE, [Field::NAME => 'Protected Role']);
        $user = $this->createUser('role-holder');
        $team = $em->createEntity(Team::ENTITY_TYPE, [Field::NAME => 'Role Holder Team']);

        // 1. Assigned to User -> Conflict.
        $em->getRelation($role, 'users')->relate($user);

        $this->assertRoleDeleteConflict($roleService, $role->getId(), 'cannotRemoveUsedByUsers', Role::ENTITY_TYPE);
        $this->assertNotNull($em->getEntityById(Role::ENTITY_TYPE, $role->getId()));

        $em->getRelation($role, 'users')->unrelate($user);

        // 2. Assigned to Team -> Conflict.
        $em->getRelation($role, 'teams')->relate($team);

        $this->assertRoleDeleteConflict($roleService, $role->getId(), 'cannotRemoveUsedByTeams', Role::ENTITY_TYPE);
        $this->assertNotNull($em->getEntityById(Role::ENTITY_TYPE, $role->getId()));

        $em->getRelation($role, 'teams')->unrelate($team);

        // 3. Configured as baselineRoleId -> Conflict.
        $origBaselineRoleId = $this->getConfig()->get('baselineRoleId');

        try {
            $this->setConfigParams(['baselineRoleId' => $role->getId()]);
            $this->assertRoleDeleteConflict($roleService, $role->getId(), 'cannotRemoveBaseline', Role::ENTITY_TYPE);
            $this->assertNotNull($em->getEntityById(Role::ENTITY_TYPE, $role->getId()));
        } finally {
            $this->setConfigParams(['baselineRoleId' => $origBaselineRoleId]);
        }

        // 4. All references cleared -> deletion succeeds.
        $roleService->delete($role->getId(), DeleteParams::create());

        $this->assertNull($em->getEntityById(Role::ENTITY_TYPE, $role->getId()));
    }

    /**
     * Regression test for commit 0780a16237: Referenced PortalRole deletion protection.
     *
     * Deleting a PortalRole assigned to a Portal must throw Conflict and preserve the
     * PortalRole in DB; once unlinked from the Portal, deletion succeeds.
     *
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testReferencedPortalRoleDeletionBlockedUntilUnlinked(): void
    {
        $em = $this->getEntityManager();

        $portalRoleService = $this->getContainer()
            ->getByClass(ServiceContainer::class)
            ->getByClass(PortalRole::class);

        $portalRole = $em->createEntity(PortalRole::ENTITY_TYPE, [Field::NAME => 'Protected Portal Role']);
        $portal = $em->createEntity(Portal::ENTITY_TYPE, [Field::NAME => 'Customer Portal']);

        $em->getRelation($portalRole, 'portals')->relate($portal);

        $this->assertRoleDeleteConflict(
            $portalRoleService,
            $portalRole->getId(),
            'cannotRemoveUsedByPortals',
            PortalRole::ENTITY_TYPE
        );
        $this->assertNotNull($em->getEntityById(PortalRole::ENTITY_TYPE, $portalRole->getId()));

        $em->getRelation($portalRole, 'portals')->unrelate($portal);

        $portalRoleService->delete($portalRole->getId(), DeleteParams::create());

        $this->assertNull($em->getEntityById(PortalRole::ENTITY_TYPE, $portalRole->getId()));
    }

    /**
     * Regression test for commit 704e274e6a: Unlinking required foreign relationship is blocked.
     *
     * When Opportunity.account is marked required in entityDefs, unlinking an Opportunity
     * from Account.opportunities must throw ForbiddenSilent and leave the DB relation intact.
     *
     * @noinspection PhpUnhandledExceptionInspection
     */
    /** @phpstan-ignore attribute.notFound */
    #[NoTransaction]
    public function testUnlinkingRequiredForeignRelationshipIsBlocked(): void
    {
        $metadataSaved = false;
        try {
        $metadata = $this->getMetadata();

        $metadata->set('entityDefs', Opportunity::ENTITY_TYPE, [
            'fields' => [
                Field::ACCOUNT => [
                    'required' => true,
                ],
            ],
        ]);
        $metadataSaved = true;
        $metadata->save();

        $this->getDataManager()->clearCache();
        $this->getDataManager()->rebuildMetadata();
        $this->reCreateApplication();

        $em = $this->getEntityManager();

        $account = $em->createEntity(Account::ENTITY_TYPE, [
            Field::NAME => 'Required Parent Account',
        ]);

        $opportunity = $em->createEntity(Opportunity::ENTITY_TYPE, [
            Field::NAME => 'Required Link Opportunity',
            'accountId' => $account->getId(),
        ]);

        $accountService = $this->getContainer()
            ->getByClass(ServiceContainer::class)
            ->getByClass(Account::class);

        $caught = null;

        try {
            $accountService->unlink($account->getId(), 'opportunities', $opportunity->getId());
        } catch (Forbidden $e) {
            $caught = $e;
        }

        $this->assertInstanceOf(ForbiddenSilent::class, $caught);
        $this->assertSame(403, $caught->getCode());

        $body = json_decode($caught->getBody() ?? '');
        $this->assertSame('cannotUnrelateRequiredLink', $body->messageTranslation->label ?? null);

        $reloadedOpp = $em->getRDBRepositoryByClass(Opportunity::class)->getById($opportunity->getId());

        $this->assertNotNull($reloadedOpp);
        $this->assertSame($account->getId(), $reloadedOpp->get('accountId'));
        } finally {
            if ($metadataSaved) {
                $this->authenticate();
                $cleanupMeta = $this->getMetadata();
                $cleanupMeta->clearChanges();
                $cleanupMeta->delete('entityDefs', Opportunity::ENTITY_TYPE, ['fields.' . Field::ACCOUNT . '.required']);
                $cleanupMeta->save();
                $this->getDataManager()->clearCache();
            }
        }
    }

    /**
     * Regression test for commits 8561b1af65, a7dba3769c, and 08bbb3fc99:
     * Multi-level cascade removal, sibling isolation, soft-deleted join exclusion,
     * deferred-load soft-deleted parent handling, and full cascade restoration.
     *
     * @noinspection PhpUnhandledExceptionInspection
     */
    /** @phpstan-ignore attribute.notFound */
    #[NoTransaction]
    public function testMultiLevelCascadeRemovalSiblingIsolationSoftDeletedJoinsAndRestore(): void
    {
        $metadataSaved = false;
        try {
        $metadata = $this->getMetadata();

        $metadata->set('entityDefs', Account::ENTITY_TYPE, [
            'links' => [
                'opportunities' => [
                    'cascadeRemoval' => true,
                ],
            ],
        ]);

        $metadata->set('entityDefs', Opportunity::ENTITY_TYPE, [
            'links' => [
                'tasks' => [
                    'cascadeRemoval' => true,
                ],
            ],
        ]);

        $metadataSaved = true;
        $metadata->save();

        $this->getDataManager()->clearCache();
        $this->getDataManager()->rebuildMetadata();
        $this->reCreateApplication();

        $em = $this->getEntityManager();

        $account = $em->createEntity(Account::ENTITY_TYPE, [Field::NAME => 'Cascade Root Account']);
        $siblingContact = $em->createEntity(Contact::ENTITY_TYPE, [
            'lastName' => 'Sibling Contact',
            Contact::ATTR_ACCOUNT_ID => $account->getId(),
        ]);
        $opp1 = $em->createEntity(Opportunity::ENTITY_TYPE, [
            Field::NAME => 'Cascade Opp 1',
            'accountId' => $account->getId(),
        ]);
        $opp2 = $em->createEntity(Opportunity::ENTITY_TYPE, [
            Field::NAME => 'Cascade Opp 2',
            'accountId' => $account->getId(),
        ]);
        $unrelatedOpp = $em->createEntity(Opportunity::ENTITY_TYPE, [
            Field::NAME => 'Unrelated Opp',
        ]);
        $nestedTask = $em->createEntity(Task::ENTITY_TYPE, [
            Field::NAME => 'Cascade Nested Task',
            'parentType' => Opportunity::ENTITY_TYPE,
            'parentId' => $opp1->getId(),
        ]);

        // Cascade soft-delete Account -> Opportunities -> Task.
        $em->removeEntity($account);

        $this->assertSoftDeleted(Account::ENTITY_TYPE, $account->getId());
        $this->assertSoftDeleted(Opportunity::ENTITY_TYPE, $opp1->getId());
        $this->assertSoftDeleted(Opportunity::ENTITY_TYPE, $opp2->getId());
        $this->assertSoftDeleted(Task::ENTITY_TYPE, $nestedTask->getId());

        // Non-cascading sibling Contact and unrelated Opportunity must remain active.
        $this->assertNotNull($em->getRDBRepositoryByClass(Opportunity::class)->getById($unrelatedOpp->getId()));

        // Commit a7dba3769c: Inner join on belongsTo relation must exclude soft-deleted Account.
        $contactJoinedWithAccount = $em->getRDBRepositoryByClass(Contact::class)
            ->join(Contact::FIELD_ACCOUNT)
            ->where([Attribute::ID => $siblingContact->getId()])
            ->findOne();

        $this->assertNull($contactJoinedWithAccount);

        // Commit a7dba3769c + 08bbb3fc99: Left join sets accountName = null; deferredLoad getAccount()
        // must NOT fabricate a partially loaded entity for the soft-deleted Account.
        // Forward-compatible with BUG-09 fix: contact.accountId may be cleared to null or remain $account->getId() on HEAD.
        $fetchedContact = $em->getRDBRepositoryByClass(Contact::class)->getById($siblingContact->getId());

        $this->assertNotNull($fetchedContact);
        $fetchedContactAccountId = $fetchedContact->get(Contact::ATTR_ACCOUNT_ID);
        $this->assertTrue(
            in_array($fetchedContactAccountId, [null, $account->getId()], true),
            sprintf(
                'Expected sibling Contact accountId after soft-deleting Account to be null or %s; got %s.',
                $account->getId(),
                var_export($fetchedContactAccountId, true)
            )
        );
        if ($fetchedContactAccountId === $account->getId()) {
            $this->assertNull(
                $fetchedContact->get('accountName'),
                'Soft-deleted Account left join must yield null accountName when accountId remains set.'
            );
        } else {
            $this->assertNull($fetchedContact->get('accountName'));
        }
        $this->assertNull($fetchedContact->getAccount());
        $this->assertNull(
            $em->getRDBRepositoryByClass(Contact::class)
                ->getRelation($fetchedContact, Contact::FIELD_ACCOUNT)
                ->findOne()
        );

        // Commit 8561b1af65: Restoring Account restores all cascaded descendants and re-activates joins.
        $accountService = $this->getContainer()
            ->getByClass(ServiceContainer::class)
            ->getByClass(Account::class);

        $accountService->restoreDeleted($account->getId());

        $restoredAccount = $em->getRDBRepositoryByClass(Account::class)->getById($account->getId());
        $restoredOpp1 = $em->getRDBRepositoryByClass(Opportunity::class)->getById($opp1->getId());
        $restoredOpp2 = $em->getRDBRepositoryByClass(Opportunity::class)->getById($opp2->getId());
        $restoredTask = $em->getRDBRepositoryByClass(Task::class)->getById($nestedTask->getId());

        $this->assertNotNull($restoredAccount);
        $this->assertNotNull($restoredOpp1);
        $this->assertNotNull($restoredOpp2);
        $this->assertNotNull($restoredTask);
        $this->assertSame($account->getId(), $restoredOpp1->get('accountId'));
        $this->assertSame($account->getId(), $restoredOpp2->get('accountId'));
        $this->assertSame($opp1->getId(), $restoredTask->get('parentId'));
        $this->assertSame(Opportunity::ENTITY_TYPE, $restoredTask->get('parentType'));

        $restoredContact = $em->getRDBRepositoryByClass(Contact::class)->getById($siblingContact->getId());

        $this->assertNotNull($restoredContact);
        $restoredContactAccountId = $restoredContact->get(Contact::ATTR_ACCOUNT_ID);
        $this->assertTrue(
            in_array($restoredContactAccountId, [null, $account->getId()], true),
            sprintf(
                'Expected sibling Contact accountId after restoring Account to be null or %s; got %s.',
                $account->getId(),
                var_export($restoredContactAccountId, true)
            )
        );

        $restoredContactJoined = $em->getRDBRepositoryByClass(Contact::class)
            ->join(Contact::FIELD_ACCOUNT)
            ->where([Attribute::ID => $siblingContact->getId()])
            ->findOne();

        if ($restoredContactAccountId === $account->getId()) {
            $this->assertNotNull($restoredContactJoined);
            $this->assertSame('Cascade Root Account', $restoredContact->get('accountName'));
            $this->assertSame($account->getId(), $restoredContact->getAccount()?->getId());
        } else {
            $this->assertNull($restoredContactJoined);
            $this->assertNull($restoredContact->get('accountName'));
            $this->assertNull($restoredContact->getAccount());
        }
        } finally {
            if ($metadataSaved) {
                $this->authenticate();
                $cleanupMeta = $this->getMetadata();
                $cleanupMeta->clearChanges();
                $cleanupMeta->delete('entityDefs', Account::ENTITY_TYPE, ['links.opportunities.cascadeRemoval']);
                $cleanupMeta->delete('entityDefs', Opportunity::ENTITY_TYPE, ['links.tasks.cascadeRemoval']);
                $cleanupMeta->save();
                $this->getDataManager()->clearCache();
            }
        }
    }

    /**
     * Dedicated non-cascading belongsTo soft-delete regression test (CaseObj -> Account)
     * that is decoupled from Contact/Account BUG-09 FK clearing and permanently guards:
     * - Raw DB FK (`case.account_id`) remains non-null pointing to the soft-deleted parent;
     * - Commit a7dba3769c: INNER JOIN on `account` excludes the soft-deleted parent;
     * - Commit 08bbb3fc99: LEFT JOIN yields `accountName === null` and deferred-loaded
     *   `CaseObj::getAccount()` returns `null` via `RDBRelations` (never a fabricated stub);
     * - Commit 8561b1af65: `Account` `restoreDeleted()` cleanly reactivates both the
     *   INNER JOIN and deferred `getAccount()`.
     *
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testNonCascadingBelongsToSoftDeleteJoinExclusionDeferredLoadAndRestore(): void
    {
        $em = $this->getEntityManager();

        $caseAccountRelation = $em->getDefs()
            ->getEntity(CaseObj::ENTITY_TYPE)
            ->getRelation(Field::ACCOUNT);

        $this->assertTrue(
            (bool) $caseAccountRelation->getParam(RelationParam::DEFERRED_LOAD),
            'Case.account must be configured with deferredLoad=true so RDBRelations deferred soft-delete handling is exercised.'
        );

        $account = $em->createEntity(Account::ENTITY_TYPE, [
            Field::NAME => 'Non-Cascading BelongsTo Parent Account',
        ]);
        $accountId = $account->getId();

        $caseObj = $em->createEntity(CaseObj::ENTITY_TYPE, [
            Field::NAME => 'BelongsTo Soft-Delete Guard Case',
            'accountId' => $accountId,
        ]);
        $caseId = $caseObj->getId();

        $this->assertMatchesRegularExpression('/^[a-zA-Z0-9_-]+$/', $accountId);
        $this->assertMatchesRegularExpression('/^[a-zA-Z0-9_-]+$/', $caseId);

        // Positive baseline before soft-deleting parent Account.
        $caseInnerBefore = $em->getRDBRepositoryByClass(CaseObj::class)
            ->join(Field::ACCOUNT)
            ->where([Attribute::ID => $caseId])
            ->findOne();
        $this->assertNotNull($caseInnerBefore);
        $this->assertSame($caseId, $caseInnerBefore->getId());

        $caseBefore = $em->getRDBRepositoryByClass(CaseObj::class)->getById($caseId);
        $this->assertNotNull($caseBefore);
        $this->assertSame($accountId, $caseBefore->get('accountId'));
        $this->assertSame('Non-Cascading BelongsTo Parent Account', $caseBefore->get('accountName'));
        $this->assertSame($accountId, $caseBefore->getAccount()?->getId());

        // Soft-delete parent Account: Case.account is non-cascading and keeps its FK intact.
        $em->removeEntity($account);

        $this->assertSoftDeleted(Account::ENTITY_TYPE, $accountId);

        // 1. Raw MariaDB row: Case stays active (deleted=0) and raw FK stays non-null pointing to deleted Account.
        $rawCaseRow = $em->getSqlExecutor()
            ->execute("SELECT account_id, deleted FROM `case` WHERE id = '{$caseId}'")
            ->fetch(PDO::FETCH_ASSOC);
        $this->assertIsArray($rawCaseRow);
        $this->assertSame(0, (int) $rawCaseRow['deleted'], 'Non-cascading Case must remain active when parent Account is soft-deleted.');
        $this->assertSame(
            $accountId,
            $rawCaseRow['account_id'],
            'Raw DB FK case.account_id must remain non-null pointing to the soft-deleted parent Account.'
        );

        // 2. Commit a7dba3769c: INNER JOIN excludes the soft-deleted parent Account.
        $caseInnerWhileDeleted = $em->getRDBRepositoryByClass(CaseObj::class)
            ->join(Field::ACCOUNT)
            ->where([Attribute::ID => $caseId])
            ->findOne();
        $this->assertNull(
            $caseInnerWhileDeleted,
            'INNER JOIN on Case.account must exclude Case whose parent Account is soft-deleted.'
        );

        // 3. Commit 08bbb3fc99: LEFT JOIN returns accountName === null while accountId remains set,
        //    and deferred-loaded getAccount() returns null via RDBRelations.
        $caseLeftWhileDeleted = $em->getRDBRepositoryByClass(CaseObj::class)
            ->leftJoin(Field::ACCOUNT)
            ->where([Attribute::ID => $caseId])
            ->findOne();
        $this->assertNotNull($caseLeftWhileDeleted);
        $this->assertSame($accountId, $caseLeftWhileDeleted->get('accountId'));
        $this->assertNull(
            $caseLeftWhileDeleted->get('accountName'),
            'Explicit LEFT JOIN on soft-deleted parent Account must yield accountName === null.'
        );
        $this->assertNull(
            $caseLeftWhileDeleted->getAccount(),
            'Deferred-loaded getAccount() via RDBRelations must return null for soft-deleted parent Account.'
        );

        $fetchedCase = $em->getRDBRepositoryByClass(CaseObj::class)->getById($caseId);
        $this->assertNotNull($fetchedCase);
        $this->assertSame($accountId, $fetchedCase->get('accountId'));
        $this->assertNull($fetchedCase->get('accountName'));
        $this->assertNull($fetchedCase->getAccount());
        $this->assertNull(
            $em->getRDBRepositoryByClass(CaseObj::class)
                ->getRelation($fetchedCase, Field::ACCOUNT)
                ->findOne()
        );

        // 4. Commit 8561b1af65: Restoring parent Account cleanly reactivates INNER JOIN and deferred getAccount().
        $accountService = $this->getContainer()
            ->getByClass(ServiceContainer::class)
            ->getByClass(Account::class);

        $accountService->restoreDeleted($accountId);

        $this->assertNotNull($em->getRDBRepositoryByClass(Account::class)->getById($accountId));

        $caseInnerAfterRestore = $em->getRDBRepositoryByClass(CaseObj::class)
            ->join(Field::ACCOUNT)
            ->where([Attribute::ID => $caseId])
            ->findOne();
        $this->assertNotNull(
            $caseInnerAfterRestore,
            'INNER JOIN on Case.account must reactivate immediately after Account::restoreDeleted().'
        );
        $this->assertSame($caseId, $caseInnerAfterRestore->getId());

        $restoredCase = $em->getRDBRepositoryByClass(CaseObj::class)->getById($caseId);
        $this->assertNotNull($restoredCase);
        $this->assertSame($accountId, $restoredCase->get('accountId'));
        $this->assertSame('Non-Cascading BelongsTo Parent Account', $restoredCase->get('accountName'));

        $reactivatedAccount = $restoredCase->getAccount();
        $this->assertInstanceOf(Account::class, $reactivatedAccount);
        $this->assertSame($accountId, $reactivatedAccount->getId());
        $this->assertSame('Non-Cascading BelongsTo Parent Account', $reactivatedAccount->getName());
        $this->assertSame(
            $accountId,
            $em->getRDBRepositoryByClass(CaseObj::class)
                ->getRelation($restoredCase, Field::ACCOUNT)
                ->findOne()
                ?->getId()
        );
    }

    /**
     * Non-admin ACL coverage with positive `own`-level controls: a standard user without admin
     * privileges and with `Account/Contact edit=own, delete=own` MUST be rejected with Forbidden
     * (403) when attempting to delete an unreferenced Role or PortalRole, unlink a Contact from an
     * admin-owned Account, or delete an admin-owned Account with cascade relations enabled — leaving
     * every admin-owned parent, cascaded child, and `account_contact` junction row intact (`deleted = 0`)
     * in MariaDB — while succeeding when unlinking an own Contact from an own Account and deleting
     * that own Account.
     *
     * @noinspection PhpUnhandledExceptionInspection
     */
    /** @phpstan-ignore attribute.notFound */
    #[NoTransaction]
    public function testNonAdminDeleteAndUnlinkEnforceRolePortalRoleAndAccountAcl(): void
    {
        $metadataSaved = false;
        try {
        $metadata = $this->getMetadata();
        $metadata->set('entityDefs', Account::ENTITY_TYPE, [
            'links' => [
                'opportunities' => [
                    'cascadeRemoval' => true,
                ],
            ],
        ]);
        $metadata->set('entityDefs', Opportunity::ENTITY_TYPE, [
            'links' => [
                'tasks' => [
                    'cascadeRemoval' => true,
                ],
            ],
        ]);
        $metadataSaved = true;
        $metadata->save();

        $this->getDataManager()->clearCache();
        $this->getDataManager()->rebuildMetadata();
        $this->reCreateApplication();

        $em = $this->getEntityManager();

        $role = $em->createEntity(Role::ENTITY_TYPE, [Field::NAME => 'NonAdmin Protected Role']);
        $portalRole = $em->createEntity(PortalRole::ENTITY_TYPE, [Field::NAME => 'NonAdmin Protected PortalRole']);

        $account = $em->createEntity(Account::ENTITY_TYPE, [
            Field::NAME => 'Admin Owned Cascade Guard Account',
        ]);
        $opp = $em->createEntity(Opportunity::ENTITY_TYPE, [
            Field::NAME => 'Admin Owned Cascade Guard Opp',
            'accountId' => $account->getId(),
        ]);
        $task = $em->createEntity(Task::ENTITY_TYPE, [
            Field::NAME => 'Admin Owned Cascade Guard Task',
            'parentType' => Opportunity::ENTITY_TYPE,
            'parentId' => $opp->getId(),
        ]);
        $contact = $em->createEntity(Contact::ENTITY_TYPE, [
            'lastName' => 'Admin Owned Cascade Guard Contact',
            Contact::ATTR_ACCOUNT_ID => $account->getId(),
        ]);

        $nonAdminUser = $this->createUser('cascade-nonadmin-acl', [
            Role::FIELD_DATA => [
                Account::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_EDIT => Table::LEVEL_OWN,
                    Table::ACTION_DELETE => Table::LEVEL_OWN,
                ],
                Contact::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_EDIT => Table::LEVEL_OWN,
                    Table::ACTION_DELETE => Table::LEVEL_OWN,
                ],
                Opportunity::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_DELETE => Table::LEVEL_ALL,
                ],
                Task::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_DELETE => Table::LEVEL_ALL,
                ],
            ],
        ]);

        // Positive own-level control fixtures assigned to `cascade-nonadmin-acl`.
        $ownAccount = $em->createEntity(Account::ENTITY_TYPE, [
            Field::NAME => 'Own Cascade Control Account',
            'assignedUserId' => $nonAdminUser->getId(),
        ]);
        $ownContact = $em->createEntity(Contact::ENTITY_TYPE, [
            'lastName' => 'Own Cascade Control Contact',
            Contact::ATTR_ACCOUNT_ID => $ownAccount->getId(),
            'assignedUserId' => $nonAdminUser->getId(),
        ]);

        $roleId = $role->getId();
        $portalRoleId = $portalRole->getId();
        $accountId = $account->getId();
        $oppId = $opp->getId();
        $taskId = $task->getId();
        $contactId = $contact->getId();
        $ownAccountId = $ownAccount->getId();
        $ownContactId = $ownContact->getId();

        foreach ([$roleId, $portalRoleId, $accountId, $oppId, $taskId, $contactId, $ownAccountId, $ownContactId] as $id) {
            $this->assertMatchesRegularExpression('/^[a-zA-Z0-9_-]+$/', $id);
        }

        // Pre-condition: own Account <-> own Contact junction row exists and is active.
        $preOwnJoinCount = (int) $em->getSqlExecutor()->execute(
            "SELECT COUNT(*) FROM account_contact WHERE account_id = '$ownAccountId' AND contact_id = '$ownContactId' AND deleted = 0"
        )->fetchColumn();
        $this->assertSame(1, $preOwnJoinCount, 'Expected active account_contact row for own control fixtures.');

        $this->authenticate('cascade-nonadmin-acl');

        $sc = $this->getContainer()->getByClass(ServiceContainer::class);

        $assertForbidden = function (callable $fn, string $label): void {
            $caught = null;

            try {
                $fn();
            } catch (Forbidden $e) {
                $caught = $e;
            }

            $this->assertInstanceOf(Forbidden::class, $caught, "Expected Forbidden for: $label");
            $this->assertSame(403, $caught->getCode(), "Expected HTTP 403 code for: $label");
        };

        $assertForbidden(
            static fn () => $sc->getByClass(Role::class)->delete($roleId, DeleteParams::create()),
            'non-admin Role::delete()'
        );
        $assertForbidden(
            static fn () => $sc->getByClass(PortalRole::class)->delete($portalRoleId, DeleteParams::create()),
            'non-admin PortalRole::delete()'
        );
        $assertForbidden(
            static fn () => $sc->getByClass(Account::class)->unlink($accountId, 'contacts', $contactId),
            'non-admin Account::unlink(contacts) on admin-owned Account'
        );
        $assertForbidden(
            static fn () => $sc->getByClass(Account::class)->delete($accountId, DeleteParams::create()),
            'non-admin Account::delete() with delete=own on admin-owned Account'
        );

        // Positive own-level controls: the same user CAN unlink own Contact from own Account and delete own Account.
        $sc->getByClass(Account::class)->unlink($ownAccountId, 'contacts', $ownContactId);

        $sql = $this->getEntityManager()->getSqlExecutor();

        $ownJoinActiveCount = (int) $sql->execute(
            "SELECT COUNT(*) FROM account_contact WHERE account_id = '$ownAccountId' AND contact_id = '$ownContactId' AND deleted = 0"
        )->fetchColumn();
        $ownJoinDeletedCount = (int) $sql->execute(
            "SELECT COUNT(*) FROM account_contact WHERE account_id = '$ownAccountId' AND contact_id = '$ownContactId' AND deleted = 1"
        )->fetchColumn();
        $this->assertSame(0, $ownJoinActiveCount, 'Own Account::unlink(contacts) must deactivate the account_contact row.');
        $this->assertSame(1, $ownJoinDeletedCount, 'Own Account::unlink(contacts) must mark account_contact.deleted = 1.');

        $sc->getByClass(Account::class)->delete($ownAccountId, DeleteParams::create());

        $ownAccountRow = $sql->execute("SELECT deleted FROM `account` WHERE id = '$ownAccountId'")->fetch(PDO::FETCH_ASSOC);
        $this->assertIsArray($ownAccountRow);
        $this->assertSame(1, (int) $ownAccountRow['deleted'], 'Own Account::delete() must soft-delete the own Account.');

        $ownContactRow = $sql->execute("SELECT deleted FROM `contact` WHERE id = '$ownContactId'")->fetch(PDO::FETCH_ASSOC);
        $this->assertIsArray($ownContactRow);
        $this->assertSame(0, (int) $ownContactRow['deleted'], 'Non-cascading own Contact must remain active after own Account delete.');

        // Verify raw MariaDB state for admin-owned & system records: zero rows deleted or unlinked.
        foreach ([
            'role' => $roleId,
            'portal_role' => $portalRoleId,
            'account' => $accountId,
            'opportunity' => $oppId,
            'task' => $taskId,
            'contact' => $contactId,
        ] as $table => $id) {
            $row = $sql->execute("SELECT deleted FROM `$table` WHERE id = '$id'")->fetch(PDO::FETCH_ASSOC);
            $this->assertIsArray($row, "Expected row '$id' to remain in `$table`.");
            $this->assertSame(0, (int) $row['deleted'], "Row '$id' in `$table` must remain active (deleted=0).");
        }

        $joinCount = (int) $sql->execute(
            "SELECT COUNT(*) FROM account_contact WHERE account_id = '$accountId' AND contact_id = '$contactId' AND deleted = 0"
        )->fetchColumn();
        $this->assertSame(1, $joinCount, 'account_contact junction row must remain active after denied unlink/delete.');
        } finally {
            if ($metadataSaved) {
                $this->authenticate();
                $cleanupMeta = $this->getMetadata();
                $cleanupMeta->clearChanges();
                $cleanupMeta->delete('entityDefs', Account::ENTITY_TYPE, ['links.opportunities.cascadeRemoval']);
                $cleanupMeta->delete('entityDefs', Opportunity::ENTITY_TYPE, ['links.tasks.cascadeRemoval']);
                $cleanupMeta->save();
                $this->getDataManager()->clearCache();
            }
        }
    }

    private function assertSoftDeleted(string $entityType, string $id): void
    {
        $em = $this->getEntityManager();

        $this->assertNull($em->getRDBRepository($entityType)->getById($id));

        $deletedRow = $em->getRDBRepository($entityType)
            ->clone(
                SelectBuilder::create()
                    ->from($entityType)
                    ->withDeleted()
                    ->build()
            )
            ->where([
                Attribute::ID => $id,
                Attribute::DELETED => true,
            ])
            ->findOne();

        $this->assertNotNull($deletedRow, "Expected $entityType '$id' to remain soft-deleted in DB.");
    }

    /**
     * @param Service<Role>|Service<PortalRole> $service
     * @noinspection PhpUnhandledExceptionInspection
     */
    private function assertRoleDeleteConflict(Service $service, string $id, string $label, string $scope): void
    {
        $exception = null;

        try {
            $service->delete($id, DeleteParams::create());
        } catch (Conflict $e) {
            $exception = $e;
        }

        $this->assertInstanceOf(Conflict::class, $exception, "Expected Conflict (409, $label) when deleting referenced $scope.");
        $this->assertSame(409, $exception->getCode());

        $body = json_decode($exception->getBody() ?? '');

        $this->assertSame($label, $body->messageTranslation->label ?? null);
        $this->assertSame($scope, $body->messageTranslation->scope ?? null);
    }
}
