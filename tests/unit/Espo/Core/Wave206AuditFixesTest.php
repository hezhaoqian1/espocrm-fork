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
use Espo\Classes\Record\Pipeline\DeletedRestorer as PipelineDeletedRestorer;
use Espo\Classes\Record\PipelineStage\DeletedRestorer as PipelineStageDeletedRestorer;
use Espo\Classes\Record\User\DeletedRestorer as UserDeletedRestorer;
use Espo\Classes\RecordHooks\User\AfterUpdate as UserAfterUpdate;
use Espo\Core\Acl;
use Espo\Core\Acl\AssignmentChecker\AssignmentCheckerManager;
use Espo\Core\Acl\AssignmentChecker\Helper as AssignmentCheckerHelper;
use Espo\Core\Acl\Cache\Clearer as AclCacheClearer;
use Espo\Core\Acl\DefaultAccessChecker;
use Espo\Core\Acl\ScopeData;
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
use Espo\Core\Authentication\AuthToken\AuthToken as AuthTokenInterface;
use Espo\Core\Authentication\AuthToken\Manager as AuthTokenManager;
use Espo\Core\Authentication\ConfigDataProvider as AuthConfigDataProvider;
use Espo\Core\Authentication\HeaderKey;
use Espo\Core\Authentication\Hook\Manager as AuthHookManager;
use Espo\Core\Authentication\Login;
use Espo\Core\Authentication\LoginFactory;
use Espo\Core\Authentication\LogoutFactory;
use Espo\Core\Authentication\Repository\AuthLogRecordRepository;
use Espo\Core\Authentication\Repository\UserRepository;
use Espo\Core\Authentication\Result as AuthResult;
use Espo\Core\Authentication\TwoFactor\LoginFactory as TwoFactorLoginFactory;
use Espo\Core\Authentication\TwoFactor\MethodProvider as TwoFactorMethodProvider;
use Espo\Core\Authentication\Util\MethodProvider;
use Espo\Core\Currency\ConfigDataProvider as CurrencyConfig;
use Espo\Core\DataManager;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\Conflict;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Field\Link;
use Espo\Core\Field\LinkMultiple;
use Espo\Core\Field\LinkMultipleItem;
use Espo\Core\FieldProcessing\Relation\LinkMultipleSaver;
use Espo\Core\FieldValidation\FieldValidationManager;
use Espo\Core\FileStorage\Manager as FileStorageManager;
use Espo\Core\Hook\Hook\AfterRelate;
use Espo\Core\Hook\Hook\AfterRemove;
use Espo\Core\Hook\Hook\AfterUnrelate;
use Espo\Core\HookManager;
use Espo\Core\InjectableFactory;
use Espo\Core\Job\JobSchedulerFactory;
use Espo\Core\ORM\Entity as CoreEntity;
use Espo\Core\ORM\EntityManager;
use Espo\Core\ORM\EntityManagerProxy;
use Espo\Core\ORM\Helper as OrmHelper;
use Espo\Core\ORM\Repository\Option\SaveOption;
use Espo\Core\PhoneNumber\Sanitizer as PhoneNumberSanitizer;
use Espo\Core\Record\Deleted\DefaultRestorer;
use Espo\Core\Record\ServiceContainer as RecordServiceContainer;
use Espo\Core\Select\SelectBuilderFactory;
use Espo\Core\Utils\Config;
use Espo\Core\Utils\Event\EventDispatcher;
use Espo\Core\Utils\File\Manager as FileManager;
use Espo\Core\Utils\Language\LanguageProxy;
use Espo\Core\Utils\Log;
use Espo\Core\Utils\Metadata;
use Espo\Core\Utils\System\SystemState;
use Espo\Entities\AuthLogRecord;
use Espo\Entities\AuthToken as AuthTokenEntity;
use Espo\Entities\Import as ImportEntity;
use Espo\Entities\ImportError;
use Espo\Entities\Note;
use Espo\Entities\Pipeline;
use Espo\Entities\PipelineStage;
use Espo\Entities\Portal;
use Espo\Entities\Role;
use Espo\Entities\Team;
use Espo\Entities\User;
use Espo\Entities\UserData;
use Espo\Hooks\Team\ClearAclCache as TeamClearAclCache;
use Espo\Hooks\User\ClearAclCache as UserClearAclCache;
use Espo\Modules\Crm\Entities\Account;
use Espo\Modules\Crm\Entities\Contact;
use Espo\Modules\Crm\Entities\Meeting;
use Espo\Modules\Crm\Hooks\Account\Contacts as AccountContactsHook;
use Espo\Modules\Crm\Hooks\Contact\Accounts as ContactAccountsHook;
use Espo\Modules\Crm\Tools\Meeting\Service as MeetingService;
use Espo\ORM\Defs;
use Espo\ORM\Defs\EntityDefs;
use Espo\ORM\Entity;
use Espo\ORM\EntityCollection;
use Espo\ORM\Executor\QueryExecutor;
use Espo\ORM\Metadata as OrmMetadata;
use Espo\ORM\Name\Attribute;
use Espo\ORM\Query\Select;
use Espo\ORM\Query\Update;
use Espo\ORM\QueryBuilder;
use Espo\ORM\Repository\Option\RelateOptions;
use Espo\ORM\Repository\Option\RemoveOptions;
use Espo\ORM\Repository\Option\SaveOptions;
use Espo\ORM\Repository\Option\UnrelateOptions;
use Espo\ORM\Repository\RDBRelation;
use Espo\ORM\Repository\RDBRelationSelectBuilder;
use Espo\ORM\Repository\RDBRepository;
use Espo\ORM\Repository\RDBSelectBuilder;
use Espo\ORM\TransactionManager;
use Espo\Tools\Import\Import;
use Espo\Tools\Import\Params as ImportParams;
use Espo\Core\Htmlizer\Htmlizer;
use Espo\Core\Htmlizer\HtmlizerFactory;
use Espo\Core\Mail\EmailSender;
use Espo\Core\Utils\Acl\UserAclManagerProvider;
use Espo\Core\Utils\Config\ApplicationConfig;
use Espo\Core\Utils\Language;
use Espo\Core\Utils\Language\LanguageFactory;
use Espo\Core\Utils\TemplateFileManager;
use Espo\Tools\Stream\NoteAccessControl;
use Espo\Tools\Notification\AccessChecker as NotificationAccessChecker;
use Espo\Tools\Notification\RecordService as NotificationRecordService;
use Espo\Tools\EmailNotification\Processor as EmailNotificationProcessor;
use Espo\ORM\Relation\RDBRelations;
use PDOException;
use Espo\Tools\OAuthServer\AuthorizationService;
use Espo\Tools\OAuthServer\Entities\AccessToken;
use Espo\Tools\OAuthServer\Entities\AuthorizationCode;
use Espo\Tools\OAuthServer\Entities\RefreshToken;
use Espo\Tools\OAuthServer\League\AuthorizationRequestStorage;
use Espo\Tools\OAuthServer\League\AuthorizationServerFactory;
use Espo\Tools\OAuthServer\Record\RevokeService;
use Espo\Tools\OAuthServer\Record\RevokeService\Params as RevokeParams;
use Espo\Tools\OAuthServer\Repository\ClientRepository;
use Espo\Tools\OAuthServer\Scope\ScopeSorter;
use Espo\Tools\OAuthServer\Scope\ScopeValidator;
use Espo\Tools\OAuthServer\UserValidation;
use Espo\Tools\Pipeline\CacheClearer as PipelineCacheClearer;
use Espo\Tools\Pipeline\MoveService as PipelineMoveService;
use Espo\Tools\User\UserUtil;
use League\OAuth2\Server\AuthorizationServer;
use League\OAuth2\Server\Entities\ClientEntityInterface;
use League\OAuth2\Server\RequestTypes\AuthorizationRequest;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use Slim\Psr7\Response as Psr7Response;

/**
 * Wave #206 TDD regressions closing QA [01:46] Wave #204 audit (3 HIGH / 5 MEDIUM)
 * and Strict Quality Auditor (631d985c) 5 findings:
 * 1. Note\AccessChecker: regular-admin edit/delete requires checkEntityRead(); TARGET_USERS
 *    soft-deleted creator fail-closed & multi-recipient AND semantics; TARGET_ALL isGlobal();
 *    hasMandatoryAccessControlFilter() checks accessControlFilterResolverClassName.
 * 2. Authentication & OAuthServer: explicit impersonation marker, Authorization-header
 *    authTokenId/authLogRecordId isolation, and fail-closed OAuth2 UserValidation/authorizeComplete.
 * 3. Contact\Accounts & Account\Contacts: symmetric AfterUnrelate/AfterRelate, stub Contact reload,
 *    and accountsIds-only stale primary eviction.
 * 4. ACL cache & DeletedRestorers: Role/Portal DeletedRestorer + recordDefs, Clearer::clearForPortalUser()
 *    withDeleted(), Team\ClearAclCache defaultTeamId cleanup, User\DeletedRestorer stub reload +
 *    updateCacheTimestamp(), User\AfterUpdate dual-scope cache clear on type switch, User\ClearAclCache AfterRemove.
 * 5. OAuthServer\Record\RevokeService: in-tx withDeleted() userName lock, adminOnly locked-IDs
 *    without FOR UPDATE join, and global User FOR UPDATE lock.
 * 6. Meeting\Service: setAcceptance/getAttendees/massSet* entityType allowlist + scope/entity READ ACL.
 * 7. Pipeline{,Stage}\DeletedRestorer: reject missing pipelineId, withDeleted() stage lock, live-row
 *    order/deleted + gap detection, and nested-tx afterRollback in-memory order restoration.
 * 8. Tools\Import\Import: whitespace BOOL updateBy -> false; empty nullable string updateBy -> null
 *    (TYPE_VALIDATION under ACTION_CREATE_AND_UPDATE), preserving empty id create semantics.
 */
class Wave206AuditFixesTest extends TestCase
{
    public function testNoteAccessCheckerEnforcesReadOnRegularAdminEditDeleteAndHardensTargetUsersAllAndResolver(): void
    {
        $regularAdmin = $this->createMock(User::class);
        $regularAdmin->method('getId')->willReturn('admin-reg');
        $regularAdmin->method('isEffectiveAdmin')->willReturn(true);
        $regularAdmin->method('isSuperAdmin')->willReturn(false);
        $regularAdmin->method('isPortal')->willReturn(false);

        $superAdmin = $this->createMock(User::class);
        $superAdmin->method('getId')->willReturn('admin-super');
        $superAdmin->method('isEffectiveAdmin')->willReturn(true);
        $superAdmin->method('isSuperAdmin')->willReturn(true);
        $superAdmin->method('isPortal')->willReturn(false);

        $normalUser = $this->createMock(User::class);
        $normalUser->method('getId')->willReturn('user-normal');

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('tryCheck')->willReturnCallback(
            static function (User $u, mixed $target, ?string $action = null) use ($superAdmin): bool {
                if ($target === $superAdmin) {
                    return $u->isSuperAdmin();
                }

                return true;
            }
        );
        $aclManager->method('getLevel')->willReturn(Table::LEVEL_ALL);

        $emptySb = $this->createMock(RDBSelectBuilder::class);
        $emptySb->method('findOne')->willReturn(null);
        $genericRepo = $this->createMock(RDBRepository::class);
        $genericRepo->method('clone')->willReturn($emptySb);

        $em = $this->createMock(EntityManager::class);
        $em->method('getEntityById')->willReturnCallback(
            static fn (string $type, string $id): ?Entity => match ([$type, $id]) {
                [User::ENTITY_TYPE, 'admin-super'] => $superAdmin,
                [User::ENTITY_TYPE, 'user-normal'] => $normalUser,
                default => null, // soft-deleted or hard-deleted
            }
        );
        $em->method('getRepository')->willReturn($genericRepo);
        $em->method('hasRepository')->willReturn(true);

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')->willReturnCallback(static function (array $path): mixed {
            if ($path === ['selectDefs', 'ImportError', 'accessControlFilterResolverClassName']) {
                return 'Espo\\Classes\\Select\\ImportError\\AccessControlFilterResolver';
            }

            if ($path === ['selectDefs', 'CustomAllRestricted', 'accessControlFilterClassNameMap', 'all']) {
                return 'Espo\\Custom\\AllFilter';
            }

            if ($path[0] === 'scopes' && ($path[2] ?? null) === 'entity') {
                return true;
            }

            return null;
        });

        $checker = new NoteAccessChecker(
            $this->createMock(DefaultAccessChecker::class),
            $aclManager,
            $em,
            $this->createMock(Config::class),
        );
        $checker->setMetadata($metadata);
        $scopeData = ScopeData::fromRaw(true);

        // 1. QA HIGH-1: Regular admin MUST NOT edit or delete an unreadable SuperAdmin TARGET_SELF note.
        $saSelfNote = $this->createMock(Note::class);
        $saSelfNote->method('getType')->willReturn(Note::TYPE_POST);
        $saSelfNote->method('getData')->willReturn((object) []);
        $saSelfNote->method('getTargetType')->willReturn(Note::TARGET_SELF);
        $saSelfNote->method('getCreatedById')->willReturn('admin-super');

        $this->assertFalse(
            $checker->checkEntityEdit($regularAdmin, $saSelfNote, $scopeData),
            'QA HIGH-1: Regular admin must not edit unreadable SuperAdmin private note (PUT {} read oracle).'
        );
        $this->assertFalse(
            $checker->checkEntityDelete($regularAdmin, $saSelfNote, $scopeData),
            'QA HIGH-1: Regular admin must not delete unreadable SuperAdmin private note.'
        );
        $this->assertTrue(
            $checker->checkEntityEdit($superAdmin, $saSelfNote, $scopeData),
            'SuperAdmin retains full edit access on Note.'
        );
        $this->assertTrue(
            $checker->checkEntityDelete($superAdmin, $saSelfNote, $scopeData),
            'SuperAdmin retains full delete access on Note.'
        );

        // 2. QA HIGH-3a: TARGET_USERS with soft-deleted creator (getEntityById === null) must fail closed.
        $deletedCreatorUsersNote = $this->createMock(Note::class);
        $deletedCreatorUsersNote->method('getType')->willReturn(Note::TYPE_POST);
        $deletedCreatorUsersNote->method('getData')->willReturn((object) []);
        $deletedCreatorUsersNote->method('getTargetType')->willReturn(Note::TARGET_USERS);
        $deletedCreatorUsersNote->method('getCreatedById')->willReturn('deleted-super-admin');
        $deletedCreatorUsersNote->method('getLinkMultipleIdList')->with('users')->willReturn(['user-normal']);

        $this->assertFalse(
            $checker->checkEntityRead($regularAdmin, $deletedCreatorUsersNote, $scopeData),
            'QA HIGH-3: TARGET_USERS note with soft-deleted creator must fail closed for non-recipient regular admin.'
        );

        // 3. QA HIGH-3b: TARGET_USERS addressed to [SuperAdmin, RegularUser] must use AND semantics (deny regular admin).
        $mixedRecipientsNote = $this->createMock(Note::class);
        $mixedRecipientsNote->method('getType')->willReturn(Note::TYPE_POST);
        $mixedRecipientsNote->method('getData')->willReturn((object) []);
        $mixedRecipientsNote->method('getTargetType')->willReturn(Note::TARGET_USERS);
        $mixedRecipientsNote->method('getCreatedById')->willReturn('user-normal');
        $mixedRecipientsNote->method('getLinkMultipleIdList')->with('users')->willReturn(['admin-super', 'user-normal']);

        $this->assertFalse(
            $checker->checkEntityRead($regularAdmin, $mixedRecipientsNote, $scopeData),
            'QA HIGH-3: TARGET_USERS with [SuperAdmin, RegularUser] must NOT leak to regular admin via OR semantics.'
        );

        // 4. QA HIGH-3c: TARGET_ALL must require $entity->isGlobal() === true for regular admin.
        $nonGlobalAllNote = $this->createMock(Note::class);
        $nonGlobalAllNote->method('getType')->willReturn(Note::TYPE_POST);
        $nonGlobalAllNote->method('getData')->willReturn((object) []);
        $nonGlobalAllNote->method('getTargetType')->willReturn(Note::TARGET_ALL);
        $nonGlobalAllNote->method('getCreatedById')->willReturn('user-normal');
        $nonGlobalAllNote->method('isGlobal')->willReturn(false);

        $this->assertFalse(
            $checker->checkEntityRead($regularAdmin, $nonGlobalAllNote, $scopeData),
            'QA HIGH-3: TARGET_ALL note with isGlobal=false must be denied for regular admin.'
        );

        // 5. QA HIGH-3d: hasMandatoryAccessControlFilter() must detect accessControlFilterResolverClassName (ImportError).
        $hardDeletedResolverNote = $this->createMock(Note::class);
        $hardDeletedResolverNote->method('getType')->willReturn(Note::TYPE_POST);
        $hardDeletedResolverNote->method('getData')->willReturn((object) []);
        $hardDeletedResolverNote->method('getRelatedType')->willReturn('ImportError');
        $hardDeletedResolverNote->method('getRelatedId')->willReturn('hard-deleted-err-1');
        $hardDeletedResolverNote->method('getTargetType')->willReturn(Note::TARGET_ALL);
        $hardDeletedResolverNote->method('isGlobal')->willReturn(true);

        $this->assertFalse(
            $checker->checkEntityRead($regularAdmin, $hardDeletedResolverNote, $scopeData),
            'QA HIGH-3: Hard-deleted related entity with selectDefs.<Type>.accessControlFilterResolverClassName must fail closed for regular admin.'
        );

        // 6. Wave #206 R1 Blocker #2: Hard-deleted related entity with selectDefs.<Type>.accessControlFilterClassNameMap.all must also fail closed.
        $hardDeletedAllFilterNote = $this->createMock(Note::class);
        $hardDeletedAllFilterNote->method('getType')->willReturn(Note::TYPE_POST);
        $hardDeletedAllFilterNote->method('getData')->willReturn((object) []);
        $hardDeletedAllFilterNote->method('getRelatedType')->willReturn('CustomAllRestricted');
        $hardDeletedAllFilterNote->method('getRelatedId')->willReturn('hard-deleted-all-1');
        $hardDeletedAllFilterNote->method('getTargetType')->willReturn(Note::TARGET_ALL);
        $hardDeletedAllFilterNote->method('isGlobal')->willReturn(true);

        $this->assertFalse(
            $checker->checkEntityRead($regularAdmin, $hardDeletedAllFilterNote, $scopeData),
            'Wave #206 R1 Blocker #2: Hard-deleted related entity with selectDefs.<Type>.accessControlFilterClassNameMap.all must fail closed for regular admin.'
        );
    }

    public function testAuthenticationImpersonationIsolationAndOAuthAuthorizeBlocksImpersonatedSession(): void
    {
        $userDefs = [
            'attributes' => [
                Attribute::ID => ['type' => Entity::ID],
                'userName' => ['type' => Entity::VARCHAR],
                'isActive' => ['type' => Entity::BOOL],
                'type' => ['type' => Entity::VARCHAR],
                'teamsIds' => ['type' => Entity::JSON_ARRAY, 'notStorable' => true, 'isLinkMultipleIdList' => true, 'relation' => 'teams'],
                'ipAddress' => ['type' => Entity::VARCHAR, 'notStorable' => true],
                'token' => ['type' => Entity::VARCHAR, 'notStorable' => true],
                'authTokenId' => ['type' => Entity::ID, 'notStorable' => true],
                'authLogRecordId' => ['type' => Entity::ID, 'notStorable' => true],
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

        $userRdbRepo = $this->createMock(RDBRepository::class);
        $userRdbRepo->method('getRelation')->willReturn($teamsRel);

        $ormMetadata = $this->createMock(OrmMetadata::class);
        $ormMetadata->method('getDefs')->willReturn($this->createMock(Defs::class));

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
        $authToken->method('getId')->willReturn('admin-tok-id');
        $authToken->method('getToken')->willReturn('raw-admin-tok');
        $authToken->method('isActive')->willReturn(true);
        $authToken->method('getUserId')->willReturn('admin-id');
        $authToken->method('getPortalId')->willReturn(null);

        $authLogRecord = $this->createMock(AuthLogRecord::class);
        $authLogRecord->method('getId')->willReturn('admin-log-id');
        $authLogRecord->method('get')->willReturnCallback(static fn (string $a): mixed => $a === 'userId' ? 'admin-id' : null);

        $authTokenManager = $this->createMock(AuthTokenManager::class);
        $authTokenManager->method('get')->with('raw-admin-tok')->willReturn($authToken);

        $authLogRepo = $this->createMock(AuthLogRecordRepository::class);
        $authLogRepo->method('findOneByAuthTokenId')->with('admin-tok-id')->willReturn($authLogRecord);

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
            authLogRecordRepository: $authLogRepo,
        );

        // 1. Authorization header + X-Another-User must mark victim as impersonated and NOT stamp admin authTokenId/authLogRecordId.
        $requestHeader = $this->createMock(Request::class);
        $requestHeader->method('getHeader')->willReturnCallback(static fn (string $name): ?string => match ($name) {
            HeaderKey::AUTHORIZATION => 'Basic YWRtaW46cmF3LWFkbWluLXRvaw==',
            'X-Another-User' => 'victim',
            default => null,
        });
        $requestHeader->method('getCookieParam')->willReturn(null);
        $requestHeader->method('getServerParam')->willReturn(null);
        $requestHeader->method('getMethod')->willReturn('GET');

        $data = AuthenticationData::create()
            ->withUsername('admin')
            ->withPassword('raw-admin-tok')
            ->withByTokenOnly(true);

        $result = $auth->login($data, $requestHeader, $this->createMock(Response::class));
        $this->assertTrue($result->isSuccess());
        $this->assertTrue(
            $victimUser->isImpersonated(),
            'QA HIGH-2: Authentication must explicitly mark X-Another-User impersonated user.'
        );
        $this->assertSame('raw-admin-tok', $victimUser->get(User::FIELD_TOKEN), 'LoginAs browser flow retains admin token on App/user.');
        $this->assertFalse(
            $victimUser->has(User::ATTR_AUTH_TOKEN_ID),
            'QA HIGH-2: Authorization-header path must NOT stamp admin authTokenId onto impersonated victim.'
        );
        $this->assertFalse(
            $victimUser->has(User::ATTR_AUTH_LOG_RECORD_ID),
            'QA HIGH-2: processAuthLogRecord() must NOT stamp admin authLogRecordId onto impersonated victim.'
        );

        // 2. OAuthServer UserValidation::assertValid() must reject impersonated users.
        $userValidation = new UserValidation();
        $forbiddenThrown = false;
        try {
            $userValidation->assertValid($victimUser);
        } catch (Forbidden) {
            $forbiddenThrown = true;
        }
        $this->assertTrue($forbiddenThrown, 'QA HIGH-2: UserValidation::assertValid() must reject X-Another-User impersonated session.');

        // 3. AuthorizationService::authorizeComplete() must reject impersonated session (even if authTokenId === null & UserValidation mocked).
        $clientEntity = $this->createMock(ClientEntityInterface::class);
        $clientEntity->method('getIdentifier')->willReturn('cid-imp');
        $authRequest = new AuthorizationRequest();
        $authRequest->setClient($clientEntity);
        $authRequest->setRedirectUri('https://client.example.com/cb');
        $authRequest->setScopes([]);

        $storage = $this->createMock(AuthorizationRequestStorage::class);
        $storage->method('get')->with('cid-imp')->willReturn($authRequest);

        $appState = $this->createMock(ApplicationState::class);
        $appState->method('getUser')->willReturn($victimUser);

        $authServer = $this->createMock(AuthorizationServer::class);
        $authServer->expects($this->never())->method('completeAuthorizationRequest');
        $serverFactory = $this->createMock(AuthorizationServerFactory::class);
        $serverFactory->method('create')->willReturn($authServer);

        $authService = new AuthorizationService(
            $serverFactory,
            $appState,
            $storage,
            $this->createMock(ScopeSorter::class),
            $this->createMock(ClientRepository::class),
            $this->createMock(UserValidation::class), // even if mocked, assertUser() itself must fail closed
            $this->createMock(ScopeValidator::class),
            $this->createMock(EntityManager::class),
        );

        $resp = $authService->authorizeComplete('cid-imp', new Psr7Response(), true, []);
        $this->assertGreaterThanOrEqual(300, $resp->getStatusCode(), 'QA HIGH-2: authorizeComplete() must deny impersonated session.');
    }

    public function testContactAccountsAndAccountContactsSymmetricRelateUnrelateAndStalePrimaryEviction(): void
    {
        // 1. Contact\Accounts must implement AfterUnrelate and promote next active Account when unrelating primary.
        $this->assertTrue(
            is_subclass_of(ContactAccountsHook::class, AfterUnrelate::class),
            'Auditor F1: Contact\\Accounts must implement AfterUnrelate to clear/promote primary accountId on Contact-side unlink.'
        );

        $this->assertTrue(
            is_subclass_of(AccountContactsHook::class, AfterRelate::class),
            'Auditor F1: Account\\Contacts must implement typed AfterRelate.'
        );
        $this->assertTrue(
            is_subclass_of(AccountContactsHook::class, AfterUnrelate::class),
            'Auditor F1: Account\\Contacts must implement typed AfterUnrelate.'
        );

        // 2. Contact\Accounts::beforeSave() (setPrimary) must evict primary accountId when accountsIds removes it
        //    (without accountId or accountsColumns changing).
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
                'account' => ['type' => Entity::BELONGS_TO, 'entity' => 'Account'],
                'accounts' => ['type' => Entity::MANY_MANY, 'entity' => 'Account'],
            ],
        ];

        $accA = $this->createMock(Account::class);
        $accA->method('getId')->willReturn('acc-a');
        $accA->method('get')->with('name')->willReturn('Alpha');

        $accB = $this->createMock(Account::class);
        $accB->method('getId')->willReturn('acc-b');
        $accB->method('get')->with('name')->willReturn('Beta');

        $em = $this->createMock(EntityManager::class);
        $em->method('getEntityById')->willReturnCallback(static fn (string $type, string $id): ?Entity => match ([$type, $id]) {
            [Account::ENTITY_TYPE, 'acc-a'] => $accA,
            [Account::ENTITY_TYPE, 'acc-b'] => $accB,
            default => null,
        });

        $contact = $this->createMock(Contact::class);
        $contact->method('hasId')->willReturn(true);
        $contact->method('getId')->willReturn('c-1');
        $contact->method('get')->willReturnCallback(static fn (string $a): mixed => match ($a) {
            Contact::ATTR_ACCOUNT_ID => 'acc-a',
            'accountName' => 'Alpha',
            default => null,
        });
        // API/UI client updates BOTH accountsIds AND accountsColumns removing acc-a while keeping acc-b (Wave #206 R1 Blocker #1):
        $contact->method('isAttributeChanged')->willReturnCallback(
            static fn (string $a): bool => in_array($a, [Contact::FIELD_ACCOUNTS . 'Ids', Contact::FIELD_ACCOUNTS . 'Columns'], true)
        );
        $contact->method('getAccountsLinkMultiple')->willReturn(
            LinkMultiple::create([LinkMultipleItem::create('acc-b')->withName('Beta')])
        );
        $contactAccountSet = [];
        $contact->method('setAccount')->willReturnCallback(static function (?Link $link) use (&$contactAccountSet, $contact): Contact {
            $contactAccountSet[] = $link?->getId();

            return $contact;
        });

        $contactHook = new ContactAccountsHook($em);
        $contactHook->beforeSave($contact, SaveOptions::fromAssoc([]));

        $this->assertSame(
            [null, 'acc-b'],
            $contactAccountSet,
            'Auditor F1: Removing primary account from accountsIds must evict stale accountId and promote remaining active account.'
        );

        // 3. Account\Contacts::afterUnrelate() on stub Contact (no accountId loaded) must reload Contact,
        //    promote next active Account acc-b (not blindly set null), and pass skipAccountUnrelate => true.
        $loadedContact = new Contact(Contact::ENTITY_TYPE, $contactDefs, $em, $this->createMock(OrmHelper::class));
        $loadedContact->set(Attribute::ID, 'c-2');
        $loadedContact->set(Contact::ATTR_ACCOUNT_ID, 'acc-a');
        $loadedContact->set('accountName', 'Alpha');
        $loadedContact->setAsFetched();

        $stubContact = new Contact(Contact::ENTITY_TYPE, $contactDefs, $em, $this->createMock(OrmHelper::class));
        $stubContact->set(Attribute::ID, 'c-2'); // stub from unrelateById(): accountId NOT set

        $relSb = $this->createMock(RDBRelationSelectBuilder::class);
        $relSb->method('select')->willReturnSelf();
        $relSb->method('where')->willReturnSelf();
        $relSb->method('order')->willReturnSelf();
        $relSb->method('findOne')->willReturn($accB);

        $rel = $this->createMock(RDBRelation::class);
        $rel->method('select')->willReturn($relSb);

        $savedOptions = null;
        $emAccHook = $this->createMock(EntityManager::class);
        $emAccHook->method('getEntityById')->willReturnCallback(
            static fn (string $type, string $id): ?Entity => ($type === Contact::ENTITY_TYPE && $id === 'c-2') ? $loadedContact : null
        );
        $emAccHook->method('getRelation')->with($loadedContact, Contact::FIELD_ACCOUNTS)->willReturn($rel);
        $emAccHook->expects($this->once())->method('saveEntity')->willReturnCallback(
            static function (Entity $e, array $opts) use (&$savedOptions): void {
                $savedOptions = $opts;
            }
        );

        $accHook = new AccountContactsHook($emAccHook);
        $accHook->afterUnrelate($accA, 'contacts', $stubContact, UnrelateOptions::fromAssoc([]));

        $this->assertSame('acc-b', $loadedContact->get(Contact::ATTR_ACCOUNT_ID), 'Auditor F1: Account\\Contacts::afterUnrelate() must reload stub Contact and promote next active Account.');
        $this->assertTrue((bool) ($savedOptions['skipAccountUnrelate'] ?? false));
        $this->assertTrue((bool) ($savedOptions[SaveOption::SILENT] ?? false));

        // 4. Wave #206 R2 Blocker: setPrimary() with skipAccountUnrelate => true must NOT resurrect stale hydrated accountsIds
        //    when afterUnrelate() clears primary accountId to null!
        $hydratedContact = $this->createMock(Contact::class);
        $hydratedContact->method('hasId')->willReturn(true);
        $hydratedContact->method('getId')->willReturn('c-hydrated');
        $hydratedContact->method('get')->willReturnCallback(static fn (string $a): mixed => null);
        $hydratedContact->method('isAttributeChanged')->willReturnCallback(
            static fn (string $a): bool => $a === Contact::ATTR_ACCOUNT_ID
        );
        $hydratedContact->method('getAccountsLinkMultiple')->willReturn(
            LinkMultiple::create([LinkMultipleItem::create('acc-a')->withName('Alpha')])
        );
        $hydratedContact->expects($this->never())->method('setAccount');

        $contactHook->beforeSave($hydratedContact, SaveOptions::fromAssoc([
            SaveOption::SILENT => true,
            'skipAccountUnrelate' => true,
        ]));

        // And afterUnrelate() itself prunes removed accountId from in-memory hydrated accountsIds.
        $loadedWithHydrated = new Contact(Contact::ENTITY_TYPE, $contactDefs, $em, $this->createMock(OrmHelper::class));
        $loadedWithHydrated->set(Attribute::ID, 'c-3');
        $loadedWithHydrated->set(Contact::ATTR_ACCOUNT_ID, 'acc-a');
        $loadedWithHydrated->set('accountsIds', ['acc-a', 'acc-b']);
        $loadedWithHydrated->setAsFetched();

        $emPrune = $this->createMock(EntityManager::class);
        $emPrune->method('getRelation')->with($loadedWithHydrated, Contact::FIELD_ACCOUNTS)->willReturn($rel);
        $emPrune->expects($this->once())->method('saveEntity');

        (new AccountContactsHook($emPrune))->afterUnrelate($accA, 'contacts', $loadedWithHydrated, UnrelateOptions::fromAssoc([]));
        $this->assertSame(['acc-b'], $loadedWithHydrated->get('accountsIds'), 'Wave #206 R2 Blocker: afterUnrelate() must prune unrelated accountId from in-memory accountsIds.');
    }

    public function testAclCacheInvalidationRestorersDeletedPortalsTeamUnrelateAndUserTypeSwitch(): void
    {
        // 1. QA MEDIUM-1 / Auditor F2: Role and Portal must have DeletedRestorer classes registered in recordDefs.
        $roleDef = json_decode((string) file_get_contents(dirname(__DIR__, 4) . '/application/Espo/Resources/metadata/recordDefs/Role.json'), true);
        $portalDef = json_decode((string) file_get_contents(dirname(__DIR__, 4) . '/application/Espo/Resources/metadata/recordDefs/Portal.json'), true);

        $this->assertSame(
            'Espo\\Classes\\Record\\Role\\DeletedRestorer',
            $roleDef['deletedRestorerClassName'] ?? null,
            'QA MEDIUM-1: recordDefs/Role.json must register Role\\DeletedRestorer.'
        );
        $this->assertSame(
            'Espo\\Classes\\Record\\Portal\\DeletedRestorer',
            $portalDef['deletedRestorerClassName'] ?? null,
            'QA MEDIUM-1: recordDefs/Portal.json must register Portal\\DeletedRestorer.'
        );
        $this->assertTrue(class_exists('Espo\\Classes\\Record\\Role\\DeletedRestorer'));
        $this->assertTrue(class_exists('Espo\\Classes\\Record\\Portal\\DeletedRestorer'));

        // 2. Auditor F2: Clearer::clearForPortalUser() must query Portal with withDeleted().
        $capturedPortalSelect = null;
        $portal = $this->createMock(Portal::class);
        $portal->method('getId')->willReturn('portal-deleted-1');

        $portalSb = $this->createMock(RDBSelectBuilder::class);
        $portalSb->method('find')->willReturn(new EntityCollection([$portal], Portal::ENTITY_TYPE));

        $portalRepo = $this->createMock(RDBRepository::class);
        $portalRepo->method('clone')->willReturnCallback(static function (Select $s) use (&$capturedPortalSelect, $portalSb): RDBSelectBuilder {
            $capturedPortalSelect = $s;

            return $portalSb;
        });

        $emClearer = $this->createMock(EntityManager::class);
        $emClearer->method('getRDBRepositoryByClass')->with(Portal::class)->willReturn($portalRepo);

        $removedPaths = [];
        $fileManager = $this->createMock(FileManager::class);
        $fileManager->method('remove')->willReturnCallback(static function (string $p) use (&$removedPaths): bool {
            $removedPaths[] = $p;

            return true;
        });

        $portalUser = $this->createMock(User::class);
        $portalUser->method('getId')->willReturn('u-portal-1');
        $portalUser->method('isPortal')->willReturn(true);

        $clearer = new AclCacheClearer(
            $fileManager,
            $emClearer,
            $this->createMock(SystemState::class),
            $this->createMock(EventDispatcher::class),
        );
        $clearer->clearForUser($portalUser);

        $this->assertInstanceOf(Select::class, $capturedPortalSelect, 'Auditor F2: Clearer::clearForPortalUser() must use SelectBuilder with withDeleted().');
        $this->assertTrue((bool) ($capturedPortalSelect->getRaw()['withDeleted'] ?? false));
        $this->assertContains('data/cache/application/aclPortal/portal-deleted-1/u-portal-1.php', $removedPaths);

        // 3. QA MEDIUM-2 / Auditor F2: Hooks\Team\ClearAclCache::afterUnrelate('users') must clear user.defaultTeamId.
        $executedUpdates = [];
        $matchedStmt = $this->createMock(\PDOStatement::class);
        $matchedStmt->method('rowCount')->willReturn(1);
        $queryExecutor = $this->createMock(QueryExecutor::class);
        $queryExecutor->method('execute')->willReturnCallback(static function (mixed $q) use (&$executedUpdates, $matchedStmt): \PDOStatement {
            $executedUpdates[] = $q;

            return $matchedStmt;
        });

        $txZero = $this->createMock(TransactionManager::class);
        $txZero->method('getLevel')->willReturn(0);

        $emTeam = $this->createMock(EntityManager::class);
        $emTeam->method('getQueryBuilder')->willReturn(new QueryBuilder());
        $emTeam->method('getQueryExecutor')->willReturn($queryExecutor);
        $emTeam->method('getTransactionManager')->willReturn($txZero);

        $team = $this->createMock(Team::class);
        $team->method('getId')->willReturn('team-9');

        $stubUser = $this->createMock(User::class);
        $stubUser->method('getId')->willReturn('user-9');
        $stubUser->method('has')->with('defaultTeamId')->willReturn(false);

        $teamHook = new TeamClearAclCache(
            $this->createMock(AclCacheClearer::class),
            $this->createMock(DataManager::class),
        );
        $teamHook->setEntityManager($emTeam);
        $teamHook->afterUnrelate($team, 'users', $stubUser, UnrelateOptions::fromAssoc([]));

        $this->assertCount(1, $executedUpdates, 'QA MEDIUM-2: Team\\ClearAclCache::afterUnrelate("users") must execute conditional defaultTeamId=NULL update.');
        $this->assertInstanceOf(Update::class, $executedUpdates[0]);

        // 3b. Wave #206 R1 Blocker #3: Team\ClearAclCache::afterUnrelate() in active tx must clear defaultTeamName
        //     and register addAfterRollbackCallback() restoring defaultTeamId + defaultTeamName on rollback.
        $teamRollbackCbs = [];
        $txActive = $this->createMock(TransactionManager::class);
        $txActive->method('getLevel')->willReturn(1);
        $txActive->method('addAfterCommitCallback');
        $txActive->method('addAfterRollbackCallback')->willReturnCallback(static function (Closure $cb) use (&$teamRollbackCbs): void {
            $teamRollbackCbs[] = $cb;
        });

        $emTeamTx = $this->createMock(EntityManager::class);
        $emTeamTx->method('getQueryBuilder')->willReturn(new QueryBuilder());
        $emTeamTx->method('getQueryExecutor')->willReturn($queryExecutor);
        $emTeamTx->method('getTransactionManager')->willReturn($txActive);

        $loadedTeamUser = new User(User::ENTITY_TYPE, [
            'attributes' => [
                Attribute::ID => ['type' => Entity::ID],
                'defaultTeamId' => ['type' => Entity::FOREIGN_ID],
                'defaultTeamName' => ['type' => Entity::FOREIGN],
            ],
        ], $emTeamTx, $this->createMock(OrmHelper::class));
        $loadedTeamUser->set(Attribute::ID, 'user-tx-9');
        $loadedTeamUser->set('defaultTeamId', 'team-9');
        $loadedTeamUser->set('defaultTeamName', 'Team Nine');

        $teamHookTx = new TeamClearAclCache(
            $this->createMock(AclCacheClearer::class),
            $this->createMock(DataManager::class),
        );
        $teamHookTx->setEntityManager($emTeamTx);
        $teamHookTx->afterUnrelate($team, 'users', $loadedTeamUser, UnrelateOptions::fromAssoc([]));

        $this->assertNull($loadedTeamUser->get('defaultTeamId'));
        $this->assertNull($loadedTeamUser->get('defaultTeamName'));
        $this->assertCount(1, $teamRollbackCbs, 'Wave #206 R1 Blocker #3: Must register rollback callback inside active tx.');
        $teamRollbackCbs[0]();
        $this->assertSame('team-9', $loadedTeamUser->get('defaultTeamId'), 'Rollback must restore defaultTeamId.');
        $this->assertSame('Team Nine', $loadedTeamUser->get('defaultTeamName'), 'Rollback must restore defaultTeamName.');

        // 4. QA MEDIUM-3: User\DeletedRestorer must reload stub User type post-commit AND call updateCacheTimestamp().
        $loadedPortalUser = $this->createMock(User::class);
        $loadedPortalUser->method('getId')->willReturn('u-restored-portal');
        $loadedPortalUser->method('getType')->willReturn(User::TYPE_PORTAL);
        $loadedPortalUser->method('isPortal')->willReturn(true);

        $stubRestoredUser = $this->createMock(User::class);
        $stubRestoredUser->method('getId')->willReturn('u-restored-portal');
        $stubRestoredUser->method('getUserName')->willReturn('puser');
        $stubRestoredUser->method('has')->willReturn(false);
        $stubRestoredUser->method('getType')->willReturn(null);

        $clearedTargetUsers = [];
        $clearerMock = $this->createMock(AclCacheClearer::class);
        $clearerMock->method('clearForUser')->willReturnCallback(static function (User $u) use (&$clearedTargetUsers): void {
            $clearedTargetUsers[] = $u;
        });

        $timestampUpdated = false;
        $dataManagerMock = $this->createMock(DataManager::class);
        $dataManagerMock->method('updateCacheTimestamp')->willReturnCallback(static function () use (&$timestampUpdated): void {
            $timestampUpdated = true;
        });

        $ifMock = $this->createMock(InjectableFactory::class);
        $ifMock->method('create')->willReturnMap([
            [AclCacheClearer::class, $clearerMock],
            [DataManager::class, $dataManagerMock],
        ]);

        $userDataSb = $this->createMock(RDBSelectBuilder::class);
        $userDataSb->method('where')->willReturnSelf();
        $userDataSb->method('forUpdate')->willReturnSelf();
        $userDataSb->method('findOne')->willReturn($this->createMock(UserData::class));
        $userDataRepo = $this->createMock(RDBRepository::class);
        $userDataRepo->method('where')->willReturn($userDataSb);

        $afterCommitCbs = [];
        $txUser = $this->createMock(TransactionManager::class);
        $txUser->method('run')->willReturnCallback(static function (Closure $fn) use (&$afterCommitCbs): void {
            $fn();
            foreach ($afterCommitCbs as $cb) {
                $cb();
            }
        });
        $txUser->method('addAfterCommitCallback')->willReturnCallback(static function (Closure $cb) use (&$afterCommitCbs): void {
            $afterCommitCbs[] = $cb;
        });

        $emUserRest = $this->createMock(EntityManager::class);
        $emUserRest->method('getTransactionManager')->willReturn($txUser);
        $emUserRest->method('getRDBRepositoryByClass')->with(UserData::class)->willReturn($userDataRepo);
        $emUserRest->method('getEntityById')->with(User::ENTITY_TYPE, 'u-restored-portal')->willReturn($loadedPortalUser);

        $userUtil = $this->createMock(UserUtil::class);

        $userRestorer = new UserDeletedRestorer($this->createMock(DefaultRestorer::class), $userUtil);
        $userRestorer->setEntityManager($emUserRest);
        $userRestorer->setInjectableFactory($ifMock);
        $userRestorer->restore($stubRestoredUser);

        $this->assertSame([$loadedPortalUser], $clearedTargetUsers, 'QA MEDIUM-3: User\\DeletedRestorer must reload stub User type before calling clearForUser().');
        $this->assertTrue($timestampUpdated, 'QA MEDIUM-3: User\\DeletedRestorer must call DataManager::updateCacheTimestamp() post-commit.');

        // 5. QA MEDIUM-3: User\AfterUpdate must clear BOTH regular and portal caches when type switches portal <-> regular.
        $switchedTypesCleared = [];
        $switchClearer = $this->createMock(AclCacheClearer::class);
        $switchClearer->method('clearForUser')->willReturnCallback(static function (User $u) use (&$switchedTypesCleared): void {
            $switchedTypesCleared[] = $u->isPortal() ? 'portal' : 'internal';
        });

        $emSwitch = $this->createMock(EntityManager::class);
        $emSwitch->method('getTransactionManager')->willReturn($txZero);

        $switchedUser = new User(User::ENTITY_TYPE, [
            'attributes' => [
                Attribute::ID => ['type' => Entity::ID],
                User::FIELD_TYPE => ['type' => Entity::VARCHAR],
            ],
        ], $emSwitch, $this->createMock(OrmHelper::class));
        $switchedUser->set(Attribute::ID, 'u-switch-1');
        $switchedUser->set(User::FIELD_TYPE, User::TYPE_PORTAL);
        $switchedUser->setAsFetched();
        $switchedUser->set(User::FIELD_TYPE, User::TYPE_REGULAR);

        $afterUpdate = new UserAfterUpdate($emSwitch, $switchClearer);
        $afterUpdate->process($switchedUser);

        $this->assertContains('internal', $switchedTypesCleared, 'QA MEDIUM-3: Switching portal->regular must clear internal ACL cache.');
        $this->assertContains('portal', $switchedTypesCleared, 'QA MEDIUM-3: Switching portal->regular must ALSO clear stale portal ACL cache.');

        // 6. Auditor F2: Hooks\User\ClearAclCache must implement AfterRemove.
        $this->assertTrue(
            is_subclass_of(UserClearAclCache::class, AfterRemove::class),
            'Auditor F2: Hooks\\User\\ClearAclCache must implement AfterRemove.'
        );
    }

    public function testOAuthRevokeServiceInTxUserNameWithDeletedAdminIdsNoJoinAndGlobalUserLock(): void
    {
        // 1. userName resolves INSIDE transaction with withDeleted()->forUpdate() (works on soft-deleted user!).
        $inTx = false;
        $userQueryInTx = false;
        $capturedUserSelect = null;

        $softDeletedAlice = $this->createMock(User::class);
        $softDeletedAlice->method('getId')->willReturn('u-soft-del-alice');

        $userSb = $this->createMock(RDBSelectBuilder::class);
        $userSb->method('find')->willReturn(new EntityCollection([$softDeletedAlice], User::ENTITY_TYPE));

        $userRepo = $this->createMock(RDBRepository::class);
        $userRepo->expects($this->never())->method('where'); // must NOT resolve unlocked outside tx!
        $userRepo->method('clone')->willReturnCallback(static function (Select $q) use (&$inTx, &$userQueryInTx, &$capturedUserSelect, $userSb): RDBSelectBuilder {
            $userQueryInTx = $inTx;
            $capturedUserSelect = $q;

            return $userSb;
        });

        $makeEmptyTokenRepo = function (string $entityType): RDBRepository {
            $sb = $this->createMock(RDBSelectBuilder::class);
            $sb->method('where')->willReturnSelf();
            $sb->expects($this->never())->method('join');
            $sb->method('order')->willReturnSelf();
            $sb->method('limit')->willReturnSelf();
            $sb->method('forUpdate')->willReturnSelf();
            $sb->method('find')->willReturn(new EntityCollection([], $entityType));

            $repo = $this->createMock(RDBRepository::class);
            $repo->method('select')->willReturn($sb);

            return $repo;
        };

        $tx = $this->createMock(TransactionManager::class);
        $tx->method('run')->willReturnCallback(static function (Closure $fn) use (&$inTx): void {
            $inTx = true;
            try {
                $fn();
            } finally {
                $inTx = false;
            }
        });

        $emUserName = $this->createMock(EntityManager::class);
        $emUserName->method('getTransactionManager')->willReturn($tx);
        $emUserName->method('getRDBRepositoryByClass')->willReturnMap([
            [User::class, $userRepo],
            [AuthorizationCode::class, $makeEmptyTokenRepo(AuthorizationCode::ENTITY_TYPE)],
            [RefreshToken::class, $makeEmptyTokenRepo(RefreshToken::ENTITY_TYPE)],
            [AccessToken::class, $makeEmptyTokenRepo(AccessToken::ENTITY_TYPE)],
        ]);

        (new RevokeService($emUserName))->revoke(new RevokeParams(userName: 'soft-deleted-alice'));

        $this->assertTrue($userQueryInTx, 'Auditor F3: userName lookup must execute INSIDE transaction.');
        $this->assertInstanceOf(Select::class, $capturedUserSelect);
        $this->assertTrue((bool) ($capturedUserSelect->getRaw()['withDeleted'] ?? false), 'Auditor F3: userName lookup must include withDeleted().');
        $this->assertTrue($capturedUserSelect->isForUpdate(), 'Auditor F3: userName lookup must lock User FOR UPDATE.');

        // 2. adminOnly: true must filter token queries by locked admin userIds with ZERO ->join('user') inside FOR UPDATE.
        $adminUser = $this->createMock(User::class);
        $adminUser->method('getId')->willReturn('admin-1');

        $adminUserSb = $this->createMock(RDBSelectBuilder::class);
        $adminUserSb->method('find')->willReturn(new EntityCollection([$adminUser], User::ENTITY_TYPE));
        $adminUserRepo = $this->createMock(RDBRepository::class);
        $adminUserRepo->method('clone')->willReturn($adminUserSb);

        $emAdmin = $this->createMock(EntityManager::class);
        $emAdmin->method('getTransactionManager')->willReturn($tx);
        $emAdmin->method('getRDBRepositoryByClass')->willReturnMap([
            [User::class, $adminUserRepo],
            [AuthorizationCode::class, $makeEmptyTokenRepo(AuthorizationCode::ENTITY_TYPE)],
            [RefreshToken::class, $makeEmptyTokenRepo(RefreshToken::ENTITY_TYPE)],
            [AccessToken::class, $makeEmptyTokenRepo(AccessToken::ENTITY_TYPE)],
        ]);

        (new RevokeService($emAdmin))->revoke(new RevokeParams(adminOnly: true));

        // 3. Global revoke (new Params()) must lock ALL User rows withDeleted()->order(id)->forUpdate() FIRST.
        $globalEvents = [];
        $globalUserSb = $this->createMock(RDBSelectBuilder::class);
        $globalUserSb->method('find')->willReturn(new EntityCollection([], User::ENTITY_TYPE));
        $globalUserRepo = $this->createMock(RDBRepository::class);
        $globalUserRepo->method('clone')->willReturnCallback(static function (Select $q) use (&$globalEvents, $globalUserSb): RDBSelectBuilder {
            if ($q->isForUpdate() && (bool) ($q->getRaw()['withDeleted'] ?? false)) {
                $globalEvents[] = 'User:FOR_UPDATE';
            }

            return $globalUserSb;
        });

        $makeTrackingTokenRepo = function (string $label, string $entityType) use (&$globalEvents): RDBRepository {
            $sb = $this->createMock(RDBSelectBuilder::class);
            $sb->method('where')->willReturnSelf();
            $sb->method('order')->willReturnSelf();
            $sb->method('limit')->willReturnSelf();
            $sb->method('forUpdate')->willReturnCallback(static function () use (&$globalEvents, $label, $sb): RDBSelectBuilder {
                $globalEvents[] = $label;

                return $sb;
            });
            $sb->method('find')->willReturn(new EntityCollection([], $entityType));
            $repo = $this->createMock(RDBRepository::class);
            $repo->method('select')->willReturn($sb);

            return $repo;
        };

        $emGlobal = $this->createMock(EntityManager::class);
        $emGlobal->method('getTransactionManager')->willReturn($tx);
        $emGlobal->method('getRDBRepositoryByClass')->willReturnMap([
            [User::class, $globalUserRepo],
            [AuthorizationCode::class, $makeTrackingTokenRepo('AC', AuthorizationCode::ENTITY_TYPE)],
            [RefreshToken::class, $makeTrackingTokenRepo('RT', RefreshToken::ENTITY_TYPE)],
            [AccessToken::class, $makeTrackingTokenRepo('AT', AccessToken::ENTITY_TYPE)],
        ]);

        (new RevokeService($emGlobal))->revoke(new RevokeParams());
        $this->assertSame(
            'User:FOR_UPDATE',
            $globalEvents[0] ?? null,
            'Auditor F3: Global revoke must lock all User rows withDeleted()->order(id)->forUpdate() BEFORE token tables.'
        );
    }

    public function testMeetingServiceSetAcceptanceGetAttendeesAndMassSetEnforceEntityTypeAndReadAcl(): void
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('u-att-1');

        // 1. setAcceptance() must reject disallowed entityType BEFORE DB lookup.
        $dummyFieldDefs = EntityDefs::fromRaw([
            'fields' => [
                'acceptanceStatus' => ['type' => 'enum', 'options' => ['None', 'Accepted']],
            ],
        ], 'Account');
        $defsForBadType = $this->createMock(Defs::class);
        $defsForBadType->method('getEntity')->willReturn($dummyFieldDefs);

        $emNoLookup = $this->createMock(EntityManager::class);
        $emNoLookup->method('getDefs')->willReturn($defsForBadType);
        $emNoLookup->expects($this->never())->method('getEntityById');

        $aclAll = $this->createMock(Acl::class);
        $aclAll->method('checkScope')->willReturn(true);
        $aclAll->method('checkField')->willReturn(true);

        $svcBadType = new MeetingService($user, $emNoLookup, $this->createMock(HookManager::class), $aclAll, $this->createMock(Metadata::class));

        $badTypeSetAcc = false;
        try {
            $svcBadType->setAcceptance('Account', 'acc-1', Meeting::ATTENDEE_STATUS_ACCEPTED);
        } catch (BadRequest) {
            $badTypeSetAcc = true;
        } catch (\Throwable) {
            $badTypeSetAcc = false;
        }
        $this->assertTrue($badTypeSetAcc, 'Auditor F4: setAcceptance() must reject disallowed entityType with BadRequest.');

        $badTypeMassHeld = false;
        try {
            $svcBadType->massSetHeld('Account', ['acc-1']);
        } catch (BadRequest) {
            $badTypeMassHeld = true;
        } catch (\Throwable) {
            $badTypeMassHeld = false;
        }
        $this->assertTrue($badTypeMassHeld, 'Auditor F4: massSetHeld() must reject disallowed entityType with BadRequest.');

        $badTypeMassNotHeld = false;
        try {
            $svcBadType->massSetNotHeld('Account', ['acc-1']);
        } catch (BadRequest) {
            $badTypeMassNotHeld = true;
        } catch (\Throwable) {
            $badTypeMassNotHeld = false;
        }
        $this->assertTrue($badTypeMassNotHeld, 'Auditor F4: massSetNotHeld() must reject disallowed entityType with BadRequest.');

        // 2. setAcceptance() and getAttendees() must check scope READ BEFORE getEntityById() (no 403-vs-404 oracle).
        $aclNoScope = $this->createMock(Acl::class);
        $aclNoScope->method('checkScope')->with(Meeting::ENTITY_TYPE, Table::ACTION_READ)->willReturn(false);

        $svcNoScope = new MeetingService($user, $emNoLookup, $this->createMock(HookManager::class), $aclNoScope, $this->createMock(Metadata::class));

        $forbiddenScopeSetAcc = false;
        try {
            $svcNoScope->setAcceptance(Meeting::ENTITY_TYPE, 'm-secret', Meeting::ATTENDEE_STATUS_ACCEPTED);
        } catch (Forbidden) {
            $forbiddenScopeSetAcc = true;
        }
        $this->assertTrue($forbiddenScopeSetAcc, 'Auditor F4: setAcceptance() must reject scope-forbidden user before getEntityById().');

        $forbiddenScopeGetAtt = false;
        try {
            $svcNoScope->getAttendees(Meeting::ENTITY_TYPE, 'm-secret');
        } catch (Forbidden) {
            $forbiddenScopeGetAtt = true;
        }
        $this->assertTrue($forbiddenScopeGetAtt, 'Auditor F4: getAttendees() must reject scope-forbidden user before getEntityById().');

        // 3. setAcceptance() must check checkEntityRead($entity) even if user is still linked in users.
        $meeting = $this->createMock(Meeting::class);
        $meeting->method('getId')->willReturn('m-unreadable');
        $meeting->method('hasLinkMultipleId')->with(Meeting::LINK_USERS, 'u-att-1')->willReturn(true);

        $entityDefs = EntityDefs::fromRaw([
            'fields' => [
                'acceptanceStatus' => [
                    'type' => 'enum',
                    'options' => ['None', 'Accepted', 'Declined', 'Tentative'],
                ],
            ],
        ], Meeting::ENTITY_TYPE);
        $defs = $this->createMock(Defs::class);
        $defs->method('getEntity')->with(Meeting::ENTITY_TYPE)->willReturn($entityDefs);

        $emReadableLookup = $this->createMock(EntityManager::class);
        $emReadableLookup->method('getDefs')->willReturn($defs);
        $emReadableLookup->method('getEntityById')->with(Meeting::ENTITY_TYPE, 'm-unreadable')->willReturn($meeting);
        $emReadableLookup->expects($this->never())->method('getRDBRepository');

        $aclDeniedEntity = $this->createMock(Acl::class);
        $aclDeniedEntity->method('checkScope')->with(Meeting::ENTITY_TYPE, Table::ACTION_READ)->willReturn(true);
        $aclDeniedEntity->method('checkEntityRead')->with($meeting)->willReturn(false);

        $svcDeniedEntity = new MeetingService($user, $emReadableLookup, $this->createMock(HookManager::class), $aclDeniedEntity, $this->createMock(Metadata::class));

        $forbiddenEntitySetAcc = false;
        try {
            $svcDeniedEntity->setAcceptance(Meeting::ENTITY_TYPE, 'm-unreadable', Meeting::ATTENDEE_STATUS_ACCEPTED);
        } catch (Forbidden) {
            $forbiddenEntitySetAcc = true;
        }
        $this->assertTrue($forbiddenEntitySetAcc, 'Auditor F4: setAcceptance() must deny attendee who lost READ ACL on Meeting.');
    }

    public function testPipelineAndStageDeletedRestorersRejectMissingParentLockWithDeletedDetectGapsAndRestoreOnRollback(): void
    {
        // 1. QA MEDIUM-4 / Auditor F5: PipelineStage\DeletedRestorer must throw Conflict when pipelineId is null or ''.
        $txDirect = $this->createMock(TransactionManager::class);
        $txDirect->method('run')->willReturnCallback(static fn (Closure $fn): mixed => $fn());

        $emOrphan = $this->createMock(EntityManager::class);
        $emOrphan->method('getTransactionManager')->willReturn($txDirect);

        $stageNoParent = $this->createMock(PipelineStage::class);
        $stageNoParent->method('getId')->willReturn('st-null-parent');
        $stageNoParent->method('get')->willReturnCallback(static fn (string $a): mixed => match ($a) {
            'pipelineId' => '',
            PipelineStage::FIELD_ORDER => 0,
            default => null,
        });

        $defaultRestorer = $this->createMock(DefaultRestorer::class);
        $defaultRestorer->expects($this->never())->method('restore');

        $stageRestorer = new PipelineStageDeletedRestorer(
            $defaultRestorer,
            $this->createMock(PipelineCacheClearer::class),
            $this->createMock(PipelineMoveService::class),
        );
        $stageRestorer->setEntityManager($emOrphan);

        $conflictOnEmptyParent = false;
        try {
            $stageRestorer->restore($stageNoParent);
        } catch (Conflict) {
            $conflictOnEmptyParent = true;
        }
        $this->assertTrue($conflictOnEmptyParent, 'QA MEDIUM-4 / Auditor F5: PipelineStage\\DeletedRestorer must fail closed with Conflict on empty/null pipelineId.');

        // 2. Pipeline\DeletedRestorer: detects non-contiguous out-of-range gap (active [0, 1], target live order = 5)
        //    AND registers afterRollbackCallback restoring in-memory order on outer rollback!
        $pipeEntity = new Pipeline(Pipeline::ENTITY_TYPE, [
            'attributes' => [
                Attribute::ID => ['type' => Entity::ID],
                Pipeline::FIELD_ORDER => ['type' => Entity::INT],
                Attribute::DELETED => ['type' => Entity::BOOL],
            ],
        ], $this->createMock(EntityManager::class));
        $pipeEntity->set(Attribute::ID, 'p-gap');
        $pipeEntity->set(Pipeline::FIELD_ORDER, 5);
        $pipeEntity->setAsFetched();

        $active0 = $this->createMock(Pipeline::class);
        $active0->method('getId')->willReturn('p-0');
        $active0->method('get')->willReturnCallback(static fn (string $a): mixed => $a === Attribute::DELETED ? false : 0);

        $active1 = $this->createMock(Pipeline::class);
        $active1->method('getId')->willReturn('p-1');
        $active1->method('get')->willReturnCallback(static fn (string $a): mixed => $a === Attribute::DELETED ? false : 1);

        $targetLocked = $this->createMock(Pipeline::class);
        $targetLocked->method('getId')->willReturn('p-gap');
        $targetLocked->method('get')->willReturnCallback(static fn (string $a): mixed => $a === Attribute::DELETED ? true : 5);

        $refreshed = $this->createMock(Pipeline::class);
        $refreshed->method('get')->with(Pipeline::FIELD_ORDER)->willReturn(2);

        $cloneSb = $this->createMock(RDBSelectBuilder::class);
        $cloneSb->method('find')->willReturn(new EntityCollection([$active0, $active1, $targetLocked], Pipeline::ENTITY_TYPE));

        $refreshSb = $this->createMock(RDBSelectBuilder::class);
        $refreshSb->method('select')->willReturnSelf();
        $refreshSb->method('where')->willReturnSelf();
        $refreshSb->method('findOne')->willReturn($refreshed);

        $pipeRepo = $this->createMock(RDBRepository::class);
        $pipeRepo->method('clone')->willReturn($cloneSb);
        $pipeRepo->method('select')->willReturn($refreshSb);

        $rollbackCbs = [];
        $txPipe = $this->createMock(TransactionManager::class);
        $txPipe->method('run')->willReturnCallback(static fn (Closure $fn): mixed => $fn());
        $txPipe->method('addAfterCommitCallback');
        $txPipe->method('addAfterRollbackCallback')->willReturnCallback(static function (Closure $cb) use (&$rollbackCbs): void {
            $rollbackCbs[] = $cb;
        });

        $emPipe = $this->createMock(EntityManager::class);
        $emPipe->method('getTransactionManager')->willReturn($txPipe);
        $emPipe->method('getRDBRepositoryByClass')->with(Pipeline::class)->willReturn($pipeRepo);

        $moveService = $this->createMock(PipelineMoveService::class);
        $moveService->expects($this->once())->method('reOrder')->with(Pipeline::class);

        $pipeRestorer = new PipelineDeletedRestorer(
            $this->createMock(DefaultRestorer::class),
            $this->createMock(PipelineCacheClearer::class),
            $moveService,
        );
        $pipeRestorer->setEntityManager($emPipe);
        $pipeRestorer->restore($pipeEntity);

        $this->assertSame(2, $pipeEntity->get(Pipeline::FIELD_ORDER), 'Auditor F5: Non-contiguous restored order=5 over active [0,1] must trigger reOrder() and refresh to 2.');
        $this->assertNotEmpty($rollbackCbs, 'QA MEDIUM-4: Pipeline\\DeletedRestorer must register addAfterRollbackCallback() when mutating in-memory $entity order.');

        foreach ($rollbackCbs as $cb) {
            $cb();
        }
        $this->assertSame(5, $pipeEntity->get(Pipeline::FIELD_ORDER), 'QA MEDIUM-4: After rollback, in-memory $entity order must be restored to pre-tx value 5.');
    }

    public function testImportUpdateByWhitespaceBoolParsesFalseAndEmptyNullableStringErrorsUnderCreateAndUpdate(): void
    {
        $entityDefs = EntityDefs::fromRaw([
            'attributes' => [
                Attribute::ID => ['type' => Entity::ID],
                'name' => ['type' => Entity::VARCHAR],
                'isActive' => ['type' => Entity::BOOL],
                'website' => ['type' => Entity::VARCHAR, 'len' => 255],
            ],
            'fields' => [
                'name' => ['type' => 'varchar'],
                'isActive' => ['type' => 'bool'],
                'website' => ['type' => 'url'],
            ],
        ], 'Account');
        $defs = $this->createMock(Defs::class);
        $defs->method('getEntity')->with('Account')->willReturn($entityDefs);

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('getScopeForbiddenAttributeList')->willReturn([]);
        $aclManager->method('getScopeForbiddenFieldList')->willReturn([]);
        $aclManager->method('check')->willReturn(true);

        $createdErrors = [];
        $em = $this->createMock(EntityManager::class);
        $em->method('getDefs')->willReturn($defs);
        $em->method('getNewEntity')->willReturnCallback(
            fn (string $type): CoreEntity => new CoreEntity($type, [
                'attributes' => [
                    Attribute::ID => ['type' => Entity::ID],
                    'type' => ['type' => Entity::VARCHAR],
                    'row' => ['type' => Entity::JSON_ARRAY],
                    'rowIndex' => ['type' => Entity::INT],
                    'exportRowIndex' => ['type' => Entity::INT],
                    'importId' => ['type' => Entity::ID],
                    'validationFailures' => ['type' => Entity::JSON_ARRAY],
                ],
            ], $em)
        );
        $em->method('createEntity')->willReturnCallback(
            function (string $type, array $values) use (&$createdErrors, $em): CoreEntity {
                $e = new CoreEntity($type, [
                    'attributes' => [
                        Attribute::ID => ['type' => Entity::ID],
                        'type' => ['type' => Entity::VARCHAR],
                        'row' => ['type' => Entity::JSON_ARRAY],
                        'rowIndex' => ['type' => Entity::INT],
                        'exportRowIndex' => ['type' => Entity::INT],
                        'importId' => ['type' => Entity::ID],
                        'validationFailures' => ['type' => Entity::JSON_ARRAY],
                    ],
                ], $em);
                $e->set($values);
                if ($type === ImportError::ENTITY_TYPE) {
                    $createdErrors[] = $e;
                }

                return $e;
            }
        );

        $selectBuilder = $this->createMock(\Espo\Core\Select\SelectBuilder::class);
        $selectBuilder->method('from')->willReturnSelf();
        $selectBuilder->method('forUser')->willReturnSelf();
        $selectBuilder->method('withAccessControlFilter')->willReturnSelf();
        $selectBuilder->method('buildQueryBuilder')->willReturn(
            \Espo\ORM\Query\SelectBuilder::create()->from('Account')
        );

        $selectBuilderFactory = $this->createMock(SelectBuilderFactory::class);
        $selectBuilderFactory->method('create')->willReturn($selectBuilder);

        $import = new Import(
            $aclManager,
            $em,
            $this->createMock(Metadata::class),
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
                ->withSkipDuplicateChecking()
        );

        $parseLookup = new ReflectionMethod(Import::class, 'parseUpdateByLookupValue');

        // 1. QA 200-HIGH-1 + QA MEDIUM-5a: Blank BOOL cell remains null (never silently matches WHERE isActive = false
        //    under ACTION_UPDATE), while explicit padded ' 0 ' / ' false ' parses to false matching parseValue().
        $this->assertNull(
            $parseLookup->invoke($import, 'isActive', ''),
            'QA 200-HIGH-1: Blank BOOL updateBy cell must return null (missing lookup key, never WHERE isActive = false).'
        );
        $this->assertNull(
            $parseLookup->invoke($import, 'isActive', '   '),
            'QA 200-HIGH-1: Whitespace-only BOOL updateBy cell must return null.'
        );
        $this->assertFalse(
            $parseLookup->invoke($import, 'isActive', ' 0 '),
            'Padded " 0 " BOOL updateBy lookup must parse to false matching parseValue().'
        );
        $this->assertFalse(
            $parseLookup->invoke($import, 'isActive', ' false '),
            'Padded " false " BOOL updateBy lookup must parse to false matching parseValue().'
        );

        // 2. QA MEDIUM-5b: Empty nullable non-ID string updateBy (website/VARCHAR/URL/ENUM/TEXT) must return null
        //    so ACTION_CREATE_AND_UPDATE errors with TYPE_VALIDATION instead of inserting duplicate NULL rows!
        $this->assertNull(
            $parseLookup->invoke($import, 'website', ''),
            'QA MEDIUM-5: Empty nullable VARCHAR/URL updateBy lookup must return null (matching parseValue() NULL).'
        );

        // 3. Upsert-by-ID BC: Empty id cell still returns '' (auto-generated on create, never stored as NULL).
        $this->assertSame(
            '',
            $parseLookup->invoke($import, Attribute::ID, ''),
            'Empty id updateBy lookup must preserve empty-id create semantics under ACTION_CREATE_AND_UPDATE.'
        );

        // 4. End-to-end importRow with empty website under ACTION_CREATE_AND_UPDATE emits TYPE_VALIDATION.
        $importEntity = $this->createMock(ImportEntity::class);
        $importEntity->method('getId')->willReturn('imp-206');
        $importRow = new ReflectionMethod(Import::class, 'importRow');
        $errorIndex = 0;

        $res = $importRow->invokeArgs($import, [['name', 'website'], ['Dup Site Acc', ''], 0, $importEntity, &$errorIndex]);
        $this->assertTrue($res['isError'] ?? false, 'QA MEDIUM-5: Empty nullable string updateBy under ACTION_CREATE_AND_UPDATE must emit TYPE_VALIDATION instead of duplicate NULL insert.');
        $this->assertCount(1, $createdErrors);
        $this->assertSame(ImportError::TYPE_VALIDATION, $createdErrors[0]->get('type'));
    }

    public function testWave205AuditorFindingsRdbRelationsCloneNotificationAllFilterProcessorSuperParentAclAndSqlState01000(): void
    {
        // 1. Auditor 468be9b1 #1: RDBRelations::__clone() must preserve staged unsaved relations ($setData) while clearing DB read cache ($data).
        $defs = $this->createMock(Defs::class);
        $defs->method('getEntity')->willReturn(EntityDefs::fromRaw([
            'attributes' => [
                Attribute::ID => ['type' => Entity::ID],
                'accountId' => ['type' => Entity::FOREIGN_ID],
            ],
            'relations' => [
                'account' => ['type' => Entity::BELONGS_TO, 'entity' => Account::ENTITY_TYPE, 'key' => 'accountId'],
            ],
        ], Contact::ENTITY_TYPE));

        $emRel = $this->createMock(EntityManager::class);
        $emRel->method('getDefs')->willReturn($defs);

        $contactEntityDefs = [
            'attributes' => [
                Attribute::ID => ['type' => Entity::ID],
                'accountId' => ['type' => Entity::FOREIGN_ID],
            ],
            'relations' => [
                'account' => ['type' => Entity::BELONGS_TO, 'entity' => Account::ENTITY_TYPE, 'key' => 'accountId'],
            ],
        ];
        $accountEntityDefs = [
            'attributes' => [
                Attribute::ID => ['type' => Entity::ID],
                'name' => ['type' => Entity::VARCHAR],
            ],
        ];

        $origContact = new Contact(Contact::ENTITY_TYPE, $contactEntityDefs, $emRel, $this->createMock(OrmHelper::class));
        $stagedAccount = new Account(Account::ENTITY_TYPE, $accountEntityDefs, $emRel);
        $stagedAccount->set(Attribute::ID, 'acc-staged-1');

        $rels = new RDBRelations($emRel);
        $rels->setEntity($origContact);
        $rels->set('account', $stagedAccount);

        $clonedContact = new Contact(Contact::ENTITY_TYPE, $contactEntityDefs, $emRel, $this->createMock(OrmHelper::class));
        $clonedRels = clone $rels;
        $clonedRels->setEntity($clonedContact);

        $this->assertTrue(
            $clonedRels->isSet('account'),
            'Auditor 468be9b1 #1: RDBRelations::__clone() must preserve staged unsaved relations ($setData).'
        );
        $this->assertSame($stagedAccount, $clonedRels->getSet('account'));

        // Mutations on cloned RDBRelations must NOT leak back to original $rels (PHP COW isolation).
        $clonedRels->reset('account');
        $this->assertFalse($clonedRels->isSet('account'));
        $this->assertTrue($rels->isSet('account'), 'Resetting cloned RDBRelations must not mutate original $setData.');

        // 2. Auditor 468be9b1 #2: Notification missing-record ACL helpers must fail closed when
        //    selectDefs.<Entity>.accessControlFilterClassNameMap.{all,portalAll} is configured.
        $metaAllFilter = $this->createMock(Metadata::class);
        $metaAllFilter->method('get')->willReturnCallback(static function (array $path): mixed {
            if ($path === ['selectDefs', 'CustomRestricted', 'accessControlFilterClassNameMap', 'all']) {
                return 'Espo\\Custom\\AllFilter';
            }
            if ($path === ['selectDefs', 'CustomPortalRestricted', 'accessControlFilterClassNameMap', 'portalAll']) {
                return 'Espo\\Custom\\PortalAllFilter';
            }

            return null;
        });

        $regUser = $this->createMock(User::class);
        $regUser->method('isSuperAdmin')->willReturn(false);
        $regUser->method('isEffectiveAdmin')->willReturn(false);
        $regUser->method('isPortal')->willReturn(false);

        $portalUser = $this->createMock(User::class);
        $portalUser->method('isSuperAdmin')->willReturn(false);
        $portalUser->method('isEffectiveAdmin')->willReturn(false);
        $portalUser->method('isPortal')->willReturn(true);

        $aclMgrAll = $this->createMock(AclManager::class);
        $aclMgrAll->method('checkReadAll')->willReturn(true);

        $notifChecker = new NotificationAccessChecker(
            $this->createMock(EntityManager::class),
            $metaAllFilter,
            $this->createMock(\Espo\Core\Utils\Acl\UserAclManagerProvider::class),
        );
        $canReadMissingMethod = new ReflectionMethod(NotificationAccessChecker::class, 'canReadMissingRemovedTargetInternal');

        $this->assertFalse(
            $canReadMissingMethod->invoke($notifChecker, $regUser, 'CustomRestricted', $aclMgrAll),
            'Auditor 468be9b1 #2: Notification\\AccessChecker must fail closed on selectDefs.<Type>.accessControlFilterClassNameMap.all.'
        );
        $this->assertFalse(
            $canReadMissingMethod->invoke($notifChecker, $portalUser, 'CustomPortalRestricted', $aclMgrAll),
            'Auditor 468be9b1 #2: Notification\\AccessChecker must fail closed on selectDefs.<Type>.accessControlFilterClassNameMap.portalAll.'
        );

        // 3. Auditor 468be9b1 #4: Import::isDataPdoException() must classify MySQL/MariaDB SQLSTATE[01000] errno 1265 as row-level data error.
        $import = new Import(
            $this->createMock(AclManager::class),
            $this->createMock(EntityManager::class),
            $this->createMock(Metadata::class),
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
            $this->createMock(SelectBuilderFactory::class),
        );
        $isDataPdo = new ReflectionMethod(Import::class, 'isDataPdoException');

        $pdo01000 = new PDOException('SQLSTATE[01000]: Warning: 1265 Data truncated for column');
        $pdo01000->errorInfo = ['01000', 1265, 'Data truncated for column'];
        $this->assertTrue(
            $isDataPdo->invoke($import, $pdo01000),
            'Auditor 468be9b1 #4: SQLSTATE[01000] errno 1265 (WARN_DATA_TRUNCATED) must be classified as row-level data error.'
        );

        $pdo01000Other = new PDOException('SQLSTATE[01000]: Warning: 9999 Non-data warning');
        $pdo01000Other->errorInfo = ['01000', 9999, 'Non-data warning'];
        $this->assertFalse(
            $isDataPdo->invoke($import, $pdo01000Other),
            'Other SQLSTATE[01000] warnings must NOT be swallowed.'
        );

        // 4. Auditor 468be9b1 #3: EmailNotification\Processor must check Note-scope forbidden superParentName
        //    before calling loadParentNameField('superParent') or exposing $data['superParentName'].
        $emEntityStub = $this->createMock(EntityManager::class);
        $parentCase = new CoreEntity('Case', [
            'attributes' => [
                Attribute::ID => ['type' => Entity::ID],
                'name' => ['type' => Entity::VARCHAR],
            ],
        ], $emEntityStub);
        $parentCase->set([Attribute::ID => 'case-206', 'name' => 'Case Alpha']);

        $superParentAcc = new Account(Account::ENTITY_TYPE, [
            'attributes' => [
                Attribute::ID => ['type' => Entity::ID],
                'name' => ['type' => Entity::VARCHAR],
            ],
        ], $emEntityStub);
        $superParentAcc->set([Attribute::ID => 'acc-super-206', 'name' => 'Secret Super Account']);

        $noteLoadSuperCalled = false;
        $noteForStatus = $this->createMock(Note::class);
        $noteForStatus->method('getParentId')->willReturn('case-206');
        $noteForStatus->method('getParentType')->willReturn('Case');
        $noteForStatus->method('getSuperParent')->willReturn($superParentAcc);
        $noteForStatus->method('getSuperParentId')->willReturn('acc-super-206');
        $noteForStatus->method('getSuperParentType')->willReturn(Account::ENTITY_TYPE);
        $noteForStatus->method('getData')->willReturn((object) ['value' => 'Closed']);
        $noteForStatus->method('loadParentNameField')->willReturnCallback(static function (string $field) use (&$noteLoadSuperCalled): void {
            if ($field === 'superParent') {
                $noteLoadSuperCalled = true;
            }
        });

        $emProc = $this->createMock(EntityManager::class);
        $emProc->method('hasRepository')->willReturn(true);
        $emProc->method('getEntityById')->willReturnCallback(
            static fn (string $type, string $id): ?Entity => ($type === 'Case' && $id === 'case-206') ? $parentCase : null
        );
        $emProc->method('getNewEntity')->willReturn($this->createMock(\Espo\Entities\Email::class));

        $aclMgrProc = $this->createMock(AclManager::class);
        $aclMgrProc->method('tryCheck')->willReturn(true);
        $aclMgrProc->method('checkField')->willReturn(true);
        $aclMgrProc->method('getScopeForbiddenFieldList')->willReturn([]);
        // Role forbids superParentName attribute on Note scope specifically:
        $aclMgrProc->method('getScopeForbiddenAttributeList')->willReturnCallback(
            static fn (User $u, string $scope): array => $scope === Note::ENTITY_TYPE ? ['superParentName'] : []
        );

        $aclProviderProc = $this->createMock(UserAclManagerProvider::class);
        $aclProviderProc->method('get')->willReturn($aclMgrProc);

        $recipientProc = $this->createMock(User::class);
        $recipientProc->method('getId')->willReturn('u-proc-206');
        $recipientProc->method('isPortal')->willReturn(false);
        $recipientProc->method('get')->willReturnCallback(static fn (string $a): mixed => $a === 'emailAddress' ? 'u@example.com' : null);

        $metaProc = $this->createMock(Metadata::class);
        $metaProc->method('get')->willReturnCallback(static function (mixed $key): mixed {
            if ($key === 'scopes.Case.statusField') {
                return 'status';
            }

            return null;
        });

        $htmlizerProc = $this->createMock(Htmlizer::class);
        $htmlizerProc->method('render')->willReturn('rendered');
        $htmlizerFactoryProc = $this->createMock(HtmlizerFactory::class);
        $htmlizerFactoryProc->method('createForUser')->willReturn($htmlizerProc);

        $tplMgrProc = $this->createMock(TemplateFileManager::class);
        $tplMgrProc->method('getTemplate')->willReturn('tpl');
        $langProc = $this->createMock(Language::class);
        $langProc->method('translateLabel')->willReturn('Case');
        $langProc->method('translateOption')->willReturn('Closed');
        $langFactoryProc = $this->createMock(LanguageFactory::class);
        $langFactoryProc->method('create')->willReturn($langProc);
        $appConfigProc = $this->createMock(ApplicationConfig::class);
        $appConfigProc->method('getSiteUrl')->willReturn('https://crm.example.com');

        $processor = new EmailNotificationProcessor(
            $emProc,
            $htmlizerFactoryProc,
            $this->createMock(EmailSender::class),
            $this->createMock(Config::class),
            $this->createMock(InjectableFactory::class),
            $tplMgrProc,
            $metaProc,
            $langProc,
            $this->createMock(Log::class),
            $this->createMock(NoteAccessControl::class),
            $appConfigProc,
            $aclProviderProc,
            $langFactoryProc,
        );

        (new ReflectionMethod(EmailNotificationProcessor::class, 'processNotificationNoteStatus'))
            ->invoke($processor, $noteForStatus, $recipientProc);

        $this->assertFalse(
            $noteLoadSuperCalled,
            'Auditor 468be9b1 #3: EmailNotification\\Processor must NOT call loadParentNameField("superParent") when Note.superParentName is forbidden.'
        );
    }
}
