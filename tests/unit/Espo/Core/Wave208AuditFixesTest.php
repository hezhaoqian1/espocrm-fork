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

namespace tests\unit\Espo\Core;

use Closure;
use Espo\Classes\Acl\Note\AccessChecker as NoteAccessChecker;
use Espo\Classes\AclPortal\Note\AccessChecker as PortalNoteAccessChecker;
use Espo\Classes\Record\Pipeline\DeletedRestorer as PipelineDeletedRestorer;
use Espo\Classes\Record\PipelineStage\DeletedRestorer as PipelineStageDeletedRestorer;
use Espo\Classes\RecordHooks\User\AfterUpdate as UserAfterUpdateHook;
use Espo\Core\Acl;
use Espo\Core\Acl\Cache\Clearer as AclCacheClearer;
use Espo\Core\Acl\DefaultAccessChecker;
use Espo\Core\Acl\ScopeData;
use Espo\Core\Acl\Table;
use Espo\Core\AclManager;
use Espo\Core\DataManager;
use Espo\Core\Di\DataManagerAware;
use Espo\Core\Exceptions\Conflict;
use Espo\Core\Name\Field;
use Espo\Core\ORM\EntityManager;
use Espo\Core\ORM\Helper as OrmHelper;
use Espo\Core\Portal\Acl as PortalAcl;
use Espo\Core\Portal\Acl\DefaultAccessChecker as PortalDefaultAccessChecker;
use Espo\Core\Portal\AclManager as PortalAclManager;
use Espo\Core\Record\Deleted\DefaultRestorer;
use Espo\Core\Utils\Config;
use Espo\Core\Utils\Metadata;
use Espo\Entities\Note;
use Espo\Entities\Pipeline;
use Espo\Entities\PipelineStage;
use Espo\Entities\Team;
use Espo\Entities\User;
use Espo\Hooks\Team\ClearAclCache as TeamClearAclCache;
use Espo\Hooks\User\ClearAclCache as UserClearAclCache;
use Espo\Modules\Crm\Entities\Account;
use Espo\Modules\Crm\Entities\Contact;
use Espo\Modules\Crm\Hooks\Account\Contacts as AccountContactsHook;
use Espo\Modules\Crm\Hooks\Contact\Accounts as ContactAccountsHook;
use Espo\ORM\Defs;
use Espo\ORM\Defs\EntityDefs;
use Espo\ORM\Entity;
use Espo\ORM\EntityCollection;
use Espo\ORM\Name\Attribute;
use Espo\ORM\Query\Select;
use Espo\ORM\Query\Update;
use Espo\ORM\QueryBuilder;
use Espo\ORM\Executor\QueryExecutor;
use Espo\ORM\Repository\Option\RelateOptions;
use Espo\ORM\Repository\Option\UnrelateOptions;
use Espo\ORM\Repository\RDBRelation;
use Espo\ORM\Repository\RDBRelationSelectBuilder;
use Espo\ORM\Repository\RDBRepository;
use Espo\ORM\Repository\RDBSelectBuilder;
use Espo\ORM\TransactionManager;
use Espo\Tools\Notification\RecordService as NotificationRecordService;
use Espo\Tools\Pipeline\CacheClearer as PipelineCacheClearer;
use Espo\Tools\Pipeline\MoveService as PipelineMoveService;
use PDO;
use PDOStatement;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;
use RuntimeException;

/**
 * Wave #208 TDD regressions closing QA [04:19] Wave #206 Red-Team Audit (HIGH-1/2/3/4c, MEDIUM-1)
 * and Wave #206 Strict Quality Auditor (432e74cc #1-#4):
 * - 1. Classes/Acl/Note/AccessChecker: TARGET_USERS NoteUser soft-deleted recipient lookup, regular-admin
 *      edit/delete denial on SuperAdmin/unreadable-creator & mixed-recipient notes, orphaned empty TARGET_TEAMS/PORTALS.
 * - 2. Classes/AclPortal/Note/AccessChecker: portalAll + portalAccessControlFilterResolverClassName fail-closed.
 * - 3. Tools/Notification/RecordService: getRestrictedRelatedScopes() LEVEL_ALL includes accessControlFilterClassNameMap.{all,portalAll}.
 * - 4. Classes/RecordHooks/User/AfterUpdate: DataManagerAware::updateCacheTimestamp() invocation (deferred in tx).
 * - 5. Classes/Record/Pipeline{,Stage}/DeletedRestorer: fail-closed Conflict when !$targetFound after FOR UPDATE scan.
 * - 6. Modules/Crm/Hooks/{Account/Contacts,Contact/Accounts}: rollback restoration of Contact & fetched snapshots,
 *      independent fetched pruning in pruneInMemoryAccountLink(), Contact\Accounts::afterRelate() active DB primary check.
 * - 7. Hooks/{Team,User}/ClearAclCache: unconditional conditional UPDATE + rowCount()>0 gated set()/setFetched() + rollback restore.
 */
class Wave208AuditFixesTest extends TestCase
{
    public function testNoteAccessCheckerSoftDeletedTargetUsersRegularAdminModifyAndOrphanedTargets(): void
    {
        $regularAdmin = $this->createMock(User::class);
        $regularAdmin->method('getId')->willReturn('admin-reg');
        $regularAdmin->method('isSuperAdmin')->willReturn(false);
        $regularAdmin->method('isEffectiveAdmin')->willReturn(true);
        $regularAdmin->method('isPortal')->willReturn(false);

        $superAdmin = $this->createMock(User::class);
        $superAdmin->method('getId')->willReturn('admin-super');
        $superAdmin->method('isSuperAdmin')->willReturn(true);
        $superAdmin->method('isEffectiveAdmin')->willReturn(true);
        $superAdmin->method('isPortal')->willReturn(false);
        $superAdmin->method('isSystem')->willReturn(false);

        $systemUser = $this->createMock(User::class);
        $systemUser->method('getId')->willReturn('system');
        $systemUser->method('isSuperAdmin')->willReturn(false);
        $systemUser->method('isSystem')->willReturn(true);

        $regularUser = $this->createMock(User::class);
        $regularUser->method('getId')->willReturn('user-normal');
        $regularUser->method('isSuperAdmin')->willReturn(false);
        $regularUser->method('isSystem')->willReturn(false);

        $account = $this->createMock(Account::class);
        $account->method('getId')->willReturn('acc-1');

        $noteUserRowsByNoteId = [
            'note-soft-deleted-recipient' => [['user-normal'], ['deleted-super-admin']],
            'note-sa-to-regadmin' => [['admin-reg']],
            'note-reg-with-sa-and-regadmin' => [['admin-reg'], ['admin-super']],
            'note-reg-to-reg' => [['user-normal']],
        ];

        $queryExecutor = $this->createMock(QueryExecutor::class);
        $queryExecutor->method('execute')->willReturnCallback(
            function (Select $query) use ($noteUserRowsByNoteId): PDOStatement {
                $raw = $query->getRaw();
                $noteId = $raw['whereClause']['noteId'] ?? null;
                $rows = is_string($noteId) ? ($noteUserRowsByNoteId[$noteId] ?? []) : [];
                $idx = 0;

                $sth = $this->createMock(PDOStatement::class);
                $sth->method('fetch')->willReturnCallback(
                    static function () use (&$idx, $rows): array|false {
                        if ($idx >= count($rows)) {
                            return false;
                        }

                        return $rows[$idx++];
                    }
                );

                return $sth;
            }
        );

        $accEntityDefs = EntityDefs::fromRaw(['attributes' => ['id' => ['type' => Entity::ID]]], Account::ENTITY_TYPE);
        $defs = $this->createMock(Defs::class);
        $defs->method('hasEntity')->willReturnCallback(static fn (string $t): bool => $t === Account::ENTITY_TYPE);
        $defs->method('getEntity')->with(Account::ENTITY_TYPE)->willReturn($accEntityDefs);

        $rdbRepo = $this->createMock(RDBRepository::class);

        $em = $this->createMock(EntityManager::class);
        $em->method('getQueryExecutor')->willReturn($queryExecutor);
        $em->method('getDefs')->willReturn($defs);
        $em->method('hasRepository')->willReturnCallback(static fn (string $t): bool => $t === Account::ENTITY_TYPE);
        $em->method('getRepository')->with(Account::ENTITY_TYPE)->willReturn($rdbRepo);
        $em->method('getEntityById')->willReturnCallback(
            static fn (string $type, string $id): ?Entity => match ([$type, $id]) {
                [User::ENTITY_TYPE, 'admin-super'] => $superAdmin,
                [User::ENTITY_TYPE, 'admin-reg'] => $regularAdmin,
                [User::ENTITY_TYPE, 'user-normal'] => $regularUser,
                [User::ENTITY_TYPE, 'system'] => $systemUser,
                [Account::ENTITY_TYPE, 'acc-1'] => $account,
                default => null,
            }
        );

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('tryCheck')->willReturnCallback(
            static function (User $u, Entity|string $target) use ($superAdmin, $systemUser): bool {
                if ($target === $superAdmin && !$u->isSuperAdmin()) {
                    return false;
                }
                if ($target === $systemUser) {
                    return false;
                }

                return true;
            }
        );

        $checker = new NoteAccessChecker(
            $this->createMock(DefaultAccessChecker::class),
            $aclManager,
            $em,
            $this->createMock(Config::class),
        );
        $scopeData = ScopeData::fromRaw(true);

        // 1. QA #206 HIGH-2: TARGET_USERS where getLinkMultipleIdList('users') omits soft-deleted SuperAdmin
        //    (because ORM filters user.deleted=0), while NoteUser join table still holds deleted-super-admin.
        $softDeletedRecipientNote = $this->createMock(Note::class);
        $softDeletedRecipientNote->method('hasId')->willReturn(true);
        $softDeletedRecipientNote->method('getId')->willReturn('note-soft-deleted-recipient');
        $softDeletedRecipientNote->method('getType')->willReturn(Note::TYPE_POST);
        $softDeletedRecipientNote->method('getData')->willReturn((object) []);
        $softDeletedRecipientNote->method('getTargetType')->willReturn(Note::TARGET_USERS);
        $softDeletedRecipientNote->method('getCreatedById')->willReturn('user-normal');
        $softDeletedRecipientNote->method('getLinkMultipleIdList')->with('users')->willReturn(['user-normal']);

        $this->assertFalse(
            $checker->checkEntityRead($regularAdmin, $softDeletedRecipientNote, $scopeData),
            'QA #206 HIGH-2: TARGET_USERS with soft-deleted recipient in NoteUser must fail closed even when getLinkMultipleIdList() omits deleted users.'
        );

        // 2. Auditor 432e74cc #1: Regular admin MUST NOT edit or delete SuperAdmin-authored TARGET_USERS note
        //    even when regular admin is a recipient (can read, cannot modify!).
        $saToRegAdminNote = $this->createMock(Note::class);
        $saToRegAdminNote->method('hasId')->willReturn(true);
        $saToRegAdminNote->method('getId')->willReturn('note-sa-to-regadmin');
        $saToRegAdminNote->method('getType')->willReturn(Note::TYPE_POST);
        $saToRegAdminNote->method('getData')->willReturn((object) []);
        $saToRegAdminNote->method('getTargetType')->willReturn(Note::TARGET_USERS);
        $saToRegAdminNote->method('getCreatedById')->willReturn('admin-super');
        $saToRegAdminNote->method('getLinkMultipleIdList')->with('users')->willReturn(['admin-reg']);

        $this->assertTrue($checker->checkEntityRead($regularAdmin, $saToRegAdminNote, $scopeData));
        $this->assertFalse(
            $checker->checkEntityEdit($regularAdmin, $saToRegAdminNote, $scopeData),
            'Auditor 432e74cc #1: Regular admin recipient must NOT edit SuperAdmin TARGET_USERS note.'
        );
        $this->assertFalse(
            $checker->checkEntityDelete($regularAdmin, $saToRegAdminNote, $scopeData),
            'Auditor 432e74cc #1: Regular admin recipient must NOT delete SuperAdmin TARGET_USERS note.'
        );

        // 2b. Regular admin recipient in mixed [admin-reg, admin-super] thread authored by regular user must NOT edit/delete.
        $mixedRecipientThread = $this->createMock(Note::class);
        $mixedRecipientThread->method('hasId')->willReturn(true);
        $mixedRecipientThread->method('getId')->willReturn('note-reg-with-sa-and-regadmin');
        $mixedRecipientThread->method('getType')->willReturn(Note::TYPE_POST);
        $mixedRecipientThread->method('getData')->willReturn((object) []);
        $mixedRecipientThread->method('getTargetType')->willReturn(Note::TARGET_USERS);
        $mixedRecipientThread->method('getCreatedById')->willReturn('user-normal');
        $mixedRecipientThread->method('getLinkMultipleIdList')->with('users')->willReturn(['admin-reg', 'admin-super']);

        $this->assertTrue($checker->checkEntityRead($regularAdmin, $mixedRecipientThread, $scopeData));
        $this->assertFalse(
            $checker->checkEntityEdit($regularAdmin, $mixedRecipientThread, $scopeData),
            'Auditor 432e74cc #1: Regular admin recipient must NOT edit TARGET_USERS thread that also targets SuperAdmin.'
        );
        $this->assertFalse(
            $checker->checkEntityDelete($regularAdmin, $mixedRecipientThread, $scopeData),
            'Auditor 432e74cc #1: Regular admin recipient must NOT delete TARGET_USERS thread that also targets SuperAdmin.'
        );

        // 2c. Regular admin MUST NOT edit or delete SuperAdmin-authored TARGET_ALL broadcast or parented Account post.
        $saGlobalNote = $this->createMock(Note::class);
        $saGlobalNote->method('getType')->willReturn(Note::TYPE_POST);
        $saGlobalNote->method('getData')->willReturn((object) []);
        $saGlobalNote->method('getTargetType')->willReturn(Note::TARGET_ALL);
        $saGlobalNote->method('isGlobal')->willReturn(true);
        $saGlobalNote->method('getCreatedById')->willReturn('admin-super');

        $this->assertTrue($checker->checkEntityRead($regularAdmin, $saGlobalNote, $scopeData));
        $this->assertFalse($checker->checkEntityEdit($regularAdmin, $saGlobalNote, $scopeData));
        $this->assertFalse($checker->checkEntityDelete($regularAdmin, $saGlobalNote, $scopeData));

        $saParentedPost = $this->createMock(Note::class);
        $saParentedPost->method('getType')->willReturn(Note::TYPE_POST);
        $saParentedPost->method('getData')->willReturn((object) []);
        $saParentedPost->method('getParentType')->willReturn(Account::ENTITY_TYPE);
        $saParentedPost->method('getParentId')->willReturn('acc-1');
        $saParentedPost->method('getCreatedById')->willReturn('admin-super');

        $this->assertTrue($checker->checkEntityRead($regularAdmin, $saParentedPost, $scopeData));
        $this->assertFalse($checker->checkEntityEdit($regularAdmin, $saParentedPost, $scopeData));
        $this->assertFalse($checker->checkEntityDelete($regularAdmin, $saParentedPost, $scopeData));

        // 2d. Control: Regular admin CAN still delete system-generated non-POST Update note on readable Account,
        //     and CAN still edit/delete a regular-user note whose creator and recipients are all readable.
        $systemUpdateNote = $this->createMock(Note::class);
        $systemUpdateNote->method('getType')->willReturn(Note::TYPE_UPDATE);
        $systemUpdateNote->method('getData')->willReturn((object) []);
        $systemUpdateNote->method('getParentType')->willReturn(Account::ENTITY_TYPE);
        $systemUpdateNote->method('getParentId')->willReturn('acc-1');
        $systemUpdateNote->method('getCreatedById')->willReturn('system');

        $this->assertTrue(
            $checker->checkEntityDelete($regularAdmin, $systemUpdateNote, $scopeData),
            'Control: Regular admin must still be allowed to delete system-generated non-POST stream updates on readable parents.'
        );

        $regToRegNote = $this->createMock(Note::class);
        $regToRegNote->method('hasId')->willReturn(true);
        $regToRegNote->method('getId')->willReturn('note-reg-to-reg');
        $regToRegNote->method('has')->willReturn(true);
        $regToRegNote->method('getType')->willReturn(Note::TYPE_POST);
        $regToRegNote->method('getData')->willReturn((object) []);
        $regToRegNote->method('getTargetType')->willReturn(Note::TARGET_USERS);
        $regToRegNote->method('getCreatedById')->willReturn('user-normal');
        $regToRegNote->method('getLinkMultipleIdList')->with('users')->willReturn(['user-normal']);

        $this->assertTrue($checker->checkEntityEdit($regularAdmin, $regToRegNote, $scopeData));
        $this->assertTrue($checker->checkEntityDelete($regularAdmin, $regToRegNote, $scopeData));

        // 3. Auditor 432e74cc #1: Orphaned TARGET_TEAMS / TARGET_PORTALS with empty target list must fail closed.
        $emptyTeamsNote = $this->createMock(Note::class);
        $emptyTeamsNote->method('getType')->willReturn(Note::TYPE_POST);
        $emptyTeamsNote->method('getData')->willReturn((object) []);
        $emptyTeamsNote->method('getTargetType')->willReturn(Note::TARGET_TEAMS);
        $emptyTeamsNote->method('getCreatedById')->willReturn('user-normal');
        $emptyTeamsNote->method('getLinkMultipleIdList')->with(Field::TEAMS)->willReturn([]);

        $this->assertFalse(
            $checker->checkEntityRead($regularAdmin, $emptyTeamsNote, $scopeData),
            'Auditor 432e74cc #1: Orphaned TARGET_TEAMS note with empty teamsIds must fail closed.'
        );

        $emptyPortalsNote = $this->createMock(Note::class);
        $emptyPortalsNote->method('getType')->willReturn(Note::TYPE_POST);
        $emptyPortalsNote->method('getData')->willReturn((object) []);
        $emptyPortalsNote->method('getTargetType')->willReturn(Note::TARGET_PORTALS);
        $emptyPortalsNote->method('getCreatedById')->willReturn('user-normal');
        $emptyPortalsNote->method('getLinkMultipleIdList')->with('portals')->willReturn([]);

        $this->assertFalse(
            $checker->checkEntityRead($regularAdmin, $emptyPortalsNote, $scopeData),
            'Auditor 432e74cc #1: Orphaned TARGET_PORTALS note with empty portalsIds must fail closed.'
        );
    }

    public function testPortalNoteAccessCheckerFailsClosedOnPortalAllAndPortalResolver(): void
    {
        $portalUser = $this->createMock(User::class);
        $portalUser->method('getId')->willReturn('portal-u-1');
        $portalUser->method('isPortal')->willReturn(true);
        $portalUser->method('getPortalId')->willReturn('portal-1');

        $emptySb = $this->createMock(RDBSelectBuilder::class);
        $emptySb->method('findOne')->willReturn(null);

        $rdbRepo = $this->createMock(RDBRepository::class);
        $rdbRepo->method('clone')->willReturn($emptySb);

        $entityDefs = EntityDefs::fromRaw(['attributes' => ['id' => ['type' => Entity::ID]]], 'CustomPortalScope');
        $defs = $this->createMock(Defs::class);
        $defs->method('hasEntity')->willReturn(true);
        $defs->method('getEntity')->willReturn($entityDefs);

        $em = $this->createMock(EntityManager::class);
        $em->method('getEntityById')->willReturn(null);
        $em->method('hasRepository')->willReturn(true);
        $em->method('getRepository')->willReturn($rdbRepo);
        $em->method('getDefs')->willReturn($defs);

        $aclManager = $this->createMock(PortalAclManager::class);
        $aclManager->method('tryCheck')->willReturn(true);
        $aclManager->method('getLevel')->willReturn(Table::LEVEL_ALL);

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')->willReturnCallback(static fn (array $path): mixed => match ($path) {
            ['selectDefs', 'PortalAllRestricted', 'accessControlFilterClassNameMap', 'portalAll'] => 'App\\PortalAllFilter',
            ['selectDefs', 'PortalResolverRestricted', 'portalAccessControlFilterResolverClassName'] => 'App\\PortalResolver',
            default => null,
        });

        $checker = new PortalNoteAccessChecker(
            $this->createMock(PortalDefaultAccessChecker::class),
            $aclManager,
            $em,
            $this->createMock(Config::class),
        );
        $checker->setMetadata($metadata);
        $scopeData = ScopeData::fromRaw(true);

        $notePortalAll = $this->createMock(Note::class);
        $notePortalAll->method('isInternal')->willReturn(false);
        $notePortalAll->method('getType')->willReturn(Note::TYPE_POST);
        $notePortalAll->method('getData')->willReturn((object) []);
        $notePortalAll->method('getRelatedType')->willReturn('PortalAllRestricted');
        $notePortalAll->method('getRelatedId')->willReturn('hard-deleted-1');
        $notePortalAll->method('getCreatedById')->willReturn('portal-u-1');

        $this->assertFalse(
            $checker->checkEntityRead($portalUser, $notePortalAll, $scopeData),
            'QA #206 HIGH-1: AclPortal\\Note\\AccessChecker must fail closed on hard-deleted related entity with portalAll filter.'
        );

        $notePortalResolver = $this->createMock(Note::class);
        $notePortalResolver->method('isInternal')->willReturn(false);
        $notePortalResolver->method('getType')->willReturn(Note::TYPE_POST);
        $notePortalResolver->method('getData')->willReturn((object) []);
        $notePortalResolver->method('getRelatedType')->willReturn('PortalResolverRestricted');
        $notePortalResolver->method('getRelatedId')->willReturn('hard-deleted-2');
        $notePortalResolver->method('getCreatedById')->willReturn('portal-u-1');

        $this->assertFalse(
            $checker->checkEntityRead($portalUser, $notePortalResolver, $scopeData),
            'QA #206 HIGH-1: AclPortal\\Note\\AccessChecker must fail closed on hard-deleted related entity with portalAccessControlFilterResolverClassName.'
        );
    }

    public function testNotificationRecordServiceRestrictedScopesIncludesAllAndPortalAllFilters(): void
    {
        $ref = new ReflectionClass(NotificationRecordService::class);
        /** @var NotificationRecordService $svc */
        $svc = $ref->newInstanceWithoutConstructor();

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')->willReturnCallback(static fn (string|array $path, mixed $default = null): mixed => match ($path) {
            'scopes' => [
                'InternalAllFiltered' => ['entity' => true],
                'PortalAllFiltered' => ['entity' => true],
            ],
            ['selectDefs', 'InternalAllFiltered', 'accessControlFilterClassNameMap'] => ['all' => 'App\\AllFilter'],
            ['selectDefs', 'InternalAllFiltered', 'accessControlFilterClassNameMap', 'all'] => 'App\\AllFilter',
            ['selectDefs', 'PortalAllFiltered', 'accessControlFilterClassNameMap'] => ['portalAll' => 'App\\PortalAllFilter'],
            ['selectDefs', 'PortalAllFiltered', 'accessControlFilterClassNameMap', 'portalAll'] => 'App\\PortalAllFilter',
            default => $default,
        });

        $rdbRepo = $this->createMock(RDBRepository::class);
        $em = $this->createMock(EntityManager::class);
        $em->method('hasRepository')->willReturn(true);
        $em->method('getRepository')->willReturn($rdbRepo);

        $ref->getProperty('metadata')->setValue($svc, $metadata);
        $ref->getProperty('entityManager')->setValue($svc, $em);

        // Internal regular user with LEVEL_ALL
        $internalAcl = $this->createMock(Acl::class);
        $internalAcl->method('checkAdmin')->willReturn(false);
        $internalAcl->method('checkScope')->willReturn(true);
        $internalAcl->method('getLevel')->willReturn(Table::LEVEL_ALL);

        $regularUser = $this->createMock(User::class);
        $regularUser->method('isSuperAdmin')->willReturn(false);
        $regularUser->method('isEffectiveAdmin')->willReturn(false);
        $regularUser->method('isPortal')->willReturn(false);

        $ref->getProperty('acl')->setValue($svc, $internalAcl);

        $method = new ReflectionMethod(NotificationRecordService::class, 'getRestrictedRelatedScopes');
        /** @var string[] $internalRestricted */
        $internalRestricted = $method->invoke($svc, $regularUser);

        $this->assertContains(
            'InternalAllFiltered',
            $internalRestricted,
            'QA #206 HIGH-3: getRestrictedRelatedScopes() must include LEVEL_ALL scopes restricted by accessControlFilterClassNameMap.all.'
        );

        // Portal user with LEVEL_ALL
        $portalAcl = $this->createMock(PortalAcl::class);
        $portalAcl->method('checkAdmin')->willReturn(false);
        $portalAcl->method('checkScope')->willReturn(true);
        $portalAcl->method('getLevel')->willReturn(Table::LEVEL_ALL);

        $portalUser = $this->createMock(User::class);
        $portalUser->method('isSuperAdmin')->willReturn(false);
        $portalUser->method('isEffectiveAdmin')->willReturn(false);
        $portalUser->method('isPortal')->willReturn(true);

        $ref->getProperty('acl')->setValue($svc, $portalAcl);

        /** @var string[] $portalRestricted */
        $portalRestricted = $method->invoke($svc, $portalUser);

        $this->assertContains(
            'PortalAllFiltered',
            $portalRestricted,
            'QA #206 HIGH-3: getRestrictedRelatedScopes() must include LEVEL_ALL scopes restricted by accessControlFilterClassNameMap.portalAll.'
        );
    }

    public function testUserRecordHookAfterUpdateUpdatesCacheTimestamp(): void
    {
        $afterCommitCbs = [];
        $tx = $this->createMock(TransactionManager::class);
        $tx->method('getLevel')->willReturn(1);
        $tx->method('addAfterCommitCallback')->willReturnCallback(static function (Closure $cb) use (&$afterCommitCbs): void {
            $afterCommitCbs[] = $cb;
        });

        $em = $this->createMock(EntityManager::class);
        $em->method('getTransactionManager')->willReturn($tx);

        $clearer = $this->createMock(AclCacheClearer::class);
        $clearer->expects($this->once())->method('clearForUser');

        $timestampUpdated = 0;
        $dataManager = $this->createMock(DataManager::class);
        $dataManager->method('updateCacheTimestamp')->willReturnCallback(static function () use (&$timestampUpdated): void {
            $timestampUpdated++;
        });

        $hook = new UserAfterUpdateHook($em, $clearer);
        $this->assertInstanceOf(
            DataManagerAware::class,
            $hook,
            'QA #206 HIGH-4c: RecordHooks\\User\\AfterUpdate must implement DataManagerAware to call updateCacheTimestamp().'
        );
        $hook->setDataManager($dataManager);

        $user = new User(User::ENTITY_TYPE, [
            'attributes' => [
                Attribute::ID => ['type' => Entity::ID],
                User::FIELD_TYPE => ['type' => Entity::VARCHAR],
                'rolesIds' => ['type' => Entity::JSON_ARRAY],
            ],
        ], $em, $this->createMock(OrmHelper::class));
        $user->set(Attribute::ID, 'u-208');
        $user->set(User::FIELD_TYPE, User::TYPE_REGULAR);
        $user->set('rolesIds', ['role-1']);
        $user->setAsFetched();
        $user->set('rolesIds', ['role-2']);

        $hook->process($user);
        $this->assertSame(0, $timestampUpdated, 'updateCacheTimestamp() must be deferred until afterCommit inside tx.');
        $this->assertCount(1, $afterCommitCbs);
        $afterCommitCbs[0]();
        $this->assertSame(1, $timestampUpdated, 'QA #206 HIGH-4c: RecordHooks\\User\\AfterUpdate must call DataManager::updateCacheTimestamp().');
    }

    public function testPipelineAndStageDeletedRestorersThrowConflictWhenTargetNotFoundInLockedRows(): void
    {
        $tx = $this->createMock(TransactionManager::class);
        $tx->method('run')->willReturnCallback(static fn (Closure $fn): mixed => $fn());

        $defaultRestorer = $this->createMock(DefaultRestorer::class);
        $defaultRestorer->expects($this->never())->method('restore');

        $moveService = $this->createMock(PipelineMoveService::class);
        $moveService->expects($this->never())->method('reOrder');

        $cacheClearer = $this->createMock(PipelineCacheClearer::class);

        // 1. PipelineStage: locked sibling list for P1 does NOT contain stage-1 (concurrently reparented to P2 or hard-deleted).
        $otherStage = $this->createMock(PipelineStage::class);
        $otherStage->method('getId')->willReturn('stage-other');
        $otherStage->method('get')->willReturnCallback(static fn (string $a): mixed => $a === Attribute::DELETED ? false : 0);

        $stageCloneSb = $this->createMock(RDBSelectBuilder::class);
        $stageCloneSb->method('find')->willReturn(new EntityCollection([$otherStage], PipelineStage::ENTITY_TYPE));

        $stageRepo = $this->createMock(RDBRepository::class);
        $stageRepo->method('clone')->willReturn($stageCloneSb);

        $parentPipeline = $this->createMock(Pipeline::class);
        $parentPipeline->method('getId')->willReturn('pipe-1');

        $parentSb = $this->createMock(RDBSelectBuilder::class);
        $parentSb->method('select')->willReturnSelf();
        $parentSb->method('where')->willReturnSelf();
        $parentSb->method('forUpdate')->willReturnSelf();
        $parentSb->method('findOne')->willReturn($parentPipeline);

        $pipeRepoForStage = $this->createMock(RDBRepository::class);
        $pipeRepoForStage->method('select')->willReturn($parentSb);

        $emStage = $this->createMock(EntityManager::class);
        $emStage->method('getTransactionManager')->willReturn($tx);
        $emStage->method('getRDBRepositoryByClass')->willReturnMap([
            [Pipeline::class, $pipeRepoForStage],
            [PipelineStage::class, $stageRepo],
        ]);

        $missingStage = $this->createMock(PipelineStage::class);
        $missingStage->method('getId')->willReturn('stage-reparented');
        $missingStage->method('get')->willReturnCallback(static fn (string $a): mixed => match ($a) {
            'pipelineId' => 'pipe-1',
            PipelineStage::FIELD_ORDER => 1,
            default => null,
        });

        $stageRestorer = new PipelineStageDeletedRestorer($defaultRestorer, $cacheClearer, $moveService);
        $stageRestorer->setEntityManager($emStage);

        $stageThrewConflict = false;
        try {
            $stageRestorer->restore($missingStage);
        } catch (Conflict) {
            $stageThrewConflict = true;
        }
        $this->assertTrue(
            $stageThrewConflict,
            'Auditor 432e74cc #2: PipelineStage\\DeletedRestorer must throw Conflict when target is missing from locked parent siblings.'
        );

        // 2. Pipeline: locked row scan does NOT contain pipe-deleted (concurrently hard-deleted).
        $otherPipe = $this->createMock(Pipeline::class);
        $otherPipe->method('getId')->willReturn('pipe-other');
        $otherPipe->method('get')->willReturnCallback(static fn (string $a): mixed => $a === Attribute::DELETED ? false : 0);

        $pipeCloneSb = $this->createMock(RDBSelectBuilder::class);
        $pipeCloneSb->method('find')->willReturn(new EntityCollection([$otherPipe], Pipeline::ENTITY_TYPE));

        $pipeRepo = $this->createMock(RDBRepository::class);
        $pipeRepo->method('clone')->willReturn($pipeCloneSb);

        $emPipe = $this->createMock(EntityManager::class);
        $emPipe->method('getTransactionManager')->willReturn($tx);
        $emPipe->method('getRDBRepositoryByClass')->with(Pipeline::class)->willReturn($pipeRepo);

        $missingPipe = $this->createMock(Pipeline::class);
        $missingPipe->method('getId')->willReturn('pipe-hard-deleted');
        $missingPipe->method('get')->willReturn(0);

        $pipeRestorer = new PipelineDeletedRestorer($defaultRestorer, $cacheClearer, $moveService);
        $pipeRestorer->setEntityManager($emPipe);

        $pipeThrewConflict = false;
        try {
            $pipeRestorer->restore($missingPipe);
        } catch (Conflict) {
            $pipeThrewConflict = true;
        }
        $this->assertTrue(
            $pipeThrewConflict,
            'Auditor 432e74cc #2: Pipeline\\DeletedRestorer must throw Conflict when target is missing from locked rows.'
        );
    }

    public function testAccountAndContactHooksRestoreInMemoryAndFetchedOnRollbackAndPreserveStagedEdits(): void
    {
        $contactDefs = [
            'attributes' => [
                Attribute::ID => ['type' => Entity::ID],
                Contact::ATTR_ACCOUNT_ID => ['type' => Entity::FOREIGN_ID],
                'accountName' => ['type' => Entity::FOREIGN],
                'accountsIds' => ['type' => Entity::JSON_ARRAY, 'notStorable' => true],
                'accountsNames' => ['type' => Entity::JSON_OBJECT, 'notStorable' => true],
                'accountsColumns' => ['type' => Entity::JSON_OBJECT, 'notStorable' => true],
            ],
            'relations' => [
                Contact::FIELD_ACCOUNT => ['type' => Entity::BELONGS_TO, 'entity' => Account::ENTITY_TYPE, 'key' => Contact::ATTR_ACCOUNT_ID],
                Contact::FIELD_ACCOUNTS => ['type' => Entity::MANY_MANY, 'entity' => Account::ENTITY_TYPE],
            ],
        ];

        $rollbackCbs = [];
        $tx = $this->createMock(TransactionManager::class);
        $tx->method('getLevel')->willReturn(1);
        $tx->method('addAfterRollbackCallback')->willReturnCallback(static function (Closure $cb) use (&$rollbackCbs): void {
            $rollbackCbs[] = $cb;
        });

        $nextRelSb = $this->createMock(RDBRelationSelectBuilder::class);
        $nextRelSb->method('select')->willReturnSelf();
        $nextRelSb->method('where')->willReturnSelf();
        $nextRelSb->method('order')->willReturnSelf();
        $nextRelSb->method('findOne')->willReturn(null);

        $relMock = $this->createMock(RDBRelation::class);
        $relMock->method('select')->willReturn($nextRelSb);

        $em = $this->createMock(EntityManager::class);
        $em->method('getTransactionManager')->willReturn($tx);
        $em->method('getRelation')->willReturn($relMock);

        $acc1 = $this->createMock(Account::class);
        $acc1->method('getId')->willReturn('acc-1');

        // 1. Account\Contacts::afterUnrelate(): staged unsaved accountsIds/accountsColumns edit MUST stay dirty,
        //    and rollback MUST restore exact pre-hook values & fetched snapshots!
        $contact1 = new Contact(Contact::ENTITY_TYPE, $contactDefs, $em, $this->createMock(OrmHelper::class));
        $contact1->set(Attribute::ID, 'c-1');
        $contact1->set(Contact::ATTR_ACCOUNT_ID, 'acc-1');
        $contact1->set('accountName', 'Account One');
        $contact1->set('accountsIds', ['acc-1', 'acc-2']);
        $contact1->set('accountsNames', (object) ['acc-1' => 'Account One', 'acc-2' => 'Account Two']);
        $contact1->set('accountsColumns', (object) ['acc-1' => (object) ['role' => 'CEO'], 'acc-2' => (object) ['role' => 'VP']]);
        $contact1->setAsFetched();
        // Caller stages unsaved addition of acc-3 BEFORE unrelating acc-1:
        $contact1->set('accountsIds', ['acc-1', 'acc-2', 'acc-3']);
        $contact1->set('accountsColumns', (object) [
            'acc-1' => (object) ['role' => 'CEO'],
            'acc-2' => (object) ['role' => 'VP'],
            'acc-3' => (object) ['role' => 'Advisor'],
        ]);

        $accountHook = new AccountContactsHook($em);
        $accountHook->afterUnrelate($acc1, 'contacts', $contact1, UnrelateOptions::fromAssoc([]));

        $this->assertNull($contact1->get(Contact::ATTR_ACCOUNT_ID));
        $this->assertSame(['acc-2', 'acc-3'], $contact1->get('accountsIds'));
        $this->assertSame(
            ['acc-2'],
            $contact1->getFetched('accountsIds'),
            'Auditor 432e74cc #3: pruneInMemoryAccountLink() must prune fetched independently so caller-staged acc-3 is NOT silently marked fetched!'
        );
        $this->assertTrue(
            $contact1->isAttributeChanged('accountsIds'),
            'Caller-staged accountsIds addition (acc-3) must remain dirty after unrelate.'
        );
        $this->assertFalse(
            property_exists($contact1->getFetched('accountsColumns'), 'acc-3'),
            'Caller-staged accountsColumns edit (acc-3) must NOT be copied into fetched.'
        );
        $this->assertNotEmpty(
            $rollbackCbs,
            'Auditor 432e74cc #3 / QA #206 MEDIUM-1: Account\\Contacts::afterUnrelate() must register addAfterRollbackCallback() in active tx.'
        );

        foreach ($rollbackCbs as $cb) {
            $cb();
        }
        $rollbackCbs = [];

        $this->assertSame('acc-1', $contact1->get(Contact::ATTR_ACCOUNT_ID), 'Rollback must restore Contact.accountId.');
        $this->assertSame('Account One', $contact1->get('accountName'), 'Rollback must restore Contact.accountName.');
        $this->assertSame(['acc-1', 'acc-2', 'acc-3'], $contact1->get('accountsIds'), 'Rollback must restore staged accountsIds.');
        $this->assertSame(['acc-1', 'acc-2'], $contact1->getFetched('accountsIds'), 'Rollback must restore fetched accountsIds.');

        // 2. Contact\Accounts::afterUnrelate(): outside tx, exception during saveEntity() must restore in-memory state.
        $txZero = $this->createMock(TransactionManager::class);
        $txZero->method('getLevel')->willReturn(0);
        $emFailSave = $this->createMock(EntityManager::class);
        $emFailSave->method('getTransactionManager')->willReturn($txZero);
        $emFailSave->method('getRelation')->willReturn($relMock);
        $emFailSave->method('saveEntity')->willThrowException(new RuntimeException('DB save failure'));

        $contact2 = new Contact(Contact::ENTITY_TYPE, $contactDefs, $emFailSave, $this->createMock(OrmHelper::class));
        $contact2->set(Attribute::ID, 'c-2');
        $contact2->set(Contact::ATTR_ACCOUNT_ID, 'acc-1');
        $contact2->set('accountName', 'Account One');
        $contact2->set('accountsIds', ['acc-1']);
        $contact2->setAsFetched();

        $contactHookFail = new ContactAccountsHook($emFailSave);
        $threw = false;
        try {
            $contactHookFail->afterUnrelate($contact2, Contact::FIELD_ACCOUNTS, $acc1, UnrelateOptions::fromAssoc([]));
        } catch (RuntimeException) {
            $threw = true;
        }
        $this->assertTrue($threw);
        $this->assertSame('acc-1', $contact2->get(Contact::ATTR_ACCOUNT_ID), 'Failed save outside tx must restore Contact.accountId.');
        $this->assertSame(['acc-1'], $contact2->get('accountsIds'), 'Failed save outside tx must restore Contact.accountsIds.');
        $this->assertSame(['acc-1'], $contact2->getFetched('accountsIds'), 'Failed save outside tx must restore fetched accountsIds.');

        // 2b. Wave #208 R1 Blocker: Failed saveEntity() INSIDE an active outer tx / nested savepoint (level > 0)
        //     must restore immediately in catch AND guard against double-restoration if outer tx rolls back later.
        $nestedRollbackCbs = [];
        $txNested = $this->createMock(TransactionManager::class);
        $txNested->method('getLevel')->willReturn(1);
        $txNested->method('addAfterRollbackCallback')->willReturnCallback(static function (Closure $cb) use (&$nestedRollbackCbs): void {
            $nestedRollbackCbs[] = $cb;
        });

        $emFailInTx = $this->createMock(EntityManager::class);
        $emFailInTx->method('getTransactionManager')->willReturn($txNested);
        $emFailInTx->method('getRelation')->willReturn($relMock);
        $emFailInTx->method('saveEntity')->willThrowException(new RuntimeException('Savepoint failure inside active tx'));

        $contact2b = new Contact(Contact::ENTITY_TYPE, $contactDefs, $emFailInTx, $this->createMock(OrmHelper::class));
        $contact2b->set(Attribute::ID, 'c-2b');
        $contact2b->set(Contact::ATTR_ACCOUNT_ID, 'acc-1');
        $contact2b->set('accountName', 'Account One');
        $contact2b->set('accountsIds', ['acc-1']);
        $contact2b->setAsFetched();

        $threwInTx = false;
        try {
            (new AccountContactsHook($emFailInTx))->afterUnrelate($acc1, 'contacts', $contact2b, UnrelateOptions::fromAssoc([]));
        } catch (RuntimeException) {
            $threwInTx = true;
        }
        $this->assertTrue($threwInTx);
        $this->assertSame(
            'acc-1',
            $contact2b->get(Contact::ATTR_ACCOUNT_ID),
            'Wave #208 R1 Blocker: Failed saveEntity() inside active tx (level > 0) must immediately restore Contact.accountId in catch.'
        );
        $this->assertSame(['acc-1'], $contact2b->get('accountsIds'));
        $this->assertSame(['acc-1'], $contact2b->getFetched('accountsIds'));

        // Outer transaction rollback must idempotently restore pre-tx S0 even after catch() already restored S0
        // (matching RDBRepository::createEntityRollbackCallback() LIFO semantics so S0 wins over any inner S1 callback).
        $contact2b->set(Contact::ATTR_ACCOUNT_ID, 'acc-uncommitted');
        foreach (array_reverse($nestedRollbackCbs) as $cb) {
            $cb();
        }
        $this->assertSame(
            'acc-1',
            $contact2b->get(Contact::ATTR_ACCOUNT_ID),
            'Wave #213 LIFO Rollback: Idempotent outer rollback restores pre-tx S0 when outer transaction rolls back.'
        );

        // 3. QA #206 MEDIUM-1: Contact\Accounts::afterRelate() must NOT trust stale soft-deleted primary accountId
        //    (even when cached accountName is present so getAccount() is non-null).
        $relatedPrimary = null;
        $accountRel = $this->createMock(RDBRelation::class);
        $accountRel->method('findOne')->willReturn(null);
        $accountRel->method('relate')->willReturnCallback(static function (Entity $e) use (&$relatedPrimary): void {
            $relatedPrimary = $e->getId();
        });

        $emRelate = $this->createMock(EntityManager::class);
        $emRelate->method('getEntityById')->willReturnCallback(
            static fn (string $type, string $id): ?Entity => null // stale-deleted-acc is soft-deleted!
        );
        $emRelate->method('getRelation')->with($this->anything(), Contact::FIELD_ACCOUNT)->willReturn($accountRel);

        $contactWithStalePrimary = new Contact(Contact::ENTITY_TYPE, $contactDefs, $emRelate, $this->createMock(OrmHelper::class));
        $contactWithStalePrimary->set(Attribute::ID, 'c-3');
        $contactWithStalePrimary->set(Contact::ATTR_ACCOUNT_ID, 'stale-deleted-acc');
        $contactWithStalePrimary->set('accountName', 'Stale Deleted Account');
        $contactWithStalePrimary->setAsFetched();

        $newActiveAcc = $this->createMock(Account::class);
        $newActiveAcc->method('getId')->willReturn('acc-active-new');

        $contactHookRelate = new ContactAccountsHook($emRelate);
        $contactHookRelate->afterRelate($contactWithStalePrimary, Contact::FIELD_ACCOUNTS, $newActiveAcc, [], RelateOptions::fromAssoc([]));

        $this->assertSame(
            'acc-active-new',
            $relatedPrimary,
            'QA #206 MEDIUM-1: Contact\\Accounts::afterRelate() must verify DB active existence of current primary instead of trusting cached getAccount().'
        );
    }

    public function testTeamAndUserClearAclCacheAlwaysExecuteConditionalUpdateAndGateInMemoryByRowCount(): void
    {
        $userDefs = [
            'attributes' => [
                Attribute::ID => ['type' => Entity::ID],
                'defaultTeamId' => ['type' => Entity::FOREIGN_ID],
                'defaultTeamName' => ['type' => Entity::FOREIGN],
            ],
        ];

        $team = $this->createMock(Team::class);
        $team->method('getId')->willReturn('team-1');

        // 1. Stale in-memory defaultTeamId='team-stale' MUST STILL execute conditional SQL UPDATE (never skipped!).
        $executed = [];
        $sthZero = $this->createMock(PDOStatement::class);
        $sthZero->method('rowCount')->willReturn(0);

        $executorZero = $this->createMock(QueryExecutor::class);
        $executorZero->method('execute')->willReturnCallback(static function (Update $q) use (&$executed, $sthZero): PDOStatement {
            $executed[] = $q;

            return $sthZero;
        });

        $txZero = $this->createMock(TransactionManager::class);
        $txZero->method('getLevel')->willReturn(0);

        $emZero = $this->createMock(EntityManager::class);
        $emZero->method('getQueryBuilder')->willReturn(new QueryBuilder());
        $emZero->method('getQueryExecutor')->willReturn($executorZero);
        $emZero->method('getTransactionManager')->willReturn($txZero);

        $staleUser = new User(User::ENTITY_TYPE, $userDefs, $emZero, $this->createMock(OrmHelper::class));
        $staleUser->set(Attribute::ID, 'u-stale');
        $staleUser->set('defaultTeamId', 'team-other');
        $staleUser->set('defaultTeamName', 'Other Team');
        $staleUser->setAsFetched();

        $teamHookZero = new TeamClearAclCache($this->createMock(AclCacheClearer::class), $this->createMock(DataManager::class));
        $teamHookZero->setEntityManager($emZero);
        $teamHookZero->afterUnrelate($team, 'users', $staleUser, UnrelateOptions::fromAssoc([]));

        $this->assertCount(
            1,
            $executed,
            'Auditor 432e74cc #4: Team\\ClearAclCache must execute conditional UPDATE even when in-memory defaultTeamId differs from unrelated team.'
        );
        $this->assertSame('team-other', $staleUser->get('defaultTeamId'));

        // 2. When rowCount() === 0 (DB concurrently switched defaultTeamId), in-memory matching defaultTeamId MUST NOT be clobbered!
        $concurrentUser = new User(User::ENTITY_TYPE, $userDefs, $emZero, $this->createMock(OrmHelper::class));
        $concurrentUser->set(Attribute::ID, 'u-conc');
        $concurrentUser->set('defaultTeamId', 'team-1');
        $concurrentUser->set('defaultTeamName', 'Team One');
        $concurrentUser->setAsFetched();

        $userHookZero = new UserClearAclCache($this->createMock(AclCacheClearer::class), $this->createMock(DataManager::class));
        $userHookZero->setEntityManager($emZero);
        $userHookZero->afterUnrelate($concurrentUser, 'teams', $team, UnrelateOptions::fromAssoc([]));

        $this->assertSame(
            'team-1',
            $concurrentUser->get('defaultTeamId'),
            'Auditor 432e74cc #4: When conditional UPDATE affects 0 rows, in-memory defaultTeamId must NOT be clobbered.'
        );

        // 3. When rowCount() === 1 inside tx: BOTH set() AND setFetched() are cleared (zero phantom dirty attribute),
        //    and rollback restores BOTH set() AND setFetched()!
        $sthOne = $this->createMock(PDOStatement::class);
        $sthOne->method('rowCount')->willReturn(1);

        $executorOne = $this->createMock(QueryExecutor::class);
        $executorOne->method('execute')->willReturn($sthOne);

        $rollbackCbs = [];
        $txActive = $this->createMock(TransactionManager::class);
        $txActive->method('getLevel')->willReturn(1);
        $txActive->method('addAfterCommitCallback');
        $txActive->method('addAfterRollbackCallback')->willReturnCallback(static function (Closure $cb) use (&$rollbackCbs): void {
            $rollbackCbs[] = $cb;
        });

        $emOne = $this->createMock(EntityManager::class);
        $emOne->method('getQueryBuilder')->willReturn(new QueryBuilder());
        $emOne->method('getQueryExecutor')->willReturn($executorOne);
        $emOne->method('getTransactionManager')->willReturn($txActive);

        $matchedUser = new User(User::ENTITY_TYPE, $userDefs, $emOne, $this->createMock(OrmHelper::class));
        $matchedUser->set(Attribute::ID, 'u-matched');
        $matchedUser->set('defaultTeamId', 'team-1');
        $matchedUser->set('defaultTeamName', 'Team One');
        $matchedUser->setAsFetched();

        $userHookOne = new UserClearAclCache($this->createMock(AclCacheClearer::class), $this->createMock(DataManager::class));
        $userHookOne->setEntityManager($emOne);
        $userHookOne->afterUnrelate($matchedUser, 'teams', $team, UnrelateOptions::fromAssoc([]));

        $this->assertNull($matchedUser->get('defaultTeamId'));
        $this->assertNull($matchedUser->getFetched('defaultTeamId'), 'Auditor 432e74cc #4: Fetched defaultTeamId must sync to null when rowCount() > 0.');
        $this->assertFalse(
            $matchedUser->isAttributeChanged('defaultTeamId'),
            'Auditor 432e74cc #4: Syncing setFetched() must avoid leaving phantom dirty defaultTeamId.'
        );
        $this->assertCount(1, $rollbackCbs);
        $rollbackCbs[0]();
        $this->assertSame('team-1', $matchedUser->get('defaultTeamId'));
        $this->assertSame('team-1', $matchedUser->getFetched('defaultTeamId'), 'Rollback must restore fetched defaultTeamId.');
        $this->assertSame('Team One', $matchedUser->get('defaultTeamName'));
        $this->assertSame('Team One', $matchedUser->getFetched('defaultTeamName'));
    }
}
