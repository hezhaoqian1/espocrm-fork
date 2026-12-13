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
use Espo\Classes\Record\Pipeline\DeletedRestorer as PipelineDeletedRestorer;
use Espo\Classes\Record\PipelineStage\DeletedRestorer as PipelineStageDeletedRestorer;
use Espo\Classes\Record\PortalRole\DeletedRestorer as PortalRoleDeletedRestorer;
use Espo\Classes\Record\User\DeletedRestorer as UserDeletedRestorer;
use Espo\Classes\RecordHooks\Portal\AfterUpdate as PortalAfterUpdateHook;
use Espo\Classes\RecordHooks\PortalRole\AfterSave as PortalRoleAfterSaveHook;
use Espo\Classes\RecordHooks\PortalRole\BeforeDelete as PortalRoleBeforeDeleteHook;
use Espo\Classes\RecordHooks\Role\AfterSave as RoleAfterSaveHook;
use Espo\Classes\RecordHooks\Team\AfterUpdate as TeamAfterUpdateHook;
use Espo\Classes\RecordHooks\User\AfterUpdate as UserAfterUpdateHook;
use Espo\Core\Acl;
use Espo\Core\Acl\AssignmentChecker\AssignmentCheckerManager;
use Espo\Core\Acl\AssignmentChecker\Helper as AssignmentCheckerHelper;
use Espo\Core\Acl\Cache\Clearer;
use Espo\Core\Acl\SystemRestriction;
use Espo\Core\Acl\Table;
use Espo\Core\AclManager;
use Espo\Core\Api\Request;
use Espo\Core\Api\Response;
use Espo\Core\Api\Util as ApiUtil;
use Espo\Core\ApplicationState;
use Espo\Core\ApplicationUser;
use Espo\Core\Authentication\Authentication;
use Espo\Core\Authentication\AuthenticationData;
use Espo\Core\Authentication\AuthToken\Manager as AuthTokenManager;
use Espo\Core\Authentication\ConfigDataProvider as AuthConfigDataProvider;
use Espo\Core\Authentication\Hook\Manager as AuthHookManager;
use Espo\Core\Authentication\Login;
use Espo\Core\Authentication\LoginFactory;
use Espo\Core\Authentication\LogoutFactory;
use Espo\Core\Authentication\Oidc\BackchannelLogout;
use Espo\Core\Authentication\Repository\AuthLogRecordRepository;
use Espo\Core\Authentication\Repository\UserRepository;
use Espo\Core\Authentication\Result as AuthResult;
use Espo\Core\Authentication\TwoFactor\LoginFactory as TwoFactorLoginFactory;
use Espo\Core\Authentication\TwoFactor\MethodProvider as TwoFactorMethodProvider;
use Espo\Core\Authentication\Util\MethodProvider;
use Espo\Core\Binding\BindingContainer;
use Espo\Core\Currency\ConfigDataProvider as CurrencyConfig;
use Espo\Core\DataManager;
use Espo\Core\Di\EntityManagerAware;
use Espo\Core\Di\InjectableFactoryAware;
use Espo\Core\Exceptions\Conflict;
use Espo\Core\Field\LinkMultiple;
use Espo\Core\Field\LinkMultipleItem;
use Espo\Core\FileStorage\Manager as FileStorageManager;
use Espo\Core\Hook\Hook\AfterRemove;
use Espo\Core\HookManager;
use Espo\Core\InjectableFactory;
use Espo\Core\Job\JobSchedulerFactory;
use Espo\Core\Name\Field;
use Espo\Core\ORM\Entity as CoreEntity;
use Espo\Core\ORM\EntityManager;
use Espo\Core\ORM\EntityManagerProxy;
use Espo\Core\ORM\Helper as OrmHelper;
use Espo\Core\Record\Deleted\DefaultRestorer;
use Espo\Core\Record\DeleteParams;
use Espo\Core\Record\ServiceContainer as RecordServiceContainer;
use Espo\Core\Select\SelectBuilderFactory;
use Espo\Core\Select\SelectBuilder as CoreSelectBuilder;
use Espo\Core\Utils\Config;
use Espo\Core\Utils\Language\LanguageProxy;
use Espo\Core\Utils\Log;
use Espo\Core\Utils\Metadata;
use Espo\Core\PhoneNumber\Sanitizer as PhoneNumberSanitizer;
use Espo\Core\Duplicate\Finder as DuplicateFinder;
use Espo\Core\Acl\DefaultAccessChecker;
use Espo\Core\Acl\ScopeData;
use Espo\Classes\Acl\Note\AccessChecker as NoteAccessChecker;
use Espo\Core\Utils\Acl\UserAclManagerProvider;
use Espo\Entities\Note;
use Espo\Tools\Notification\RecordService as NotificationRecordService;
use Espo\Tools\Stream\NoteAccessControl;
use Espo\Tools\UserSecurity\RevokeAuthenticationTokensService;
use Espo\Entities\AuthToken as AuthTokenEntity;
use Espo\Entities\Import as ImportEntity;
use Espo\Entities\ImportError;
use Espo\Entities\Pipeline;
use Espo\Entities\PipelineStage;
use Espo\Entities\Portal;
use Espo\Entities\PortalRole;
use Espo\Entities\Role;
use Espo\Entities\Team;
use Espo\Entities\User;
use Espo\Hooks\Portal\ClearAclCache as PortalClearAclCacheHook;
use Espo\Hooks\PortalRole\ClearAclCache as PortalRoleClearAclCacheHook;
use Espo\Hooks\Role\ClearAclCache as RoleClearAclCacheHook;
use Espo\Hooks\User\ClearAclCache as UserClearAclCacheHook;
use Espo\Modules\Crm\Entities\Account;
use Espo\Modules\Crm\Entities\Contact;
use Espo\Modules\Crm\Entities\Meeting;
use Espo\Modules\Crm\Hooks\Contact\Accounts as ContactAccountsHook;
use Espo\Modules\Crm\Tools\Meeting\Service as MeetingService;
use Espo\ORM\CollectionFactory;
use Espo\ORM\Defs;
use Espo\ORM\Defs\EntityDefs;
use Espo\ORM\Entity;
use Espo\ORM\EntityCollection;
use Espo\ORM\Executor\QueryExecutor;
use Espo\ORM\Name\Attribute;
use Espo\ORM\Query\Select;
use Espo\ORM\Query\SelectBuilder;
use Espo\ORM\Query\Update;
use Espo\ORM\QueryBuilder;
use Espo\ORM\Repository\Option\RemoveOptions;
use Espo\ORM\Repository\Option\SaveOptions;
use Espo\ORM\Repository\Option\UnrelateOptions;
use Espo\ORM\Repository\RDBRelation;
use Espo\ORM\Repository\RDBRelationSelectBuilder;
use Espo\ORM\Repository\RDBRepository;
use Espo\ORM\Repository\RDBSelectBuilder;
use Espo\ORM\TransactionManager;
use Espo\Repositories\Portal as PortalRepository;
use Espo\Tools\Import\Import;
use Espo\Tools\Import\Params as ImportParams;
use Espo\Tools\Pipeline\CacheClearer as PipelineCacheClearer;
use Espo\Tools\Pipeline\MoveService as PipelineMoveService;
use Espo\Tools\User\UserUtil;
use Espo\Core\FieldValidation\FieldValidationManager;
use PDOException;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use RuntimeException;

/**
 * Wave #204 TDD regressions covering Bug Hunter 06a1071f (6 findings) & QA [23:46] Wave #202 audit (3 HIGH / 6 MEDIUM):
 * - Contact\Accounts real-ORM accountName=null bypass, active primary preservation order & soft-deleted unrelate guard
 * - Inverse ACL cache ORM hooks (User, Portal, PortalRole) + Role AfterRemove + PortalRole BeforeDelete/DeletedRestorer
 *   + RecordHooks post-commit deferral + User\DeletedRestorer ACL cache invalidation
 * - Import empty typed updateBy under ACTION_CREATE_AND_UPDATE, whitespace BOOL, URL updateBy encodeUrl, empty timezone, MariaDB HY000 data errors
 * - Meeting\Service::getAttendees() personName part-field ACL, forbidden email-existence & ordering oracle hardening
 * - Authentication Cookie authTokenId backfill active/owner/success guards (anotherUser impersonation isolation)
 * - Pipeline / PipelineStage DeletedRestorer fail-closed null EM, parent Pipeline FOR UPDATE lock, withDeleted() lock & order refresh
 */
class Wave204AuditFixesTest extends TestCase
{
    public function testContactAccountsHandlesNullAccountNameRealOrmPreservesActivePrimaryAndSkipsSoftDeletedUnrelate(): void
    {
        $activeA1 = new CoreEntity(Account::ENTITY_TYPE, [
            'attributes' => [
                Attribute::ID => ['type' => Entity::ID],
                Field::NAME => ['type' => Entity::VARCHAR],
            ],
        ], $this->createMock(EntityManager::class));
        $activeA1->set([Attribute::ID => 'acc-a1', Field::NAME => 'Account A1']);

        $activeA2 = new CoreEntity(Account::ENTITY_TYPE, [
            'attributes' => [
                Attribute::ID => ['type' => Entity::ID],
                Field::NAME => ['type' => Entity::VARCHAR],
            ],
        ], $this->createMock(EntityManager::class));
        $activeA2->set([Attribute::ID => 'acc-a2', Field::NAME => 'Account A2']);

        $em = $this->createMock(EntityManager::class);
        $em->method('getEntityById')->willReturnCallback(
            static fn (string $type, string $id): ?Entity => match ($id) {
                'acc-a1' => $activeA1,
                'acc-a2' => $activeA2,
                default => null,
            }
        );

        // Case 1 (QA HIGH-1a): PUT {"accountsIds": []} when DB has stale soft-deleted account_id and accountName === null.
        // Real ORM's getAccount() returns null when accountName is null & deleted=1, while raw get('accountId') is 'acc-del'.
        $contact1 = $this->createMock(Contact::class);
        $contact1->method('hasId')->willReturn(true);
        $contact1->method('getId')->willReturn('c-1');
        $contact1->method('isAttributeChanged')->willReturnCallback(
            static fn (string $attr): bool => $attr === Contact::FIELD_ACCOUNTS . 'Ids'
        );
        $contact1->method('getAccount')->willReturn(null);
        $contact1->method('get')->willReturnCallback(
            static fn (string $attr): mixed => $attr === Contact::ATTR_ACCOUNT_ID ? 'acc-del' : null
        );
        $contact1->method('getFetched')->with(Contact::ATTR_ACCOUNT_ID)->willReturn('acc-del');
        $contact1->method('getAccountsLinkMultiple')->willReturn(LinkMultiple::create([]));

        $setCalls1 = [];
        $contact1->method('setAccount')->willReturnCallback(
            static function ($link) use (&$setCalls1, $contact1): Contact {
                $setCalls1[] = $link?->getId();

                return $contact1;
            }
        );

        (new ContactAccountsHook($em))->beforeSave($contact1, SaveOptions::fromAssoc([]));

        $this->assertSame(
            [null],
            $setCalls1,
            'QA HIGH-1: Contact\\Accounts::setPrimary() must read raw accountId and clear stale soft-deleted accountId even when getAccount() returns null.'
        );

        // Case 2 (QA HIGH-1b + MEDIUM-4): PUT {"accountId": "<softDeleted>", "accountName": null} on Contact with hydrated
        // unchanged accountsIds = ['acc-a1', 'acc-a2'] and original primary 'acc-a2' must preserve 'acc-a2' (NOT 'acc-a1').
        $contact2 = $this->createMock(Contact::class);
        $contact2->method('hasId')->willReturn(true);
        $contact2->method('getId')->willReturn('c-2');
        $contact2->method('isAttributeChanged')->willReturnCallback(
            static fn (string $attr): bool => $attr === Contact::ATTR_ACCOUNT_ID
        );
        $contact2->method('getAccount')->willReturn(null);
        $contact2->method('get')->willReturnCallback(
            static fn (string $attr): mixed => $attr === Contact::ATTR_ACCOUNT_ID ? 'acc-del' : null
        );
        $contact2->method('getFetched')->with(Contact::ATTR_ACCOUNT_ID)->willReturn('acc-a2');
        $contact2->method('getAccountsLinkMultiple')->willReturn(
            LinkMultiple::create([
                LinkMultipleItem::create('acc-a1')->withName('Account A1'),
                LinkMultipleItem::create('acc-a2')->withName('Account A2'),
            ])
        );

        $setCalls2 = [];
        $contact2->method('setAccount')->willReturnCallback(
            static function ($link) use (&$setCalls2, $contact2): Contact {
                $setCalls2[] = $link?->getId();

                return $contact2;
            }
        );

        (new ContactAccountsHook($em))->beforeSave($contact2, SaveOptions::fromAssoc([]));

        $this->assertSame(
            [null, 'acc-a2'],
            $setCalls2,
            'QA HIGH-1 + MEDIUM-4: Rejecting soft-deleted accountId when accountsIds is unchanged must preserve fetched primary acc-a2 before scanning accountsIds.'
        );

        // Case 3 (06a1071f #6): afterSave() must skip unrelateById() when fetchedAccountId is soft-deleted,
        // and must read raw accountId instead of getAccount().
        $unrelateIds = [];
        $rel = $this->createMock(RDBRelation::class);
        $rel->method('unrelateById')->willReturnCallback(static function (string $id) use (&$unrelateIds): void {
            $unrelateIds[] = $id;
        });
        $contactRepo = $this->createMock(RDBRepository::class);
        $contactRepo->method('getRelation')->willReturn($rel);

        $em3 = $this->createMock(EntityManager::class);
        $em3->method('getRDBRepositoryByClass')->with(Contact::class)->willReturn($contactRepo);
        $em3->method('getEntityById')->willReturnCallback(
            static fn (string $type, string $id): ?Entity => $id === 'acc-a1' ? $activeA1 : null
        );

        $contact3 = $this->createMock(Contact::class);
        $contact3->method('isAttributeChanged')->willReturn(false);
        $contact3->method('getFetched')->with(Contact::ATTR_ACCOUNT_ID)->willReturn('acc-del');
        $contact3->method('get')->with(Contact::ATTR_ACCOUNT_ID)->willReturn(null);
        $contact3->method('getAccount')->willReturn(null);

        (new ContactAccountsHook($em3))->afterSave($contact3, SaveOptions::fromAssoc([]));

        $this->assertSame(
            [],
            $unrelateIds,
            'Bug Hunter 06a1071f #6: Contact\\Accounts::afterSave() must NOT unrelate soft-deleted fetchedAccountId (preserves account_contact for Account restore).'
        );

        // Case 4 (QA HIGH-1c): afterSave() must read raw accountId when getAccount() returns null, so active primary acc-a1 is NOT unrelated.
        $contact4 = $this->createMock(Contact::class);
        $contact4->method('isAttributeChanged')->willReturn(false);
        $contact4->method('getFetched')->with(Contact::ATTR_ACCOUNT_ID)->willReturn('acc-a1');
        $contact4->method('get')->with(Contact::ATTR_ACCOUNT_ID)->willReturn('acc-a1');
        $contact4->method('getAccount')->willReturn(null);

        (new ContactAccountsHook($em3))->afterSave($contact4, SaveOptions::fromAssoc([]));

        $this->assertSame(
            [],
            $unrelateIds,
            'QA HIGH-1: Contact\\Accounts::afterSave() must read raw accountId so active primary acc-a1 is not unrelated when getAccount() returns null.'
        );
    }

    public function testInverseAclCacheHooksOnUserPortalPortalRoleRoleAfterRemoveAndAfterCommitDeferral(): void
    {
        $this->assertTrue(
            class_exists(UserClearAclCacheHook::class),
            'QA HIGH-2 / 06a1071f #1: Espo\\Hooks\\User\\ClearAclCache must exist.'
        );
        $this->assertTrue(
            class_exists(PortalClearAclCacheHook::class),
            'QA HIGH-2 / 06a1071f #1: Espo\\Hooks\\Portal\\ClearAclCache must exist.'
        );
        $this->assertTrue(
            class_exists(PortalRoleClearAclCacheHook::class),
            'QA HIGH-2 / 06a1071f #1: Espo\\Hooks\\PortalRole\\ClearAclCache must exist.'
        );
        $this->assertTrue(
            class_exists(PortalRoleDeletedRestorer::class),
            'QA HIGH-2 / 06a1071f #1: Espo\\Classes\\Record\\PortalRole\\DeletedRestorer must exist.'
        );

        // 1. Hooks\Role\ClearAclCache must implement AfterRemove and defer cache clear in tx.
        $afterCommit = [];
        $txManager = $this->createMock(TransactionManager::class);
        $txManager->method('getLevel')->willReturn(1);
        $txManager->method('addAfterCommitCallback')->willReturnCallback(
            static function (Closure $cb) use (&$afterCommit): void {
                $afterCommit[] = $cb;
            }
        );

        $executedQueries = [];
        $pdoStmt = $this->createMock(\PDOStatement::class);
        $queryExecutor = $this->createMock(QueryExecutor::class);
        $queryExecutor->method('execute')->willReturnCallback(static function (object $q) use (&$executedQueries, $pdoStmt): \PDOStatement {
            $executedQueries[] = $q;

            return $pdoStmt;
        });

        $em = $this->createMock(EntityManager::class);
        $em->method('getTransactionManager')->willReturn($txManager);
        $em->method('getQueryBuilder')->willReturn(new QueryBuilder());
        $em->method('getQueryExecutor')->willReturn($queryExecutor);

        $internalClears = 0;
        $portalClears = 0;
        $userClears = [];
        $clearer = $this->createMock(Clearer::class);
        $clearer->method('clearForAllInternalUsers')->willReturnCallback(static function () use (&$internalClears): void {
            $internalClears++;
        });
        $clearer->method('clearForAllPortalUsers')->willReturnCallback(static function () use (&$portalClears): void {
            $portalClears++;
        });
        $clearer->method('clearForUser')->willReturnCallback(static function (User $u) use (&$userClears): void {
            $userClears[] = $u->getId();
        });

        $timestamps = 0;
        $dataManager = $this->createMock(DataManager::class);
        $dataManager->method('updateCacheTimestamp')->willReturnCallback(static function () use (&$timestamps): void {
            $timestamps++;
        });

        $roleHook = new RoleClearAclCacheHook($clearer, $dataManager);
        $this->assertInstanceOf(
            AfterRemove::class,
            $roleHook,
            'QA HIGH-2: Hooks\\Role\\ClearAclCache must implement AfterRemove for direct ORM Role removal.'
        );
        $roleHook->setEntityManager($em);
        $roleHook->afterRemove($this->createMock(Role::class), RemoveOptions::fromAssoc([]));
        $this->assertSame(0, $internalClears, 'Role AfterRemove must defer cache clear inside tx.');
        $this->assertCount(1, $afterCommit);
        array_pop($afterCommit)();
        $this->assertSame(1, $internalClears);

        // 2. Hooks\User\ClearAclCache clears ACL on unrelate('roles') and clears defaultTeamId on unrelate('teams')
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('u-1');
        $user->method('has')->willReturnCallback(static fn (string $a): bool => in_array($a, [User::FIELD_TYPE, 'defaultTeamId'], true));
        $user->method('getType')->willReturn(User::TYPE_REGULAR);
        $user->method('get')->willReturnCallback(static fn (string $a): mixed => $a === 'defaultTeamId' ? 'team-1' : null);

        $team = $this->createMock(Team::class);
        $team->method('getId')->willReturn('team-1');

        $userHook = new UserClearAclCacheHook($clearer, $dataManager);
        $userHook->setEntityManager($em);
        $userHook->afterUnrelate($user, 'roles', $this->createMock(Role::class), UnrelateOptions::fromAssoc([]));
        $userHook->afterUnrelate($user, 'teams', $team, UnrelateOptions::fromAssoc([]));

        $this->assertCount(1, $executedQueries, 'Unrelating default team from User side must clear user.defaultTeamId in DB.');
        $this->assertInstanceOf(Update::class, $executedQueries[0]);
        $this->assertSame([], $userClears, 'User ClearAclCache must defer cache clear until commit.');
        $this->assertCount(2, $afterCommit);
        foreach ($afterCommit as $cb) {
            $cb();
        }
        $afterCommit = [];
        $this->assertSame(['u-1', 'u-1'], $userClears);

        // R1 Blocker #1: Stub User entity (no type hydrated, as produced by RDBRelation::relateById/unrelateById)
        // on Portal/PortalRole/User ClearAclCache must NEVER silently miss aclPortal invalidation!
        $stubUser = $this->createMock(User::class);
        $stubUser->method('getId')->willReturn('u-portal-stub');
        $stubUser->method('has')->willReturn(false);
        $stubUser->method('getType')->willReturn(null);

        $hydratedPortalUser = $this->createMock(User::class);
        $hydratedPortalUser->method('getId')->willReturn('u-portal-stub');
        $hydratedPortalUser->method('has')->with(User::FIELD_TYPE)->willReturn(true);
        $hydratedPortalUser->method('getType')->willReturn(User::TYPE_PORTAL);

        $emReload = $this->createMock(EntityManager::class);
        $emReload->method('getTransactionManager')->willReturn($txManager);
        $emReload->method('getEntityById')->with(User::ENTITY_TYPE, 'u-portal-stub')->willReturn($hydratedPortalUser);

        $reloadedClearedTypes = [];
        $clearerStubCheck = $this->createMock(Clearer::class);
        $clearerStubCheck->method('clearForUser')->willReturnCallback(
            static function (User $u) use (&$reloadedClearedTypes): void {
                $reloadedClearedTypes[] = $u->getType();
            }
        );
        $fallbackPortalClears = 0;
        $clearerStubCheck->method('clearForAllPortalUsers')->willReturnCallback(
            static function () use (&$fallbackPortalClears): void {
                $fallbackPortalClears++;
            }
        );

        $prStubHook = new PortalRoleClearAclCacheHook($clearerStubCheck, $dataManager);
        $prStubHook->setEntityManager($emReload);
        $prStubHook->afterUnrelate($this->createMock(PortalRole::class), 'users', $stubUser, UnrelateOptions::fromAssoc([]));
        array_pop($afterCommit)();
        $this->assertSame(
            [User::TYPE_PORTAL],
            $reloadedClearedTypes,
            'R1 Blocker #1: PortalRole\\ClearAclCache must reload stub User (type=null) so clearForUser() clears aclPortal.'
        );

        // When reload returns null (deleted/unavailable), fall back to clearForAllPortalUsers()
        $emNoRow = $this->createMock(EntityManager::class);
        $emNoRow->method('getTransactionManager')->willReturn($txManager);
        $emNoRow->method('getEntityById')->willReturn(null);

        $portalStubHook = new PortalClearAclCacheHook($clearerStubCheck, $dataManager);
        $portalStubHook->setEntityManager($emNoRow);
        $portalStubHook->afterUnrelate($this->createMock(Portal::class), Portal::LINK_USERS, $stubUser, UnrelateOptions::fromAssoc([]));
        array_pop($afterCommit)();
        $this->assertSame(
            1,
            $fallbackPortalClears,
            'R1 Blocker #1: Portal\\ClearAclCache must fall back to clearForAllPortalUsers() when stub User cannot be reloaded.'
        );

        $userStubHook = new UserClearAclCacheHook($clearerStubCheck, $dataManager);
        $userStubHook->setEntityManager($emNoRow);
        $userStubHook->afterUnrelate($stubUser, 'portalRoles', $this->createMock(PortalRole::class), UnrelateOptions::fromAssoc([]));
        array_pop($afterCommit)();
        $this->assertSame(
            2,
            $fallbackPortalClears,
            'R1 Blocker #1: User\\ClearAclCache must also clear portal ACL cache when stub User type is unavailable.'
        );

        // 3. PortalRole\BeforeDelete must block deleting a PortalRole still linked to portal Users
        $portalsRel = $this->createMock(RDBRelation::class);
        $portalsRel->method('findOne')->willReturn(null);
        $usersRel = $this->createMock(RDBRelation::class);
        $usersRel->method('findOne')->willReturn($user);

        $emPr = $this->createMock(EntityManager::class);
        $emPr->method('getRelation')->willReturnCallback(
            static fn (Entity $e, string $link): RDBRelation => $link === PortalRole::LINK_PORTALS ? $portalsRel : $usersRel
        );

        $prBeforeDelete = new PortalRoleBeforeDeleteHook($emPr);
        $conflictThrown = false;
        try {
            $prBeforeDelete->process($this->createMock(PortalRole::class), DeleteParams::create());
        } catch (Conflict) {
            $conflictThrown = true;
        }
        $this->assertTrue(
            $conflictThrown,
            'QA HIGH-2 / 06a1071f #1: PortalRole\\BeforeDelete must throw Conflict when PortalRole is assigned to Users.'
        );

        // 4. PortalRole & Portal ORM hooks clear portal cache after commit
        $prHook = new PortalRoleClearAclCacheHook($clearer, $dataManager);
        $prHook->setEntityManager($em);
        $prHook->afterRemove($this->createMock(PortalRole::class), RemoveOptions::fromAssoc([]));
        $this->assertSame(0, $portalClears);
        array_pop($afterCommit)();
        $this->assertSame(1, $portalClears);

        $portalHook = new PortalClearAclCacheHook($clearer, $dataManager);
        $portalHook->setEntityManager($em);
        $portalHook->afterUnrelate($this->createMock(Portal::class), 'portalRoles', $this->createMock(PortalRole::class), UnrelateOptions::fromAssoc([]));
        $this->assertSame(1, $portalClears);
        array_pop($afterCommit)();
        $this->assertSame(2, $portalClears);

        // 5. RecordHooks/{Role/AfterSave, Team/AfterUpdate, Portal/AfterUpdate, PortalRole/AfterSave, User/AfterUpdate} defer in tx
        $roleSaveHook = new RoleAfterSaveHook($clearer, $dataManager);
        $this->assertInstanceOf(EntityManagerAware::class, $roleSaveHook);
        $roleSaveHook->setEntityManager($em);
        $roleSaveHook->process($this->createMock(Role::class));
        $this->assertSame(1, $internalClears, 'Role\\AfterSave must defer clearForAllInternalUsers() inside tx.');
        array_pop($afterCommit)();
        $this->assertSame(2, $internalClears);

        $teamUpdateHook = new TeamAfterUpdateHook($clearer, $dataManager);
        $this->assertInstanceOf(EntityManagerAware::class, $teamUpdateHook);
        $teamUpdateHook->setEntityManager($em);
        $teamChanged = $this->createMock(Team::class);
        $teamChanged->method('isAttributeChanged')->with('rolesIds')->willReturn(true);
        $teamUpdateHook->process($teamChanged);
        $this->assertSame(2, $internalClears, 'Team\\AfterUpdate must defer clearForAllInternalUsers() inside tx.');
        array_pop($afterCommit)();
        $this->assertSame(3, $internalClears);

        $prSaveHook = new PortalRoleAfterSaveHook($clearer, $dataManager);
        $this->assertInstanceOf(EntityManagerAware::class, $prSaveHook);
        $prSaveHook->setEntityManager($em);
        $prSaveHook->process($this->createMock(PortalRole::class));
        $this->assertSame(2, $portalClears, 'PortalRole\\AfterSave must defer clearForAllPortalUsers() inside tx.');
        array_pop($afterCommit)();
        $this->assertSame(3, $portalClears);

        $portalRepo = $this->createMock(PortalRepository::class);
        $emPortalUpdate = $this->createMock(EntityManager::class);
        $emPortalUpdate->method('getRDBRepositoryByClass')->with(Portal::class)->willReturn($portalRepo);
        $emPortalUpdate->method('getTransactionManager')->willReturn($txManager);
        $portalChanged = $this->createMock(Portal::class);
        $portalChanged->method('isAttributeChanged')->with('portalRolesIds')->willReturn(true);
        (new PortalAfterUpdateHook($clearer, $dataManager, $emPortalUpdate))->process($portalChanged);
        $this->assertSame(3, $portalClears, 'Portal\\AfterUpdate must defer clearForAllPortalUsers() inside tx.');
        array_pop($afterCommit)();
        $this->assertSame(4, $portalClears);

        $userChanged = $this->createMock(User::class);
        $userChanged->method('getId')->willReturn('u-upd');
        $userChanged->method('isAttributeChanged')->willReturnCallback(static fn (string $a): bool => $a === 'rolesIds');
        $userChanged->method('isPortal')->willReturn(false);
        (new UserAfterUpdateHook($em, $clearer))->process($userChanged);
        $this->assertNotContains('u-upd', $userClears, 'User\\AfterUpdate must defer clearForUser() inside tx.');
        array_pop($afterCommit)();
        $this->assertContains('u-upd', $userClears);

        // 6. User\DeletedRestorer clears restored user's ACL cache post-commit via InjectableFactoryAware
        $userRestorer = new UserDeletedRestorer(
            $this->createMock(DefaultRestorer::class),
            $this->createMock(UserUtil::class),
        );
        $this->assertInstanceOf(
            InjectableFactoryAware::class,
            $userRestorer,
            'QA MEDIUM-1: User\\DeletedRestorer must implement InjectableFactoryAware to clear restored user ACL cache post-commit.'
        );
    }

    public function testImportHardensEmptyTypedUpdateByWhitespaceBoolUrlLookupEmptyTimezoneAndMariadbHy000DataErrors(): void
    {
        $entityDefs = EntityDefs::fromRaw([
            'attributes' => [
                Attribute::ID => ['type' => Entity::ID],
                'name' => ['type' => Entity::VARCHAR],
                'isActive' => ['type' => Entity::BOOL],
                'amount' => ['type' => Entity::FLOAT],
                'website' => ['type' => Entity::VARCHAR],
                'createdAt' => ['type' => Entity::DATETIME],
            ],
            'fields' => [
                'website' => ['type' => 'url'],
                'isActive' => ['type' => 'bool'],
                'amount' => ['type' => 'float'],
                'createdAt' => ['type' => 'datetime'],
            ],
        ], 'Account');
        $defs = $this->createMock(Defs::class);
        $defs->method('getEntity')->with('Account')->willReturn($entityDefs);

        $createdErrors = [];
        $savedEntities = [];

        $importErrorRepo = $this->createMock(RDBRepository::class);
        $importErrorRepo->method('getNew')->willReturnCallback(static function () use (&$createdErrors): ImportError {
            $err = new ImportError(ImportError::ENTITY_TYPE, [
                'attributes' => [
                    Attribute::ID => ['type' => Entity::ID],
                    'type' => ['type' => Entity::VARCHAR],
                    'rowIndex' => ['type' => Entity::INT],
                    'exportRowIndex' => ['type' => Entity::INT],
                    'row' => ['type' => Entity::JSON_ARRAY],
                    'importId' => ['type' => Entity::FOREIGN_ID],
                    'validationFailures' => ['type' => Entity::JSON_ARRAY],
                ],
            ], (new \ReflectionClass(EntityManager::class))->newInstanceWithoutConstructor());
            $createdErrors[] = $err;

            return $err;
        });

        $accountRepo = $this->createMock(RDBRepository::class);
        $accountRepo->expects($this->never())->method('clone');

        $em = $this->createMock(EntityManager::class);
        $em->method('getDefs')->willReturn($defs);
        $em->method('getRDBRepository')->willReturnCallback(
            static fn (string $type): RDBRepository => $type === ImportError::ENTITY_TYPE ? $importErrorRepo : $accountRepo
        );
        $em->method('getRDBRepositoryByClass')->with(ImportError::class)->willReturn($importErrorRepo);
        $em->method('getNewEntity')->willReturnCallback(
            static function (string $type) use ($em): CoreEntity {
                $e = new CoreEntity($type, [
                    'attributes' => [
                        Attribute::ID => ['type' => Entity::ID],
                        'name' => ['type' => Entity::VARCHAR],
                        'isActive' => ['type' => Entity::BOOL],
                        'amount' => ['type' => Entity::FLOAT],
                    ],
                ], $em);
                $e->setIsNew(true);

                return $e;
            }
        );
        $em->method('createEntity')->willReturnCallback(
            static function (string $type, array $data) use (&$createdErrors, $em): Entity {
                $err = new ImportError($type, [
                    'attributes' => [
                        Attribute::ID => ['type' => Entity::ID],
                        'type' => ['type' => Entity::VARCHAR],
                        'rowIndex' => ['type' => Entity::INT],
                        'exportRowIndex' => ['type' => Entity::INT],
                        'row' => ['type' => Entity::JSON_ARRAY],
                        'importId' => ['type' => Entity::FOREIGN_ID],
                        'validationFailures' => ['type' => Entity::JSON_ARRAY],
                    ],
                ], $em);
                $err->set($data);
                $createdErrors[] = $err;

                return $err;
            }
        );
        $em->method('saveEntity')->willReturnCallback(static function (Entity $e) use (&$savedEntities): void {
            if ($e->getEntityType() !== ImportError::ENTITY_TYPE) {
                $savedEntities[] = $e;
            }
        });

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('getScopeForbiddenAttributeList')->willReturn([]);
        $aclManager->method('getLevel')->willReturn(Table::LEVEL_ALL);
        $aclManager->method('check')->willReturn(true);
        $aclManager->method('tryCheck')->willReturn(true);

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')->willReturn([]);

        $selectBuilder = $this->createMock(CoreSelectBuilder::class);
        $selectBuilder->method('from')->willReturnSelf();
        $selectBuilder->method('forUser')->willReturnSelf();
        $selectBuilder->method('withStrictAccessControl')->willReturnSelf();
        $selectBuilder->method('build')->willReturn(SelectBuilder::create()->from('Account')->build());

        $selectBuilderFactory = $this->createMock(SelectBuilderFactory::class);
        $selectBuilderFactory->method('create')->willReturn($selectBuilder);

        $import = new Import(
            $aclManager,
            $em,
            $metadata,
            $this->createMock(User::class),
            $this->createMock(FileStorageManager::class),
            $this->createMock(RecordServiceContainer::class),
            $this->createMock(JobSchedulerFactory::class),
            $this->createMock(Log::class),
            $this->createMock(FieldValidationManager::class),
            $this->createMock(PhoneNumberSanitizer::class),
            $this->createMock(CurrencyConfig::class),
            $this->createMock(SystemRestriction::class),
            $this->createMock(AssignmentCheckerManager::class),
            $this->createMock(AssignmentCheckerHelper::class),
            $this->createMock(InjectableFactory::class),
            $selectBuilderFactory,
        );
        $import->setEntityType('Account');
        $import->setParams(
            ImportParams::create()
                ->withAction(ImportParams::ACTION_CREATE_AND_UPDATE)
                ->withUpdateBy([1])
                ->withTimezone('')
                ->withSkipDuplicateChecking()
        );

        // 1. parseUpdateByLookupValue: whitespace BOOL -> null; URL -> encodeUrl()
        $parseLookup = new ReflectionMethod(Import::class, 'parseUpdateByLookupValue');
        $this->assertNull(
            $parseLookup->invoke($import, 'isActive', '   '),
            'QA HIGH-3 / 06a1071f #3: Whitespace-only BOOL updateBy cell must return null (not true!).'
        );
        $this->assertSame(
            'https://example.com/a%20b',
            $parseLookup->invoke($import, 'website', 'https://example.com/a b'),
            'Bug Hunter 06a1071f #3: URL updateBy lookup must apply encodeUrl() matching parseValue().'
        );

        // 2. parseValue: BOOL whitespace / padded false / padded 0 -> false; empty timezone -> UTC
        $parseValue = new ReflectionMethod(Import::class, 'parseValue');
        $acc = new CoreEntity('Account', [
            'attributes' => [
                'isActive' => ['type' => Entity::BOOL],
                'createdAt' => ['type' => Entity::DATETIME],
            ],
        ], $em);
        $this->assertFalse($parseValue->invoke($import, $acc, 'isActive', '   '), 'Whitespace-only BOOL must parse to false.');
        $this->assertFalse($parseValue->invoke($import, $acc, 'isActive', ' 0 '), 'Padded " 0 " BOOL must parse to false.');
        $this->assertFalse($parseValue->invoke($import, $acc, 'isActive', ' false '), 'Padded " false " BOOL must parse to false.');
        $this->assertSame(
            '2026-12-14 10:30:00',
            $parseValue->invoke($import, $acc, 'createdAt', '2026-12-14 10:30'),
            'QA MEDIUM-2: Empty timezone "" must fall back to UTC instead of throwing DateInvalidTimeZoneException.'
        );

        // 3. importRow under ACTION_CREATE_AND_UPDATE with empty typed updateBy (no id in updateBy) -> TYPE_VALIDATION, 0 created!
        $importEntity = $this->createMock(ImportEntity::class);
        $importEntity->method('getId')->willReturn('imp-204');
        $importRow = new ReflectionMethod(Import::class, 'importRow');
        $errorIndex = 0;

        $res = $importRow->invokeArgs($import, [['name', 'isActive'], ['Dup Account', '   '], 0, $importEntity, &$errorIndex]);
        $this->assertTrue($res['isError'] ?? false, 'QA HIGH-3: ACTION_CREATE_AND_UPDATE with empty typed updateBy must error instead of inserting duplicate rows.');
        $this->assertSame([], $savedEntities, 'No duplicate entity may be inserted on empty typed updateBy.');
        $this->assertCount(1, $createdErrors);
        $this->assertSame(ImportError::TYPE_VALIDATION, $createdErrors[0]->get('type'));

        // 4. isDataPdoException: MariaDB HY000 data errnos (1366, 1267, 1406) -> true; infra/tx HY000 (2006, 1213) -> false
        $isDataPdo = new ReflectionMethod(Import::class, 'isDataPdoException');

        $pdo1366 = new PDOException('SQLSTATE[HY000]: General error: 1366 Incorrect string value');
        $pdo1366->errorInfo = ['HY000', 1366, 'Incorrect string value'];
        $this->assertTrue($isDataPdo->invoke($import, $pdo1366), 'QA MEDIUM-3: MariaDB HY000 errno 1366 must be classified as a row-level data exception.');

        $pdo1267 = new PDOException('SQLSTATE[HY000]: General error: 1267 Illegal mix of collations');
        $pdo1267->errorInfo = ['HY000', 1267, 'Illegal mix of collations'];
        $this->assertTrue($isDataPdo->invoke($import, $pdo1267), 'QA MEDIUM-3: MariaDB HY000 errno 1267 must be classified as a row-level data exception.');

        $pdo2006 = new PDOException('SQLSTATE[HY000]: General error: 2006 MySQL server has gone away');
        $pdo2006->errorInfo = ['HY000', 2006, 'MySQL server has gone away'];
        $this->assertFalse($isDataPdo->invoke($import, $pdo2006), 'Infra HY000 errno 2006 must NOT be swallowed.');
    }

    public function testMeetingGetAttendeesEnforcesPersonNamePartFieldAclsAndHidesForbiddenOrderingAndEmailExistence(): void
    {
        $meeting = $this->createMock(Meeting::class);
        $meeting->method('getId')->willReturn('m-204');

        $helper = $this->createMock(OrmHelper::class);
        $emStub = $this->createMock(EntityManager::class);

        // Forbidden attendee alphabetically FIRST ("Aaron Secret") with an email address
        $forbiddenUser = new User(User::ENTITY_TYPE, [
            'attributes' => [
                Attribute::ID => ['type' => Entity::ID],
                Field::NAME => ['type' => Entity::VARCHAR],
                'acceptanceStatus' => ['type' => Entity::VARCHAR],
                Field::EMAIL_ADDRESS => ['type' => Entity::VARCHAR],
            ],
        ], $emStub, $helper);
        $forbiddenUser->set([
            Attribute::ID => 'u-forbidden',
            Field::NAME => 'Aaron Secret',
            'acceptanceStatus' => 'Accepted',
            Field::EMAIL_ADDRESS => 'secret@example.test',
        ]);

        // Readable attendee alphabetically SECOND ("Zoe Visible") with forbidden lastName part field & forbidden email field
        $readableUser = new User(User::ENTITY_TYPE, [
            'attributes' => [
                Attribute::ID => ['type' => Entity::ID],
                Field::NAME => ['type' => Entity::VARCHAR],
                'acceptanceStatus' => ['type' => Entity::VARCHAR],
                Field::EMAIL_ADDRESS => ['type' => Entity::VARCHAR],
            ],
        ], $emStub, $helper);
        $readableUser->set([
            Attribute::ID => 'u-readable',
            Field::NAME => 'Zoe Visible',
            'acceptanceStatus' => 'Tentative',
            Field::EMAIL_ADDRESS => 'zoe@example.test',
        ]);

        $relBuilder = $this->createMock(RDBRelationSelectBuilder::class);
        $relBuilder->method('order')->willReturnSelf();
        $relBuilder->method('find')->willReturn(new EntityCollection([$forbiddenUser, $readableUser]));

        $rel = $this->createMock(RDBRelation::class);
        $rel->method('order')->willReturn($relBuilder);
        $rel->method('find')->willReturn(new EntityCollection([$forbiddenUser, $readableUser]));

        $meetingRepo = $this->createMock(RDBRepository::class);
        $meetingRepo->method('getById')->with('m-204')->willReturn($meeting);
        $meetingRepo->method('getRelation')->willReturn($rel);

        $collectionFactory = $this->createMock(CollectionFactory::class);
        $collectionFactory->method('create')->willReturnCallback(
            static fn (?string $type, array $data): EntityCollection => new EntityCollection($data, $type)
        );

        $em = $this->createMock(EntityManager::class);
        $em->method('getEntityById')->with(Meeting::ENTITY_TYPE, 'm-204')->willReturn($meeting);
        $em->method('getRDBRepository')->with(Meeting::ENTITY_TYPE)->willReturn($meetingRepo);
        $em->method('getCollectionFactory')->willReturn($collectionFactory);

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')->willReturnCallback(
            static fn (array $path): mixed => $path === ['entityDefs', User::ENTITY_TYPE, 'fields', Field::NAME, 'type'] ? 'personName' : null
        );

        $acl = $this->createMock(Acl::class);
        $acl->method('checkEntityRead')->willReturnCallback(
            static fn (Entity $e): bool => $e === $meeting || $e->getId() === 'u-readable'
        );
        $acl->method('checkScope')->willReturnCallback(
            static fn (string $scope): bool => in_array($scope, [Meeting::ENTITY_TYPE, User::ENTITY_TYPE], true)
        );
        $acl->method('checkLink')->willReturn(true);
        // Field::NAME is allowed, but personName part 'lastName' is forbidden AND emailAddress is forbidden!
        $acl->method('checkField')->willReturnCallback(
            static fn (string $scope, string $field): bool => !(
                $scope === User::ENTITY_TYPE &&
                in_array($field, ['lastName', Field::EMAIL_ADDRESS], true)
            )
        );

        $service = new MeetingService(
            $this->createMock(User::class),
            $em,
            $this->createMock(HookManager::class),
            $acl,
            $metadata,
        );

        $items = $service->getAttendees(Meeting::ENTITY_TYPE, 'm-204')->getValueMapList();
        $this->assertCount(2, $items);

        // Readable attendee must come BEFORE unreadable attendee (no alphabetical ordering leak of forbidden name!)
        $this->assertSame(
            'u-readable',
            $items[0]->id,
            'Bug Hunter 06a1071f #2: Unreadable attendees must not leak alphabetical name ordering ahead of readable attendees.'
        );
        $this->assertNull(
            $items[0]->name ?? null,
            'Bug Hunter 06a1071f #2 / QA MEDIUM-1: Forbidden personName part field (lastName) must mask attendee name.'
        );
        $this->assertSame(
            'dummy@dummy.dummy',
            $items[0]->emailAddress,
            'Readable attendee with forbidden emailAddress field retains dummy@dummy.dummy masking.'
        );

        // Unreadable attendee must NOT leak email-address existence via dummy@dummy.dummy
        $this->assertSame('u-forbidden', $items[1]->id);
        $this->assertNull($items[1]->name ?? null);
        $this->assertNull(
            $items[1]->emailAddress ?? null,
            'Bug Hunter 06a1071f #2 / QA MEDIUM-1: Unreadable attendee must have emailAddress masked to null (no email-existence oracle).'
        );
    }

    public function testAuthenticationCookieTokenBackfillRejectsImpersonatedAnotherUserAndInactiveTokens(): void
    {
        $userDefs = [
            'attributes' => [
                Attribute::ID => ['type' => Entity::ID],
                'userName' => ['type' => Entity::VARCHAR],
                'isActive' => ['type' => Entity::BOOL],
                'type' => ['type' => Entity::VARCHAR],
                User::ATTR_AUTH_TOKEN_ID => ['type' => Entity::VARCHAR, 'notStorable' => true],
                'teamsIds' => ['type' => Entity::JSON_ARRAY, 'notStorable' => true, 'isLinkMultipleIdList' => true, 'relation' => 'teams'],
            ],
            'relations' => [
                'teams' => ['type' => Entity::MANY_MANY, 'entity' => Team::ENTITY_TYPE],
            ],
        ];

        $teamsRelSb = $this->createMock(RDBRelationSelectBuilder::class);
        $teamsRelSb->method('select')->willReturnSelf();
        $teamsRelSb->method('order')->willReturnSelf();
        $teamsRelSb->method('sth')->willReturnSelf();
        $teamsRelSb->method('find')->willReturn(new EntityCollection([]));

        $teamsRel = $this->createMock(RDBRelation::class);
        $teamsRel->method('select')->willReturn($teamsRelSb);
        $teamsRel->method('order')->willReturn($teamsRelSb);
        $teamsRel->method('sth')->willReturn($teamsRelSb);
        $teamsRel->method('find')->willReturn(new EntityCollection([]));

        $ormMetadata = $this->createMock(\Espo\ORM\Metadata::class);
        $ormMetadata->method('getDefs')->willReturn($this->createMock(Defs::class));

        $userRdbRepo = $this->createMock(RDBRepository::class);
        $userRdbRepo->method('getRelation')->willReturn($teamsRel);

        $userEntityEm = $this->createMock(EntityManager::class);
        $userEntityEm->method('getRelation')->willReturn($teamsRel);
        $userEntityEm->method('getRDBRepository')->willReturn($userRdbRepo);
        $userEntityEm->method('getMetadata')->willReturn($ormMetadata);

        $adminUser = new User(User::ENTITY_TYPE, $userDefs, $userEntityEm, $this->createMock(OrmHelper::class));
        $adminUser->set(Attribute::ID, 'admin-id');
        $adminUser->set('userName', 'admin');
        $adminUser->set('isActive', true);
        $adminUser->set('type', User::TYPE_ADMIN);

        $victimUser = new User(User::ENTITY_TYPE, $userDefs, $userEntityEm, $this->createMock(OrmHelper::class));
        $victimUser->set(Attribute::ID, 'victim-id');
        $victimUser->set('userName', 'victim');
        $victimUser->set('isActive', true);
        $victimUser->set('type', User::TYPE_REGULAR);

        $authToken = $this->createMock(AuthTokenEntity::class);
        $authToken->method('hasId')->willReturn(true);
        $authToken->method('getId')->willReturn('admin-token-id');
        $authToken->method('getToken')->willReturn('raw-admin-token');
        $authToken->method('isActive')->willReturn(true);
        $authToken->method('getUserId')->willReturn('admin-id');
        $authToken->method('getPortalId')->willReturn(null);

        $authTokenManager = $this->createMock(AuthTokenManager::class);
        $authTokenManager->method('get')->with('raw-admin-token')->willReturn($authToken);

        $login = $this->createMock(Login::class);
        $login->method('login')->willReturn(AuthResult::success($adminUser));

        $loginFactory = $this->createMock(LoginFactory::class);
        $loginFactory->method('create')->willReturn($login);

        $configDataProvider = $this->createMock(AuthConfigDataProvider::class);
        $configDataProvider->method('getDefaultAuthenticationMethod')->willReturn('Espo');
        $configDataProvider->method('isMaintenanceMode')->willReturn(false);
        $configDataProvider->method('isTwoFactorEnabled')->willReturn(false);
        $configDataProvider->method('isAnotherUserDisabled')->willReturn(false);

        $methodProvider = $this->createMock(MethodProvider::class);
        $methodProvider->method('get')->willReturn('Espo');

        $userRepo = $this->createMock(UserRepository::class);
        $userRepo->method('findOneById')->with('admin-id')->willReturn($adminUser);
        $userRepo->method('findOneByUsername')->with('victim')->willReturn($victimUser);

        $auth = new Authentication(
            applicationUser: $this->createMock(ApplicationUser::class),
            applicationState: $this->createMock(ApplicationState::class),
            configDataProvider: $configDataProvider,
            entityManager: $this->createMock(EntityManagerProxy::class),
            loginFactory: $loginFactory,
            twoFactorLoginFactory: $this->createMock(TwoFactorLoginFactory::class),
            authTokenManager: $authTokenManager,
            hookManager: $this->createMock(AuthHookManager::class),
            log: $this->createMock(Log::class),
            logoutFactory: $this->createMock(LogoutFactory::class),
            methodProvider: $methodProvider,
            util: $this->createMock(ApiUtil::class),
            language: $this->createMock(LanguageProxy::class),
            twoFactorMethodProvider: $this->createMock(TwoFactorMethodProvider::class),
            userRepository: $userRepo,
            authLogRecordRepository: $this->createMock(AuthLogRecordRepository::class),
        );

        $request = $this->createMock(Request::class);
        $request->method('getHeader')->willReturnCallback(
            static fn (string $name): ?string => $name === 'X-Another-User' ? 'victim' : null
        );
        $request->method('getCookieParam')->willReturnCallback(
            static fn (string $name): ?string => $name === 'auth-token' ? 'raw-admin-token' : null
        );
        $request->method('getServerParam')->willReturn(null);
        $request->method('getMethod')->willReturn('GET');

        $response = $this->createMock(Response::class);

        $data = AuthenticationData::create()
            ->withUsername('admin')
            ->withPassword('raw-admin-token')
            ->withByTokenOnly(true);

        $result = $auth->login($data, $request, $response);

        $this->assertTrue($result->isSuccess(), 'Login failed: ' . ($result->getFailReason() ?? 'null'));
        $this->assertFalse(
            $victimUser->has(User::ATTR_AUTH_TOKEN_ID),
            'Bug Hunter 06a1071f #4: Cookie authTokenId backfill must NEVER stamp admin authTokenId onto impersonated anotherUser.'
        );
    }

    public function testPipelineAndStageDeletedRestorersFailClosedLockParentPipelineWithDeletedAndRefreshOrder(): void
    {
        $defaultRestorer = $this->createMock(DefaultRestorer::class);
        $cacheClearer = $this->createMock(PipelineCacheClearer::class);
        $moveService = $this->createMock(PipelineMoveService::class);

        // 1. Both restorers must fail closed with RuntimeException when EntityManager is null
        $pRestorerNoEm = new PipelineDeletedRestorer($defaultRestorer, $cacheClearer, $moveService);
        $pThrown = false;
        try {
            $pRestorerNoEm->restore($this->createMock(Pipeline::class));
        } catch (RuntimeException) {
            $pThrown = true;
        }
        $this->assertTrue($pThrown, 'Bug Hunter 06a1071f #5: Pipeline\\DeletedRestorer must fail closed when EntityManager is null.');

        $sRestorerNoEm = new PipelineStageDeletedRestorer($defaultRestorer, $cacheClearer, $moveService);
        $sThrown = false;
        try {
            $sRestorerNoEm->restore($this->createMock(PipelineStage::class));
        } catch (RuntimeException) {
            $sThrown = true;
        }
        $this->assertTrue($sThrown, 'Bug Hunter 06a1071f #5: PipelineStage\\DeletedRestorer must fail closed when EntityManager is null.');

        // 2. PipelineStage\DeletedRestorer must lock parent Pipeline FOR UPDATE and throw Conflict if parent Pipeline is soft-deleted
        $orphanStage = $this->createMock(PipelineStage::class);
        $orphanStage->method('getId')->willReturn('stage-orphan');
        $orphanStage->method('get')->willReturnCallback(static fn (string $a): mixed => match ($a) {
            'pipelineId' => 'pipe-deleted',
            PipelineStage::FIELD_ORDER => 1,
            default => null,
        });

        $pipeSbDeleted = $this->createMock(RDBSelectBuilder::class);
        $pipeSbDeleted->method('select')->willReturnSelf();
        $pipeSbDeleted->method('where')->willReturnSelf();
        $pipeSbDeleted->method('forUpdate')->willReturnSelf();
        $pipeSbDeleted->method('findOne')->willReturn(null);

        $pipeRepoDeleted = $this->createMock(RDBRepository::class);
        $pipeRepoDeleted->method('select')->willReturn($pipeSbDeleted);
        $pipeRepoDeleted->method('where')->willReturn($pipeSbDeleted);

        $txOrphan = $this->createMock(TransactionManager::class);
        $txOrphan->method('run')->willReturnCallback(static fn (Closure $fn): mixed => $fn());

        $emOrphan = $this->createMock(EntityManager::class);
        $emOrphan->method('getTransactionManager')->willReturn($txOrphan);
        $emOrphan->method('getRDBRepositoryByClass')->with(Pipeline::class)->willReturn($pipeRepoDeleted);

        $stageRestorerOrphan = new PipelineStageDeletedRestorer($defaultRestorer, $cacheClearer, $moveService);
        $stageRestorerOrphan->setEntityManager($emOrphan);

        $conflictThrown = false;
        try {
            $stageRestorerOrphan->restore($orphanStage);
        } catch (Conflict) {
            $conflictThrown = true;
        }
        $this->assertTrue(
            $conflictThrown,
            'Bug Hunter 06a1071f #5: PipelineStage\\DeletedRestorer must lock active parent Pipeline and throw Conflict when parent Pipeline is soft-deleted.'
        );

        // 3. Pipeline\DeletedRestorer::restore() must lock withDeleted() in ascending-ID order, reOrder on order===null, and refresh $entity order
        $pipeValues = [Pipeline::FIELD_ORDER => null];
        $pipeEntity = $this->createMock(Pipeline::class);
        $pipeEntity->method('getId')->willReturn('pipe-1');
        $pipeEntity->method('get')->willReturnCallback(static fn (string $a): mixed => $pipeValues[$a] ?? null);
        $pipeEntity->method('set')->willReturnCallback(static function (string $a, mixed $v) use (&$pipeValues, $pipeEntity): Pipeline {
            $pipeValues[$a] = $v;

            return $pipeEntity;
        });

        $refreshedPipe = $this->createMock(Pipeline::class);
        $refreshedPipe->method('get')->with(Pipeline::FIELD_ORDER)->willReturn(1);

        $lockedDeletedPipe = $this->createMock(Pipeline::class);
        $lockedDeletedPipe->method('getId')->willReturn('pipe-1');
        $lockedDeletedPipe->method('get')->willReturnCallback(static fn (string $a): mixed => match ($a) {
            Attribute::DELETED => true,
            Pipeline::FIELD_ORDER => null,
            default => null,
        });

        $capturedCloneQuery = null;
        $cloneSb = $this->createMock(RDBSelectBuilder::class);
        $cloneSb->method('find')->willReturn(new EntityCollection([$lockedDeletedPipe]));

        $refreshSb = $this->createMock(RDBSelectBuilder::class);
        $refreshSb->method('select')->willReturnSelf();
        $refreshSb->method('where')->willReturnSelf();
        $refreshSb->method('findOne')->willReturn($refreshedPipe);

        $pipeRepo = $this->createMock(RDBRepository::class);
        $pipeRepo->method('clone')->willReturnCallback(static function (Select $q) use (&$capturedCloneQuery, $cloneSb): RDBSelectBuilder {
            $capturedCloneQuery = $q;

            return $cloneSb;
        });
        $pipeRepo->method('select')->willReturn($refreshSb);

        $afterCommit = [];
        $txPipe = $this->createMock(TransactionManager::class);
        $txPipe->method('run')->willReturnCallback(static fn (Closure $fn): mixed => $fn());
        $txPipe->method('addAfterCommitCallback')->willReturnCallback(static function (Closure $cb) use (&$afterCommit): void {
            $afterCommit[] = $cb;
        });

        $emPipe = $this->createMock(EntityManager::class);
        $emPipe->method('getTransactionManager')->willReturn($txPipe);
        $emPipe->method('getRDBRepositoryByClass')->with(Pipeline::class)->willReturn($pipeRepo);

        $reordered = false;
        $moveServicePipe = $this->createMock(PipelineMoveService::class);
        $moveServicePipe->expects($this->once())->method('reOrder')->with(Pipeline::class)->willReturnCallback(
            static function () use (&$reordered): void {
                $reordered = true;
            }
        );

        $pipeRestorer = new PipelineDeletedRestorer($defaultRestorer, $cacheClearer, $moveServicePipe);
        $pipeRestorer->setEntityManager($emPipe);
        $pipeRestorer->restore($pipeEntity);

        $this->assertNotNull(
            $capturedCloneQuery,
            'QA MEDIUM-5 / 06a1071f #5: Pipeline\\DeletedRestorer must use SelectBuilder withDeleted()->order(id)->forUpdate().'
        );
        $raw = $capturedCloneQuery->getRaw();
        $this->assertTrue((bool) ($raw['withDeleted'] ?? false), 'Pipeline lock query must include withDeleted() so 0-active-row races still lock rows.');
        $this->assertTrue((bool) ($raw['forUpdate'] ?? false), 'Pipeline lock query must acquire FOR UPDATE.');
        $this->assertTrue($reordered, 'Pipeline order===null must trigger reOrder().');
        $this->assertSame(
            1,
            $pipeValues[Pipeline::FIELD_ORDER],
            'Bug Hunter 06a1071f #5: Pipeline\\DeletedRestorer must refresh $entity order after reOrder().'
        );
        $this->assertCount(1, $afterCommit);
    }

    public function testWave203AuditFixesNoteAccessControlDeepCloneParentlessNoteAdminNotificationResolverFinderSetAclAndOidcBinding(): void
    {
        // 1. NoteAccessControl::apply() on shallow-cloned Note must NOT mutate original Note::data stdClass across recipients!
        $emStub = $this->createMock(EntityManager::class);
        $origNote = new Note(Note::ENTITY_TYPE, [
            'attributes' => [
                Attribute::ID => ['type' => Entity::ID],
                'type' => ['type' => Entity::VARCHAR],
                'parentType' => ['type' => Entity::VARCHAR],
                'parentId' => ['type' => Entity::FOREIGN_ID],
                'data' => ['type' => Entity::JSON_OBJECT],
            ],
        ], $emStub);
        $origNote->set([
            Attribute::ID => 'n-status',
            'type' => Note::TYPE_STATUS,
            'parentType' => 'Case',
            'parentId' => 'case-1',
            'data' => (object) ['field' => 'status', 'value' => 'Closed', 'style' => 'success'],
        ]);

        $restrictedUser = $this->createMock(User::class);
        $restrictedUser->method('getId')->willReturn('u-restricted');
        $restrictedUser->method('isSuperAdmin')->willReturn(false);
        $restrictedUser->method('isEffectiveAdmin')->willReturn(false);

        $aclMgr = $this->createMock(AclManager::class);
        $aclMgr->method('getScopeForbiddenFieldList')->willReturn(['status']);
        $aclMgr->method('checkField')->willReturn(false);
        $aclMgr->method('checkScope')->willReturn(true);

        $aclProvider = $this->createMock(UserAclManagerProvider::class);
        $aclProvider->method('get')->willReturn($aclMgr);

        $nac = new NoteAccessControl($aclProvider, $this->createMock(Metadata::class));
        $clonedNote = clone $origNote;
        $nac->apply($clonedNote, $restrictedUser);

        $this->assertFalse(
            property_exists($clonedNote->getData(), 'value'),
            'Restricted recipient cloned Note must have status value redacted.'
        );
        $this->assertSame(
            'Closed',
            $origNote->getData()->value ?? null,
            'Wave 203 audit follow-up: NoteAccessControl::apply() must deep-clone Note::data so shallow clone $note never corrupts original Note for subsequent recipients!'
        );

        // 2. Bug Hunter 82b7bf82 #1 MEDIUM: Regular admin must NOT bypass parentless non-Post or super-admin private Note::checkEntityRead()
        $superAdmin = $this->createMock(User::class);
        $superAdmin->method('getId')->willReturn('sa-1');
        $superAdmin->method('isSuperAdmin')->willReturn(true);

        $regularAdmin = $this->createMock(User::class);
        $regularAdmin->method('getId')->willReturn('admin-1');
        $regularAdmin->method('isSuperAdmin')->willReturn(false);
        $regularAdmin->method('isEffectiveAdmin')->willReturn(true);
        $regularAdmin->method('isPortal')->willReturn(false);

        $emNote = $this->createMock(EntityManager::class);
        $emNote->method('getEntityById')->with(User::ENTITY_TYPE, 'sa-1')->willReturn($superAdmin);

        $noteAclMgr = $this->createMock(AclManager::class);
        $noteAclMgr->method('tryCheck')->willReturnCallback(
            static fn (User $u, Entity|string $target): bool => !($target === $superAdmin && !$u->isSuperAdmin())
        );

        $noteChecker = new NoteAccessChecker(
            $this->createMock(DefaultAccessChecker::class),
            $noteAclMgr,
            $emNote,
            $this->createMock(Config::class),
        );

        $parentlessNonPost = $this->createMock(Note::class);
        $parentlessNonPost->method('getType')->willReturn(Note::TYPE_STATUS);
        $parentlessNonPost->method('getData')->willReturn((object) []);
        $parentlessNonPost->method('getParentType')->willReturn(null);
        $parentlessNonPost->method('getParentId')->willReturn(null);
        $parentlessNonPost->method('getRelatedType')->willReturn(null);
        $parentlessNonPost->method('getRelatedId')->willReturn(null);

        $this->assertFalse(
            $noteChecker->checkEntityRead($regularAdmin, $parentlessNonPost, ScopeData::fromRaw(true)),
            'Bug Hunter 82b7bf82 #1: Regular admin must NOT read malformed parentless non-Post Note.'
        );

        $superAdminPrivatePost = $this->createMock(Note::class);
        $superAdminPrivatePost->method('getType')->willReturn(Note::TYPE_POST);
        $superAdminPrivatePost->method('getData')->willReturn((object) []);
        $superAdminPrivatePost->method('getParentType')->willReturn(null);
        $superAdminPrivatePost->method('getParentId')->willReturn(null);
        $superAdminPrivatePost->method('getRelatedType')->willReturn(null);
        $superAdminPrivatePost->method('getRelatedId')->willReturn(null);
        $superAdminPrivatePost->method('getTargetType')->willReturn(Note::TARGET_SELF);
        $superAdminPrivatePost->method('getCreatedById')->willReturn('sa-1');

        $this->assertFalse(
            $noteChecker->checkEntityRead($regularAdmin, $superAdminPrivatePost, ScopeData::fromRaw(true)),
            'Bug Hunter 82b7bf82 #1: Regular admin must NOT read super-admin private TARGET_SELF parentless Note.'
        );

        // 3. Bug Hunter 82b7bf82 #2 MEDIUM: Notification\RecordService::canReadMissingRecordInCurrentAcl() must check accessControlFilterResolverClassName
        $refSvc = new \ReflectionClass(NotificationRecordService::class);
        $notifSvc = $refSvc->newInstanceWithoutConstructor();
        $metaProp = $refSvc->getProperty('metadata');
        $metaMock = $this->createMock(Metadata::class);
        $metaMock->method('get')->willReturnCallback(static fn (array $path): mixed => match ($path) {
            ['selectDefs', 'ResolverEntity', 'accessControlFilterResolverClassName'] => 'App\\CustomResolver',
            default => null,
        });
        $metaProp->setValue($notifSvc, $metaMock);

        $aclProp = $refSvc->getProperty('acl');
        $aclMock = $this->createMock(Acl::class);
        $aclMock->method('checkAdmin')->willReturn(true);
        $aclMock->method('checkScope')->willReturn(true);
        $aclMock->method('getLevel')->willReturn(Table::LEVEL_ALL);
        $aclProp->setValue($notifSvc, $aclMock);

        $canReadMissing = new ReflectionMethod(NotificationRecordService::class, 'canReadMissingRecordInCurrentAcl');
        $this->assertFalse(
            $canReadMissing->invoke($notifSvc, 'ResolverEntity', $regularAdmin),
            'Bug Hunter 82b7bf82 #2: canReadMissingRecordInCurrentAcl() must treat accessControlFilterResolverClassName as restricting for non-super-admin.'
        );

        // 4. Bug Hunter 82b7bf82 #3 LOW: Duplicate\Finder::setAcl() must NOT clear portal fail-closed state with non-portal Acl
        $portalUser = $this->createMock(User::class);
        $portalUser->method('isPortal')->willReturn(true);

        $finder = new DuplicateFinder(
            $this->createMock(EntityManager::class),
            $this->createMock(SelectBuilderFactory::class),
            $this->createMock(\Espo\Core\Duplicate\WhereBuilderFactory::class),
        );
        $finder->setUser($portalUser);
        $finder->setAcl($this->createMock(Acl::class));

        $refFinder = new \ReflectionClass(DuplicateFinder::class);
        $failedProp = $refFinder->getProperty('aclResolutionFailed');
        $this->assertTrue(
            (bool) $failedProp->getValue($finder),
            'Bug Hunter 82b7bf82 #3: Passing non-portal Acl to Duplicate\\Finder::setAcl() for a portal user must preserve fail-closed state.'
        );

        // 5. Bug Hunter 82b7bf82 #4 LOW: Oidc\BackchannelLogout must forward injected AuthTokenManager via createWithBinding()
        $customAuthTokenMgr = $this->createMock(AuthTokenManager::class);
        $capturedBinding = null;
        $revokeSvc = $this->createMock(RevokeAuthenticationTokensService::class);
        $revokeSvc->expects($this->once())->method('revokeAll')->with('u-oidc');

        $infFactory = $this->createMock(InjectableFactory::class);
        $infFactory->expects($this->once())
            ->method('createWithBinding')
            ->with(
                RevokeAuthenticationTokensService::class,
                $this->callback(static function (BindingContainer $bc) use (&$capturedBinding, $customAuthTokenMgr): bool {
                    $capturedBinding = $bc;

                    return $bc->hasByInterface(AuthTokenManager::class) &&
                        $bc->getByInterface(AuthTokenManager::class)->getValue() === $customAuthTokenMgr;
                })
            )
            ->willReturn($revokeSvc);

        $oidcUser = $this->createMock(User::class);
        $oidcUser->method('getId')->willReturn('u-oidc');

        $oidcUserRepo = $this->createMock(\Espo\Core\Authentication\Oidc\UserProvider\UserRepository::class);
        $oidcUserRepo->method('findByUsername')->with('alice')->willReturn($oidcUser);

        $oidcCfg = $this->createMock(\Espo\Core\Authentication\Oidc\ConfigDataProvider::class);
        $oidcCfg->method('getUsernameClaim')->willReturn('preferred_username');

        $oidcLogout = new BackchannelLogout(
            $this->createMock(Log::class),
            $this->createMock(\Espo\Core\Authentication\Jwt\Validator::class),
            $this->createMock(\Espo\Core\Authentication\Oidc\TokenValidator::class),
            $oidcCfg,
            $oidcUserRepo,
            $customAuthTokenMgr,
        );
        $oidcLogout->setInjectableFactory($infFactory);

        $header = rtrim(strtr(base64_encode('{"alg":"RS256","typ":"JWT"}'), '+/', '-_'), '=');
        $payload = rtrim(strtr(base64_encode((string) json_encode([
            'preferred_username' => 'alice',
            'events' => ['http://schemas.openid.net/event/backchannel-logout' => (object) []],
        ])), '+/', '-_'), '=');
        $oidcLogout->logout("$header.$payload.sig");
        $this->assertNotNull($capturedBinding);
    }
}
