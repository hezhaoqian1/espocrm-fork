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
use Espo\Classes\Record\User\DeletedRestorer as UserDeletedRestorer;
use Espo\Classes\RecordHooks\Team\ClearCacheAfterLink as TeamClearCacheAfterLink;
use Espo\Classes\RecordHooks\Team\ClearCacheAfterUnlink as TeamClearCacheAfterUnlink;
use Espo\Core\Acl;
use Espo\Core\Acl\AssignmentChecker\AssignmentCheckerManager;
use Espo\Core\Acl\AssignmentChecker\Helper as AssignmentCheckerHelper;
use Espo\Core\Acl\Cache\Clearer;
use Espo\Core\Acl\SystemRestriction;
use Espo\Core\Acl\Table;
use Espo\Core\AclManager;
use Espo\Core\Currency\ConfigDataProvider as CurrencyConfig;
use Espo\Core\FieldValidation\FieldValidationManager;
use Espo\Core\FileStorage\Manager as FileStorageManager;
use Espo\Core\InjectableFactory;
use Espo\Core\Job\JobSchedulerFactory;
use Espo\Core\PhoneNumber\Sanitizer as PhoneNumberSanitizer;
use Espo\Core\Record\Service as RecordService;
use Espo\Core\Record\ServiceContainer as ServiceContainer;
use Espo\Core\Select\SelectBuilder;
use Espo\Core\Select\SelectBuilderFactory;
use Espo\ORM\Executor\QueryExecutor;
use Espo\Core\Api\Request;
use Espo\Core\Api\Response;
use Espo\Core\Api\Util as ApiUtil;
use Espo\Core\ApplicationState;
use Espo\Core\ApplicationUser;
use Espo\Core\Authentication\Authentication;
use Espo\Core\Authentication\AuthenticationData;
use Espo\Core\Authentication\AuthToken\Manager as AuthTokenManager;
use Espo\Core\Authentication\ConfigDataProvider;
use Espo\Core\Authentication\Hook\Manager as AuthHookManager;
use Espo\Core\Authentication\LoginFactory;
use Espo\Core\Authentication\Login;
use Espo\Core\Authentication\Logins\Espo as EspoLogin;
use Espo\Core\Authentication\LogoutFactory;
use Espo\Core\Authentication\Repository\AuthLogRecordRepository;
use Espo\Core\Authentication\Repository\UserRepository;
use Espo\Core\Authentication\Result;
use Espo\Core\Authentication\TwoFactor\LoginFactory as TwoFactorLoginFactory;
use Espo\Core\Authentication\TwoFactor\MethodProvider as TwoFactorMethodProvider;
use Espo\Core\Authentication\Util\MethodProvider;
use Espo\Core\DataManager;
use Espo\Core\Di\EntityManagerAware;
use Espo\Core\Field\Link;
use Espo\Core\Field\LinkMultiple;
use Espo\Core\Field\LinkMultipleItem;
use Espo\Core\HookManager;
use Espo\Core\ORM\Entity as CoreEntity;
use Espo\Core\ORM\EntityManagerProxy;
use Espo\Core\ORM\Helper as OrmHelper;
use Espo\Core\ORM\Repository\Option\SaveOption;
use Espo\Core\Portal\Acl\Events\PortalUserRoleUpdate;
use Espo\Core\Record\Deleted\DefaultRestorer;
use Espo\Core\Utils\Event\EventDispatcher;
use Espo\Core\Utils\File\Manager as FileManager;
use Espo\Core\Utils\Language\LanguageProxy;
use Espo\Core\Utils\Log;
use Espo\Core\Utils\Metadata;
use Espo\Core\Utils\System\SystemState;
use Espo\Entities\AuthToken;
use Espo\Entities\Import as ImportEntity;
use Espo\Entities\Role;
use Espo\Entities\Team;
use Espo\Entities\User;
use Espo\Entities\UserData;
use Espo\Hooks\Team\ClearAclCache as TeamClearAclCacheHook;
use Espo\Modules\Crm\Entities\Account;
use Espo\Modules\Crm\Entities\Contact;
use Espo\Modules\Crm\Entities\Lead;
use Espo\Modules\Crm\Entities\Meeting;
use Espo\Modules\Crm\Hooks\Account\Contacts as AccountContactsHook;
use Espo\Modules\Crm\Hooks\Contact\Accounts as ContactAccountsHook;
use Espo\Modules\Crm\Tools\Meeting\Service as MeetingService;
use Espo\ORM\CollectionFactory;
use Espo\ORM\Defs;
use Espo\ORM\Defs\AttributeDefs;
use Espo\ORM\Defs\EntityDefs;
use Espo\ORM\Entity;
use Espo\ORM\EntityCollection;
use Espo\ORM\EntityManager;
use Espo\ORM\Name\Attribute;
use Espo\ORM\Query\Select;
use Espo\ORM\Query\Update;
use Espo\ORM\Query\UpdateBuilder;
use Espo\ORM\QueryBuilder;
use Espo\ORM\Repository\Option\RemoveOptions;
use Espo\ORM\Repository\Option\SaveOptions;
use Espo\ORM\Value\ValueAccessor;
use Espo\ORM\Value\ValueAccessorFactory;
use Espo\ORM\Repository\RDBRelation;
use Espo\ORM\Repository\RDBRelationSelectBuilder;
use Espo\ORM\Repository\RDBRepository;
use Espo\ORM\Repository\RDBSelectBuilder;
use Espo\ORM\TransactionManager;
use Espo\Core\Name\Field;
use Espo\Tools\Import\Import;
use Espo\Tools\Import\Params as ImportParams;
use Espo\Tools\User\UserUtil;
use PDOException;
use PDOStatement;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;
use ReflectionProperty;
use RuntimeException;

/**
 * Wave #201 TDD regressions:
 * - QA 199-HIGH-1 & 198-MED-3 & Auditor 5518d0a3 #1 HIGH / #4 LOW (Import int/float/updateBy)
 * - QA 197-HIGH-1 (Authentication cookie flow ATTR_AUTH_TOKEN_ID)
 * - QA 199-HIGH-2 & 199-MED-1 (Meeting::getAttendees full-entity ACL + scope/name + projection)
 * - QA 199-HIGH-3 & 199-MED-4 (Account\Contacts SKIP_HOOKS + Contact\Accounts soft-deleted accountId)
 * - QA 199-HIGH-4 (BUG-13 Team delete defaultTeamId + post-commit cache clear + Role/Team role links + Portal wildcard)
 * - QA 199-MED-2 (User\DeletedRestorer tx-wrapped checkExists, forUpdate, auth2FA priority, fail-closed without EM)
 */
class Wave201AuditFixesTest extends TestCase
{
    public function testImportIntRejectsZeroPrefixedThousandGroupsFloatRejectsControlCharsAndUpdateBySkipsEmptyStringNullLookup(): void
    {
        $ref = new ReflectionClass(Import::class);
        /** @var Import $import */
        $import = $ref->newInstanceWithoutConstructor();

        $transformInt = new ReflectionMethod(Import::class, 'transformIntString');
        $transformFloat = new ReflectionMethod(Import::class, 'transformFloatString');

        // 199-HIGH-1: EU decimalMark=',' (thousandMark='.') MUST reject '0.250', '0.001', '-0.005' (not 250, 1, -5!)
        $this->assertNull(
            $transformInt->invoke($import, ',', '0.250'),
            'QA 199-HIGH-1: EU decimal 0.250 must NOT be corrupted to integer 250.'
        );
        $this->assertNull(
            $transformInt->invoke($import, ',', '0.001'),
            'QA 199-HIGH-1: EU decimal 0.001 must NOT be corrupted to integer 1.'
        );
        $this->assertNull(
            $transformInt->invoke($import, ',', '-0.005'),
            'QA 199-HIGH-1: EU decimal -0.005 must NOT be corrupted to integer -5.'
        );
        $this->assertNull(
            $transformInt->invoke($import, '.', '0,250'),
            'QA 199-HIGH-1: US zero-prefixed thousand group 0,250 must be rejected.'
        );
        $this->assertNull(
            $transformInt->invoke($import, '.', '00,001'),
            'QA 199-HIGH-1: US zero-prefixed thousand group 00,001 must be rejected.'
        );
        // Valid non-grouped leading zeros and valid thousand-grouped ints still work
        $this->assertSame(7, $transformInt->invoke($import, '.', '007'));
        $this->assertSame(0, $transformInt->invoke($import, '.', '000'));
        $this->assertSame(1250, $transformInt->invoke($import, ',', '1.250'));
        $this->assertSame(-1234567, $transformInt->invoke($import, '.', '-1,234,567'));

        // 198-MED-3: transformFloatString must reject trailing newline / NUL byte
        $this->assertNull(
            $transformFloat->invoke($import, '.', "123.45\n"),
            'QA 198-MED-3: transformFloatString() must reject trailing newline.'
        );
        $this->assertNull(
            $transformFloat->invoke($import, '.', "123.45\0"),
            'QA 198-MED-3: transformFloatString() must reject NUL byte.'
        );
        $this->assertSame('123.45', $transformFloat->invoke($import, '.', "  123.45\t"));

        // Auditor 5518d0a3 #1 HIGH: empty CSV cell in typed INT updateBy must NOT query WHERE externalId IS NULL
        $rawDefs = [
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'externalId' => ['type' => Entity::INT],
            ],
            'fields' => [
                'externalId' => ['type' => 'int'],
            ],
            'relations' => [],
        ];
        $entityDefs = EntityDefs::fromRaw($rawDefs, 'Account');

        $defs = $this->createMock(Defs::class);
        $defs->method('getEntity')->with('Account')->willReturn($entityDefs);

        $whereCalled = [];
        $throwDeadlock = false;
        $deadlockException = new PDOException('SQLSTATE[40001]: Serialization failure: 1213 Deadlock', 40001);
        $codeProp = new ReflectionProperty(PDOException::class, 'code');
        $codeProp->setValue($deadlockException, '40001');

        $selectBuilder = $this->createMock(RDBSelectBuilder::class);
        $selectBuilder->method('where')->willReturnCallback(
            static function (array $clause) use (&$whereCalled, $selectBuilder): RDBSelectBuilder {
                $whereCalled[] = $clause;

                return $selectBuilder;
            }
        );
        $selectBuilder->method('findOne')->willReturnCallback(
            static function () use (&$throwDeadlock, $deadlockException): ?Entity {
                if ($throwDeadlock) {
                    throw $deadlockException;
                }

                return null;
            }
        );

        $repo = $this->createMock(RDBRepository::class);
        $repo->method('clone')->willReturn($selectBuilder);

        $em = $this->createMock(EntityManager::class);
        $em->method('getDefs')->willReturn($defs);
        $em->method('getRDBRepository')->with('Account')->willReturn($repo);
        $em->method('createEntity')->willReturn($this->createMock(Entity::class));

        $sb = $this->createMock(SelectBuilder::class);
        $sb->method('forUser')->willReturnSelf();
        $sb->method('from')->willReturnSelf();
        $sb->method('withAccessControlFilter')->willReturnSelf();
        $sb->method('build')->willReturn(Select::fromRaw(['from' => 'Account']));

        $sbf = $this->createMock(SelectBuilderFactory::class);
        $sbf->method('create')->willReturn($sb);

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('getScopeForbiddenAttributeList')->willReturn([]);

        $svcContainer = $this->createMock(ServiceContainer::class);
        $svcContainer->method('get')->willReturn($this->createMock(RecordService::class));

        $realImport = new Import(
            $aclManager,
            $em,
            $this->createMock(Metadata::class),
            $this->createMock(User::class),
            $this->createMock(FileStorageManager::class),
            $svcContainer,
            $this->createMock(JobSchedulerFactory::class),
            $this->createMock(Log::class),
            $this->createMock(FieldValidationManager::class),
            $this->createMock(PhoneNumberSanitizer::class),
            $this->createMock(CurrencyConfig::class),
            $this->createMock(SystemRestriction::class),
            $this->createMock(AssignmentCheckerManager::class),
            $this->createMock(AssignmentCheckerHelper::class),
            $this->createMock(InjectableFactory::class),
            $sbf,
        );
        $realImport
            ->setEntityType('Account')
            ->setAttributeList(['externalId'])
            ->setParams(
                ImportParams::create()
                    ->withAction(ImportParams::ACTION_UPDATE)
                    ->withUpdateBy([0])
                    ->withDecimalMark('.')
            );

        $importEntity = $this->createMock(ImportEntity::class);
        $importEntity->method('getId')->willReturn('imp-201');

        $importRow = new ReflectionMethod(Import::class, 'importRow');
        $errorIndex = 0;
        $importRow->invokeArgs($realImport, [['externalId'], [''], 0, $importEntity, &$errorIndex]);

        $this->assertSame(
            [],
            $whereCalled,
            'Auditor 5518d0a3 #1 HIGH: Empty CSV cell for typed updateBy column must NOT execute WHERE col IS NULL lookup.'
        );

        // Auditor 5518d0a3 #4 LOW: transient deadlock PDOException (SQLSTATE 40001) must propagate, not be swallowed
        $throwDeadlock = true;

        $propagated = false;
        try {
            $importRow->invokeArgs($realImport, [['externalId'], ['42'], 1, $importEntity, &$errorIndex]);
        } catch (PDOException $e) {
            $propagated = ($e === $deadlockException);
        }

        $this->assertTrue(
            $propagated,
            'Auditor 5518d0a3 #4 LOW: Operational PDOException (SQLSTATE 40001 deadlock) during updateBy lookup must propagate instead of being swallowed as TYPE_VALIDATION.'
        );
    }

    public function testAuthenticationPopulatesAuthTokenIdOnCookieAuthWithoutAuthorizationHeader(): void
    {
        $userDefs = [
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'userName' => ['type' => Entity::VARCHAR],
                'isActive' => ['type' => Entity::BOOL],
                'type' => ['type' => Entity::VARCHAR],
                'teamsIds' => ['type' => Entity::JSON_ARRAY, 'notStorable' => true, 'relation' => 'teams', 'isLinkMultipleIdList' => true],
                'teamsNames' => ['type' => Entity::JSON_OBJECT, 'notStorable' => true, 'relation' => 'teams'],
                User::FIELD_TOKEN => ['type' => Entity::VARCHAR, 'notStorable' => true],
                User::ATTR_AUTH_TOKEN_ID => ['type' => Entity::ID, 'notStorable' => true],
                User::ATTR_AUTH_LOG_RECORD_ID => ['type' => Entity::ID, 'notStorable' => true],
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

        $user = new User(
            User::ENTITY_TYPE,
            $userDefs,
            $userEntityEm,
            $this->createMock(OrmHelper::class)
        );
        $user->set(Attribute::ID, 'u-cookie');
        $user->set('userName', 'alice');
        $user->set('isActive', true);
        $user->set('type', User::TYPE_REGULAR);

        $authToken = $this->createMock(AuthToken::class);
        $authToken->method('hasId')->willReturn(true);
        $authToken->method('getId')->willReturn('tok-cookie-1');
        $authToken->method('getToken')->willReturn('raw-cookie-token');
        $authToken->method('isActive')->willReturn(true);
        $authToken->method('getUserId')->willReturn('u-cookie');
        $authToken->method('getPortalId')->willReturn(null);

        $authTokenManager = $this->createMock(AuthTokenManager::class);
        $authTokenManager->method('get')->with('raw-cookie-token')->willReturn($authToken);

        $login = $this->createMock(Login::class);
        $login->method('login')->willReturn(Result::success($user));

        $loginFactory = $this->createMock(LoginFactory::class);
        $loginFactory->method('create')->willReturn($login);

        $configDataProvider = $this->createMock(ConfigDataProvider::class);
        $configDataProvider->method('getDefaultAuthenticationMethod')->willReturn(EspoLogin::NAME);
        $configDataProvider->method('isMaintenanceMode')->willReturn(false);
        $configDataProvider->method('isTwoFactorEnabled')->willReturn(false);

        $methodProvider = $this->createMock(MethodProvider::class);
        $methodProvider->method('get')->willReturn(EspoLogin::NAME);

        $userRepo = $this->createMock(UserRepository::class);
        $userRepo->method('findOneById')->willReturn($user);

        $em = $this->createMock(EntityManagerProxy::class);

        $auth = new Authentication(
            applicationUser: $this->createMock(ApplicationUser::class),
            applicationState: $this->createMock(ApplicationState::class),
            configDataProvider: $configDataProvider,
            entityManager: $em,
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

        // Browser OAuth2 consent POST sends Cookie: auth-token=... and NO Espo-Authorization header!
        $request = $this->createMock(Request::class);
        $request->method('getHeader')->willReturn(null);
        $request->method('getCookieParam')->willReturnCallback(
            static fn (string $name): ?string => $name === 'auth-token' ? 'raw-cookie-token' : null
        );
        $request->method('getServerParam')->willReturn(null);
        $request->method('getMethod')->willReturn('POST');

        $response = $this->createMock(Response::class);

        $data = AuthenticationData::create()
            ->withUsername('alice')
            ->withPassword('raw-cookie-token')
            ->withByTokenOnly(true);

        $result = $auth->login($data, $request, $response);

        $this->assertTrue($result->isSuccess(), 'Login failed with reason: ' . ($result->getFailReason() ?? 'null'));
        $this->assertSame(
            'tok-cookie-1',
            $user->get(User::ATTR_AUTH_TOKEN_ID),
            'QA 197-HIGH-1: Cookie-authenticated browser requests without Espo-Authorization header must still populate User::ATTR_AUTH_TOKEN_ID.'
        );
    }

    public function testMeetingGetAttendeesHydratesFullEntityForAclEnforcesScopeAndNameAndProjectsSafeFields(): void
    {
        $meeting = $this->createMock(Meeting::class);
        $meeting->method('getId')->willReturn('m-1');

        $userDefs = [
            'attributes' => [
                Attribute::ID => ['type' => Entity::ID],
                Field::NAME => ['type' => Entity::VARCHAR],
                'acceptanceStatus' => ['type' => Entity::VARCHAR],
                Field::EMAIL_ADDRESS => ['type' => Entity::VARCHAR],
                'type' => ['type' => Entity::VARCHAR],
                'isActive' => ['type' => Entity::BOOL],
                'password' => ['type' => Entity::VARCHAR],
            ],
        ];
        $ormHelper = $this->createMock(OrmHelper::class);
        $superAdminAttendee = new User(User::ENTITY_TYPE, $userDefs, $this->createMock(EntityManager::class), $ormHelper);
        $superAdminAttendee->set([
            Attribute::ID => 'u-super',
            Field::NAME => 'Root Admin',
            'acceptanceStatus' => 'Accepted',
            Field::EMAIL_ADDRESS => 'root@secret.test',
            'type' => User::TYPE_SUPER_ADMIN,
            'isActive' => true,
            'password' => 'SECRET_HASH',
        ]);

        $regularAttendee = new User(User::ENTITY_TYPE, $userDefs, $this->createMock(EntityManager::class), $ormHelper);
        $regularAttendee->set([
            Attribute::ID => 'u-reg',
            Field::NAME => 'Regular User',
            'acceptanceStatus' => 'Tentative',
            Field::EMAIL_ADDRESS => 'reg@example.test',
            'type' => User::TYPE_REGULAR,
            'isActive' => true,
            'password' => 'REG_HASH',
        ]);

        $narrowSelectCalled = false;
        $fetchedLinks = [];

        $makeRel = function (string $link, array $items) use (&$narrowSelectCalled, &$fetchedLinks): RDBRelation {
            $relSb = $this->createMock(RDBRelationSelectBuilder::class);
            $relSb->method('order')->willReturnSelf();
            $relSb->method('find')->willReturnCallback(static function () use (&$fetchedLinks, $link, $items): EntityCollection {
                $fetchedLinks[] = $link;

                return new EntityCollection($items);
            });

            $rel = $this->createMock(RDBRelation::class);
            $rel->method('select')->willReturnCallback(static function () use (&$narrowSelectCalled, $relSb): RDBRelationSelectBuilder {
                $narrowSelectCalled = true;

                return $relSb;
            });
            $rel->method('order')->willReturn($relSb);
            $rel->method('find')->willReturnCallback(static function () use (&$fetchedLinks, $link, $items): EntityCollection {
                $fetchedLinks[] = $link;

                return new EntityCollection($items);
            });

            return $rel;
        };

        $meetingRepo = $this->createMock(RDBRepository::class);
        $meetingRepo->method('getRelation')->willReturnCallback(
            static fn (Entity $e, string $link): RDBRelation => match ($link) {
                Meeting::LINK_USERS => $makeRel($link, [$superAdminAttendee, $regularAttendee]),
                Meeting::LINK_CONTACTS => $makeRel($link, []),
                default => $makeRel($link, []),
            }
        );

        $collectionFactory = $this->createMock(CollectionFactory::class);
        $collectionFactory->method('create')->willReturnCallback(
            static fn (?string $type, array $data): EntityCollection => new EntityCollection($data, $type)
        );

        $em = $this->createMock(EntityManager::class);
        $em->method('getEntityById')->with(Meeting::ENTITY_TYPE, 'm-1')->willReturn($meeting);
        $em->method('getRDBRepository')->with(Meeting::ENTITY_TYPE)->willReturn($meetingRepo);
        $em->method('getCollectionFactory')->willReturn($collectionFactory);

        $acl = $this->createMock(Acl::class);
        // Simulate real User\AccessChecker: denies super-admin when type='super-admin', allows active regular user
        $acl->method('checkEntityRead')->willReturnCallback(static function (Entity $e): bool {
            if ($e instanceof User) {
                return $e->isActive() && !$e->isSuperAdmin();
            }

            return true;
        });
        // Contact scope read is FORBIDDEN; Meeting & User scope read are allowed
        $acl->method('checkScope')->willReturnCallback(
            static fn (string $scope): bool => in_array($scope, [Meeting::ENTITY_TYPE, User::ENTITY_TYPE], true)
        );
        // Meeting link fields & links allowed, but User.name is forbidden!
        $acl->method('checkField')->willReturnCallback(
            static fn (string $scope, string $field): bool => !($scope === User::ENTITY_TYPE && $field === Field::NAME)
        );
        $acl->method('checkLink')->willReturn(true);

        $service = new MeetingService(
            $this->createMock(User::class),
            $em,
            $this->createMock(HookManager::class),
            $acl,
            $this->createMock(Metadata::class),
        );

        $result = $service->getAttendees(Meeting::ENTITY_TYPE, 'm-1');

        $this->assertFalse(
            $narrowSelectCalled,
            'QA 199-HIGH-2: getAttendees() must NOT use a narrow select([id,name,acceptanceStatus,emailAddress]) that strips type/isActive/ownership columns before checkEntityRead().'
        );
        $this->assertSame(
            [Meeting::LINK_USERS],
            $fetchedLinks,
            'QA 199-MED-1: getAttendees() must enforce checkScope($foreignEntityType, READ) and skip forbidden attendee scopes (Contact/Lead).'
        );

        $items = $result->getValueMapList();
        $this->assertCount(2, $items);

        // Readable active regular attendee comes FIRST (no alphabetical leak from unreadable attendee),
        // email preserved, forbidden name cleared, extra attrs stripped.
        $this->assertSame('reg@example.test', $items[0]->emailAddress);
        $this->assertNull($items[0]->name ?? null, 'QA 199-MED-1: Forbidden User.name must be cleared.');
        $this->assertFalse(property_exists($items[0], 'password'));

        // Unreadable super-admin attendee comes AFTER readable attendees, email masked to null (no existence oracle),
        // forbidden name cleared, and password/type stripped.
        $this->assertNull($items[1]->emailAddress ?? null);
        $this->assertNull($items[1]->name ?? null);
        $this->assertFalse(property_exists($items[1], 'password'), 'Projected attendee must never leak password attribute.');
        $this->assertFalse(property_exists($items[1], 'type'), 'Projected attendee must strip extra attributes after ACL check.');
    }

    public function testAccountContactsAfterRemovePassesSkipHooksAndContactAccountsClearsSoftDeletedDirectAccountId(): void
    {
        // 199-HIGH-3: Account\Contacts::afterRemove() must pass SaveOption::SKIP_HOOKS => true
        $account = $this->createMock(Account::class);
        $account->method('getId')->willReturn('acc-del');

        $contact = $this->createMock(Contact::class);
        $contact->method('getId')->willReturn('c-1');

        $contactSb = $this->createMock(RDBSelectBuilder::class);
        $contactSb->method('order')->willReturnSelf();
        $contactSb->method('limit')->willReturnSelf();
        $contactSb->method('find')->willReturn(new EntityCollection([$contact]));

        $contactRepo = $this->createMock(RDBRepository::class);
        $contactRepo->method('where')->willReturn($contactSb);

        $relSb = $this->createMock(RDBRelationSelectBuilder::class);
        $relSb->method('where')->willReturnSelf();
        $relSb->method('order')->willReturnSelf();
        $relSb->method('findOne')->willReturn(null);

        $rel = $this->createMock(RDBRelation::class);
        $rel->method('select')->willReturn($relSb);

        $capturedSaveOptions = null;
        $em = $this->createMock(EntityManager::class);
        $em->method('getRDBRepository')->with(Contact::ENTITY_TYPE)->willReturn($contactRepo);
        $em->method('getRelation')->with($contact, Contact::FIELD_ACCOUNTS)->willReturn($rel);
        $em->expects($this->once())
            ->method('saveEntity')
            ->willReturnCallback(static function (Entity $e, array $opts) use (&$capturedSaveOptions): void {
                $capturedSaveOptions = $opts;
            });

        $hook = new AccountContactsHook($em);
        $hook->afterRemove($account, RemoveOptions::fromAssoc([]));

        $this->assertIsArray($capturedSaveOptions);
        $this->assertTrue(
            ($capturedSaveOptions['skipAccountUnrelate'] ?? false) === true,
            'QA 199-HIGH-3 / Wave #202: Account\\Contacts::afterRemove() must pass scoped skipAccountUnrelate => true so Contact\\Accounts::afterSave() does not soft-delete account_contact without suppressing other hooks.'
        );

        // 199-MED-4: Contact\Accounts::beforeSave() must reject/clear directly passed soft-deleted accountId
        $activeAccount = new CoreEntity(Account::ENTITY_TYPE, [
            'attributes' => [
                Attribute::ID => ['type' => Entity::ID],
                Field::NAME => ['type' => Entity::VARCHAR],
            ],
        ], $this->createMock(EntityManager::class));
        $activeAccount->set([Attribute::ID => 'acc-active', Field::NAME => 'Active Co']);

        $deletedAccountLink = $this->createMock(Account::class);
        $deletedAccountLink->method('getId')->willReturn('acc-soft-deleted');

        $contactEntity = $this->createMock(Contact::class);
        $contactEntity->method('isAttributeChanged')->willReturn(true);
        $contactEntity->method('get')->willReturnCallback(
            static fn (string $a): mixed => $a === Contact::ATTR_ACCOUNT_ID ? 'acc-soft-deleted' : null
        );
        $contactEntity->method('getAccount')->willReturn($deletedAccountLink);
        $contactEntity->method('getAccountsLinkMultiple')->willReturn(
            LinkMultiple::create([
                LinkMultipleItem::create('acc-soft-deleted')->withName('Deleted Co'),
                LinkMultipleItem::create('acc-active')->withName('Active Co'),
            ])
        );

        $setAccounts = [];
        $contactEntity->method('setAccount')->willReturnCallback(
            static function (?Link $link) use (&$setAccounts, $contactEntity): Contact {
                $setAccounts[] = $link?->getId();

                return $contactEntity;
            }
        );

        $em2 = $this->createMock(EntityManager::class);
        $em2->method('getEntityById')->willReturnCallback(
            static fn (string $type, string $id): ?Entity => $id === 'acc-active' ? $activeAccount : null
        );

        $contactHook = new ContactAccountsHook($em2);
        $contactHook->beforeSave($contactEntity, SaveOptions::fromAssoc([]));

        $this->assertContains(
            'acc-active',
            $setAccounts,
            'QA 199-MED-4: Contact\\Accounts::beforeSave() must clear directly passed soft-deleted accountId and promote active account.'
        );
    }

    public function testTeamDeleteClearsUserDefaultTeamDefersCacheClearAfterCommitAndClearsOnRoleLinksAndPortalWildcard(): void
    {
        // 199-HIGH-4 (a) + (b): Hooks\Team\ClearAclCache clears user.default_team_id AND defers cache clear to afterCommit when in tx
        $clearCalls = [];
        $clearer = $this->createMock(Clearer::class);
        $clearer->method('clearForAllInternalUsers')->willReturnCallback(static function () use (&$clearCalls): void {
            $clearCalls[] = 'clear';
        });

        $dataManager = $this->createMock(DataManager::class);
        $dataManager->method('updateCacheTimestamp')->willReturnCallback(static function () use (&$clearCalls): void {
            $clearCalls[] = 'timestamp';
        });

        $hook = new TeamClearAclCacheHook($clearer, $dataManager);
        $this->assertInstanceOf(
            EntityManagerAware::class,
            $hook,
            'QA 199-HIGH-4: Hooks\\Team\\ClearAclCache must implement Di\\EntityManagerAware to clear user.default_team_id and defer cache clear after commit.'
        );

        $executedQueries = [];
        $queryExecutor = $this->createMock(QueryExecutor::class);
        $queryExecutor->method('execute')->willReturnCallback(
            function (mixed $query) use (&$executedQueries): PDOStatement {
                $executedQueries[] = $query;

                return $this->createMock(PDOStatement::class);
            }
        );

        $afterCommitCallbacks = [];
        $txManager = $this->createMock(TransactionManager::class);
        $txManager->method('getLevel')->willReturn(1);
        $txManager->method('addAfterCommitCallback')->willReturnCallback(
            static function (Closure $cb) use (&$afterCommitCallbacks): void {
                $afterCommitCallbacks[] = $cb;
            }
        );

        $em = $this->createMock(EntityManager::class);
        $em->method('getQueryBuilder')->willReturn(new QueryBuilder());
        $em->method('getQueryExecutor')->willReturn($queryExecutor);
        $em->method('getTransactionManager')->willReturn($txManager);

        $hook->setEntityManager($em);

        $team = $this->createMock(Team::class);
        $team->method('getId')->willReturn('team-del-1');

        $hook->afterRemove($team, RemoveOptions::fromAssoc([]));

        $this->assertNotEmpty(
            $executedQueries,
            'QA 199-HIGH-4(a): Soft-deleting a Team must clear user.default_team_id referencing the deleted team.'
        );
        $this->assertInstanceOf(Update::class, $executedQueries[0]);
        $this->assertSame(
            [],
            $clearCalls,
            'QA 199-HIGH-4(b): Inside an active transaction (level > 0), ACL cache clearing must be deferred until after commit.'
        );
        $this->assertCount(1, $afterCommitCallbacks);
        $afterCommitCallbacks[0]();
        $this->assertSame(['clear', 'timestamp'], $clearCalls);

        // 199-HIGH-4 (c): Team link/unlink on 'roles' AND Role recordDefs link/unlink hooks
        $roleLinkClears = 0;
        $clearer2 = $this->createMock(Clearer::class);
        $clearer2->method('clearForAllInternalUsers')->willReturnCallback(static function () use (&$roleLinkClears): void {
            $roleLinkClears++;
        });
        $dm2 = $this->createMock(DataManager::class);

        $role = $this->createMock(Role::class);
        (new TeamClearCacheAfterLink($clearer2, $dm2))->process($team, 'roles', $role);
        (new TeamClearCacheAfterUnlink($clearer2))->process($team, 'roles', $role);

        $this->assertSame(
            2,
            $roleLinkClears,
            'QA 199-HIGH-4(c): Linking/unlinking roles on a Team must clear internal users ACL cache.'
        );

        $roleDefs = json_decode(
            (string) file_get_contents('application/Espo/Resources/metadata/recordDefs/Role.json'),
            true
        );
        $this->assertIsArray($roleDefs);
        $this->assertNotEmpty(
            $roleDefs['afterLinkHookClassNameList'] ?? [],
            'QA 199-HIGH-4(c): Role recordDefs must register afterLinkHookClassNameList to clear ACL cache on /Role/{id}/teams & /users.'
        );
        $this->assertNotEmpty(
            $roleDefs['afterUnlinkHookClassNameList'] ?? [],
            'QA 199-HIGH-4(c): Role recordDefs must register afterUnlinkHookClassNameList to clear ACL cache on /Role/{id}/teams & /users.'
        );

        // 199-HIGH-4 (d): Clearer::clearForAllPortalUsers() dispatches PortalUserRoleUpdate('*', '*')
        $dispatched = [];
        $dispatcher = $this->createMock(EventDispatcher::class);
        $dispatcher->method('dispatch')->willReturnCallback(
            static function (object $event) use (&$dispatched): void {
                $dispatched[] = $event;
            }
        );

        $realClearer = new Clearer(
            $this->createMock(FileManager::class),
            $this->createMock(EntityManager::class),
            $this->createMock(SystemState::class),
            $dispatcher,
        );
        $realClearer->clearForAllPortalUsers();

        $this->assertCount(
            1,
            $dispatched,
            'QA 199-HIGH-4(d): Clearer::clearForAllPortalUsers() must dispatch wildcard PortalUserRoleUpdate.'
        );
        $this->assertInstanceOf(PortalUserRoleUpdate::class, $dispatched[0]);
        $this->assertSame('*', $dispatched[0]->userId);
        $this->assertSame('*', $dispatched[0]->portalId);
    }

    public function testUserDeletedRestorerChecksExistsInsideTxLocksForUpdatePrefers2FAAndFailsClosedWithoutEm(): void
    {
        $deletedUser = $this->createMock(User::class);
        $deletedUser->method('getId')->willReturn('u-2fa-med2');

        $defaultRestorer = $this->createMock(DefaultRestorer::class);
        $userUtil = $this->createMock(UserUtil::class);

        // Fail closed if EntityManager is not set!
        $unwiredRestorer = new UserDeletedRestorer($defaultRestorer, $userUtil);
        $threwWithoutEm = false;
        try {
            $unwiredRestorer->restore($deletedUser);
        } catch (RuntimeException) {
            $threwWithoutEm = true;
        }
        $this->assertTrue(
            $threwWithoutEm,
            'QA 199-MED-2: User\\DeletedRestorer must fail closed (throw RuntimeException) when EntityManager is unset instead of silently skipping UserData restoration.'
        );

        // Inside transaction: checkExists runs AFTER tx:start, active & deleted UserData queries use forUpdate() + auth2FA DESC
        $events = [];
        $defaultRestorer2 = $this->createMock(DefaultRestorer::class);
        $defaultRestorer2->method('restore')->willReturnCallback(static function () use (&$events): void {
            $events[] = 'restore_user';
        });

        $userUtil2 = $this->createMock(UserUtil::class);
        $userUtil2->method('checkExists')->willReturnCallback(static function () use (&$events): bool {
            $events[] = 'check_exists';

            return false;
        });

        $activeForUpdateCalled = false;
        $activeSb = $this->createMock(RDBSelectBuilder::class);
        $activeSb->method('forUpdate')->willReturnCallback(static function () use (&$activeForUpdateCalled, $activeSb): RDBSelectBuilder {
            $activeForUpdateCalled = true;

            return $activeSb;
        });
        $activeSb->method('findOne')->willReturn(null);

        $capturedDeletedQuery = null;
        $deletedUserData = $this->createMock(UserData::class);
        $deletedUserData->method('getId')->willReturn('ud-2fa-active');

        $deletedSb = $this->createMock(RDBSelectBuilder::class);
        $deletedSb->method('findOne')->willReturn($deletedUserData);

        $userDataRepo = $this->createMock(RDBRepository::class);
        $userDataRepo->method('where')->willReturn($activeSb);
        $userDataRepo->method('clone')->willReturnCallback(
            static function (Select $q) use (&$capturedDeletedQuery, $deletedSb): RDBSelectBuilder {
                $capturedDeletedQuery = $q;

                return $deletedSb;
            }
        );
        $userDataRepo->expects($this->once())
            ->method('restoreDeleted')
            ->with('ud-2fa-active')
            ->willReturnCallback(static function () use (&$events): void {
                $events[] = 'restore_user_data';
            });

        $txManager = $this->createMock(TransactionManager::class);
        $txManager->method('run')->willReturnCallback(static function (Closure $fn) use (&$events): mixed {
            $events[] = 'tx:start';
            $res = $fn();
            $events[] = 'tx:commit';

            return $res;
        });

        $em = $this->createMock(EntityManager::class);
        $em->method('getTransactionManager')->willReturn($txManager);
        $em->method('getRDBRepositoryByClass')->with(UserData::class)->willReturn($userDataRepo);

        $restorer = new UserDeletedRestorer($defaultRestorer2, $userUtil2);
        $restorer->setEntityManager($em);
        $restorer->restore($deletedUser);

        $this->assertSame(
            ['tx:start', 'check_exists', 'restore_user', 'restore_user_data', 'tx:commit'],
            $events,
            'QA 199-MED-2: processUserExistsChecking() must execute inside the restoration transaction.'
        );
        $this->assertTrue(
            $activeForUpdateCalled,
            'QA 199-MED-2: Active UserData check must use forUpdate() inside transaction.'
        );
        $this->assertInstanceOf(Select::class, $capturedDeletedQuery);
        $this->assertTrue(
            $capturedDeletedQuery->isForUpdate(),
            'QA 199-MED-2: Soft-deleted UserData query must use forUpdate().'
        );
        $whereRaw = $capturedDeletedQuery->getWhere()?->getRaw() ?? [];
        $this->assertSame(
            true,
            $whereRaw['auth2FA'] ?? null,
            'QA 199-MED-2 / Wave #202: Soft-deleted UserData lookup must explicitly query auth2FA = true first (DB-agnostic).'
        );
    }
}
