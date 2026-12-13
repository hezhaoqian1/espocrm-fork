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
use Espo\Classes\Record\User\DeletedRestorer as UserDeletedRestorer;
use Espo\Classes\RecordHooks\Role\ClearCacheAfterLink as RoleClearCacheAfterLink;
use Espo\Classes\RecordHooks\Role\ClearCacheAfterUnlink as RoleClearCacheAfterUnlink;
use Espo\Classes\RecordHooks\Team\ClearCacheAfterLink as TeamClearCacheAfterLink;
use Espo\Classes\RecordHooks\Team\ClearCacheAfterUnlink as TeamClearCacheAfterUnlink;
use Espo\Core\Acl\AssignmentChecker\AssignmentCheckerManager;
use Espo\Core\Acl\AssignmentChecker\Helper as AssignmentCheckerHelper;
use Espo\Core\Acl\Cache\Clearer;
use Espo\Core\Acl\SystemRestriction;
use Espo\Core\AclManager;
use Espo\Core\Currency\ConfigDataProvider as CurrencyConfig;
use Espo\Core\DataManager;
use Espo\Core\Di\EntityManagerAware;
use Espo\Core\Exceptions\Error;
use Espo\Core\Field\Link;
use Espo\Core\Field\LinkMultiple;
use Espo\Core\FieldValidation\Exceptions\ValidationError;
use Espo\Core\FieldValidation\FieldValidationManager;
use Espo\Core\FileStorage\Manager as FileStorageManager;
use Espo\Core\Hook\Hook\AfterMassRelate;
use Espo\Core\Hook\Hook\AfterRelate;
use Espo\Core\Hook\Hook\AfterUnrelate;
use Espo\Core\InjectableFactory;
use Espo\Core\Job\JobSchedulerFactory;
use Espo\Core\Name\Field;
use Espo\Core\ORM\Entity as CoreEntity;
use Espo\Core\ORM\Repository\Option\SaveOption;
use Espo\Core\PhoneNumber\Sanitizer as PhoneNumberSanitizer;
use Espo\Core\Record\Deleted\DefaultRestorer;
use Espo\Core\Record\Service as RecordService;
use Espo\Core\Record\ServiceContainer;
use Espo\Core\Select\SelectBuilder;
use Espo\Core\Select\SelectBuilderFactory;
use Espo\Core\Utils\Log;
use Espo\Core\Utils\Metadata;
use Espo\Entities\Import as ImportEntity;
use Espo\Entities\ImportError;
use Espo\Entities\Pipeline;
use Espo\Entities\PipelineStage;
use Espo\Entities\Role;
use Espo\Entities\Team;
use Espo\Entities\User;
use Espo\Entities\UserData;
use Espo\Hooks\Team\ClearAclCache as TeamClearAclCacheHook;
use Espo\Modules\Crm\Entities\Account;
use Espo\Modules\Crm\Entities\Contact;
use Espo\Modules\Crm\Hooks\Account\Contacts as AccountContactsHook;
use Espo\Modules\Crm\Hooks\Contact\Accounts as ContactAccountsHook;
use Espo\ORM\Defs;
use Espo\ORM\Defs\EntityDefs;
use Espo\ORM\Entity;
use Espo\ORM\EntityCollection;
use Espo\ORM\EntityManager;
use Espo\ORM\Name\Attribute;
use Espo\ORM\Query\Select;
use Espo\ORM\Repository\Option\MassRelateOptions;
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
use Espo\Tools\Pipeline\CacheClearer as PipelineCacheClearer;
use Espo\Tools\Pipeline\MoveService as PipelineMoveService;
use Espo\Tools\User\UserUtil;
use PDOException;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;
use ReflectionProperty;

/**
 * Wave #202 TDD regressions closing Wave #201 strict-audit findings (ee5a03c9)
 * and QA [22:15] Wave #200 findings:
 * - ee5a03c9 #1 HIGH: Import::transformFloatString() 1,000x corruption on zero-prefixed cross-locale decimals
 * - QA 200-HIGH-1 / 200-HIGH-2 / ee5a03c9 #7 MED+LOW: BOOL empty updateBy, id+empty typed cell, invalid timezone, isDataPdoException
 * - ee5a03c9 #2 HIGH: User\DeletedRestorer DB-agnostic 2FA-first query (PostgreSQL NULLS FIRST safe)
 * - ee5a03c9 #3 HIGH & #6 MED: Role/Team ORM AfterRelate/AfterUnrelate/AfterMassRelate & post-commit deferral
 * - ee5a03c9 #4 MED & #5 MED: Account\Contacts scoped option (no SKIP_HOOKS) & Contact\Accounts active-account preservation
 * - QA 200-HIGH-3 & Auditor 5518d0a3 #3 MED: Pipeline/PipelineStage DeletedRestorer duplicate-order reOrder & post-commit cache clear
 */
class Wave202AuditFixesTest extends TestCase
{
    public function testImportFloatDecimalRejectsZeroPrefixedThousandGroupsAndHandlesInvalidTimezoneAndDataPdoExplicitErrorInfo(): void
    {
        $ref = new ReflectionClass(Import::class);
        /** @var Import $import */
        $import = $ref->newInstanceWithoutConstructor();

        $transformFloat = new ReflectionMethod(Import::class, 'transformFloatString');
        $transformDecimal = new ReflectionMethod(Import::class, 'transformDecimalString');
        $isDataPdo = new ReflectionMethod(Import::class, 'isDataPdoException');

        // ee5a03c9 #1 HIGH: EU decimalMark=',' must NOT corrupt '0.250', '0.001', '-0.005', '0.250,50' into 250 / 1 / -5 / 250.50!
        $this->assertNull(
            $transformFloat->invoke($import, ',', '0.250'),
            'Auditor ee5a03c9 #1 HIGH: transformFloatString must reject EU zero-prefixed 0.250 instead of returning 0250 (1000x corruption).'
        );
        $this->assertNull(
            $transformDecimal->invoke($import, ',', '0.001'),
            'Auditor ee5a03c9 #1 HIGH: transformDecimalString must reject EU zero-prefixed 0.001 instead of returning 1.'
        );
        $this->assertNull(
            $transformDecimal->invoke($import, ',', '-0.005'),
            'Auditor ee5a03c9 #1 HIGH: transformDecimalString must reject EU zero-prefixed -0.005.'
        );
        $this->assertNull(
            $transformFloat->invoke($import, ',', '0.250,50'),
            'Auditor ee5a03c9 #1 HIGH: transformFloatString must reject EU 0.250,50.'
        );
        $this->assertNull(
            $transformFloat->invoke($import, '.', '0,250'),
            'Auditor ee5a03c9 #1 HIGH: transformFloatString must reject US zero-prefixed 0,250.'
        );
        // Valid grouped decimals still work
        $this->assertSame('1250.50', $transformFloat->invoke($import, ',', '1.250,50'));
        $this->assertSame('0.250', $transformFloat->invoke($import, '.', '0.250'));

        // ee5a03c9 #7 LOW: explicit non-22xxx errorInfo[0] must return false even if message contains SQLSTATE[22P02]
        $fakeOpErr = new PDOException('Operational proxy failure mentioning SQLSTATE[22P02] in upstream text');
        $fakeOpErr->errorInfo = ['40001', 1213, 'Deadlock found'];
        $this->assertFalse(
            $isDataPdo->invoke($import, $fakeOpErr),
            'Auditor ee5a03c9 #7 LOW: Explicit non-22xxx PDOException::$errorInfo[0] must NOT fall through to message regex.'
        );

        // QA 200-HIGH-2: Import::validate() rejects invalid timezone with Error instead of crashing mid-batch
        $setProp = static function (string $name, mixed $value) use ($import): void {
            $p = new ReflectionProperty(Import::class, $name);
            $p->setValue($import, $value);
        };
        $setProp('entityType', 'Account');
        $setProp('attachmentId', 'att-1');
        $setProp('params', ImportParams::create()->withTimezone('Mars/Olympus_Invalid'));

        $validate = new ReflectionMethod(Import::class, 'validate');
        $threwInvalidTz = false;
        try {
            $validate->invoke($import);
        } catch (Error) {
            $threwInvalidTz = true;
        }
        $this->assertTrue(
            $threwInvalidTz,
            'QA 200-HIGH-2: Import::validate() must reject invalid timezone with Espo\\Core\\Exceptions\\Error.'
        );
    }

    public function testImportUpdateBySkipsEmptyBoolAndRejectsCreateWithIdPlusEmptyTypedCell(): void
    {
        $rawDefs = [
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'isActive' => ['type' => Entity::BOOL],
                'externalId' => ['type' => Entity::INT],
            ],
            'fields' => [
                'isActive' => ['type' => 'bool'],
                'externalId' => ['type' => 'int'],
            ],
            'relations' => [],
        ];
        $entityDefs = EntityDefs::fromRaw($rawDefs, 'Account');

        $defs = $this->createMock(Defs::class);
        $defs->method('getEntity')->with('Account')->willReturn($entityDefs);

        $whereCalled = [];
        $sb = $this->createMock(RDBSelectBuilder::class);
        $sb->method('where')->willReturnCallback(static function (array $clause) use (&$whereCalled, $sb): RDBSelectBuilder {
            $whereCalled[] = $clause;

            return $sb;
        });
        $sb->method('findOne')->willReturn(null);

        $repo = $this->createMock(RDBRepository::class);
        $repo->method('clone')->willReturn($sb);

        $createdErrors = [];
        $em = $this->createMock(EntityManager::class);
        $em->method('getDefs')->willReturn($defs);
        $em->method('getRDBRepository')->with('Account')->willReturn($repo);
        $em->method('createEntity')->willReturnCallback(
            function (string $type, array $data) use (&$createdErrors): Entity {
                if ($type === ImportError::ENTITY_TYPE) {
                    $createdErrors[] = $data['type'] ?? null;
                }

                return $this->createMock(Entity::class);
            }
        );
        $em->method('getNewEntity')->with('Account')->willReturnCallback(
            static fn (): CoreEntity => new CoreEntity('Account', $rawDefs, $em)
        );

        $selectBuilder = $this->createMock(SelectBuilder::class);
        $selectBuilder->method('forUser')->willReturnSelf();
        $selectBuilder->method('from')->willReturnSelf();
        $selectBuilder->method('withAccessControlFilter')->willReturnSelf();
        $selectBuilder->method('build')->willReturn(Select::fromRaw(['from' => 'Account']));

        $sbf = $this->createMock(SelectBuilderFactory::class);
        $sbf->method('create')->willReturn($selectBuilder);

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('getScopeForbiddenAttributeList')->willReturn([]);

        $svcContainer = $this->createMock(ServiceContainer::class);
        $svcContainer->method('get')->willReturn($this->createMock(RecordService::class));

        $import = new Import(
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

        $importEntity = $this->createMock(ImportEntity::class);
        $importEntity->method('getId')->willReturn('imp-202');

        $importRow = new ReflectionMethod(Import::class, 'importRow');
        $errorIndex = 0;

        // QA 200-HIGH-1: empty CSV cell for BOOL updateBy must NOT query WHERE isActive = false
        $import
            ->setEntityType('Account')
            ->setAttributeList(['isActive'])
            ->setParams(
                ImportParams::create()
                    ->withAction(ImportParams::ACTION_UPDATE)
                    ->withUpdateBy([0])
            );
        $importRow->invokeArgs($import, [['isActive'], [''], 0, $importEntity, &$errorIndex]);

        $this->assertSame(
            [],
            $whereCalled,
            'QA 200-HIGH-1: Empty CSV cell in BOOL updateBy column must NOT execute WHERE col = false lookup.'
        );

        // ee5a03c9 #7 MEDIUM: updateBy=['id', 'externalId'] + empty externalId under CREATE_AND_UPDATE must record TYPE_VALIDATION, not insert duplicate ID
        $createdErrors = [];
        $import
            ->setEntityType('Account')
            ->setAttributeList(['id', 'externalId'])
            ->setParams(
                ImportParams::create()
                    ->withAction(ImportParams::ACTION_CREATE_AND_UPDATE)
                    ->withUpdateBy([0, 1])
            );
        $result = $importRow->invokeArgs($import, [['id', 'externalId'], ['existing-id-1', ''], 1, $importEntity, &$errorIndex]);

        $this->assertSame(
            ['isError' => true],
            $result,
            'Auditor ee5a03c9 #7 MEDIUM: Multi-column updateBy with id + empty typed cell under CREATE_AND_UPDATE must fail row validation instead of attempting duplicate-ID INSERT.'
        );
        $this->assertSame([ImportError::TYPE_VALIDATION], $createdErrors);
    }

    public function testUserDeletedRestorerQueries2FAEnabledDeletedRowExplicitlyInsteadOfOrderByAuth2FADesc(): void
    {
        $deletedUser = $this->createMock(User::class);
        $deletedUser->method('getId')->willReturn('u-pg-2fa');

        $defaultRestorer = $this->createMock(DefaultRestorer::class);
        $userUtil = $this->createMock(UserUtil::class);
        $userUtil->method('checkExists')->willReturn(false);

        $activeSb = $this->createMock(RDBSelectBuilder::class);
        $activeSb->method('forUpdate')->willReturnSelf();
        $activeSb->method('findOne')->willReturn(null);

        $capturedQueries = [];
        $userData2fa = $this->createMock(UserData::class);
        $userData2fa->method('getId')->willReturn('ud-true');

        $deletedSb = $this->createMock(RDBSelectBuilder::class);
        $deletedSb->method('findOne')->willReturn($userData2fa);

        $userDataRepo = $this->createMock(RDBRepository::class);
        $userDataRepo->method('where')->willReturn($activeSb);
        $userDataRepo->method('clone')->willReturnCallback(
            static function (Select $q) use (&$capturedQueries, $deletedSb): RDBSelectBuilder {
                $capturedQueries[] = $q;

                return $deletedSb;
            }
        );
        $userDataRepo->expects($this->once())->method('restoreDeleted')->with('ud-true');

        $txManager = $this->createMock(TransactionManager::class);
        $txManager->method('run')->willReturnCallback(static fn (Closure $fn): mixed => $fn());

        $em = $this->createMock(EntityManager::class);
        $em->method('getTransactionManager')->willReturn($txManager);
        $em->method('getRDBRepositoryByClass')->with(UserData::class)->willReturn($userDataRepo);

        $restorer = new UserDeletedRestorer($defaultRestorer, $userUtil);
        $restorer->setEntityManager($em);
        $restorer->restore($deletedUser);

        $this->assertNotEmpty($capturedQueries);
        $firstWhere = $capturedQueries[0]->getWhere()?->getRaw() ?? [];
        $this->assertSame(
            true,
            $firstWhere['auth2FA'] ?? null,
            'Auditor ee5a03c9 #2 HIGH: User\\DeletedRestorer must explicitly query WHERE auth2FA = true first (DB-agnostic, immune to PostgreSQL ORDER BY auth2FA DESC NULLS FIRST).'
        );
        $this->assertTrue($capturedQueries[0]->isForUpdate());
    }

    public function testRoleAndTeamOrmRelateHooksAndRecordHooksDeferAclCacheClearAfterCommit(): void
    {
        // ee5a03c9 #3 HIGH: ORM Hooks\Team\ClearAclCache & new Hooks\Role\ClearAclCache cover direct ORM relate/unrelate/massRelate
        $this->assertTrue(
            class_exists(\Espo\Hooks\Role\ClearAclCache::class),
            'Auditor ee5a03c9 #3 HIGH: ORM Espo\\Hooks\\Role\\ClearAclCache must exist to invalidate ACL cache on direct ORM relate/unrelate/massRelate.'
        );

        $events = [];
        $clearer = $this->createMock(Clearer::class);
        $clearer->method('clearForUser')->willReturnCallback(static function (User $u) use (&$events): void {
            $events[] = 'clear_user:' . $u->getId();
        });
        $clearer->method('clearForAllInternalUsers')->willReturnCallback(static function () use (&$events): void {
            $events[] = 'clear_all';
        });

        $dm = $this->createMock(DataManager::class);
        $dm->method('updateCacheTimestamp')->willReturnCallback(static function () use (&$events): void {
            $events[] = 'ts';
        });

        $afterCommitCbs = [];
        $txManager = $this->createMock(TransactionManager::class);
        $txManager->method('getLevel')->willReturn(1);
        $txManager->method('addAfterCommitCallback')->willReturnCallback(
            static function (Closure $cb) use (&$afterCommitCbs): void {
                $afterCommitCbs[] = $cb;
            }
        );

        $em = $this->createMock(EntityManager::class);
        $em->method('getTransactionManager')->willReturn($txManager);

        $teamHook = new TeamClearAclCacheHook($clearer, $dm);
        $this->assertInstanceOf(AfterRelate::class, $teamHook);
        $this->assertInstanceOf(AfterUnrelate::class, $teamHook);
        $this->assertInstanceOf(AfterMassRelate::class, $teamHook);
        $teamHook->setEntityManager($em);

        $roleHook = new \Espo\Hooks\Role\ClearAclCache($clearer, $dm);
        $this->assertInstanceOf(AfterRelate::class, $roleHook);
        $this->assertInstanceOf(AfterUnrelate::class, $roleHook);
        $this->assertInstanceOf(AfterMassRelate::class, $roleHook);
        $roleHook->setEntityManager($em);

        $team = $this->createMock(Team::class);
        $role = $this->createMock(Role::class);
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('u-role-1');

        $teamHook->afterUnrelate($team, 'roles', $role, UnrelateOptions::fromAssoc([]));
        $roleHook->afterUnrelate($role, Role::LINK_USERS, $user, UnrelateOptions::fromAssoc([]));
        $roleHook->afterMassRelate($role, Role::LINK_TEAMS, Select::fromRaw(['from' => 'Team']), [], MassRelateOptions::fromAssoc([]));

        // ee5a03c9 #6 MEDIUM: RecordHooks also implement EntityManagerAware & defer inside tx
        $teamLinkHook = new TeamClearCacheAfterLink($clearer, $dm);
        $this->assertInstanceOf(EntityManagerAware::class, $teamLinkHook);
        $teamLinkHook->setEntityManager($em);
        $teamLinkHook->process($team, 'users', $user);

        $roleLinkHook = new RoleClearCacheAfterLink($clearer, $dm);
        $this->assertInstanceOf(EntityManagerAware::class, $roleLinkHook);
        $roleLinkHook->setEntityManager($em);
        $roleLinkHook->process($role, Role::LINK_TEAMS, $team);

        $this->assertSame(
            [],
            $events,
            'Auditor ee5a03c9 #6 MEDIUM: All Team/Role ORM & RecordHook ACL cache clears must defer via addAfterCommitCallback when in an active transaction.'
        );
        $this->assertCount(5, $afterCommitCbs);
        foreach ($afterCommitCbs as $cb) {
            $cb();
        }
        $this->assertContains('clear_all', $events);
        $this->assertContains('clear_user:u-role-1', $events);
    }

    public function testAccountContactsUsesScopedSkipAccountUnrelateAndContactAccountsPreservesActivePrimaryOnDeletedInput(): void
    {
        // ee5a03c9 #5 MEDIUM: Account\Contacts::afterRemove() uses scoped option (NOT SaveOption::SKIP_HOOKS)
        $account = $this->createMock(Account::class);
        $account->method('getId')->willReturn('acc-del');

        $contact = $this->createMock(Contact::class);
        $contact->method('getId')->willReturn('c-scoped');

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

        $capturedOpts = null;
        $em = $this->createMock(EntityManager::class);
        $em->method('getRDBRepository')->with(Contact::ENTITY_TYPE)->willReturn($contactRepo);
        $em->method('getRelation')->with($contact, Contact::FIELD_ACCOUNTS)->willReturn($rel);
        $em->expects($this->once())->method('saveEntity')->willReturnCallback(
            static function (Entity $e, array $opts) use (&$capturedOpts): void {
                $capturedOpts = $opts;
            }
        );

        (new AccountContactsHook($em))->afterRemove($account, RemoveOptions::fromAssoc([]));

        $this->assertIsArray($capturedOpts);
        $this->assertArrayNotHasKey(
            SaveOption::SKIP_HOOKS,
            $capturedOpts,
            'Auditor ee5a03c9 #5 MEDIUM: Account\\Contacts::afterRemove() must NOT pass global SaveOption::SKIP_HOOKS (which disables Formula/Webhooks/custom hooks).'
        );
        $this->assertTrue(
            ($capturedOpts['skipAccountUnrelate'] ?? false) === true,
            'Auditor ee5a03c9 #5 MEDIUM: Account\\Contacts::afterRemove() must pass scoped skipAccountUnrelate => true.'
        );

        // Verify Contact\Accounts::afterSave() honors skipAccountUnrelate => true and does NOT call unrelateById()
        $unrelateCalled = false;
        $cRel = $this->createMock(RDBRelation::class);
        $cRel->method('unrelateById')->willReturnCallback(static function () use (&$unrelateCalled): void {
            $unrelateCalled = true;
        });
        $cRepo = $this->createMock(RDBRepository::class);
        $cRepo->method('getRelation')->willReturn($cRel);
        $emSave = $this->createMock(EntityManager::class);
        $emSave->method('getRDBRepositoryByClass')->with(Contact::class)->willReturn($cRepo);

        $savedContact = $this->createMock(Contact::class);
        $savedContact->method('isAttributeChanged')->willReturn(true);
        $savedContact->method('getFetched')->with(Contact::ATTR_ACCOUNT_ID)->willReturn('acc-del');
        $savedContact->method('getAccount')->willReturn(null);

        (new ContactAccountsHook($emSave))->afterSave(
            $savedContact,
            SaveOptions::fromAssoc(['skipAccountUnrelate' => true])
        );
        $this->assertFalse(
            $unrelateCalled,
            'Contact\\Accounts::afterSave() must skip unrelateById() when skipAccountUnrelate option is true.'
        );

        // ee5a03c9 #4 MEDIUM (Repro A): partial PUT {"accountId": "<softDeleted>"} without accountsIds must fall back to existing active primary Account A1 in DB instead of clearing to null & unrelating A1!
        $activeA1 = new CoreEntity(Account::ENTITY_TYPE, [
            'attributes' => [
                Attribute::ID => ['type' => Entity::ID],
                Field::NAME => ['type' => Entity::VARCHAR],
            ],
        ], $this->createMock(EntityManager::class));
        $activeA1->set([Attribute::ID => 'acc-a1', Field::NAME => 'Active Primary']);

        $deletedAccObj = $this->createMock(Account::class);
        $deletedAccObj->method('getId')->willReturn('acc-soft-deleted');

        $setAccounts = [];
        $partialContact = $this->createMock(Contact::class);
        $partialContact->method('hasId')->willReturn(true);
        $partialContact->method('getId')->willReturn('c-existing');
        $partialContact->method('isAttributeChanged')->willReturnCallback(
            static fn (string $a): bool => $a === Contact::ATTR_ACCOUNT_ID
        );
        $partialContact->method('get')->willReturnCallback(
            static fn (string $a): mixed => $a === Contact::ATTR_ACCOUNT_ID ? 'acc-soft-deleted' : null
        );
        $partialContact->method('getAccount')->willReturn($deletedAccObj);
        $partialContact->method('getFetched')->with(Contact::ATTR_ACCOUNT_ID)->willReturn('acc-a1');
        $partialContact->method('getAccountsLinkMultiple')->willReturn(LinkMultiple::create([]));
        $partialContact->method('setAccount')->willReturnCallback(
            static function (?Link $l) use (&$setAccounts, $partialContact): Contact {
                $setAccounts[] = $l?->getId();

                return $partialContact;
            }
        );

        $emPartial = $this->createMock(EntityManager::class);
        $emPartial->method('getEntityById')->willReturnCallback(
            static fn (string $t, string $id): ?Entity => $id === 'acc-a1' ? $activeA1 : null
        );

        (new ContactAccountsHook($emPartial))->beforeSave($partialContact, SaveOptions::fromAssoc([]));

        $this->assertSame(
            'acc-a1',
            end($setAccounts),
            'Auditor ee5a03c9 #4 MEDIUM: Partial update passing soft-deleted accountId without accountsIds must preserve active primary account instead of nulling & unrelating it.'
        );

        // R1 Blocker #1: Explicit PUT {"accountsIds": []} on Contact with stale soft-deleted accountId must NOT resurrect an active DB account!
        $clearSetAccounts = [];
        $clearContact = $this->createMock(Contact::class);
        $clearContact->method('hasId')->willReturn(true);
        $clearContact->method('getId')->willReturn('c-clear-all');
        $clearContact->method('isAttributeChanged')->willReturnCallback(
            static fn (string $a): bool => $a === Contact::FIELD_ACCOUNTS . 'Ids'
        );
        $clearContact->method('get')->willReturnCallback(
            static fn (string $a): mixed => $a === Contact::ATTR_ACCOUNT_ID ? 'acc-soft-deleted' : null
        );
        $clearContact->method('getAccount')->willReturn($deletedAccObj);
        $clearContact->method('getFetched')->with(Contact::ATTR_ACCOUNT_ID)->willReturn('acc-soft-deleted');
        $clearContact->method('getAccountsLinkMultiple')->willReturn(LinkMultiple::create([]));
        $clearContact->method('setAccount')->willReturnCallback(
            static function (?Link $l) use (&$clearSetAccounts, $clearContact): Contact {
                $clearSetAccounts[] = $l?->getId();

                return $clearContact;
            }
        );

        $emClear = $this->createMock(EntityManager::class);
        $emClear->method('getEntityById')->willReturn(null);
        $emClear->expects($this->never())->method('getRelation');

        (new ContactAccountsHook($emClear))->beforeSave($clearContact, SaveOptions::fromAssoc([]));

        $this->assertSame(
            [null],
            $clearSetAccounts,
            'R1 Blocker #1: Explicit accountsIds: [] must leave accountId null and NEVER query DB to resurrect unlinked accounts.'
        );
    }

    public function testPipelineAndStageDeletedRestorersResolveDuplicateOrderAndDeferCacheClearAfterCommit(): void
    {
        $stage = $this->createMock(PipelineStage::class);
        $stage->method('getId')->willReturn('stage-1');
        $stage->method('get')->willReturnCallback(static fn (string $attr): mixed => match ($attr) {
            PipelineStage::FIELD_ORDER => 1,
            'pipelineId' => 'pipe-1',
            default => null,
        });

        $siblingStage = $this->createMock(PipelineStage::class);
        $siblingStage->method('getId')->willReturn('stage-2');
        $siblingStage->method('get')->willReturnCallback(static fn (string $attr): mixed => match ($attr) {
            PipelineStage::FIELD_ORDER => 1,
            Attribute::DELETED => false,
            default => null,
        });

        $events = [];

        $stageSb = $this->createMock(RDBSelectBuilder::class);
        $stageSb->method('select')->willReturnSelf();
        $stageSb->method('where')->willReturnSelf();
        $stageSb->method('order')->willReturnCallback(static function (string $col) use (&$events, $stageSb): RDBSelectBuilder {
            $events[] = 'order:' . $col;

            return $stageSb;
        });
        $stageSb->method('forUpdate')->willReturnCallback(static function () use (&$events, $stageSb): RDBSelectBuilder {
            $events[] = 'forUpdate';

            return $stageSb;
        });
        $lockedTargetStage = $this->createMock(PipelineStage::class);
        $lockedTargetStage->method('getId')->willReturn('stage-1');
        $lockedTargetStage->method('get')->willReturnCallback(static fn (string $attr): mixed => match ($attr) {
            PipelineStage::FIELD_ORDER => 1,
            Attribute::DELETED => true,
            default => null,
        });

        $stageSb->method('find')->willReturnCallback(static function () use (&$events, $lockedTargetStage, $siblingStage): EntityCollection {
            $events[] = 'lock_siblings';

            return new EntityCollection([$lockedTargetStage, $siblingStage]);
        });

        $stageRepo = $this->createMock(RDBRepository::class);
        $stageRepo->method('select')->willReturn($stageSb);
        $stageRepo->method('where')->willReturn($stageSb);
        $stageRepo->method('clone')->willReturnCallback(static function (Select $q) use (&$events, $stageSb): RDBSelectBuilder {
            $raw = $q->getRaw();
            if (($raw['orderBy'][0][0] ?? null) === Attribute::ID) {
                $events[] = 'order:id';
            }
            if ($q->isForUpdate() && (bool) ($raw['withDeleted'] ?? false)) {
                $events[] = 'forUpdate';
            }

            return $stageSb;
        });

        $afterCommitCbs = [];
        $txManager = $this->createMock(TransactionManager::class);
        $txManager->expects($this->once())
            ->method('run')
            ->willReturnCallback(static function (Closure $fn) use (&$events): mixed {
                $events[] = 'tx:start';
                $res = $fn();
                $events[] = 'tx:commit';

                return $res;
            });
        $txManager->method('addAfterCommitCallback')->willReturnCallback(
            static function (Closure $cb) use (&$afterCommitCbs, &$events): void {
                $events[] = 'register_after_commit';
                $afterCommitCbs[] = $cb;
            }
        );

        $parentPipeline = $this->createMock(Pipeline::class);
        $parentPipeline->method('getId')->willReturn('pipe-1');

        $pipeSb = $this->createMock(RDBSelectBuilder::class);
        $pipeSb->method('select')->willReturnSelf();
        $pipeSb->method('where')->willReturnSelf();
        $pipeSb->method('forUpdate')->willReturnCallback(static function () use (&$events, $pipeSb): RDBSelectBuilder {
            $events[] = 'lock_parent_pipeline';

            return $pipeSb;
        });
        $pipeSb->method('findOne')->willReturn($parentPipeline);

        $pipeRepo = $this->createMock(RDBRepository::class);
        $pipeRepo->method('select')->willReturn($pipeSb);
        $pipeRepo->method('where')->willReturn($pipeSb);

        $em = $this->createMock(EntityManager::class);
        $em->method('getRDBRepositoryByClass')->willReturnCallback(
            static fn (string $cls): RDBRepository => $cls === Pipeline::class ? $pipeRepo : $stageRepo
        );
        $em->method('getTransactionManager')->willReturn($txManager);

        $reordered = [];
        $moveService = $this->createMock(PipelineMoveService::class);
        $moveService->method('reOrder')->willReturnCallback(
            static function (string $cls, ?string $parentId = null) use (&$reordered, &$events): void {
                $events[] = 'reOrder';
                $reordered[] = [$cls, $parentId];
            }
        );

        $cacheClears = 0;
        $cacheClearer = $this->createMock(PipelineCacheClearer::class);
        $cacheClearer->method('clear')->willReturnCallback(static function () use (&$cacheClears): void {
            $cacheClears++;
        });

        $defaultRestorer = $this->createMock(DefaultRestorer::class);
        $defaultRestorer->method('restore')->willReturnCallback(static function () use (&$events): void {
            $events[] = 'default_restore';
        });

        $stageRestorer = new PipelineStageDeletedRestorer($defaultRestorer, $cacheClearer, $moveService);
        $this->assertInstanceOf(
            EntityManagerAware::class,
            $stageRestorer,
            'QA 200-HIGH-3: PipelineStage\\DeletedRestorer must implement EntityManagerAware for collision detection & post-commit cache clear.'
        );
        $stageRestorer->setEntityManager($em);
        $stageRestorer->restore($stage);

        $this->assertSame(
            ['tx:start', 'lock_parent_pipeline', 'order:id', 'forUpdate', 'lock_siblings', 'default_restore', 'reOrder', 'register_after_commit', 'tx:commit'],
            $events,
            'R1 Blocker #2: PipelineStage\\DeletedRestorer must wrap in tx, lock active parent Pipeline, acquire ascending-ID forUpdate lock BEFORE defaultRestorer->restore(), reOrder atomically, and defer cache clear to afterCommit.'
        );
        $this->assertSame([[PipelineStage::class, 'pipe-1']], $reordered);
        $this->assertSame(0, $cacheClears);
        $this->assertCount(1, $afterCommitCbs);
        $afterCommitCbs[0]();
        $this->assertSame(1, $cacheClears);

        // Pipeline\DeletedRestorer also implements EntityManagerAware
        $pipelineRestorer = new PipelineDeletedRestorer($defaultRestorer, $cacheClearer, $moveService);
        $this->assertInstanceOf(EntityManagerAware::class, $pipelineRestorer);
    }
}
