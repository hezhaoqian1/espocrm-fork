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
use Espo\Core\Acl;
use Espo\Core\Acl\AssignmentChecker\AssignmentCheckerManager;
use Espo\Core\Acl\AssignmentChecker\Helper as AssignmentCheckerHelper;
use Espo\Core\Acl\SystemRestriction;
use Espo\Core\Acl\Table;
use Espo\Core\AclManager;
use Espo\Core\ApplicationState;
use Espo\Core\Authentication\Logins\Espo as EspoLogin;
use Espo\Core\Authentication\Util\MethodProvider as AuthenticationMethodProvider;
use Espo\Core\Currency\ConfigDataProvider as CurrencyConfig;
use Espo\Core\Duplicate\Finder as DuplicateFinder;
use Espo\Core\Duplicate\WhereBuilderFactory;
use Espo\Core\Exceptions\Error;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Exceptions\NotFound;
use Espo\Core\Field\DateTime;
use Espo\Core\FieldValidation\FieldValidationManager;
use Espo\Core\FileStorage\Manager as FileStorageManager;
use Espo\Core\Htmlizer\HtmlizerFactory;
use Espo\Core\InjectableFactory;
use Espo\Core\Job\JobSchedulerFactory;
use Espo\Core\Mail\EmailSender;
use Espo\Core\Mail\Exceptions\SendingError;
use Espo\Core\ORM\EntityManager as CoreEntityManager;
use Espo\Core\PhoneNumber\Sanitizer as PhoneNumberSanitizer;
use Espo\Core\Record\Service as RecordService;
use Espo\Core\Record\ServiceContainer;
use Espo\Core\Select\SelectBuilder as CoreSelectBuilder;
use Espo\Core\Select\SelectBuilderFactory;
use Espo\Core\Utils\Config;
use Espo\Core\Utils\Config\ApplicationConfig;
use Espo\Core\Utils\Log;
use Espo\Core\Utils\Metadata;
use Espo\Core\Utils\PasswordHash;
use Espo\Core\Utils\TemplateFileManager;
use Espo\Entities\PasswordChangeRequest;
use Espo\Entities\User;
use Espo\ORM\Defs;
use Espo\ORM\Defs\EntityDefs;
use Espo\ORM\Entity;
use Espo\ORM\EntityCollection;
use Espo\ORM\EntityManager;
use Espo\ORM\Name\Attribute;
use Espo\ORM\Query\Part\WhereClause;
use Espo\ORM\Query\Select;
use Espo\ORM\Query\SelectBuilder as OrmSelectBuilder;
use Espo\ORM\Repository\RDBRepository;
use Espo\ORM\Repository\RDBSelectBuilder;
use Espo\ORM\TransactionManager;
use Espo\Tools\Import\Import;
use Espo\Tools\OAuthServer\Entities\AccessToken;
use Espo\Tools\OAuthServer\Entities\AuthorizationCode;
use Espo\Tools\OAuthServer\Entities\RefreshToken;
use Espo\Tools\OAuthServer\Record\RevokeService;
use Espo\Tools\OAuthServer\Record\RevokeService\Params as RevokeParams;
use Espo\Tools\UserSecurity\Password\Checker;
use Espo\Tools\UserSecurity\Password\Generator;
use Espo\Tools\UserSecurity\Password\Recovery\UrlValidator;
use Espo\Tools\UserSecurity\Password\RecoveryService;
use Espo\Tools\UserSecurity\Password\Sender;
use Espo\Tools\UserSecurity\Password\Service as PasswordService;
use Espo\Tools\UserSecurity\RevokeAuthenticationTokensService;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use Throwable;

/**
 * Wave #195: Closure of all 6 real verified findings from Strict Adversarial Audit 0ccb5db2
 * on Waves #192-#194.
 */
class Wave195AuditFixesTest extends TestCase
{
    public function testGenerateAndSendNewPasswordValidatesAndLocksInsideTxBeforeSendingEmailAndRollsBackOnSmtpError(): void
    {
        $admin = $this->createMock(User::class);
        $admin->method('isEffectiveAdmin')->willReturn(true);

        $acl = $this->createMock(Acl::class);
        $acl->method('checkAdmin')->willReturn(true);

        // Case 1: Concurrently deactivated before FOR UPDATE -> Forbidden AND email is NEVER sent!
        $preUser = $this->createMockUser('u-gen-1', User::TYPE_REGULAR, true);
        $preUser->method('getEmailAddress')->willReturn('u1@example.com');
        $lockedInactive = $this->createMockUser('u-gen-1', User::TYPE_REGULAR, false);

        $userRecService = $this->createMock(RecordService::class);
        $userRecService->method('getEntity')->with('u-gen-1')->willReturn($preUser);
        $svcContainer = $this->createMock(ServiceContainer::class);
        $svcContainer->method('getByClass')->with(User::class)->willReturn($userRecService);

        $lockSb = $this->createMock(RDBSelectBuilder::class);
        $lockSb->method('where')->willReturnSelf();
        $lockSb->method('forUpdate')->willReturnSelf();
        $lockSb->method('findOne')->willReturn($lockedInactive);

        $userRepo = $this->createMock(RDBRepository::class);
        $userRepo->method('select')->willReturn($lockSb);

        $txManager = $this->createMock(TransactionManager::class);
        $txManager->method('run')->willReturnCallback(static fn (Closure $fn): mixed => $fn());

        $em = $this->createMock(EntityManager::class);
        $em->method('getTransactionManager')->willReturn($txManager);
        $em->method('getRDBRepositoryByClass')->with(User::class)->willReturn($userRepo);
        $em->expects($this->never())->method('saveEntity');

        $sender = $this->createMock(Sender::class);
        $sender->expects($this->never())->method('sendPassword');

        $pwService = $this->createPasswordService($em, $admin, $acl, $svcContainer, $sender);

        $caughtForbidden = false;

        try {
            $pwService->generateAndSendNewPasswordForUser('u-gen-1');
        } catch (Forbidden) {
            $caughtForbidden = true;
        }

        $this->assertTrue($caughtForbidden, 'Concurrently deactivated user must fail with Forbidden without sending cleartext password.');

        // Case 2: SMTP SendingError occurs after savePassword -> transaction MUST roll back!
        $activeUser2 = $this->createMockUser('u-gen-2', User::TYPE_REGULAR, true);
        $activeUser2->method('getEmailAddress')->willReturn('u2@example.com');

        $userRecService2 = $this->createMock(RecordService::class);
        $userRecService2->method('getEntity')->with('u-gen-2')->willReturn($activeUser2);
        $svcContainer2 = $this->createMock(ServiceContainer::class);
        $svcContainer2->method('getByClass')->with(User::class)->willReturn($userRecService2);

        $lockSb2 = $this->createMock(RDBSelectBuilder::class);
        $lockSb2->method('where')->willReturnSelf();
        $lockSb2->method('forUpdate')->willReturnSelf();
        $lockSb2->method('findOne')->willReturn($activeUser2);

        $userRepo2 = $this->createMock(RDBRepository::class);
        $userRepo2->method('select')->willReturn($lockSb2);
        $userRepo2->method('getById')->with('u-gen-2')->willReturn($activeUser2);

        $events = [];
        $rolledBack = false;
        $txManager2 = $this->createMock(TransactionManager::class);
        $txManager2->method('run')->willReturnCallback(function (Closure $fn) use (&$events, &$rolledBack): mixed {
            $events[] = 'tx:start';

            try {
                $res = $fn();
                $events[] = 'tx:commit';

                return $res;
            } catch (Throwable $e) {
                $rolledBack = true;
                $events[] = 'tx:rollback';

                throw $e;
            }
        });

        $em2 = $this->createMock(EntityManager::class);
        $em2->method('getTransactionManager')->willReturn($txManager2);
        $em2->method('getRDBRepositoryByClass')->with(User::class)->willReturn($userRepo2);
        $em2->method('saveEntity')->willReturnCallback(function () use (&$events): void {
            $events[] = 'save_password';
        });

        $sender2 = $this->createMock(Sender::class);
        $sender2->expects($this->once())->method('sendPassword')->willReturnCallback(function () use (&$events): void {
            $events[] = 'send_password';

            throw new SendingError('SMTP refused');
        });

        $pwService2 = $this->createPasswordService($em2, $admin, $acl, $svcContainer2, $sender2);

        $caughtError = false;

        try {
            $pwService2->generateAndSendNewPasswordForUser('u-gen-2');
        } catch (Error) {
            $caughtError = true;
        }

        $this->assertTrue($caughtError);
        $this->assertFalse($rolledBack, 'DB transaction must commit and release FOR UPDATE locks BEFORE synchronous external SMTP sendPassword().');
        $this->assertSame(['tx:start', 'save_password', 'tx:commit', 'send_password'], $events);
    }

    public function testRevokeServiceAdminOnlyLocksAdminUsersOrderByIdBeforeTokenTables(): void
    {
        $lockOrder = [];

        $adminUser = $this->createMock(User::class);
        $adminUser->method('getId')->willReturn('admin-1');

        $userSb = $this->createMock(RDBSelectBuilder::class);
        $userSb->method('where')->willReturnSelf();
        $userSb->method('order')->with(Attribute::ID)->willReturnSelf();
        $userSb->method('forUpdate')->willReturnCallback(function () use (&$lockOrder, $userSb): RDBSelectBuilder {
            $lockOrder[] = 'User:FOR_UPDATE';

            return $userSb;
        });
        $userSb->method('find')->willReturn(new EntityCollection([$adminUser], User::ENTITY_TYPE));

        $userRepo = $this->createMock(RDBRepository::class);
        $userRepo->method('select')->with([Attribute::ID])->willReturn($userSb);
        $userRepo->method('clone')->willReturnCallback(function (Select $query) use (&$lockOrder, $userSb): RDBSelectBuilder {
            if ($query->isForUpdate()) {
                $lockOrder[] = 'User:FOR_UPDATE';
            }

            return $userSb;
        });

        $makeTokenRepo = function (string $label, string $entityType) use (&$lockOrder): RDBRepository {
            $sb = $this->createMock(RDBSelectBuilder::class);
            $sb->method('where')->willReturnSelf();
            $sb->method('join')->willReturnSelf();
            $sb->method('order')->willReturnSelf();
            $sb->method('limit')->willReturnSelf();
            $sb->method('forUpdate')->willReturnCallback(function () use (&$lockOrder, $label, $sb): RDBSelectBuilder {
                $lockOrder[] = $label . ':FOR_UPDATE';

                return $sb;
            });
            $sb->method('find')->willReturn(new EntityCollection([], $entityType));

            $repo = $this->createMock(RDBRepository::class);
            $repo->method('select')->willReturn($sb);

            return $repo;
        };

        $txManager = $this->createMock(TransactionManager::class);
        $txManager->method('run')->willReturnCallback(static fn (Closure $fn): mixed => $fn());

        $em = $this->createMock(EntityManager::class);
        $em->method('getTransactionManager')->willReturn($txManager);
        $em->method('getRDBRepositoryByClass')->willReturnMap([
            [User::class, $userRepo],
            [AuthorizationCode::class, $makeTokenRepo('AuthorizationCode', AuthorizationCode::ENTITY_TYPE)],
            [RefreshToken::class, $makeTokenRepo('RefreshToken', RefreshToken::ENTITY_TYPE)],
            [AccessToken::class, $makeTokenRepo('AccessToken', AccessToken::ENTITY_TYPE)],
        ]);

        $service = new RevokeService($em);
        $service->revoke(new RevokeParams(adminOnly: true));

        $this->assertSame(
            [
                'User:FOR_UPDATE',
                'AuthorizationCode:FOR_UPDATE',
                'RefreshToken:FOR_UPDATE',
                'RefreshToken:FOR_UPDATE',
                'AccessToken:FOR_UPDATE',
                'AccessToken:FOR_UPDATE',
            ],
            $lockOrder,
            'RevokeService(adminOnly: true) must lock admin User rows ORDER BY id FOR UPDATE BEFORE token tables and finish all RT passes before AT to preserve canonical User -> AC -> RT -> AT lock DAG.'
        );
    }

    public function testDuplicateFinderCheckByWhereAndFindByWhereRejectForbiddenAttributesFromCustomWhereClause(): void
    {
        $user = $this->createMock(User::class);
        $acl = $this->createMock(Acl::class);
        $acl->method('getScopeForbiddenAttributeList')->with('Contact')->willReturn(['secretTaxId', 'emailAddress']);
        $acl->method('getScopeForbiddenFieldList')->with('Contact')->willReturn(['secretTaxId', 'emailAddress']);
        $acl->method('checkScope')->with('Contact', Table::ACTION_READ)->willReturn(true);
        $acl->method('checkField')->willReturnCallback(
            static fn (string $scope, string $field): bool => !in_array($field, ['secretTaxId', 'emailAddress'], true)
        );

        $entityDefs = EntityDefs::fromRaw([
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'secretTaxId' => ['type' => Entity::VARCHAR],
                'emailAddress' => ['type' => Entity::VARCHAR],
                'name' => ['type' => Entity::VARCHAR],
            ],
            'fields' => [
                'secretTaxId' => ['type' => 'varchar'],
                'emailAddress' => ['type' => 'email'],
                'name' => ['type' => 'personName'],
            ],
        ], 'Contact');

        $defs = $this->createMock(Defs::class);
        $defs->method('tryGetEntity')->with('Contact')->willReturn($entityDefs);

        $repo = $this->createMock(RDBRepository::class);
        $repo->expects($this->never())->method('clone');

        $em = $this->createMock(EntityManager::class);
        $em->method('getDefs')->willReturn($defs);
        $em->method('getRDBRepository')->with('Contact')->willReturn($repo);

        $sbf = $this->createMock(SelectBuilderFactory::class);
        $sbf->expects($this->never())->method('create');

        $finder = new DuplicateFinder(
            $em,
            $sbf,
            $this->createMock(WhereBuilderFactory::class),
        );
        $finder->setUser($user);
        $finder->setAcl($acl);

        $target = $this->createMock(Entity::class);
        $target->method('getEntityType')->willReturn('Contact');
        $target->method('hasId')->willReturn(false);

        $forbiddenDirect = WhereClause::fromRaw(['secretTaxId=' => '999-00-1234']);
        $forbiddenEmailRel = WhereClause::fromRaw(['OR' => [['emailAddresses.lower' => 'ceo@secret.test']]]);

        $this->assertFalse($finder->checkByWhere($target, $forbiddenDirect), 'checkByWhere must fail closed when raw where references a forbidden attribute.');
        $this->assertNull($finder->findByWhere($target, $forbiddenDirect), 'findByWhere must fail closed when raw where references a forbidden attribute.');
        $this->assertFalse($finder->checkByWhere($target, $forbiddenEmailRel), 'checkByWhere must fail closed when raw where references forbidden emailAddresses link.');
        $this->assertNull($finder->findByWhere($target, $forbiddenEmailRel), 'findByWhere must fail closed when raw where references forbidden emailAddresses link.');
    }

    public function testDuplicateFinderPaginatesPastFirstFiveInaccessibleMatchesToFindSixthReadableDuplicate(): void
    {
        $user = $this->createMock(User::class);

        $candidates = [];
        for ($i = 1; $i <= 6; $i++) {
            $e = $this->createMock(Entity::class);
            $e->method('getId')->willReturn(sprintf('acc-%02d', $i));
            $candidates[] = $e;
        }

        // First 5 fail PHP-level AccessChecker; 6th IS readable!
        $acl = $this->createMock(Acl::class);
        $acl->method('getScopeForbiddenAttributeList')->willReturn([]);
        $acl->method('getScopeForbiddenFieldList')->willReturn([]);
        $acl->method('checkScope')->willReturn(true);
        $acl->method('checkField')->willReturn(true);
        $acl->method('tryCheck')->willReturnCallback(
            static fn (mixed $subject): bool => $subject instanceof Entity && $subject->getId() === 'acc-06'
        );

        $accountDefs = EntityDefs::fromRaw([
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'name' => ['type' => Entity::VARCHAR],
            ],
            'fields' => [
                'name' => ['type' => 'varchar'],
            ],
            'relations' => [],
        ], 'Account');
        $defs = $this->createMock(Defs::class);
        $defs->method('tryGetEntity')->with('Account')->willReturn($accountDefs);

        $ormSb = (new OrmSelectBuilder())->from('Account');
        $coreSb = $this->createMock(CoreSelectBuilder::class);
        $coreSb->method('from')->with('Account')->willReturnSelf();
        $coreSb->method('forUser')->with($user)->willReturnSelf();
        $coreSb->method('withStrictAccessControl')->willReturnSelf();
        $coreSb->method('buildQueryBuilder')->willReturnCallback(static fn (): OrmSelectBuilder => clone $ormSb);

        $sbf = $this->createMock(SelectBuilderFactory::class);
        $sbf->method('create')->willReturn($coreSb);

        $repo = $this->createMock(RDBRepository::class);
        $repo->method('clone')->willReturnCallback(function (Select $query) use ($candidates): RDBSelectBuilder {
            $raw = $query->getRaw();
            $limit = $raw['limit'] ?? 5;
            $select = $raw['select'] ?? [];
            $isHydration = in_array('*', $select, true);

            $sb = $this->createMock(RDBSelectBuilder::class);
            $sb->method('select')->willReturnSelf();
            $sb->method('where')->willReturnCallback(function (array $w) use ($candidates, $sb): RDBSelectBuilder {
                $ids = $w[Attribute::ID] ?? [];
                $matched = array_values(array_filter(
                    $candidates,
                    static fn (Entity $c): bool => in_array($c->getId(), $ids, true)
                ));
                $sb2 = $this->createMock(RDBSelectBuilder::class);
                $sb2->method('find')->willReturn(new EntityCollection($matched, 'Account'));

                return $sb2;
            });

            if (!$isHydration) {
                // Respect the SQL limit passed by Finder! (If Finder passes LIMIT 5, only acc-01..05 are returned!)
                $sliced = array_slice($candidates, 0, $limit);
                $sb->method('find')->willReturn(new EntityCollection($sliced, 'Account'));
            }

            return $sb;
        });

        $em = $this->createMock(EntityManager::class);
        $em->method('getDefs')->willReturn($defs);
        $em->method('getRDBRepository')->with('Account')->willReturn($repo);

        $finder = new DuplicateFinder(
            $em,
            $sbf,
            $this->createMock(WhereBuilderFactory::class),
        );
        $finder->setUser($user);
        $finder->setAcl($acl);

        $target = $this->createMock(Entity::class);
        $target->method('getEntityType')->willReturn('Account');
        $target->method('hasId')->willReturn(false);

        $where = WhereClause::fromRaw(['name' => 'Acme']);

        $this->assertTrue(
            $finder->checkByWhere($target, $where),
            'checkByWhere must NOT return false negative when first 5 rows fail tryCheck and 6th row is readable.'
        );

        $found = $finder->findByWhere($target, $where);
        $this->assertNotNull($found, 'findByWhere must find the 6th readable duplicate.');
        $foundIds = [];
        foreach ($found as $row) {
            $foundIds[] = $row->getId();
        }
        $this->assertSame(['acc-06'], $foundIds);
    }

    public function testImportTransformFloatStringSupportsScientificNotationWhileRejectingOverflowAndMalformedInputs(): void
    {
        $import = new Import(
            $this->createMock(AclManager::class),
            $this->createMock(EntityManager::class),
            $this->createMock(Metadata::class),
            $this->createMock(User::class),
            $this->createMock(FileStorageManager::class),
            $this->createMock(ServiceContainer::class),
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

        $method = new ReflectionMethod(Import::class, 'transformFloatString');

        // Valid scientific notation (Excel / Python / R CSV exports) MUST NOT silently drop to NULL!
        $this->assertSame('1e5', $method->invoke($import, '.', '1e5'));
        $this->assertSame('1.5e2', $method->invoke($import, '.', '1.5e2'));
        $this->assertSame('-2.5E-3', $method->invoke($import, '.', '-2.5E-3'));
        $this->assertSame('1.23e+06', $method->invoke($import, '.', '+1.23e+06'));
        $this->assertSame('1.5e2', $method->invoke($import, ',', '1,5e2'));
        $this->assertSame('0.5e2', $method->invoke($import, ',', ',5e2'));

        // Overflow (INF) and malformed exponent / BUG-61 V3 strings MUST still return null!
        $this->assertNull($method->invoke($import, '.', '1e999'), 'Overflowing scientific float (INF) must be rejected.');
        $this->assertNull($method->invoke($import, '.', '-1e400'), 'Negative overflowing float (-INF) must be rejected.');
        $this->assertNull($method->invoke($import, '.', '1e'));
        $this->assertNull($method->invoke($import, '.', '1e+'));
        $this->assertNull($method->invoke($import, '.', '1.2e3.4'));
        $this->assertNull($method->invoke($import, '.', '1e2abc'));
        $this->assertNull($method->invoke($import, ',', '1,234,567'));
        $this->assertNull($method->invoke($import, ',', '12,34abc'));
    }

    public function testRecoveryServiceRequestSelectsDeletedInForUpdateAndGetRequestChecksDisabledBeforeUserStatus(): void
    {
        // Part A: RecoveryService::request() selects Attribute::DELETED in User FOR UPDATE and rejects deleted=true with NotFound.
        $preUser = $this->createMockUser('u-del', User::TYPE_REGULAR, true);
        $lockedDeleted = $this->createMockUser('u-del', User::TYPE_REGULAR, true, deleted: true);

        $userFindSb = $this->createMock(RDBSelectBuilder::class);
        $userFindSb->method('findOne')->willReturn($preUser);

        $capturedCols = null;
        $userLockSb = $this->createMock(RDBSelectBuilder::class);
        $userLockSb->method('where')->willReturnSelf();
        $userLockSb->method('forUpdate')->willReturnSelf();
        $userLockSb->method('findOne')->willReturn($lockedDeleted);

        $userRepo = $this->createMock(RDBRepository::class);
        $userRepo->method('where')->willReturn($userFindSb);
        $userRepo->method('select')->willReturnCallback(function (array $cols) use (&$capturedCols, $userLockSb): RDBSelectBuilder {
            $capturedCols = $cols;

            return $userLockSb;
        });

        $txManager = $this->createMock(TransactionManager::class);
        $txManager->method('run')->willReturnCallback(static fn (Closure $fn): mixed => $fn());

        $em = $this->createMock(CoreEntityManager::class);
        $em->method('getTransactionManager')->willReturn($txManager);
        $em->method('getRDBRepositoryByClass')->willReturnMap([
            [User::class, $userRepo],
        ]);

        $config = $this->createMock(Config::class);
        $config->method('get')->willReturn(false);

        $authMethodProvider = $this->createMock(AuthenticationMethodProvider::class);
        $authMethodProvider->method('get')->willReturn(EspoLogin::NAME);

        $recovery = new RecoveryService(
            $em,
            $config,
            $this->createMock(EmailSender::class),
            $this->createMock(HtmlizerFactory::class),
            $this->createMock(TemplateFileManager::class),
            $this->createMock(Log::class),
            $this->createMock(JobSchedulerFactory::class),
            $this->createMock(ApplicationState::class),
            $authMethodProvider,
            $this->createMock(UrlValidator::class),
            $this->createMock(ApplicationConfig::class),
        );

        $caughtNotFound = false;

        try {
            $recovery->request('del@example.com', 'deluser', null);
        } catch (NotFound) {
            $caughtNotFound = true;
        }

        $this->assertTrue($caughtNotFound, 'Soft-deleted locked user must trigger NotFound.');
        $this->assertSame(
            [Attribute::ID, Attribute::DELETED, User::ATTR_TYPE, User::FIELD_IS_ACTIVE],
            $capturedCols,
            'RecoveryService::request() FOR UPDATE must include Attribute::DELETED in select list.'
        );

        // Part B: When passwordRecoveryDisabled=true, getRequest('r_...') for an inactive user must fail
        // with "Password recovery: Disabled." BEFORE leaking user status!
        $disabledConfig = $this->createMock(Config::class);
        $disabledConfig->method('get')->willReturnCallback(static fn (string $k): mixed => match ($k) {
            'passwordRecoveryDisabled' => true,
            'passwordRecoveryRequestLifetime' => '3 hours',
            default => null,
        });

        $pcr = $this->createMock(PasswordChangeRequest::class);
        $pcr->method('getRequestId')->willReturn('r_disabled123');
        $pcr->method('getUserId')->willReturn('u-inactive');
        $pcr->method('get')->with('createdAt')->willReturn(DateTime::createNow()->toString());

        $pcrSb = $this->createMock(RDBSelectBuilder::class);
        $pcrSb->method('findOne')->willReturn($pcr);
        $pcrRepo = $this->createMock(RDBRepository::class);
        $pcrRepo->method('where')->willReturn($pcrSb);

        $inactiveUser = $this->createMockUser('u-inactive', User::TYPE_REGULAR, false);
        $userRepo2 = $this->createMock(RDBRepository::class);
        $userRepo2->method('getById')->with('u-inactive')->willReturn($inactiveUser);

        $em2 = $this->createMock(CoreEntityManager::class);
        $em2->method('getRDBRepositoryByClass')->willReturnMap([
            [PasswordChangeRequest::class, $pcrRepo],
            [User::class, $userRepo2],
        ]);

        $recovery2 = new RecoveryService(
            $em2,
            $disabledConfig,
            $this->createMock(EmailSender::class),
            $this->createMock(HtmlizerFactory::class),
            $this->createMock(TemplateFileManager::class),
            $this->createMock(Log::class),
            $this->createMock(JobSchedulerFactory::class),
            $this->createMock(ApplicationState::class),
            $authMethodProvider,
            $this->createMock(UrlValidator::class),
            $this->createMock(ApplicationConfig::class),
        );

        $exceptionMsg = null;

        try {
            $recovery2->getRequest('r_disabled123');
        } catch (Forbidden $e) {
            $exceptionMsg = $e->getMessage();
        }

        $this->assertSame(
            'Password recovery: Disabled.',
            $exceptionMsg,
            'Global passwordRecoveryDisabled must short-circuit self-service requests BEFORE checking user active state.'
        );
    }

    private function createMockUser(string $id, string $type, bool $isActive, bool $deleted = false): User&\PHPUnit\Framework\MockObject\MockObject
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn($id);
        $user->method('getType')->willReturn($type);
        $user->method('isActive')->willReturn($isActive);
        $user->method('isRegular')->willReturn($type === User::TYPE_REGULAR);
        $user->method('isAdmin')->willReturn($type === User::TYPE_ADMIN || $type === User::TYPE_SUPER_ADMIN);
        $user->method('isPortal')->willReturn($type === User::TYPE_PORTAL);
        $user->method('isApi')->willReturn($type === User::TYPE_API);
        $user->method('isSystem')->willReturn($type === User::TYPE_SYSTEM);
        $user->method('isSuperAdmin')->willReturn($type === User::TYPE_SUPER_ADMIN);
        $user->method('get')->willReturnCallback(static fn (string $attr): mixed => match ($attr) {
            Attribute::DELETED => $deleted,
            User::ATTR_TYPE => $type,
            User::FIELD_IS_ACTIVE => $isActive,
            default => null,
        });

        return $user;
    }

    private function createPasswordService(
        EntityManager $em,
        User $currentUser,
        Acl $acl,
        ServiceContainer $serviceContainer,
        Sender $sender,
    ): PasswordService {
        $emailSender = $this->createMock(EmailSender::class);
        $emailSender->method('hasSystemSmtp')->willReturn(true);

        $generator = $this->createMock(Generator::class);
        $generator->method('generate')->willReturn('GeneratedPass123!');

        $passwordHash = $this->createMock(PasswordHash::class);
        $passwordHash->method('hash')->willReturn('hashed');

        $authMethodProvider = $this->createMock(AuthenticationMethodProvider::class);
        $authMethodProvider->method('get')->willReturn(EspoLogin::NAME);

        return new PasswordService(
            $currentUser,
            $serviceContainer,
            $emailSender,
            $this->createMock(Config::class),
            $generator,
            $sender,
            $passwordHash,
            $em,
            $this->createMock(RecoveryService::class),
            $this->createMock(FieldValidationManager::class),
            $this->createMock(Checker::class),
            $authMethodProvider,
            $this->createMock(ApplicationState::class),
            $this->createMock(RevokeAuthenticationTokensService::class),
            $acl,
        );
    }
}
