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

use Espo\Classes\DuplicateWhereBuilders\General as GeneralDuplicateWhereBuilder;
use Espo\Classes\DuplicateWhereBuilders\Name as NameDuplicateWhereBuilder;
use Espo\Core\Acl;
use Espo\Core\Acl\AssignmentChecker\AssignmentCheckerManager;
use Espo\Core\Acl\AssignmentChecker\Helper as AssignmentCheckerHelper;
use Espo\Core\Acl\SystemRestriction;
use Espo\Core\Acl\Table;
use Espo\Core\AclManager;
use Espo\Core\Api\Request;
use Espo\Core\Currency\ConfigDataProvider as CurrencyConfig;
use Espo\Core\Duplicate\Finder as DuplicateFinder;
use Espo\Core\Duplicate\WhereBuilderFactory;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Exceptions\NotFound;
use Espo\Core\FieldValidation\FieldValidationManager;
use Espo\Core\FileStorage\Manager as FileStorageManager;
use Espo\Core\InjectableFactory;
use Espo\Core\Job\JobSchedulerFactory;
use Espo\Core\ORM\Entity as CoreEntity;
use Espo\Core\ORM\Type\FieldType;
use Espo\Core\PhoneNumber\Sanitizer as PhoneNumberSanitizer;
use Espo\Core\Record\EntityProvider;
use Espo\Core\Record\ServiceContainer as RecordServiceContainer;
use Espo\Core\Select\SelectBuilder as CoreSelectBuilder;
use Espo\Core\Select\SelectBuilderFactory;
use Espo\Core\Utils\Acl\UserAclManagerProvider;
use Espo\Core\Utils\Config;
use Espo\Core\Utils\Log;
use Espo\Core\Utils\Metadata;
use Espo\Entities\Note;
use Espo\Entities\User;
use Espo\ORM\Defs;
use Espo\ORM\Defs\EntityDefs;
use Espo\ORM\Defs\FieldDefs;
use Espo\ORM\Entity;
use Espo\ORM\EntityCollection;
use Espo\ORM\EntityManager;
use Espo\ORM\Query\Part\Condition as Cond;
use Espo\ORM\Query\SelectBuilder as OrmSelectBuilder;
use Espo\ORM\Repository\RDBRepository;
use Espo\ORM\Repository\RDBSelectBuilder;
use Espo\ORM\Type\AttributeType;
use Espo\Tools\Import\Import;
use Espo\Tools\Notification\AccessChecker as NotificationAccessChecker;
use Espo\Tools\Notification\RecordService as NotificationRecordService;
use Espo\Tools\Stream\Api\DeleteMyReactions;
use Espo\Tools\Stream\Api\PostMyReactions;
use Espo\Tools\Stream\MyReactionsService;
use Espo\Tools\Stream\NoteAccessControl;
use Espo\Tools\User\PreferencesProvider;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

/**
 * Wave #192: Closure of QA [15:22] BUG-61 V3 (Import decimalMark=',' strict float validation),
 * QA BUG-53 (Duplicate\Finder + WhereBuilders + Import per-user ACL), and remaining Core186
 * security items (Post/DeleteMyReactions anti-oracle, Notification\RecordService & AccessChecker
 * custom accessCheckerClassName fail-closed).
 */
class Wave192AuditFixesTest extends TestCase
{
    public function testImportTransformFloatStringRejectsMalformedCommaAndDotFloatsWithoutSilentCorruption(): void
    {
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

        $method = new ReflectionMethod(Import::class, 'transformFloatString');

        // QA BUG-61 V3 malformed decimalMark=',' cases MUST return null (never silently truncate/corrupt!).
        $this->assertNull(
            $method->invoke($import, ',', '1,234,567'),
            'QA BUG-61 V3: Multiple decimal marks "1,234,567" with decimalMark="," must be rejected.'
        );
        $this->assertNull(
            $method->invoke($import, ',', '12,34abc'),
            'QA BUG-61 V3: Trailing non-digits "12,34abc" must be rejected.'
        );
        $this->assertNull(
            $method->invoke($import, ',', '1 234, 56'),
            'QA BUG-61 V3: Space after decimal mark "1 234, 56" must be rejected.'
        );
        $this->assertNull(
            $method->invoke($import, ',', '12,'),
            'Trailing bare decimal mark "12," must be rejected.'
        );
        $this->assertNull(
            $method->invoke($import, '.', '1.234.567'),
            'Multiple decimal marks "1.234.567" with decimalMark="." must be rejected.'
        );
        $this->assertNull(
            $method->invoke($import, ',', '1..234,56'),
            'Consecutive thousand separators "1..234,56" must be rejected.'
        );
        $this->assertNull(
            $method->invoke($import, ',', '1.234 567,89'),
            'Mixed thousand separators "1.234 567,89" must be rejected.'
        );

        // Legitimate formats MUST continue working seamlessly.
        $this->assertSame('1234.56', $method->invoke($import, ',', '1.234,56'));
        $this->assertSame('1234.56', $method->invoke($import, ',', '1 234,56'));
        $this->assertSame('-1234567.89', $method->invoke($import, ',', ' -1.234.567,89 '));
        $this->assertSame('0.5', $method->invoke($import, ',', ',5'));
        $this->assertSame('1234.56', $method->invoke($import, '.', '1,234.56'));
        $this->assertSame('42', $method->invoke($import, ',', '42'));
    }

    public function testDuplicateFinderCheckByWhereAndFindByWhereEnforceUserStrictAccessControl(): void
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('u-low');

        $victim = $this->createMock(Entity::class);
        $victim->method('getId')->willReturn('acc-victim');

        $acl = $this->createMock(Acl::class);
        $acl->method('checkField')->willReturn(true);
        $acl->method('tryCheck')->willReturnCallback(static fn (mixed $subject): bool => $subject !== $victim);

        $target = $this->createMock(Entity::class);
        $target->method('getEntityType')->willReturn('Account');
        $target->method('hasId')->willReturn(false);

        $forUserCalled = 0;
        $strictAclCalled = 0;

        $ormSb = (new OrmSelectBuilder())->from('Account');
        $coreSb = $this->createMock(CoreSelectBuilder::class);
        $coreSb->method('from')->with('Account')->willReturnSelf();
        $coreSb->method('forUser')->with($user)->willReturnCallback(static function () use (&$forUserCalled, $coreSb): CoreSelectBuilder {
            $forUserCalled++;

            return $coreSb;
        });
        $coreSb->method('withStrictAccessControl')->willReturnCallback(static function () use (&$strictAclCalled, $coreSb): CoreSelectBuilder {
            $strictAclCalled++;

            return $coreSb;
        });
        $coreSb->method('buildQueryBuilder')->willReturnCallback(static fn (): OrmSelectBuilder => clone $ormSb);

        $sbf = $this->createMock(SelectBuilderFactory::class);
        $sbf->method('create')->willReturn($coreSb);

        $rdbSb = $this->createMock(RDBSelectBuilder::class);
        $rdbSb->method('where')->willReturnSelf();
        $rdbSb->method('select')->willReturnSelf();
        $rdbSb->method('limit')->willReturnSelf();
        $rdbSb->method('findOne')->willReturn($victim);
        $rdbSb->method('find')->willReturn(new EntityCollection([$victim], 'Account'));

        $repo = $this->createMock(RDBRepository::class);
        $repo->method('where')->willReturn($rdbSb);
        $repo->method('clone')->willReturn($rdbSb);

        $accountDefs = \Espo\ORM\Defs\EntityDefs::fromRaw([
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'name' => ['type' => Entity::VARCHAR],
            ],
            'fields' => [
                'name' => ['type' => 'varchar'],
            ],
            'relations' => [],
        ], 'Account');
        $defs = $this->createMock(\Espo\ORM\Defs::class);
        $defs->method('tryGetEntity')->with('Account')->willReturn($accountDefs);

        $em = $this->createMock(EntityManager::class);
        $em->method('getDefs')->willReturn($defs);
        $em->method('getRDBRepository')->with('Account')->willReturn($repo);

        $finder = new DuplicateFinder($em, $sbf, $this->createMock(WhereBuilderFactory::class));
        if (method_exists($finder, 'setUser')) {
            $finder->setUser($user);
        }
        if (method_exists($finder, 'setAcl')) {
            $finder->setAcl($acl);
        }

        $where = Cond::equal(Cond::column('name'), 'Secret Corp');

        // 1. checkByWhere() MUST apply forUser + withStrictAccessControl + entity tryCheck (must NOT return true for victim!).
        $isDup = $finder->checkByWhere($target, $where);
        $this->assertFalse(
            $isDup,
            'QA BUG-53: Duplicate\\Finder::checkByWhere() must NOT report unreadable victim records as duplicates.'
        );
        $this->assertGreaterThanOrEqual(
            1,
            $strictAclCalled,
            'QA BUG-53: Duplicate\\Finder::checkByWhere() must invoke SelectBuilder::withStrictAccessControl().'
        );
        $this->assertGreaterThanOrEqual(
            1,
            $forUserCalled,
            'QA BUG-53: Duplicate\\Finder::checkByWhere() must bind ->forUser($user).'
        );

        // 2. findByWhere() MUST filter out candidates failing tryCheck and return null when Forbidden on read=no scope (never 500!).
        $this->assertNull(
            $finder->findByWhere($target, $where),
            'QA BUG-53: Duplicate\\Finder::findByWhere() must return null when all candidates fail tryCheck().'
        );

        $forbiddenSb = $this->createMock(CoreSelectBuilder::class);
        $forbiddenSb->method('from')->willReturnSelf();
        $forbiddenSb->method('forUser')->willReturnSelf();
        $forbiddenSb->method('withStrictAccessControl')->willThrowException(new Forbidden('No read access.'));
        $sbfForbidden = $this->createMock(SelectBuilderFactory::class);
        $sbfForbidden->method('create')->willReturn($forbiddenSb);

        $finderForbidden = new DuplicateFinder($em, $sbfForbidden, $this->createMock(WhereBuilderFactory::class));
        if (method_exists($finderForbidden, 'setUser')) {
            $finderForbidden->setUser($user);
        }
        $this->assertFalse($finderForbidden->checkByWhere($target, $where));
        $this->assertNull($finderForbidden->findByWhere($target, $where));
    }

    public function testDuplicateWhereBuildersSkipFieldsWithReadNoFieldAcl(): void
    {
        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')->with(['scopes', 'Contact', 'duplicateCheckFieldList'])->willReturn([
            'name',
            'emailAddress',
            'phoneNumber',
            'sicCode',
        ]);

        $makeFieldDefs = function (string $type): FieldDefs {
            $fd = $this->createMock(FieldDefs::class);
            $fd->method('getType')->willReturn($type);

            return $fd;
        };

        $entityDefs = $this->createMock(EntityDefs::class);
        $entityDefs->method('tryGetField')->willReturnCallback(fn (string $field): ?FieldDefs => match ($field) {
            'name' => $makeFieldDefs(FieldType::PERSON_NAME),
            'emailAddress' => $makeFieldDefs(FieldType::EMAIL),
            'phoneNumber' => $makeFieldDefs(FieldType::PHONE),
            default => null,
        });

        $defs = $this->createMock(Defs::class);
        $defs->method('getEntity')->with('Contact')->willReturn($entityDefs);

        $acl = $this->createMock(Acl::class);
        $acl->method('tryCheck')->with('Contact', Table::ACTION_READ)->willReturn(true);
        // Only sicCode is readable; name (lastName), emailAddress, and phoneNumber are read=no!
        $acl->method('checkField')->willReturnCallback(
            static fn (string $scope, string $field): bool => $field === 'sicCode' || $field === 'firstName'
        );
        $acl->method('getScopeForbiddenFieldList')->with('Contact', Table::ACTION_READ)->willReturn(['emailAddress', 'phoneNumber', 'lastName']);
        $acl->method('getScopeForbiddenAttributeList')->with('Contact', Table::ACTION_READ)->willReturn(['emailAddress', 'phoneNumber', 'lastName']);

        $contact = new CoreEntity('Contact', [
            'attributes' => [
                'firstName' => ['type' => AttributeType::VARCHAR],
                'lastName' => ['type' => AttributeType::VARCHAR],
                'emailAddress' => ['type' => AttributeType::VARCHAR],
                'phoneNumber' => ['type' => AttributeType::VARCHAR],
                'sicCode' => ['type' => AttributeType::VARCHAR],
            ],
        ], $this->createMock(EntityManager::class));
        $contact->set([
            'firstName' => 'Alice',
            'lastName' => 'SecretLast',
            'emailAddress' => 'secret@example.test',
            'phoneNumber' => '+15550001111',
            'sicCode' => 'PUBLIC-SIC',
        ]);

        $general = new GeneralDuplicateWhereBuilder($metadata, $defs, $this->createMock(Config::class));
        if (method_exists($general, 'setAcl')) {
            $general->setAcl($acl);
        }

        $where = $general->build($contact);
        $this->assertNotNull($where);
        $raw = json_encode($where->getRaw());
        $this->assertIsString($raw);
        $this->assertStringNotContainsString(
            'secret@example.test',
            $raw,
            'QA BUG-53: General DuplicateWhereBuilder must NOT build predicates on emailAddress when read=no.'
        );
        $this->assertStringNotContainsString(
            'SecretLast',
            $raw,
            'QA BUG-53: General DuplicateWhereBuilder must NOT build predicates on personName when lastName is read=no.'
        );
        $this->assertStringNotContainsString(
            '+15550001111',
            $raw,
            'QA BUG-53: General DuplicateWhereBuilder must NOT build predicates on phoneNumber when read=no.'
        );
        $this->assertStringContainsString('PUBLIC-SIC', $raw);

        // Name DuplicateWhereBuilder must also return null when Account.name is read=no!
        $nameAcl = $this->createMock(Acl::class);
        $nameAcl->method('tryCheck')->with('Account', Table::ACTION_READ)->willReturn(true);
        $nameAcl->method('checkField')->with('Account', 'name', Table::ACTION_READ)->willReturn(false);
        $nameAcl->method('getScopeForbiddenFieldList')->willReturn(['name']);
        $nameAcl->method('getScopeForbiddenAttributeList')->willReturn(['name']);

        $acc = $this->createMock(Entity::class);
        $acc->method('getEntityType')->willReturn('Account');
        $acc->method('get')->with('name')->willReturn('Secret Account');

        $nameBuilder = new NameDuplicateWhereBuilder();
        if (method_exists($nameBuilder, 'setAcl')) {
            $nameBuilder->setAcl($nameAcl);
        }
        $this->assertNull(
            $nameBuilder->build($acc),
            'QA BUG-53: Name DuplicateWhereBuilder must return null when name field is read=no.'
        );
    }

    public function testImportUsesPerUserBoundDuplicateFinderInsteadOfContainerSystemRecordService(): void
    {
        $importUser = $this->createMock(User::class);
        $importUser->method('getId')->willReturn('u-import');
        $userAcl = $this->createMock(Acl::class);

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('createUserAcl')->with($importUser)->willReturn($userAcl);

        $finderChecked = false;
        $mockFinder = $this->createMock(DuplicateFinder::class);
        $mockFinder->method('check')->willReturnCallback(static function () use (&$finderChecked): bool {
            $finderChecked = true;

            return false;
        });

        $boundUserOk = false;
        $injectableFactory = $this->createMock(InjectableFactory::class);
        $injectableFactory->method('createWithBinding')->willReturnCallback(
            static function (string $className) use ($mockFinder, &$boundUserOk): object {
                if ($className === DuplicateFinder::class) {
                    $boundUserOk = true;

                    return $mockFinder;
                }

                throw new \RuntimeException("Unexpected class: $className");
            }
        );

        $import = new Import(
            $aclManager,
            $this->createMock(EntityManager::class),
            $this->createMock(Metadata::class),
            $importUser,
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
            $injectableFactory,
            $this->createMock(SelectBuilderFactory::class),
        );

        $this->assertTrue(
            method_exists($import, 'checkIsDuplicateForUser'),
            'QA BUG-53: Import must route duplicate checking through a per-user bound DuplicateFinder.'
        );

        $method = new ReflectionMethod(Import::class, 'checkIsDuplicateForUser');
        $entity = $this->createMock(CoreEntity::class);
        $recordService = new class () {};

        $res = $method->invoke($import, $entity, $recordService);
        $this->assertFalse($res);
        $this->assertTrue($boundUserOk);
        $this->assertTrue($finderChecked);
    }

    public function testPostAndDeleteMyReactionsUseUniformForbiddenAntiOracleForNonAdmins(): void
    {
        $acl = $this->createMock(Acl::class);
        $acl->method('checkAdmin')->willReturn(false);
        $acl->method('checkScope')->with(Note::ENTITY_TYPE, Table::ACTION_READ)->willReturn(true);

        $missingProvider = $this->createMock(EntityProvider::class);
        $missingProvider->method('getByClass')->willThrowException(new NotFound('Note not found.'));

        $request = $this->createMock(Request::class);
        $request->method('getRouteParam')->willReturnCallback(static fn (string $k): string => $k === 'id' ? 'missing-note' : 'Like');

        $postAction = new PostMyReactions($missingProvider, $this->createMock(MyReactionsService::class));
        if (method_exists($postAction, 'setAcl')) {
            $postAction->setAcl($acl);
        }

        $postReason = null;
        try {
            $postAction->process($request);
        } catch (Forbidden $e) {
            $postReason = $e->getMessage();
        } catch (NotFound) {
            $postReason = 'NOT_FOUND_ORACLE';
        }
        $this->assertSame(
            'No access to note reactions.',
            $postReason,
            'Core186 H-2: PostMyReactions must return uniform Forbidden for missing notes to non-admins.'
        );

        $deleteAction = new DeleteMyReactions($missingProvider, $this->createMock(MyReactionsService::class));
        if (method_exists($deleteAction, 'setAcl')) {
            $deleteAction->setAcl($acl);
        }

        $deleteReason = null;
        try {
            $deleteAction->process($request);
        } catch (Forbidden $e) {
            $deleteReason = $e->getMessage();
        } catch (NotFound) {
            $deleteReason = 'NOT_FOUND_ORACLE';
        }
        $this->assertSame(
            'No access to note reactions.',
            $deleteReason,
            'Core186 H-2: DeleteMyReactions must return uniform Forbidden for missing notes to non-admins.'
        );
    }

    public function testNotificationRecordServiceAndAccessCheckerFailClosedOnCustomAccessCheckerForMissingRecords(): void
    {
        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')->willReturnCallback(static fn (mixed $path): mixed => match ($path) {
            ['aclDefs', 'CustomGuarded', 'accessCheckerClassName'] => 'App\\CustomChecker',
            default => null,
        });

        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('u-reg');
        $user->method('isPortal')->willReturn(false);
        $user->method('isSuperAdmin')->willReturn(false);
        $user->method('isEffectiveAdmin')->willReturn(false);

        $acl = $this->createMock(Acl::class);
        $acl->method('checkAdmin')->willReturn(false);
        $acl->method('checkScope')->willReturn(true);
        $acl->method('getLevel')->willReturn(Table::LEVEL_ALL);

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('checkReadAll')->with($user, 'CustomGuarded')->willReturn(true);
        $aclManager->method('checkScope')->with($user, 'CustomGuarded', Table::ACTION_READ)->willReturn(true);
        $aclManager->method('getLevel')->with($user, 'CustomGuarded', Table::ACTION_READ)->willReturn(Table::LEVEL_ALL);
        $aclManager->method('createUserAcl')->with($user)->willReturn($acl);

        $provider = $this->createMock(UserAclManagerProvider::class);
        $provider->method('get')->with($user)->willReturn($aclManager);

        $em = $this->createMock(EntityManager::class);

        // 1. Notification\RecordService::canReadMissingRecord() must return false for CustomGuarded & User.
        $recSvc = new NotificationRecordService(
            $em,
            $acl,
            $metadata,
            $this->createMock(NoteAccessControl::class),
            $this->createMock(SelectBuilderFactory::class),
            $this->createMock(Config::class),
            $this->createMock(PreferencesProvider::class),
        );
        $recSvc->setUser($user);
        $recSvc->setAclManager($aclManager);
        $this->assertFalse(
            $recSvc->canReadMissingRecord('CustomGuarded'),
            'Core186 H-3: Notification\\RecordService::canReadMissingRecord() must fail closed when custom accessCheckerClassName is configured.'
        );
        $this->assertFalse(
            $recSvc->canReadMissingRecord(User::ENTITY_TYPE),
            'Core186 H-3: Notification\\RecordService::canReadMissingRecord() must fail closed for User scope for non-admins.'
        );

        // 2. Notification\AccessChecker::canReadMissingRemovedTargetInternal() must fail closed for CustomGuarded.
        $ac = new NotificationAccessChecker($em, $metadata, $provider);
        $method = new ReflectionMethod(NotificationAccessChecker::class, 'canReadMissingRemovedTargetInternal');
        $this->assertFalse(
            $method->invoke($ac, $user, 'CustomGuarded', $aclManager),
            'Core186 M-1: Notification\\AccessChecker::canReadMissingRemovedTargetInternal() must fail closed when custom accessCheckerClassName is configured.'
        );
    }
}
