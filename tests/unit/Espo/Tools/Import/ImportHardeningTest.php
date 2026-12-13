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

namespace tests\unit\Espo\Tools\Import;

use Espo\Classes\Acl\Import\AccessChecker as ImportAccessChecker;
use Espo\Core\Acl;
use Espo\Core\Acl\AssignmentChecker\AssignmentCheckerManager;
use Espo\Core\Acl\AssignmentChecker\Helper as AssignmentCheckerHelper;
use Espo\Core\Acl\Exceptions\NotImplemented;
use Espo\Core\Acl\ScopeData;
use Espo\Core\Acl\SystemRestriction;
use Espo\Core\Acl\Table;
use Espo\Core\AclManager;
use Espo\Core\Api\Request;
use Espo\Core\Currency\ConfigDataProvider as CurrencyConfig;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Exceptions\NotFound;
use Espo\Core\FieldValidation\FieldValidationManager;
use Espo\Core\FileStorage\Manager as FileStorageManager;
use Espo\Core\InjectableFactory;
use Espo\Core\Job\JobSchedulerFactory;
use Espo\Core\ORM\Entity as CoreEntity;
use Espo\Core\ORM\EntityManager;
use Espo\Core\PhoneNumber\Sanitizer as PhoneNumberSanitizer;
use Espo\Core\Record\Service as RecordService;
use Espo\Core\Record\ServiceContainer as RecordServiceContainer;
use Espo\Core\Select\SelectBuilder;
use Espo\Core\Select\SelectBuilderFactory;
use Espo\Core\Utils\Log;
use Espo\Core\Utils\Metadata;
use Espo\Entities\Import as ImportEntity;
use Espo\Entities\ImportEntity as ImportEntityRecord;
use Espo\Entities\ImportError;
use Espo\Entities\User;
use Espo\ORM\Defs;
use Espo\ORM\Defs\EntityDefs;
use Espo\ORM\Entity;
use Espo\ORM\EntityCollection;
use Espo\ORM\EntityFactory;
use Espo\ORM\Executor\QueryExecutor;
use Espo\ORM\Name\Attribute;
use Espo\ORM\Query\Part\Order;
use Espo\ORM\Query\Select;
use Espo\ORM\Query\SelectBuilder as OrmSelectBuilder;
use Espo\ORM\QueryBuilder;
use Espo\ORM\QueryComposer\MysqlQueryComposer;
use Espo\ORM\Repository\RDBRepository;
use Espo\ORM\Repository\RDBSelectBuilder;
use Espo\Tools\Import\Api\Post as PostImportAction;
use Espo\Tools\Import\Api\PostUnmarkDuplicates;
use Espo\Tools\Import\Import;
use Espo\Tools\Import\ImportFactory;
use Espo\Tools\Import\Params;
use Espo\Tools\Import\Service as ImportService;
use PDO;
use PDOStatement;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use TypeError;

class ImportHardeningTest extends TestCase
{
    public function testImportUpdateByBlocksOrmOperatorsComplexExpressionsNumericKeysAndReadForbiddenAttributes(): void
    {
        $rawDefs = [
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'name' => ['type' => Entity::VARCHAR],
                'secretReadOnly' => ['type' => Entity::VARCHAR],
                'nonStorableCalc' => ['type' => Entity::VARCHAR, 'notStorable' => true],
            ],
            'relations' => [],
        ];
        $entityDefs = EntityDefs::fromRaw($rawDefs, 'Account');

        $defs = $this->createMock(Defs::class);
        $defs->method('getEntity')->with('Account')->willReturn($entityDefs);

        $repo = $this->createMock(RDBRepository::class);
        $repo->expects($this->never())->method('where');
        $repo->expects($this->never())->method('clone');

        $em = $this->createMock(EntityManager::class);
        $em->method('getDefs')->willReturn($defs);
        $em->method('getRDBRepository')->with('Account')->willReturn($repo);

        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('u-1');

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('getScopeForbiddenAttributeList')->willReturnCallback(
            static fn (User $u, string $scope, string $action = Table::ACTION_READ): array =>
                $action === Table::ACTION_READ ? ['secretReadOnly'] : []
        );

        $selectBuilderFactory = $this->createMock(SelectBuilderFactory::class);
        $selectBuilderFactory->expects($this->never())->method('create');

        $recordServiceContainer = $this->createMock(RecordServiceContainer::class);
        $recordServiceContainer->method('get')->with('Account')->willReturn($this->createMock(RecordService::class));

        $import = $this->createImport($aclManager, $em, $user, $recordServiceContainer, $selectBuilderFactory);
        $import->setEntityType('Account');

        $importEntity = $this->createMock(ImportEntity::class);
        $importRow = new ReflectionMethod(Import::class, 'importRow');

        $attackCases = [
            'wildcard operator' => [['secretReadOnly*'], [0], ['A%']],
            'not-equal operator' => [['id!='], [0], ['acc-0']],
            'complex expression' => [['LOWER:(name)*'], [0], ['a%']],
            'numeric key injection' => [['0'], [0], ['1=1']],
            'SQL logical operator' => [['AND'], [0], ['1']],
            'value-as-column colon' => [['name:'], [0], ['secretReadOnly']],
            'read-forbidden attribute' => [['secretReadOnly'], [0], ['top-secret']],
            'non-storable without where' => [['nonStorableCalc'], [0], ['x']],
            'composite with invalid second key (no partial broadening)' => [['name', 'secretReadOnly*'], [0, 1], ['Acme', 'A%']],
        ];

        foreach ($attackCases as $label => [$attrList, $updateBy, $row]) {
            $import->setParams(
                Params::create()
                    ->withAction(Params::ACTION_UPDATE)
                    ->withUpdateBy($updateBy)
            );

            $errorIndex = 0;
            $result = $importRow->invokeArgs($import, [$attrList, $row, 0, $importEntity, &$errorIndex]);

            $this->assertNull($result, "Attack case '$label' must be skipped without executing any lookup query.");
        }
    }

    public function testImportUpdateByScopesLookupByUserAccessControlWithoutExistenceOracle(): void
    {
        $rawDefs = [
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'name' => ['type' => Entity::VARCHAR],
            ],
            'relations' => [],
        ];
        $entityDefs = EntityDefs::fromRaw($rawDefs, 'Account');

        $defs = $this->createMock(Defs::class);
        $defs->method('getEntity')->with('Account')->willReturn($entityDefs);

        $baseQuery = Select::fromRaw(['from' => 'Account']);

        $selectBuilder = $this->createMock(SelectBuilder::class);
        $selectBuilder->expects($this->once())->method('forUser')->willReturnSelf();
        $selectBuilder->expects($this->once())->method('from')->with('Account')->willReturnSelf();
        $selectBuilder->expects($this->once())->method('withAccessControlFilter')->willReturnSelf();
        $selectBuilder->expects($this->once())->method('build')->willReturn($baseQuery);

        $selectBuilderFactory = $this->createMock(SelectBuilderFactory::class);
        $selectBuilderFactory->expects($this->once())->method('create')->willReturn($selectBuilder);

        $rdbSelect = $this->createMock(RDBSelectBuilder::class);
        $rdbSelect->expects($this->never())->method('select');
        $rdbSelect->expects($this->once())->method('where')->with(['name' => 'AdminSecretCorp'])->willReturnSelf();
        $rdbSelect->expects($this->once())->method('findOne')->willReturn(null);

        $accountRepo = $this->createMock(RDBRepository::class);
        $accountRepo->expects($this->never())->method('where');
        $accountRepo->expects($this->once())->method('clone')->willReturn($rdbSelect);

        $createdErrorTypes = [];

        $em = $this->createMock(EntityManager::class);
        $em->method('getDefs')->willReturn($defs);
        $em->method('getRDBRepository')->with('Account')->willReturn($accountRepo);
        $em->method('createEntity')->willReturnCallback(
            function (string $entityType, array $data) use (&$createdErrorTypes): Entity {
                if ($entityType === ImportError::ENTITY_TYPE) {
                    $createdErrorTypes[] = $data['type'] ?? null;
                }

                return $this->createMock(Entity::class);
            }
        );

        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('u-low');

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('getScopeForbiddenAttributeList')->willReturn([]);

        $recordServiceContainer = $this->createMock(RecordServiceContainer::class);
        $recordServiceContainer->method('get')->with('Account')->willReturn($this->createMock(RecordService::class));

        $import = $this->createImport($aclManager, $em, $user, $recordServiceContainer, $selectBuilderFactory);
        $import->setEntityType('Account');
        $import->setParams(
            Params::create()
                ->withAction(Params::ACTION_UPDATE)
                ->withUpdateBy([0])
        );

        $importEntity = $this->createMock(ImportEntity::class);
        $importEntity->method('getId')->willReturn('imp-1');

        $importRow = new ReflectionMethod(Import::class, 'importRow');
        $errorIndex = 0;
        $res = $importRow->invokeArgs($import, [['name'], ['AdminSecretCorp'], 0, $importEntity, &$errorIndex]);

        $this->assertSame(['isError' => true], $res);
        $this->assertSame([ImportError::TYPE_NOT_FOUND], $createdErrorTypes);

        // Case B: User with read=no on scope -> SelectBuilder::build() throws Forbidden -> TYPE_NO_ACCESS without DB query.
        $forbiddenBuilder = $this->createMock(SelectBuilder::class);
        $forbiddenBuilder->method('forUser')->willReturnSelf();
        $forbiddenBuilder->method('from')->willReturnSelf();
        $forbiddenBuilder->method('withAccessControlFilter')->willReturnSelf();
        $forbiddenBuilder->method('build')->willThrowException(new Forbidden());

        $forbiddenFactory = $this->createMock(SelectBuilderFactory::class);
        $forbiddenFactory->expects($this->once())->method('create')->willReturn($forbiddenBuilder);

        $noQueryRepo = $this->createMock(RDBRepository::class);
        $noQueryRepo->expects($this->never())->method('clone');

        $forbiddenErrorTypes = [];
        $emForbidden = $this->createMock(EntityManager::class);
        $emForbidden->method('getDefs')->willReturn($defs);
        $emForbidden->method('getRDBRepository')->with('Account')->willReturn($noQueryRepo);
        $emForbidden->method('createEntity')->willReturnCallback(
            function (string $entityType, array $data) use (&$forbiddenErrorTypes): Entity {
                if ($entityType === ImportError::ENTITY_TYPE) {
                    $forbiddenErrorTypes[] = $data['type'] ?? null;
                }

                return $this->createMock(Entity::class);
            }
        );

        $importForbidden = $this->createImport($aclManager, $emForbidden, $user, $recordServiceContainer, $forbiddenFactory);
        $importForbidden->setEntityType('Account');
        $importForbidden->setParams(Params::create()->withAction(Params::ACTION_UPDATE)->withUpdateBy([0]));

        $errorIndex2 = 0;
        $resForbidden = $importRow->invokeArgs($importForbidden, [['name'], ['Any'], 0, $importEntity, &$errorIndex2]);
        $this->assertSame(['isError' => true], $resForbidden);
        $this->assertSame([ImportError::TYPE_NO_ACCESS], $forbiddenErrorTypes);
    }

    public function testImportUpdateByAllowsValidWhereBackedEmailAddressAndChecksForeignAttributeReadAcl(): void
    {
        $contactDefs = EntityDefs::fromRaw([
            'fields' => [
                'name' => ['type' => 'personName'],
            ],
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'name' => ['type' => Entity::VARCHAR, 'notStorable' => true, 'where' => ['=' => 'custom']],
                'firstName' => ['type' => Entity::VARCHAR],
                'lastName' => ['type' => Entity::VARCHAR],
                'emailAddress' => ['type' => Entity::VARCHAR, 'notStorable' => true, 'where' => ['=' => 'custom']],
                'hasPortalUser' => ['type' => Entity::BOOL, 'notStorable' => true, 'where' => ['= TRUE' => 'x', '= FALSE' => 'y']],
                'accountName' => ['type' => Entity::FOREIGN, 'relation' => 'account', 'foreign' => 'name'],
                'accountSecret' => ['type' => Entity::FOREIGN, 'relation' => 'account', 'foreign' => 'secretCode'],
                'assignedUserName' => ['type' => Entity::FOREIGN, 'relation' => 'assignedUser', 'foreign' => ['firstName', ' ', 'lastName']],
                'brokenForeign' => ['type' => Entity::FOREIGN, 'relation' => 'account'],
            ],
            'relations' => [
                'account' => ['type' => Entity::BELONGS_TO, 'entity' => 'Account'],
                'assignedUser' => ['type' => Entity::BELONGS_TO, 'entity' => 'User'],
            ],
        ], 'Contact');

        $defs = $this->createMock(Defs::class);
        $defs->method('getEntity')->with('Contact')->willReturn($contactDefs);

        $em = $this->createMock(EntityManager::class);
        $em->method('getDefs')->willReturn($defs);

        $user = $this->createMock(User::class);
        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('tryCheck')->willReturnCallback(
            static fn (User $u, string|Entity $subject, ?string $action = null): bool =>
                in_array($subject, ['Account', 'User'], true)
        );
        $aclManager->method('checkLink')->willReturn(true);
        $aclManager->method('checkField')->willReturn(true);
        $aclManager->method('getScopeForbiddenAttributeList')->willReturnCallback(
            static fn (User $u, string $scope, string $action = Table::ACTION_READ): array => match ($scope) {
                'Account' => ['secretCode'],
                'User' => ['lastName'],
                default => [],
            }
        );

        $import = $this->createImport(
            $aclManager,
            $em,
            $user,
            $this->createMock(RecordServiceContainer::class),
            $this->createMock(SelectBuilderFactory::class),
        );
        $import->setEntityType('Contact');

        $validator = new ReflectionMethod(Import::class, 'isValidUpdateByAttribute');

        $this->assertTrue($validator->invoke($import, 'emailAddress', $contactDefs, []));
        $this->assertTrue($validator->invoke($import, 'accountName', $contactDefs, []));
        $this->assertFalse($validator->invoke($import, 'accountSecret', $contactDefs, []));
        // Finding #5.1: notStorable without '=' handler (only '= TRUE'/'= FALSE') must be rejected.
        $this->assertFalse($validator->invoke($import, 'hasPortalUser', $contactDefs, []));
        // Finding #5.2: array foreign param ['firstName', ' ', 'lastName'] must check all components (lastName forbidden).
        $this->assertFalse($validator->invoke($import, 'assignedUserName', $contactDefs, []));
        // Finding #5.2: FOREIGN without foreign param must be rejected.
        $this->assertFalse($validator->invoke($import, 'brokenForeign', $contactDefs, []));
        // Finding #5.3: personName field ('name') must check component read ACL (firstName/lastName).
        $this->assertFalse($validator->invoke($import, 'name', $contactDefs, ['lastName']));
        $this->assertTrue($validator->invoke($import, 'name', $contactDefs, []));

        // Finding #5.3: checkLink / checkField on relation must be enforced.
        $aclDeniedLink = $this->createMock(AclManager::class);
        $aclDeniedLink->method('tryCheck')->willReturn(true);
        $aclDeniedLink->method('checkLink')->willReturn(false);
        $aclDeniedLink->method('checkField')->willReturn(true);
        $aclDeniedLink->method('getScopeForbiddenAttributeList')->willReturn([]);

        $importDeniedLink = $this->createImport(
            $aclDeniedLink,
            $em,
            $user,
            $this->createMock(RecordServiceContainer::class),
            $this->createMock(SelectBuilderFactory::class),
        );
        $importDeniedLink->setEntityType('Contact');
        $this->assertFalse($validator->invoke($importDeniedLink, 'accountName', $contactDefs, []));
    }

    public function testImportUpdateByForeignAttributeAddsLeftJoinAndRowLevelForeignAclSubqueryAndComposesValidSql(): void
    {
        $contactRaw = [
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'deleted' => ['type' => Entity::BOOL],
                'accountId' => ['type' => Entity::FOREIGN_ID],
                'accountName' => ['type' => Entity::FOREIGN, 'relation' => 'account', 'foreign' => 'name'],
            ],
            'relations' => [
                'account' => ['type' => Entity::BELONGS_TO, 'entity' => 'Account', 'key' => 'accountId', 'foreignKey' => 'id'],
            ],
        ];
        $accountRaw = [
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'deleted' => ['type' => Entity::BOOL],
                'name' => ['type' => Entity::VARCHAR],
                'assignedUserId' => ['type' => Entity::FOREIGN_ID],
            ],
            'relations' => [],
        ];

        $contactDefs = EntityDefs::fromRaw($contactRaw, 'Contact');
        $accountDefs = EntityDefs::fromRaw($accountRaw, 'Account');
        $defs = $this->createMock(Defs::class);
        $defs->method('hasEntity')->willReturnCallback(
            static fn (string $type): bool => in_array($type, ['Contact', 'Account'], true)
        );
        $defs->method('getEntity')->willReturnMap([
            ['Contact', $contactDefs],
            ['Account', $accountDefs],
        ]);

        $baseContactQuery = Select::fromRaw(['from' => 'Contact']);
        $foreignAccountQuery = OrmSelectBuilder::create()
            ->from('Account')
            ->where(['assignedUserId' => 'u-low'])
            ->build();

        $selectBuilderContact = $this->createMock(SelectBuilder::class);
        $selectBuilderContact->method('forUser')->willReturnSelf();
        $selectBuilderContact->method('from')->with('Contact')->willReturnSelf();
        $selectBuilderContact->method('withAccessControlFilter')->willReturnSelf();
        $selectBuilderContact->method('build')->willReturn($baseContactQuery);

        $selectBuilderAccount = $this->createMock(SelectBuilder::class);
        $selectBuilderAccount->method('forUser')->willReturnSelf();
        $selectBuilderAccount->method('from')->with('Account')->willReturnSelf();
        $selectBuilderAccount->method('withAccessControlFilter')->willReturnSelf();
        $selectBuilderAccount->method('build')->willReturn($foreignAccountQuery);

        $createCalls = 0;
        $selectBuilderFactory = $this->createMock(SelectBuilderFactory::class);
        $selectBuilderFactory->method('create')->willReturnCallback(
            function () use (&$createCalls, $selectBuilderContact, $selectBuilderAccount): SelectBuilder {
                $createCalls++;

                return $createCalls === 1 ? $selectBuilderContact : $selectBuilderAccount;
            }
        );

        // Capture the compiled Select cloned into RDBRepository and compose with real MysqlQueryComposer!
        $ormBuilder = null;
        $capturedSelect = null;

        $rdbSelect = $this->createMock(RDBSelectBuilder::class);
        $rdbSelect->expects($this->never())->method('select');
        $rdbSelect->method('where')->willReturnCallback(function (mixed $w) use (&$ormBuilder, $rdbSelect): RDBSelectBuilder {
            assert($ormBuilder instanceof OrmSelectBuilder);
            $ormBuilder->where($w);

            return $rdbSelect;
        });
        $rdbSelect->method('findOne')->willReturnCallback(function () use (&$ormBuilder, &$capturedSelect): ?Entity {
            assert($ormBuilder instanceof OrmSelectBuilder);
            $capturedSelect = $ormBuilder->build();

            return null;
        });

        $contactRepo = $this->createMock(RDBRepository::class);
        $contactRepo->expects($this->once())->method('clone')->willReturnCallback(
            function (Select $query) use (&$ormBuilder, $rdbSelect): RDBSelectBuilder {
                $ormBuilder = OrmSelectBuilder::create()->clone($query);

                return $rdbSelect;
            }
        );

        $em = $this->createMock(EntityManager::class);
        $em->method('getDefs')->willReturn($defs);
        $em->method('getRDBRepository')->with('Contact')->willReturn($contactRepo);
        $em->method('createEntity')->willReturn($this->createMock(Entity::class));

        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('u-low');

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('getScopeForbiddenAttributeList')->willReturn([]);
        $aclManager->method('tryCheck')->willReturn(true);
        $aclManager->method('checkLink')->willReturn(true);
        $aclManager->method('checkField')->willReturn(true);
        // Account has row-level OWN read ACL, NOT LEVEL_ALL!
        $aclManager->method('getLevel')->with($user, 'Account', Table::ACTION_READ)->willReturn(Table::LEVEL_OWN);

        $recordServiceContainer = $this->createMock(RecordServiceContainer::class);
        $recordServiceContainer->method('get')->with('Contact')->willReturn($this->createMock(RecordService::class));

        $import = $this->createImport($aclManager, $em, $user, $recordServiceContainer, $selectBuilderFactory);
        $import->setEntityType('Contact');
        $import->setParams(Params::create()->withAction(Params::ACTION_UPDATE)->withUpdateBy([0]));

        $importEntity = $this->createMock(ImportEntity::class);
        $importEntity->method('getId')->willReturn('imp-foreign');

        $importRow = new ReflectionMethod(Import::class, 'importRow');
        $errorIndex = 0;
        $importRow->invokeArgs($import, [['accountName'], ['Acme'], 0, $importEntity, &$errorIndex]);

        $this->assertInstanceOf(Select::class, $capturedSelect);

        // Compose with real MysqlQueryComposer to verify LEFT JOIN `account` AND foreign ACL subquery!
        $pdo = $this->createMock(PDO::class);
        $pdo->method('quote')->willReturnCallback(static fn (string $v): string => "'" . addslashes($v) . "'");

        $entityFactory = $this->createMock(EntityFactory::class);
        $entityFactory->method('create')->willReturnCallback(
            fn (string $type): Entity => new CoreEntity($type, $type === 'Contact' ? $contactRaw : $accountRaw, $em)
        );

        $ormMeta = $this->getMockBuilder(\Espo\ORM\Metadata::class)->disableOriginalConstructor()->getMock();
        $ormMeta->method('getDefs')->willReturn($defs);
        $ormMeta->method('get')->willReturnCallback(
            static function (string|array $key1, mixed $key2 = null, mixed $default = null) use ($contactRaw, $accountRaw): mixed {
                $map = [
                    'Contact' => $contactRaw,
                    'Account' => $accountRaw,
                ];

                if (is_string($key1) && is_string($key2)) {
                    return $map[$key1][$key2] ?? $default;
                }

                if (is_array($key1)) {
                    $cur = $map;

                    foreach ($key1 as $k) {
                        if (!is_array($cur) || !array_key_exists($k, $cur)) {
                            return $default;
                        }

                        $cur = $cur[$k];
                    }

                    return $cur;
                }

                return $default;
            }
        );
        $composer = new MysqlQueryComposer($pdo, $entityFactory, $ormMeta);
        $sql = $composer->composeSelect($capturedSelect);

        $this->assertStringContainsString('LEFT JOIN `account` AS `account`', $sql, 'FOREIGN updateBy must LEFT JOIN relation so SQL 1054 never occurs.');
        $this->assertSame(1, substr_count($sql, 'LEFT JOIN `account` AS `account`'), 'Full-entity query must not emit duplicate LEFT JOIN alias.');
        $this->assertStringContainsString("account.name = 'Acme'", $sql);
        $this->assertStringContainsString('account.id IN (SELECT account.id', $sql, 'Row-level foreign ACL must constrain joined foreign record.');
    }

    public function testImportServiceUnmarkAsDuplicateUsesCheckEntityDeleteCompatibleWithRealImportAccessChecker(): void
    {
        $realChecker = new ImportAccessChecker();
        $owner = $this->createMock(User::class);
        $owner->method('getId')->willReturn('u-owner');
        $owner->method('isEffectiveAdmin')->willReturn(false);

        $other = $this->createMock(User::class);
        $other->method('getId')->willReturn('u-other');
        $other->method('isEffectiveAdmin')->willReturn(false);

        $importRecord = $this->createMock(ImportEntity::class);
        $importRecord->method('getId')->willReturn('imp-1');
        $importRecord->method('getTargetEntityType')->willReturn('Account');
        $importRecord->method('get')->with('createdById')->willReturn('u-owner');

        $importRepo = $this->createMock(RDBRepository::class);
        $importRepo->method('getById')->with('imp-1')->willReturn($importRecord);

        // Verify Acl::checkEntityEdit is NEVER called (Import\AccessChecker does NOT implement edit -> throws NotImplemented!).
        $acl = $this->createMock(Acl::class);
        $acl->expects($this->never())->method('checkEntityEdit');
        $acl->method('checkScope')->with(ImportEntity::ENTITY_TYPE)->willReturn(true);
        $acl->method('checkEntityRead')->with($importRecord)->willReturn(true);
        $acl->method('checkEntityDelete')->with($importRecord)->willReturnCallback(
            static fn (Entity $e): bool => $realChecker->checkEntityDelete($other, $e, ScopeData::fromRaw(true))
        );

        $em = $this->createMock(EntityManager::class);
        $em->method('getRepositoryByClass')->with(ImportEntity::class)->willReturn($importRepo);
        $em->expects($this->never())->method('getRDBRepository');

        $serviceOther = $this->createImportService($em, $acl);

        try {
            $serviceOther->unmarkAsDuplicate('imp-1', 'Account', 'acc-1');
            $this->fail('Expected Forbidden for non-owner.');
        } catch (Forbidden) {
            $this->addToAssertionCount(1);
        }

        // Case 2: Owner passes checkEntityDelete via real ImportAccessChecker, and target scope read uses tryCheck (fail-closed on NotImplemented).
        $importEntityRow = new CoreEntity(ImportEntityRecord::ENTITY_TYPE, [
            'attributes' => ['id' => ['type' => Entity::ID], 'isDuplicate' => ['type' => Entity::BOOL]],
        ], $this->createMock(EntityManager::class));
        $importEntityRow->setMultiple(['id' => 'ie-1', 'isDuplicate' => true]);

        $ieSelect = $this->createMock(RDBSelectBuilder::class);
        $ieSelect->method('where')->willReturnSelf();
        $ieSelect->method('findOne')->willReturn($importEntityRow);

        $ieRepo = $this->createMock(RDBRepository::class);
        $ieRepo->method('where')->willReturn($ieSelect);

        $targetEntity = $this->createMock(Entity::class);

        $em2 = $this->createMock(EntityManager::class);
        $em2->method('getRepositoryByClass')->with(ImportEntity::class)->willReturn($importRepo);
        $em2->method('getRDBRepository')->with(ImportEntityRecord::ENTITY_TYPE)->willReturn($ieRepo);
        $em2->method('hasRepository')->with('Account')->willReturn(true);
        $em2->method('getEntityById')->with('Account', 'acc-1')->willReturn($targetEntity);
        $em2->expects($this->once())->method('saveEntity')->with($importEntityRow);

        $aclOwner = $this->createMock(Acl::class);
        $aclOwner->expects($this->never())->method('checkEntityEdit');
        $aclOwner->method('checkScope')->with(ImportEntity::ENTITY_TYPE)->willReturn(true);
        $aclOwner->method('checkEntityRead')->willReturnCallback(
            function (Entity $e) use ($importRecord): bool {
                $this->assertSame($importRecord, $e, 'checkEntityRead must only be called on Import, not targetEntity (use tryCheck).');

                return true;
            }
        );
        $aclOwner->method('checkEntityDelete')->with($importRecord)->willReturn(
            $realChecker->checkEntityDelete($owner, $importRecord, ScopeData::fromRaw(true))
        );
        $aclOwner->expects($this->once())->method('tryCheck')->with($targetEntity, Table::ACTION_READ)->willReturn(true);

        $serviceOwner = $this->createImportService($em2, $aclOwner);
        $serviceOwner->unmarkAsDuplicate('imp-1', 'Account', 'acc-1');
        $this->assertFalse($importEntityRow->get('isDuplicate'));
    }

    public function testImportServiceUnmarkAsDuplicateAuthorizesImportEditBeforeLookupAndChecksTargetRead(): void
    {
        $importRecord = $this->createMock(ImportEntity::class);
        $importRecord->method('getId')->willReturn('imp-1');
        $importRecord->method('getTargetEntityType')->willReturn('Account');

        $importRepo = $this->createMock(RDBRepository::class);
        $importRepo->method('getById')->with('imp-1')->willReturn($importRecord);

        // Case 1: Read-only user on Import MUST get Forbidden BEFORE ImportEntity lookup (no 404 oracle / IDOR).
        $em1 = $this->createMock(EntityManager::class);
        $em1->method('getRepositoryByClass')->with(ImportEntity::class)->willReturn($importRepo);
        $em1->expects($this->never())->method('getRDBRepository');
        $em1->expects($this->never())->method('saveEntity');

        $aclReadOnly = $this->createMock(Acl::class);
        $aclReadOnly->expects($this->never())->method('checkEntityEdit');
        $aclReadOnly->method('checkScope')->with(ImportEntity::ENTITY_TYPE)->willReturn(true);
        $aclReadOnly->method('checkEntityRead')->with($importRecord)->willReturn(true);
        $aclReadOnly->method('checkEntityDelete')->with($importRecord)->willReturn(false);

        $service1 = $this->createImportService($em1, $aclReadOnly);

        try {
            $service1->unmarkAsDuplicate('imp-1', 'Account', 'acc-1');
            $this->fail('Expected Forbidden for read-only user on Import.');
        } catch (Forbidden) {
            $this->addToAssertionCount(1);
        }

        // Case 2: User has delete on Import, ImportEntity exists, but cannot read target Account -> Forbidden.
        $importEntityRow = new CoreEntity(ImportEntityRecord::ENTITY_TYPE, [
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'isDuplicate' => ['type' => Entity::BOOL],
            ],
        ], $this->createMock(EntityManager::class));
        $importEntityRow->setMultiple(['id' => 'ie-1', 'isDuplicate' => true]);

        $ieSelect = $this->createMock(RDBSelectBuilder::class);
        $ieSelect->method('where')->willReturnSelf();
        $ieSelect->method('findOne')->willReturn($importEntityRow);

        $ieRepo = $this->createMock(RDBRepository::class);
        $ieRepo->method('where')->willReturn($ieSelect);

        $targetAccount = $this->createMock(Entity::class);

        $em2 = $this->createMock(EntityManager::class);
        $em2->method('getRepositoryByClass')->with(ImportEntity::class)->willReturn($importRepo);
        $em2->method('getRDBRepository')->with(ImportEntityRecord::ENTITY_TYPE)->willReturn($ieRepo);
        $em2->method('hasRepository')->with('Account')->willReturn(true);
        $em2->method('getEntityById')->with('Account', 'acc-secret')->willReturn($targetAccount);
        $em2->expects($this->never())->method('saveEntity');

        $aclNoTargetRead = $this->createMock(Acl::class);
        $aclNoTargetRead->expects($this->never())->method('checkEntityEdit');
        $aclNoTargetRead->method('checkScope')->with(ImportEntity::ENTITY_TYPE)->willReturn(true);
        $aclNoTargetRead->method('checkEntityRead')->with($importRecord)->willReturn(true);
        $aclNoTargetRead->method('checkEntityDelete')->with($importRecord)->willReturn(true);
        $aclNoTargetRead->method('tryCheck')->with($targetAccount, Table::ACTION_READ)->willReturn(false);

        $service2 = $this->createImportService($em2, $aclNoTargetRead);

        try {
            $service2->unmarkAsDuplicate('imp-1', 'Account', 'acc-secret');
            $this->fail('Expected Forbidden when target record is not readable.');
        } catch (Forbidden) {
            $this->addToAssertionCount(1);
        }

        // Case 3: Authorized user (delete on Import + read on target) succeeds and sets isDuplicate = false.
        $importEntityRowOk = clone $importEntityRow;
        $importEntityRowOk->set('isDuplicate', true);

        $ieSelectOk = $this->createMock(RDBSelectBuilder::class);
        $ieSelectOk->method('where')->willReturnSelf();
        $ieSelectOk->method('findOne')->willReturn($importEntityRowOk);

        $ieRepoOk = $this->createMock(RDBRepository::class);
        $ieRepoOk->method('where')->willReturn($ieSelectOk);

        $emOk = $this->createMock(EntityManager::class);
        $emOk->method('getRepositoryByClass')->with(ImportEntity::class)->willReturn($importRepo);
        $emOk->method('getRDBRepository')->with(ImportEntityRecord::ENTITY_TYPE)->willReturn($ieRepoOk);
        $emOk->method('hasRepository')->with('Account')->willReturn(true);
        $emOk->method('getEntityById')->with('Account', 'acc-ok')->willReturn($targetAccount);
        $emOk->expects($this->once())->method('saveEntity')->with($importEntityRowOk);

        $aclOk = $this->createMock(Acl::class);
        $aclOk->expects($this->never())->method('checkEntityEdit');
        $aclOk->method('checkScope')->with(ImportEntity::ENTITY_TYPE)->willReturn(true);
        $aclOk->method('checkEntityRead')->with($importRecord)->willReturn(true);
        $aclOk->method('checkEntityDelete')->with($importRecord)->willReturn(true);
        $aclOk->method('tryCheck')->with($targetAccount, Table::ACTION_READ)->willReturn(true);

        $serviceOk = $this->createImportService($emOk, $aclOk);
        $serviceOk->unmarkAsDuplicate('imp-1', 'Account', 'acc-ok');
        $this->assertFalse($importEntityRowOk->get('isDuplicate'));

        // Case 4: Target entityType mismatch -> NotFound before querying ImportEntity.
        $em3 = $this->createMock(EntityManager::class);
        $em3->method('getRepositoryByClass')->with(ImportEntity::class)->willReturn($importRepo);
        $em3->expects($this->never())->method('getRDBRepository');

        $service3 = $this->createImportService($em3, $aclNoTargetRead);

        $this->expectException(NotFound::class);
        $service3->unmarkAsDuplicate('imp-1', 'Contact', 'c-1');
    }

    public function testImportServiceRevertAndRemoveDuplicatesUseKeysetBatchingWithoutSthAndExecuteDeletions(): void
    {
        foreach (['revert', 'removeDuplicates'] as $method) {
            $importRecord = $this->createMock(ImportEntity::class);
            $importRecord->method('getId')->willReturn('imp-1');
            $importRecord->method('getTargetEntityType')->willReturn('Account');
            $importRecord->method('get')->willReturn(null);

            $ieRow = new CoreEntity(ImportEntityRecord::ENTITY_TYPE, [
                'attributes' => [
                    'id' => ['type' => Entity::ID],
                    'entityType' => ['type' => Entity::VARCHAR],
                    'entityId' => ['type' => Entity::FOREIGN_ID],
                ],
            ], $this->createMock(EntityManager::class));
            $ieRow->setMultiple(['id' => '101', 'entityType' => 'Account', 'entityId' => 'acc-1']);

            $capturedLimit = null;
            $capturedOrder = null;

            $ieSelect = $this->createMock(RDBSelectBuilder::class);
            $ieSelect->expects($this->once())->method('where')->willReturnSelf();
            $ieSelect->expects($this->once())
                ->method('order')
                ->willReturnCallback(function (string $col, ?string $dir = null) use ($ieSelect, &$capturedOrder): RDBSelectBuilder {
                    $capturedOrder = [$col, $dir];

                    return $ieSelect;
                });
            $ieSelect->expects($this->once())
                ->method('limit')
                ->willReturnCallback(function (?int $offset, ?int $limit) use ($ieSelect, &$capturedLimit): RDBSelectBuilder {
                    $capturedLimit = [$offset, $limit];

                    return $ieSelect;
                });
            $ieSelect->expects($this->once())
                ->method('find')
                ->willReturn(new EntityCollection([$ieRow], ImportEntityRecord::ENTITY_TYPE));

            $ieRepo = $this->createMock(RDBRepository::class);
            $ieRepo->expects($this->never())->method('sth');
            $ieRepo->expects($this->once())
                ->method('select')
                ->with([Attribute::ID, 'entityType', 'entityId'])
                ->willReturn($ieSelect);

            $accountEntity = $this->createMock(Entity::class);
            $accountEntity->method('getEntityType')->willReturn('Account');
            $accountEntity->method('getId')->willReturn('acc-1');

            $accountRepo = $this->createMock(RDBRepository::class);
            if ($method === 'removeDuplicates') {
                $accountRepo->expects($this->once())->method('deleteFromDb')->with('acc-1');
            }

            $entityDefs = EntityDefs::fromRaw(['relations' => []], 'Account');
            $defs = $this->createMock(Defs::class);
            $defs->method('getEntity')->with('Account')->willReturn($entityDefs);

            $queryExecutor = $this->createMock(QueryExecutor::class);
            $queryExecutor->expects($this->once())->method('execute')->willReturn($this->createMock(PDOStatement::class));

            $em = $this->createMock(EntityManager::class);
            $em->method('getEntityById')->willReturnMap([
                [ImportEntity::ENTITY_TYPE, 'imp-1', $importRecord],
                ['Account', 'acc-1', $accountEntity],
            ]);
            $em->method('getRDBRepository')->willReturnMap([
                [ImportEntityRecord::ENTITY_TYPE, $ieRepo],
                ['Account', $accountRepo],
            ]);
            $em->method('hasRepository')->with('Account')->willReturn(true);
            $em->method('getDefs')->willReturn($defs);
            $em->method('getQueryBuilder')->willReturn(new QueryBuilder());
            $em->method('getQueryExecutor')->willReturn($queryExecutor);
            $em->expects($method === 'revert' ? $this->exactly(2) : $this->once())->method('removeEntity');

            $acl = $this->createMock(Acl::class);
            $acl->method('checkScope')->willReturn(true);
            $acl->method('check')->willReturn(true);
            $acl->method('checkEntityDelete')->willReturn(true);

            $service = $this->createImportService($em, $acl);
            $service->$method('imp-1');

            $this->assertSame([Attribute::ID, Order::ASC], $capturedOrder);
            $this->assertIsArray($capturedLimit);
            $this->assertSame(0, $capturedLimit[0]);
            $this->assertGreaterThan(0, $capturedLimit[1]);
        }
    }

    public function testImportApiEndpointsRejectMalformedTypesAndParamsFromRawDefaultsTimeFormatToNull(): void
    {
        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')->with(ImportEntity::ENTITY_TYPE)->willReturn(true);

        $importService = $this->createMock(ImportService::class);
        $importService->expects($this->never())->method('import');
        $importService->expects($this->never())->method('unmarkAsDuplicate');

        $postAction = new PostImportAction($importService, $acl);

        foreach (
            [
                (object) ['entityType' => ['Account'], 'attachmentId' => 'att-1', 'attributeList' => ['name']],
                (object) ['entityType' => 'Account', 'attachmentId' => 123, 'attributeList' => ['name']],
                (object) ['entityType' => 'Account', 'attachmentId' => 'att-1', 'attributeList' => ['name'], 'updateBy' => [[]]],
                (object) ['entityType' => 'Account', 'attachmentId' => 'att-1', 'attributeList' => ['name'], 'updateBy' => '0'],
                (object) ['entityType' => 'Account', 'attachmentId' => 'att-1', 'attributeList' => ['name'], 'action' => ['update']],
                (object) ['entityType' => 'Account', 'attachmentId' => 'att-1', 'attributeList' => ['name'], 'defaultValues' => 'bad'],
                (object) ['entityType' => 'Account', 'attachmentId' => 'att-1', 'attributeList' => ['name'], 'headerRow' => []],
            ] as $badBody
        ) {
            $req = $this->createMock(Request::class);
            $req->method('getParsedBody')->willReturn($badBody);

            try {
                $postAction->process($req);
                $this->fail('Expected BadRequest for malformed Post Import payload.');
            } catch (BadRequest) {
                $this->addToAssertionCount(1);
            }
        }

        // Params::withUpdateBy() directly rejects non-int indices with TypeError instead of crashing Import::importRow().
        $nonIntRejected = false;
        try {
            /** @phpstan-ignore-next-line */
            Params::create()->withUpdateBy([[]]);
        } catch (TypeError) {
            $nonIntRejected = true;
        }
        $this->assertTrue($nonIntRejected, 'Params::withUpdateBy() must reject non-int elements.');

        $unmarkAction = new PostUnmarkDuplicates($importService, $acl);

        foreach (
            [
                (object) ['entityType' => ['Account'], 'entityId' => 'acc-1'],
                (object) ['entityType' => 'Account', 'entityId' => 999],
            ] as $badBody
        ) {
            $req = $this->createMock(Request::class);
            $req->method('getRouteParam')->with('id')->willReturn('imp-1');
            $req->method('getParsedBody')->willReturn($badBody);

            try {
                $unmarkAction->process($req);
                $this->fail('Expected BadRequest for malformed PostUnmarkDuplicates payload.');
            } catch (BadRequest) {
                $this->addToAssertionCount(1);
            }
        }

        $params = Params::fromRaw((object) []);
        $this->assertNull($params->getTimeFormat(), 'Omitted timeFormat must default to null, not false/empty string.');
    }

    public function testImportUpdateByPreservesReadOnlyIdentifierColumnWithoutWritingItAndStripsSystemRestrictedColumns(): void
    {
        $caseRaw = [
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'number' => ['type' => Entity::VARCHAR],
                'name' => ['type' => Entity::VARCHAR],
                'readOnlyNote' => ['type' => Entity::VARCHAR],
                'deleted' => ['type' => Entity::BOOL],
            ],
            'fields' => [
                'number' => ['type' => 'varchar', 'readOnly' => true],
                'name' => ['type' => 'varchar'],
                'readOnlyNote' => ['type' => 'varchar', 'readOnly' => true],
            ],
            'relations' => [],
        ];
        $caseDefs = EntityDefs::fromRaw($caseRaw, 'Case');

        $defs = $this->createMock(Defs::class);
        $defs->method('getEntity')->with('Case')->willReturn($caseDefs);

        $baseQuery = Select::fromRaw(['from' => 'Case']);
        $selectBuilder = $this->createMock(SelectBuilder::class);
        $selectBuilder->method('forUser')->willReturnSelf();
        $selectBuilder->method('from')->with('Case')->willReturnSelf();
        $selectBuilder->method('withAccessControlFilter')->willReturnSelf();
        $selectBuilder->method('build')->willReturn($baseQuery);

        $selectBuilderFactory = $this->createMock(SelectBuilderFactory::class);
        $selectBuilderFactory->expects($this->once())->method('create')->willReturn($selectBuilder);

        $existingCase = new CoreEntity('Case', $caseRaw, $this->createMock(EntityManager::class));
        $existingCase->setMultiple(['id' => 'case-existing-1', 'number' => 'CASE-200', 'name' => 'Old Title', 'readOnlyNote' => 'ORIG']);
        $existingCase->setAsFetched();

        $findCall = 0;
        $capturedWheres = [];
        $rdbSelect = $this->createMock(RDBSelectBuilder::class);
        $rdbSelect->method('where')->willReturnCallback(function (array $where) use (&$capturedWheres, $rdbSelect): RDBSelectBuilder {
            $capturedWheres[] = $where;

            return $rdbSelect;
        });
        // Row 1 returns null (creates new entity); Row 2 returns existingCase (updates matched entity).
        $rdbSelect->method('findOne')->willReturnCallback(function () use (&$findCall, $existingCase): ?CoreEntity {
            $findCall++;

            return $findCall === 1 ? null : $existingCase;
        });

        $caseRepo = $this->createMock(RDBRepository::class);
        $caseRepo->method('clone')->willReturn($rdbSelect);

        $createdEntities = [];
        $em = $this->createMock(EntityManager::class);
        $em->method('getDefs')->willReturn($defs);
        $em->method('getRDBRepository')->with('Case')->willReturn($caseRepo);
        $em->method('getNewEntity')->with('Case')->willReturnCallback(
            function () use ($caseRaw, $em, &$createdEntities): CoreEntity {
                $e = new CoreEntity('Case', $caseRaw, $em);
                $createdEntities[] = $e;

                return $e;
            }
        );
        $em->method('saveEntity')->willReturnCallback(function (Entity $e): void {
            if (!$e->hasId()) {
                $e->set('id', 'case-new-1');
            }
        });

        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('u-1');
        $user->method('isAdmin')->willReturn(false);

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('checkScope')->willReturn(true);
        $aclManager->method('tryCheck')->willReturn(true);
        $aclManager->method('checkEntityEdit')->willReturn(true);
        $aclManager->method('getLevel')->willReturn(Table::LEVEL_ALL);
        $aclManager->method('getScopeForbiddenAttributeList')->willReturnCallback(
            static fn (User $u, string $scope, string $action = Table::ACTION_READ): array =>
                $action === Table::ACTION_EDIT ? ['number', 'readOnlyNote'] : []
        );

        $systemRestriction = $this->createMock(SystemRestriction::class);
        $systemRestriction->method('checkEntityTypeWrite')->with('Case')->willReturn(true);

        $userAcl = $this->createMock(Acl::class);
        $aclManager->method('createUserAcl')->willReturn($userAcl);

        $linkCheck = $this->createMock(\Espo\Core\Record\Access\LinkCheck::class);
        $validationManager = $this->createMock(FieldValidationManager::class);
        $validationManager->method('processAll')->willReturn([]);
        $injectableFactory = $this->createMock(InjectableFactory::class);
        $injectableFactory->method('createWithBinding')->willReturnCallback(
            static fn (string $class): object => $class === \Espo\Core\Record\Access\LinkCheck::class
                ? $linkCheck
                : $validationManager
        );

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')->willReturn([]);

        $recordServiceContainer = $this->createMock(RecordServiceContainer::class);
        $recordServiceContainer->method('get')->with('Case')->willReturn($this->createMock(RecordService::class));

        $assignmentCheckerManager = $this->createMock(AssignmentCheckerManager::class);
        $assignmentCheckerManager->method('check')->willReturn(true);

        $import = new Import(
            $aclManager,
            $em,
            $metadata,
            $user,
            $this->createMock(FileStorageManager::class),
            $recordServiceContainer,
            $this->createMock(JobSchedulerFactory::class),
            $this->createMock(Log::class),
            $validationManager,
            $this->createMock(PhoneNumberSanitizer::class),
            $this->createMock(CurrencyConfig::class),
            $systemRestriction,
            $assignmentCheckerManager,
            $this->createMock(AssignmentCheckerHelper::class),
            $injectableFactory,
            $selectBuilderFactory,
        );
        $import->setEntityType('Case');
        $import->setParams(
            Params::create()
                ->withAction(Params::ACTION_CREATE_AND_UPDATE)
                ->withUpdateBy([0])
                ->withSkipDuplicateChecking()
        );

        $attributeList = ['number', 'name', 'readOnlyNote', 'deleted'];
        $applyAcl = new ReflectionMethod(Import::class, 'applyAcl');
        $applyAcl->invokeArgs($import, [&$attributeList]);

        $this->assertSame('number', $attributeList[0], 'Readable read-only updateBy identifier must be preserved by applyAcl().');
        $this->assertSame('name', $attributeList[1]);
        $this->assertSame('', $attributeList[2], 'Non-updateBy edit-forbidden column must still be stripped.');
        $this->assertSame('', $attributeList[3], 'System-restricted column deleted must still be stripped.');

        $importEntity = $this->createMock(ImportEntity::class);
        $importEntity->method('getId')->willReturn('imp-ro');
        $importRow = new ReflectionMethod(Import::class, 'importRow');
        $errorIndex = 0;

        $rowRes = $importRow->invokeArgs($import, [$attributeList, ['CASE-100', 'New Case Title', 'HACKED', '1'], 0, $importEntity, &$errorIndex]);

        $this->assertIsArray($rowRes);
        $this->assertTrue($rowRes['isImported'] ?? false);
        $this->assertCount(1, $createdEntities);
        $this->assertSame('New Case Title', $createdEntities[0]->get('name'));
        $this->assertFalse($createdEntities[0]->has('number'), 'Edit-forbidden updateBy identifier must NEVER be written onto newly created entity.');
        $this->assertFalse($createdEntities[0]->has('readOnlyNote'));

        // Row 2 matches existing record by read-only `number` and updates ONLY writable `name`.
        $rowRes2 = $importRow->invokeArgs($import, [$attributeList, ['CASE-200', 'Updated Title', 'HACKED-2', '1'], 1, $importEntity, &$errorIndex]);

        $this->assertIsArray($rowRes2);
        $this->assertTrue($rowRes2['isUpdated'] ?? false);
        $this->assertSame([['number' => 'CASE-100'], ['number' => 'CASE-200']], $capturedWheres);
        $this->assertSame('Updated Title', $existingCase->get('name'));
        $this->assertSame('ORIG', $existingCase->get('readOnlyNote'));
        $this->assertSame('CASE-200', $existingCase->get('number'));
    }

    public function testImportUpdateByRaggedRowMissingValidUpdateByCellRecordsNotFoundErrorInsteadOfSilentDrop(): void
    {
        $rawDefs = [
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'name' => ['type' => Entity::VARCHAR],
                'externalId' => ['type' => Entity::VARCHAR],
            ],
            'relations' => [],
        ];
        $entityDefs = EntityDefs::fromRaw($rawDefs, 'Account');

        $defs = $this->createMock(Defs::class);
        $defs->method('getEntity')->with('Account')->willReturn($entityDefs);

        $baseQuery = Select::fromRaw(['from' => 'Account']);
        $selectBuilder = $this->createMock(SelectBuilder::class);
        $selectBuilder->method('forUser')->willReturnSelf();
        $selectBuilder->method('from')->with('Account')->willReturnSelf();
        $selectBuilder->method('withAccessControlFilter')->willReturnSelf();
        $selectBuilder->method('build')->willReturn($baseQuery);

        $selectBuilderFactory = $this->createMock(SelectBuilderFactory::class);
        $selectBuilderFactory->expects($this->once())->method('create')->willReturn($selectBuilder);

        $accountRepo = $this->createMock(RDBRepository::class);
        $accountRepo->expects($this->never())->method('clone');

        $createdErrorTypes = [];
        $em = $this->createMock(EntityManager::class);
        $em->method('getDefs')->willReturn($defs);
        $em->method('getRDBRepository')->with('Account')->willReturn($accountRepo);
        $em->method('createEntity')->willReturnCallback(
            function (string $entityType, array $data) use (&$createdErrorTypes): Entity {
                if ($entityType === ImportError::ENTITY_TYPE) {
                    $createdErrorTypes[] = $data['type'] ?? null;
                }

                return $this->createMock(Entity::class);
            }
        );

        $user = $this->createMock(User::class);
        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('getScopeForbiddenAttributeList')->willReturn([]);

        $recordServiceContainer = $this->createMock(RecordServiceContainer::class);
        $recordServiceContainer->method('get')->with('Account')->willReturn($this->createMock(RecordService::class));

        $import = $this->createImport($aclManager, $em, $user, $recordServiceContainer, $selectBuilderFactory);
        $import->setEntityType('Account');
        $import->setParams(Params::create()->withAction(Params::ACTION_UPDATE)->withUpdateBy([1]));

        $importEntity = $this->createMock(ImportEntity::class);
        $importEntity->method('getId')->willReturn('imp-ragged');

        $importRow = new ReflectionMethod(Import::class, 'importRow');
        $errorIndex = 0;

        // Ragged CSV row: only 1 cell (index 0), missing valid updateBy cell at index 1.
        $res = $importRow->invokeArgs($import, [['name', 'externalId'], ['Acme Only'], 0, $importEntity, &$errorIndex]);

        $this->assertSame(['isError' => true], $res, 'Ragged row missing valid updateBy cell must record an error instead of silently dropping.');
        $this->assertSame([ImportError::TYPE_NOT_FOUND], $createdErrorTypes);
    }

    public function testImportUpdateByHoistsPlanAndUsesSingleQueryPerMatchedRow(): void
    {
        $rawDefs = [
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'name' => ['type' => Entity::VARCHAR],
                'description' => ['type' => Entity::TEXT],
            ],
            'relations' => [],
        ];
        $entityDefs = EntityDefs::fromRaw($rawDefs, 'Account');

        $defs = $this->createMock(Defs::class);
        $defs->method('getEntity')->with('Account')->willReturn($entityDefs);

        $baseQuery = Select::fromRaw(['from' => 'Account']);
        $selectBuilder = $this->createMock(SelectBuilder::class);
        $selectBuilder->expects($this->once())->method('forUser')->willReturnSelf();
        $selectBuilder->expects($this->once())->method('from')->with('Account')->willReturnSelf();
        $selectBuilder->expects($this->once())->method('withAccessControlFilter')->willReturnSelf();
        $selectBuilder->expects($this->once())->method('build')->willReturn($baseQuery);

        $selectBuilderFactory = $this->createMock(SelectBuilderFactory::class);
        // Critical O(1) hoisting invariant: must build SelectBuilder ONCE across all 3 rows!
        $selectBuilderFactory->expects($this->once())->method('create')->willReturn($selectBuilder);

        $readAclCalls = 0;
        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('getScopeForbiddenAttributeList')->willReturnCallback(
            function (User $u, string $scope, string $action = Table::ACTION_READ) use (&$readAclCalls): array {
                if ($action === Table::ACTION_READ) {
                    $readAclCalls++;
                }

                return [];
            }
        );
        $aclManager->method('tryCheck')->willReturn(true);
        $aclManager->method('checkEntityEdit')->willReturn(false);

        $matchedEntity = new CoreEntity('Account', $rawDefs, $this->createMock(EntityManager::class));
        $matchedEntity->setMultiple(['id' => 'acc-1', 'name' => 'Acme']);
        $matchedEntity->setAsFetched();

        $rdbSelect = $this->createMock(RDBSelectBuilder::class);
        $rdbSelect->expects($this->never())->method('select');
        $rdbSelect->expects($this->exactly(3))->method('where')->willReturnSelf();
        $rdbSelect->expects($this->exactly(3))->method('findOne')->willReturn($matchedEntity);

        $accountRepo = $this->createMock(RDBRepository::class);
        $accountRepo->expects($this->exactly(3))->method('clone')->willReturn($rdbSelect);

        $em = $this->createMock(EntityManager::class);
        $em->method('getDefs')->willReturn($defs);
        $em->method('getRDBRepository')->with('Account')->willReturn($accountRepo);
        // Critical single-query invariant: matched entity is loaded in 1 query; NO second getEntityById()!
        $em->expects($this->never())->method('getEntityById');
        $em->method('createEntity')->willReturn($this->createMock(Entity::class));

        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('u-1');

        $recordServiceContainer = $this->createMock(RecordServiceContainer::class);
        $recordServiceContainer->method('get')->with('Account')->willReturn($this->createMock(RecordService::class));

        $import = $this->createImport($aclManager, $em, $user, $recordServiceContainer, $selectBuilderFactory);
        $import->setEntityType('Account');
        $import->setParams(Params::create()->withAction(Params::ACTION_UPDATE)->withUpdateBy([0]));

        $importEntity = $this->createMock(ImportEntity::class);
        $importEntity->method('getId')->willReturn('imp-perf');
        $importRow = new ReflectionMethod(Import::class, 'importRow');
        $errorIndex = 0;

        foreach ([['Acme 1'], ['Acme 2'], ['Acme 3']] as $idx => $row) {
            $res = $importRow->invokeArgs($import, [['name'], $row, $idx, $importEntity, &$errorIndex]);
            $this->assertSame(['isError' => true], $res);
        }

        $this->assertSame(1, $readAclCalls, 'Read-forbidden ACL list must be resolved ONCE per Import run, not O(N) per row.');
    }

    public function testImportUpdateByDoesNotPoisonCacheOnTransientSelectBuilderException(): void
    {
        $rawDefs = [
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'name' => ['type' => Entity::VARCHAR],
            ],
            'relations' => [],
        ];
        $entityDefs = EntityDefs::fromRaw($rawDefs, 'Account');

        $defs = $this->createMock(Defs::class);
        $defs->method('getEntity')->with('Account')->willReturn($entityDefs);

        $baseQuery = Select::fromRaw(['from' => 'Account']);

        $failingBuilder = $this->createMock(SelectBuilder::class);
        $failingBuilder->method('forUser')->willReturnSelf();
        $failingBuilder->method('from')->with('Account')->willReturnSelf();
        $failingBuilder->method('withAccessControlFilter')->willReturnSelf();
        $failingBuilder->method('build')->willThrowException(new \RuntimeException('Transient DB failure'));

        $okBuilder = $this->createMock(SelectBuilder::class);
        $okBuilder->method('forUser')->willReturnSelf();
        $okBuilder->method('from')->with('Account')->willReturnSelf();
        $okBuilder->method('withAccessControlFilter')->willReturnSelf();
        $okBuilder->method('build')->willReturn($baseQuery);

        $createCalls = 0;
        $selectBuilderFactory = $this->createMock(SelectBuilderFactory::class);
        $selectBuilderFactory->expects($this->exactly(2))
            ->method('create')
            ->willReturnCallback(function () use (&$createCalls, $failingBuilder, $okBuilder): SelectBuilder {
                $createCalls++;

                return $createCalls === 1 ? $failingBuilder : $okBuilder;
            });

        $rdbSelect = $this->createMock(RDBSelectBuilder::class);
        $rdbSelect->expects($this->once())->method('where')->with(['name' => 'Acme'])->willReturnSelf();
        $rdbSelect->expects($this->once())->method('findOne')->willReturn(null);

        $accountRepo = $this->createMock(RDBRepository::class);
        $accountRepo->expects($this->once())->method('clone')->willReturn($rdbSelect);

        $em = $this->createMock(EntityManager::class);
        $em->method('getDefs')->willReturn($defs);
        $em->method('getRDBRepository')->with('Account')->willReturn($accountRepo);
        $em->method('createEntity')->willReturn($this->createMock(Entity::class));

        $user = $this->createMock(User::class);
        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('getScopeForbiddenAttributeList')->willReturn([]);

        $recordServiceContainer = $this->createMock(RecordServiceContainer::class);
        $recordServiceContainer->method('get')->with('Account')->willReturn($this->createMock(RecordService::class));

        $import = $this->createImport($aclManager, $em, $user, $recordServiceContainer, $selectBuilderFactory);
        $import->setEntityType('Account');
        $import->setParams(Params::create()->withAction(Params::ACTION_UPDATE)->withUpdateBy([0]));

        $importEntity = $this->createMock(ImportEntity::class);
        $importEntity->method('getId')->willReturn('imp-retry');
        $importRow = new ReflectionMethod(Import::class, 'importRow');
        $errorIndex = 0;

        try {
            $importRow->invokeArgs($import, [['name'], ['Acme'], 0, $importEntity, &$errorIndex]);
            $this->fail('Expected RuntimeException on transient SelectBuilder failure.');
        } catch (\RuntimeException) {
            $this->addToAssertionCount(1);
        }

        // Subsequent call must retry compilation rather than reading a poisoned null cache entry.
        $res = $importRow->invokeArgs($import, [['name'], ['Acme'], 1, $importEntity, &$errorIndex]);
        $this->assertSame(['isError' => true], $res);
    }

    private function createImport(
        AclManager $aclManager,
        EntityManager $em,
        User $user,
        RecordServiceContainer $recordServiceContainer,
        SelectBuilderFactory $selectBuilderFactory,
    ): Import {
        return new Import(
            $aclManager,
            $em,
            $this->createMock(Metadata::class),
            $user,
            $this->createMock(FileStorageManager::class),
            $recordServiceContainer,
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
    }

    private function createImportService(EntityManager $em, Acl $acl): ImportService
    {
        $recordServiceContainer = $this->createMock(RecordServiceContainer::class);
        $recordServiceContainer->method('get')->willReturn($this->createMock(RecordService::class));

        return new ImportService(
            $this->createMock(ImportFactory::class),
            $recordServiceContainer,
            $em,
            $acl,
            $this->createMock(FileStorageManager::class),
        );
    }
}
