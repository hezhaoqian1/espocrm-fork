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

use Espo\Core\Acl\AssignmentChecker\AssignmentCheckerManager;
use Espo\Core\Acl\AssignmentChecker\Helper as AssignmentCheckerHelper;
use Espo\Core\Acl\SystemRestriction;
use Espo\Core\Acl\Table;
use Espo\Core\AclManager;
use Espo\Core\Currency\ConfigDataProvider as CurrencyConfig;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\FieldValidation\Exceptions\ValidationError;
use Espo\Core\FieldValidation\FieldValidationManager;
use Espo\Core\FileStorage\Manager as FileStorageManager;
use Espo\Core\InjectableFactory;
use Espo\Core\Job\JobSchedulerFactory;
use Espo\Core\ORM\Entity as CoreEntity;
use Espo\Core\ORM\Type\FieldType;
use Espo\Core\PhoneNumber\Sanitizer as PhoneNumberSanitizer;
use Espo\Core\Record\Service as RecordService;
use Espo\Core\Record\ServiceContainer as RecordServiceContainer;
use Espo\Core\Select\SelectBuilder;
use Espo\Core\Select\SelectBuilderFactory;
use Espo\Core\Utils\Log;
use Espo\Core\Utils\Metadata;
use Espo\Entities\Attachment;
use Espo\Entities\Import as ImportEntity;
use Espo\Entities\ImportError;
use Espo\Entities\User;
use Espo\ORM\Defs;
use Espo\ORM\Defs\AttributeDefs;
use Espo\ORM\Defs\EntityDefs;
use Espo\ORM\Defs\FieldDefs;
use Espo\ORM\Defs\RelationDefs;
use Espo\ORM\Entity;
use Espo\ORM\EntityCollection;
use Espo\ORM\EntityManager;
use PDOException;
use Espo\ORM\Query\Select;
use Espo\ORM\Repository\RDBRepository;
use Espo\ORM\Repository\RDBSelectBuilder;
use Espo\ORM\Type\AttributeType;
use Espo\ORM\Value\ValueAccessorFactory;
use Espo\Tools\Import\Import;
use Espo\Tools\Import\Params;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

class ImportBug61SecurityTest extends TestCase
{
    private function createImport(
        ?AclManager $aclManager = null,
        ?User $user = null,
        ?EntityManager $entityManager = null,
        ?Metadata $metadata = null,
        ?FileStorageManager $fileStorageManager = null,
        ?RecordServiceContainer $recordServiceContainer = null,
        ?SystemRestriction $systemRestriction = null,
        ?SelectBuilderFactory $selectBuilderFactory = null,
        ?InjectableFactory $injectableFactory = null,
        ?AssignmentCheckerManager $assignmentCheckerManager = null,
    ): Import {
        $sysRestriction = $systemRestriction ?? $this->createMock(SystemRestriction::class);

        if ($systemRestriction === null) {
            $sysRestriction->method('checkEntityTypeWrite')->willReturn(true);
        }

        $assignmentMgr = $assignmentCheckerManager ?? $this->createMock(AssignmentCheckerManager::class);

        if ($assignmentCheckerManager === null) {
            $assignmentMgr->method('check')->willReturn(true);
        }

        return new Import(
            $aclManager ?? $this->createMock(AclManager::class),
            $entityManager ?? $this->createMock(EntityManager::class),
            $metadata ?? $this->createMock(Metadata::class),
            $user ?? $this->createMock(User::class),
            $fileStorageManager ?? $this->createMock(FileStorageManager::class),
            $recordServiceContainer ?? $this->createMock(RecordServiceContainer::class),
            $this->createMock(JobSchedulerFactory::class),
            $this->createMock(Log::class),
            $this->createMock(FieldValidationManager::class),
            $this->createMock(PhoneNumberSanitizer::class),
            $this->createMock(CurrencyConfig::class),
            $sysRestriction,
            $assignmentMgr,
            $this->createMock(AssignmentCheckerHelper::class),
            $injectableFactory ?? $this->createMock(InjectableFactory::class),
            $selectBuilderFactory ?? $this->createMock(SelectBuilderFactory::class),
        );
    }

    /**
     * @param array<string, mixed> $defsRaw
     */
    private function createEntityWithDefs(string $entityType, array $defsRaw): CoreEntity
    {
        return new CoreEntity(
            $entityType,
            $defsRaw,
            null,
            $this->createMock(ValueAccessorFactory::class),
        );
    }

    // -------------------------------------------------------------------------
    // BUG-61 V3: Malformed comma/dot floats, decimal currencies, and ints
    // -------------------------------------------------------------------------

    public function testBug61V3RejectsMalformedCommaAndDotFloatsAndCurrenciesWithoutSilentCorruption(): void
    {
        $entityDefs = EntityDefs::fromRaw([
            'attributes' => [
                'id' => ['type' => AttributeType::ID],
                'ratio' => ['type' => AttributeType::FLOAT],
                'amount' => ['type' => AttributeType::VARCHAR],
                'count' => ['type' => AttributeType::INT],
            ],
            'fields' => [
                'ratio' => ['type' => FieldType::FLOAT],
                'amount' => ['type' => FieldType::CURRENCY, 'decimal' => true],
                'count' => ['type' => FieldType::INT],
            ],
        ], 'Account');

        $defs = $this->createMock(Defs::class);
        $defs->method('getEntity')->with('Account')->willReturn($entityDefs);

        $em = $this->createMock(EntityManager::class);
        $em->method('getDefs')->willReturn($defs);

        $entity = $this->createEntityWithDefs('Account', [
            'attributes' => [
                'id' => ['type' => AttributeType::ID],
                'ratio' => ['type' => AttributeType::FLOAT],
                'amount' => ['type' => AttributeType::VARCHAR],
                'count' => ['type' => AttributeType::INT],
            ],
        ]);

        $parseValue = new ReflectionMethod(Import::class, 'parseValue');

        // 1. Comma decimalMark: QA BUG-61 V3 exact live vectors + edge variants MUST throw ValidationError!
        $importComma = $this->createImport(entityManager: $em)
            ->setEntityType('Account')
            ->setParams(Params::create()->withDecimalMark(','));

        $malformedCommaFloats = [
            '1,234,567',
            '12,34abc',
            '1 234, 56',
            '12,34.56',
            '12,',
            ',56',
            '- 12,34',
            '12 ,34',
            '1..234,56',
            '1  234,56',
            '12,34e2',
            '1' . str_repeat('0', 400),
        ];

        foreach ($malformedCommaFloats as $raw) {
            foreach (['ratio', 'amount'] as $attr) {
                if ($attr === 'amount' && strlen($raw) > 50) {
                    continue;
                }

                $caught = false;

                try {
                    $parseValue->invoke($importComma, $entity, $attr, $raw);
                } catch (ValidationError) {
                    $caught = true;
                }

                $this->assertTrue(
                    $caught,
                    "BUG-61 V3: decimalMark=',' must reject malformed {$attr} value '{$raw}' with ValidationError."
                );
            }
        }

        // Positive comma floats & decimal currencies continue to parse accurately.
        $this->assertSame(1234.56, $parseValue->invoke($importComma, $entity, 'ratio', '1 234,56'));
        $this->assertSame(-1234.56, $parseValue->invoke($importComma, $entity, 'ratio', '-1.234,56'));
        $this->assertSame(0.05, $parseValue->invoke($importComma, $entity, 'ratio', ' 0,05 '));
        $this->assertSame(1000.0, $parseValue->invoke($importComma, $entity, 'ratio', '1.000'));
        $this->assertSame('1234.56', $parseValue->invoke($importComma, $entity, 'amount', '1 234,56'));
        $this->assertSame('-1234.56', $parseValue->invoke($importComma, $entity, 'amount', '-1.234,56'));

        // 2. Dot decimalMark: malformed dot floats MUST throw ValidationError; valid dot floats pass.
        $importDot = $this->createImport(entityManager: $em)
            ->setEntityType('Account')
            ->setParams(Params::create()->withDecimalMark('.'));

        foreach (['1.234.567', '12.34abc', '1 234. 56', '12.34,56', '12.', '.56', '1e500'] as $raw) {
            $caught = false;

            try {
                $parseValue->invoke($importDot, $entity, 'ratio', $raw);
            } catch (ValidationError) {
                $caught = true;
            }

            $this->assertTrue($caught, "decimalMark='.' must reject malformed float '{$raw}'.");
        }

        $this->assertSame(1234.56, $parseValue->invoke($importDot, $entity, 'ratio', '1,234.56'));
        $this->assertSame(-42.5, $parseValue->invoke($importDot, $entity, 'ratio', ' -42.5 '));

        // 3. INT parsing rejects scientific notation truncation ('1e3' -> 1), overflow, trailing garbage, malformed spaces.
        foreach (['1e3', '12,34', '12abc', '1  234', '- 1234', '1. 234', '1234.', '99999999999999999999999999'] as $rawInt) {
            $caught = false;

            try {
                $parseValue->invoke($importComma, $entity, 'count', $rawInt);
            } catch (ValidationError) {
                $caught = true;
            }

            $this->assertTrue($caught, "INT must reject malformed/overflow value '{$rawInt}'.");
        }
        $this->assertSame(1234, $parseValue->invoke($importComma, $entity, 'count', '1 234'));
        $this->assertSame(1234, $parseValue->invoke($importComma, $entity, 'count', ' 1 234 '));
        $this->assertSame(-1234, $parseValue->invoke($importComma, $entity, 'count', '-1.234'));
        $this->assertSame(1234, $parseValue->invoke($importDot, $entity, 'count', '1,234'));

        // 4. Empty decimalMark='' safely falls back to '.' without throwing ValueError.
        $importEmptyMark = $this->createImport(entityManager: $em)
            ->setEntityType('Account')
            ->setParams(Params::create()->withDecimalMark(''));
        $this->assertSame(12.5, $parseValue->invoke($importEmptyMark, $entity, 'ratio', '12.5'));
    }

    // -------------------------------------------------------------------------
    // BUG-61 V4: updateBy ORM operator injection, read-forbidden field, & ACL oracle
    // -------------------------------------------------------------------------

    public function testBug61V4RejectsOrmOperatorInjectionReadForbiddenAndNonQueryableUpdateByAttributes(): void
    {
        $entityDefs = EntityDefs::fromRaw([
            'attributes' => [
                'id' => ['type' => AttributeType::ID],
                'name' => ['type' => AttributeType::VARCHAR],
                'description' => ['type' => AttributeType::TEXT],
                'emailAddress' => [
                    'type' => AttributeType::VARCHAR,
                    'notStorable' => true,
                    'where' => ['=' => 'email_address_where'],
                ],
                'teamsIds' => [
                    'type' => AttributeType::JSON_ARRAY,
                    'notStorable' => true,
                ],
                'accountId' => ['type' => AttributeType::FOREIGN_ID],
                'accountName' => [
                    'type' => AttributeType::FOREIGN,
                    'relation' => 'account',
                    'foreign' => 'name',
                ],
            ],
            'relations' => [
                'account' => [
                    'type' => Entity::BELONGS_TO,
                    'entity' => 'Account',
                ],
            ],
        ], 'Contact');

        $accountDefs = EntityDefs::fromRaw([
            'attributes' => [
                'id' => ['type' => AttributeType::ID],
                'name' => ['type' => AttributeType::VARCHAR],
            ],
        ], 'Account');

        $defs = $this->createMock(Defs::class);
        $defs->method('hasEntity')->willReturnCallback(
            static fn (string $t): bool => in_array($t, ['Contact', 'Account'], true)
        );
        $defs->method('getEntity')->willReturnCallback(
            static fn (string $t): EntityDefs => $t === 'Account' ? $accountDefs : $entityDefs
        );

        $em = $this->createMock(EntityManager::class);
        $em->method('getDefs')->willReturn($defs);

        $user = $this->createMock(User::class);
        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('checkScope')->willReturn(true);
        $aclManager->method('checkLink')->willReturn(true);
        $aclManager->method('tryCheck')->willReturn(true);
        $aclManager->method('getScopeForbiddenAttributeList')->willReturnCallback(
            static function (User $u, string $scope, string $action): array {
                if ($scope === 'Contact' && $action === Table::ACTION_READ) {
                    return ['description'];
                }

                return [];
            }
        );

        $applyAcl = new ReflectionMethod(Import::class, 'applyAcl');

        // 1. ORM operator injections ('description*', 'name!=', 'id=s'), read-forbidden 'description',
        //    and non-storable 'teamsIds' MUST all throw Forbidden!
        $rejectedAttrs = ['description*', 'name!=', 'id=s', 'description', 'teamsIds', 'unknownCol'];

        foreach ($rejectedAttrs as $badAttr) {
            $import = $this->createImport($aclManager, $user, $em)
                ->setEntityType('Contact')
                ->setParams(
                    Params::create()
                        ->withAction(Params::ACTION_UPDATE)
                        ->withUpdateBy([0])
                );

            $attrs = [$badAttr, 'name'];
            $caught = false;

            try {
                $applyAcl->invokeArgs($import, [&$attrs]);
            } catch (Forbidden) {
                $caught = true;
            }

            $this->assertTrue($caught, "BUG-61 V4: updateBy targeting '{$badAttr}' must throw Forbidden.");
        }

        // 2. Foreign updateBy ('accountName') when foreign Account.name is read-forbidden -> Forbidden!
        $aclForeignReadNo = $this->createMock(AclManager::class);
        $aclForeignReadNo->method('checkScope')->willReturn(true);
        $aclForeignReadNo->method('checkLink')->willReturn(true);
        $aclForeignReadNo->method('tryCheck')->willReturn(true);
        $aclForeignReadNo->method('getScopeForbiddenAttributeList')->willReturnCallback(
            static fn (User $u, string $scope, string $action): array =>
                $scope === 'Account' && $action === Table::ACTION_READ ? ['name'] : []
        );

        $importForeignReadNo = $this->createImport($aclForeignReadNo, $user, $em)
            ->setEntityType('Contact')
            ->setParams(
                Params::create()
                    ->withAction(Params::ACTION_UPDATE)
                    ->withUpdateBy([0])
            );

        $foreignAttrs = ['accountName', 'name'];
        $caughtForeign = false;

        try {
            $applyAcl->invokeArgs($importForeignReadNo, [&$foreignAttrs]);
        } catch (Forbidden) {
            $caughtForeign = true;
        }
        $this->assertTrue($caughtForeign, 'updateBy on foreign attribute with read=no foreign field must throw Forbidden.');

        // 3. Valid readable storable ('name') and virtual where-handled ('emailAddress') succeed.
        foreach (['name', 'emailAddress'] as $allowedAttr) {
            $importOk = $this->createImport($aclManager, $user, $em)
                ->setEntityType('Contact')
                ->setParams(
                    Params::create()
                        ->withAction(Params::ACTION_UPDATE)
                        ->withUpdateBy([0])
                );

            $attrs = [$allowedAttr, 'name'];
            $applyAcl->invokeArgs($importOk, [&$attrs]);
            $this->assertSame($allowedAttr, $attrs[0]);
        }

        // 4. Edit scope is enforced for ACTION_UPDATE and ACTION_CREATE_AND_UPDATE.
        $aclNoEdit = $this->createMock(AclManager::class);
        $aclNoEdit->method('getScopeForbiddenAttributeList')->willReturn([]);
        $aclNoEdit->method('checkScope')->willReturnCallback(
            static fn (User $u, string $scope, ?string $action = null): bool => $action !== Table::ACTION_EDIT
        );

        foreach ([Params::ACTION_UPDATE, Params::ACTION_CREATE_AND_UPDATE] as $action) {
            $importNoEdit = $this->createImport($aclNoEdit, $user, $em)
                ->setEntityType('Contact')
                ->setParams(
                    Params::create()
                        ->withAction($action)
                        ->withUpdateBy([0])
                );

            $attrs = ['name'];
            $caughtNoEdit = false;

            try {
                $applyAcl->invokeArgs($importNoEdit, [&$attrs]);
            } catch (Forbidden) {
                $caughtNoEdit = true;
            }
            $this->assertTrue($caughtNoEdit, "Action '{$action}' must enforce ACTION_EDIT scope ACL.");
        }

        // 5. BC preservation (ImportTest::testStrippedUpdateBy): system-restricted 'deleted' strips to '' without Forbidden.
        $importDeleted = $this->createImport($aclManager, $user, $em)
            ->setEntityType('Contact')
            ->setParams(
                Params::create()
                    ->withAction(Params::ACTION_UPDATE)
                    ->withUpdateBy([0])
            );
        $deletedAttrs = ['deleted', 'name'];
        $applyAcl->invokeArgs($importDeleted, [&$deletedAttrs]);
        $this->assertSame(['', 'name'], $deletedAttrs);
    }

    public function testBug61V4UpdateByLookupUsesAccessControlFilterAndReturnsNotFoundForUnreadableRecords(): void
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('u-own');
        $user->method('hasId')->willReturn(true);

        $entityDefs = EntityDefs::fromRaw([
            'attributes' => [
                'id' => ['type' => AttributeType::ID],
                'name' => ['type' => AttributeType::VARCHAR],
                'description' => ['type' => AttributeType::TEXT],
                'accountId' => ['type' => AttributeType::FOREIGN_ID],
                'accountName' => [
                    'type' => AttributeType::FOREIGN,
                    'relation' => 'account',
                    'foreign' => 'name',
                ],
            ],
            'relations' => [
                'account' => [
                    'type' => Entity::BELONGS_TO,
                    'entity' => 'Account',
                ],
            ],
        ], 'Account');

        $defs = $this->createMock(Defs::class);
        $defs->method('hasEntity')->with('Account')->willReturn(true);
        $defs->method('getEntity')->with('Account')->willReturn($entityDefs);

        $scopedQuery = Select::fromRaw(['from' => 'Account', 'whereClause' => ['assignedUserId' => 'u-own']]);

        $selectBuilder = $this->createMock(SelectBuilder::class);
        $selectBuilder->expects($this->atLeastOnce())->method('forUser')->with($user)->willReturnSelf();
        $selectBuilder->expects($this->atLeastOnce())->method('from')->with('Account')->willReturnSelf();
        $selectBuilder->expects($this->atLeastOnce())->method('withAccessControlFilter')->willReturnSelf();
        $selectBuilder->expects($this->atLeastOnce())->method('build')->willReturn($scopedQuery);

        $selectBuilderFactory = $this->createMock(SelectBuilderFactory::class);
        $selectBuilderFactory->method('create')->willReturn($selectBuilder);

        $capturedErrors = [];
        $cloneCalled = 0;

        // Case 1: Unreadable record filtered out by withAccessControlFilter() -> TYPE_NOT_FOUND (no oracle!).
        $rdbSelectBuilder = $this->createMock(RDBSelectBuilder::class);
        $rdbSelectBuilder->method('where')->willReturnSelf();
        $rdbSelectBuilder->method('findOne')->willReturn(null);

        $accountRepo = $this->createMock(RDBRepository::class);
        // MUST NEVER run unscoped repo->where()->findOne() directly!
        $accountRepo->expects($this->never())->method('where');
        $accountRepo->expects($this->once())
            ->method('clone')
            ->with($scopedQuery)
            ->willReturnCallback(function () use (&$cloneCalled, $rdbSelectBuilder): RDBSelectBuilder {
                $cloneCalled++;

                return $rdbSelectBuilder;
            });

        $em = $this->createMock(EntityManager::class);
        $em->method('getDefs')->willReturn($defs);
        $em->method('getRDBRepository')->with('Account')->willReturn($accountRepo);
        $em->method('createEntity')->willReturnCallback(
            function (string $type, array $data) use (&$capturedErrors): Entity {
                if ($type === ImportError::ENTITY_TYPE) {
                    $capturedErrors[] = $data['type'] ?? null;
                }

                return $this->createMock(Entity::class);
            }
        );

        $recordServiceContainer = $this->createMock(RecordServiceContainer::class);
        $recordServiceContainer->method('get')->with('Account')->willReturn($this->createMock(RecordService::class));

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('tryCheck')->willReturn(false);
        $aclManager->method('checkEntityEdit')->willReturn(false);

        $import = $this->createImport(
            aclManager: $aclManager,
            user: $user,
            entityManager: $em,
            recordServiceContainer: $recordServiceContainer,
            selectBuilderFactory: $selectBuilderFactory,
        )
            ->setEntityType('Account')
            ->setParams(
                Params::create()
                    ->withAction(Params::ACTION_UPDATE)
                    ->withUpdateBy([0])
            );

        $importEntity = $this->createMock(ImportEntity::class);
        $importEntity->method('getId')->willReturn('imp-oracle');
        $errorIndex = 1;

        $importRow = new ReflectionMethod(Import::class, 'importRow');
        $res = $importRow->invokeArgs($import, [
            ['name', 'description'],
            ['Secret Victim Account', 'Probe'],
            1,
            $importEntity,
            &$errorIndex,
        ]);

        $this->assertSame(1, $cloneCalled, 'BUG-61 V4: updateBy lookup must clone SelectBuilder withAccessControlFilter().');
        $this->assertSame(['isError' => true], $res);
        $this->assertSame([ImportError::TYPE_NOT_FOUND], $capturedErrors, 'Unreadable record must report NOT_FOUND, never NO_ACCESS.');

        // Case 2: Record returned by query but denied by PHP entity-level READ ACL (or foreign READ ACL) -> TYPE_NOT_FOUND!
        $victimEntity = $this->createEntityWithDefs('Account', [
            'attributes' => [
                'id' => ['type' => AttributeType::ID],
                'name' => ['type' => AttributeType::VARCHAR],
                'accountId' => ['type' => AttributeType::FOREIGN_ID],
            ],
        ]);
        $victimEntity->setMultiple(['id' => 'acc-victim', 'name' => 'Secret Victim Account', 'accountId' => 'parent-secret']);
        $victimEntity->setAsNotNew();
        $victimEntity->setAsFetched();

        $rdbSelectBuilder2 = $this->createMock(RDBSelectBuilder::class);
        $rdbSelectBuilder2->method('where')->willReturnSelf();
        $rdbSelectBuilder2->method('findOne')->willReturn($victimEntity);

        $accountRepo2 = $this->createMock(RDBRepository::class);
        $accountRepo2->expects($this->never())->method('where');
        $accountRepo2->expects($this->once())->method('clone')->with($scopedQuery)->willReturn($rdbSelectBuilder2);

        $capturedErrors2 = [];
        $em2 = $this->createMock(EntityManager::class);
        $em2->method('getDefs')->willReturn($defs);
        $em2->method('getRDBRepository')->with('Account')->willReturn($accountRepo2);
        $em2->method('createEntity')->willReturnCallback(
            function (string $type, array $data) use (&$capturedErrors2): Entity {
                if ($type === ImportError::ENTITY_TYPE) {
                    $capturedErrors2[] = $data['type'] ?? null;
                }

                return $this->createMock(Entity::class);
            }
        );

        $aclDenyRead = $this->createMock(AclManager::class);
        $aclDenyRead->method('tryCheck')->with($user, $victimEntity, Table::ACTION_READ)->willReturn(false);
        $aclDenyRead->expects($this->never())->method('checkEntityEdit');

        $import2 = $this->createImport(
            aclManager: $aclDenyRead,
            user: $user,
            entityManager: $em2,
            recordServiceContainer: $recordServiceContainer,
            selectBuilderFactory: $selectBuilderFactory,
        )
            ->setEntityType('Account')
            ->setParams(
                Params::create()
                    ->withAction(Params::ACTION_UPDATE)
                    ->withUpdateBy([0])
            );

        $errorIndex2 = 1;
        $res2 = $importRow->invokeArgs($import2, [
            ['name', 'description'],
            ['Secret Victim Account', 'Probe'],
            1,
            $importEntity,
            &$errorIndex2,
        ]);

        $this->assertSame(['isError' => true], $res2);
        $this->assertSame([ImportError::TYPE_NOT_FOUND], $capturedErrors2);

        // Case 3: Foreign updateBy ('accountName') where parent Account is unreadable -> TYPE_NOT_FOUND!
        $foreignParent = $this->createEntityWithDefs('Account', [
            'attributes' => ['id' => ['type' => AttributeType::ID], 'name' => ['type' => AttributeType::VARCHAR]],
        ]);
        $foreignParent->setMultiple(['id' => 'parent-secret', 'name' => 'Hidden Corp']);

        $rdbSelectBuilder3 = $this->createMock(RDBSelectBuilder::class);
        $rdbSelectBuilder3->method('where')->willReturnSelf();
        $rdbSelectBuilder3->method('findOne')->willReturn($victimEntity);

        $accountRepo3 = $this->createMock(RDBRepository::class);
        $accountRepo3->expects($this->once())->method('clone')->with($scopedQuery)->willReturn($rdbSelectBuilder3);

        $capturedErrors3 = [];
        $em3 = $this->createMock(EntityManager::class);
        $em3->method('getDefs')->willReturn($defs);
        $em3->method('getRDBRepository')->with('Account')->willReturn($accountRepo3);
        $em3->method('getEntityById')->with('Account', 'parent-secret')->willReturn($foreignParent);
        $em3->method('createEntity')->willReturnCallback(
            function (string $type, array $data) use (&$capturedErrors3): Entity {
                if ($type === ImportError::ENTITY_TYPE) {
                    $capturedErrors3[] = $data['type'] ?? null;
                }

                return $this->createMock(Entity::class);
            }
        );

        $aclDenyForeign = $this->createMock(AclManager::class);
        $aclDenyForeign->method('tryCheck')->willReturnCallback(
            static fn (User $u, Entity|string $subject, string $action): bool => $subject === $victimEntity
        );
        $aclDenyForeign->expects($this->never())->method('checkEntityEdit');

        $import3 = $this->createImport(
            aclManager: $aclDenyForeign,
            user: $user,
            entityManager: $em3,
            recordServiceContainer: $recordServiceContainer,
            selectBuilderFactory: $selectBuilderFactory,
        )
            ->setEntityType('Account')
            ->setParams(
                Params::create()
                    ->withAction(Params::ACTION_UPDATE)
                    ->withUpdateBy([0])
            );

        $errorIndex3 = 1;
        $res3 = $importRow->invokeArgs($import3, [
            ['accountName', 'description'],
            ['Hidden Corp', 'Probe'],
            1,
            $importEntity,
            &$errorIndex3,
        ]);

        $this->assertSame(['isError' => true], $res3);
        $this->assertSame([ImportError::TYPE_NOT_FOUND], $capturedErrors3);
    }

    public function testBug61V4ReadOnlyUpdateByKeyIsAllowedForMatchingWithoutBeingWritten(): void
    {
        $entityDefs = EntityDefs::fromRaw([
            'attributes' => [
                'id' => ['type' => AttributeType::ID],
                'name' => ['type' => AttributeType::VARCHAR],
                'description' => ['type' => AttributeType::TEXT],
            ],
        ], 'Account');

        $defs = $this->createMock(Defs::class);
        $defs->method('getEntity')->with('Account')->willReturn($entityDefs);

        $em = $this->createMock(EntityManager::class);
        $em->method('getDefs')->willReturn($defs);

        $user = $this->createMock(User::class);
        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('checkScope')->willReturn(true);
        $aclManager->method('getScopeForbiddenAttributeList')->willReturnCallback(
            static fn (User $u, string $scope, string $action): array =>
                $action === Table::ACTION_EDIT ? ['name'] : []
        );

        $import = $this->createImport($aclManager, $user, $em)
            ->setEntityType('Account')
            ->setParams(
                Params::create()
                    ->withAction(Params::ACTION_CREATE_AND_UPDATE)
                    ->withUpdateBy([0])
            );

        $applyAcl = new ReflectionMethod($import, 'applyAcl');
        $attrs = ['name', 'description'];
        $applyAcl->invokeArgs($import, [&$attrs]);

        // Read-only 'name' survives in $attrs for updateBy lookup, NOT stripped to ''.
        $this->assertSame(['name', 'description'], $attrs);

        // Even on a NEW entity in CREATE_AND_UPDATE, processRowItem must NOT write edit-forbidden updateBy-only 'name'.
        $newEntity = $this->createEntityWithDefs('Account', [
            'attributes' => [
                'id' => ['type' => AttributeType::ID],
                'name' => ['type' => AttributeType::VARCHAR],
                'description' => ['type' => AttributeType::TEXT],
            ],
        ]);
        $processRowItem = new ReflectionMethod($import, 'processRowItem');
        $processRowItem->invoke($import, $newEntity, 'name', 'ShouldNotWrite', (object) ['name' => 'ShouldNotWrite'], ['name']);

        $this->assertFalse($newEntity->has('name'), 'Edit-forbidden updateBy-only attribute must not be written onto new entities.');
    }

    public function testF4RejectsMismatchedDotCommaDecimalsMixedSeparatorsAndSupportsApostropheThousands(): void
    {
        $ratioField = $this->createMock(FieldDefs::class);
        $ratioField->method('getType')->willReturn(FieldType::FLOAT);

        $amountField = $this->createMock(FieldDefs::class);
        $amountField->method('getType')->willReturn(FieldType::CURRENCY);
        $amountField->method('getParam')->willReturnCallback(
            static fn (string $param): mixed => $param === 'decimal' ? true : null
        );

        $countField = $this->createMock(FieldDefs::class);
        $countField->method('getType')->willReturn(FieldType::INT);

        $entityDefs = $this->createMock(EntityDefs::class);
        $entityDefs->method('tryGetField')->willReturnCallback(
            static fn (string $field): ?FieldDefs => match ($field) {
                'ratio' => $ratioField,
                'amount' => $amountField,
                'count' => $countField,
                default => null,
            }
        );

        $defs = $this->createMock(Defs::class);
        $defs->method('getEntity')->with('Account')->willReturn($entityDefs);

        $em = $this->createMock(EntityManager::class);
        $em->method('getDefs')->willReturn($defs);

        $entity = $this->createEntityWithDefs('Account', [
            'attributes' => [
                'ratio' => ['type' => AttributeType::FLOAT],
                'amount' => ['type' => AttributeType::VARCHAR],
                'count' => ['type' => AttributeType::INT],
            ],
        ]);

        $parseValue = new ReflectionMethod(Import::class, 'parseValue');

        $importComma = $this->createImport(entityManager: $em)
            ->setEntityType('Account')
            ->setParams(Params::create()->withDecimalMark(','));

        foreach (['12.5', '99.95', '0.125', '0.500', '1 234.567', '1.2.3,45'] as $bad) {
            foreach (['ratio', 'amount', 'count'] as $attr) {
                $caught = false;

                try {
                    $parseValue->invoke($importComma, $entity, $attr, $bad);
                } catch (ValidationError) {
                    $caught = true;
                }

                $this->assertTrue(
                    $caught,
                    "F4: decimalMark=',' must reject malformed {$attr} '{$bad}' instead of 10x-100x corruption."
                );
            }
        }

        $importDot = $this->createImport(entityManager: $em)
            ->setEntityType('Account')
            ->setParams(Params::create()->withDecimalMark('.'));

        foreach (['12,5', '1,2,3.45', '1 234,567'] as $bad) {
            foreach (['ratio', 'amount', 'count'] as $attr) {
                $caught = false;

                try {
                    $parseValue->invoke($importDot, $entity, $attr, $bad);
                } catch (ValidationError) {
                    $caught = true;
                }

                $this->assertTrue(
                    $caught,
                    "F4: decimalMark='.' must reject malformed {$attr} '{$bad}' instead of silent corruption."
                );
            }
        }

        // Swiss apostrophe thousands separator must remain supported.
        $this->assertSame(1234.56, $parseValue->invoke($importDot, $entity, 'ratio', "1'234.56"));
        $this->assertSame(1234.56, $parseValue->invoke($importComma, $entity, 'ratio', "1'234,56"));
        $this->assertSame(1234, $parseValue->invoke($importDot, $entity, 'count', "1'234"));
        $this->assertSame(1234, $parseValue->invoke($importComma, $entity, 'count', "1'234"));
    }

    public function testF5NonAdminCannotSetCallerIdOrTriggerDeleteFromDbInCreateOrCreateAndUpdate(): void
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('u-regular');
        $user->method('hasId')->willReturn(true);
        $user->method('isPortal')->willReturn(false);
        $user->method('isSystem')->willReturn(false);

        $idAttr = $this->createMock(AttributeDefs::class);
        $idAttr->method('getType')->willReturn(AttributeType::ID);
        $idAttr->method('isNotStorable')->willReturn(false);

        $nameAttr = $this->createMock(AttributeDefs::class);
        $nameAttr->method('getType')->willReturn(AttributeType::VARCHAR);
        $nameAttr->method('isNotStorable')->willReturn(false);

        $entityDefs = $this->createMock(EntityDefs::class);
        $entityDefs->method('hasAttribute')->willReturnCallback(
            static fn (string $a): bool => in_array($a, ['id', 'name'], true)
        );
        $entityDefs->method('getAttribute')->willReturnCallback(
            static fn (string $a): AttributeDefs => $a === 'id' ? $idAttr : $nameAttr
        );
        $entityDefs->method('getFieldList')->willReturn([]);

        $defs = $this->createMock(Defs::class);
        $defs->method('getEntity')->with('Account')->willReturn($entityDefs);

        $scopedQuery = Select::fromRaw(['from' => 'Account']);
        $selectBuilder = $this->createMock(SelectBuilder::class);
        $selectBuilder->method('forUser')->willReturnSelf();
        $selectBuilder->method('from')->willReturnSelf();
        $selectBuilder->method('withAccessControlFilter')->willReturnSelf();
        $selectBuilder->method('build')->willReturn($scopedQuery);

        $selectBuilderFactory = $this->createMock(SelectBuilderFactory::class);
        $selectBuilderFactory->method('create')->willReturn($selectBuilder);

        $rdbSelectBuilder = $this->createMock(RDBSelectBuilder::class);
        $rdbSelectBuilder->method('where')->willReturnSelf();
        $rdbSelectBuilder->method('findOne')->willReturn(null);

        $accountRepo = $this->createMock(RDBRepository::class);
        $accountRepo->method('clone')->willReturn($rdbSelectBuilder);
        $accountRepo->expects($this->never())->method('deleteFromDb');

        $newEntity = $this->createEntityWithDefs('Account', [
            'attributes' => [
                'id' => ['type' => AttributeType::ID],
                'name' => ['type' => AttributeType::VARCHAR],
            ],
        ]);

        $savedEntity = null;
        $em = $this->createMock(EntityManager::class);
        $em->method('getDefs')->willReturn($defs);
        $em->method('getRDBRepository')->with('Account')->willReturn($accountRepo);
        $em->method('getNewEntity')->with('Account')->willReturn($newEntity);
        $em->expects($this->once())->method('saveEntity')->willReturnCallback(
            function (Entity $e) use (&$savedEntity): void {
                $savedEntity = $e;
            }
        );

        $recordService = $this->createMock(RecordService::class);
        $recordService->method('checkIsDuplicate')->willReturn(false);
        $recordServiceContainer = $this->createMock(RecordServiceContainer::class);
        $recordServiceContainer->method('get')->with('Account')->willReturn($recordService);

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('checkAdmin')->with($user)->willReturn(false);
        $aclManager->method('getScopeForbiddenAttributeList')->willReturn([]);
        $aclManager->method('tryCheck')->willReturn(true);
        $aclManager->method('getPermissionLevel')->willReturn(Table::LEVEL_ALL);

        $fieldValidationManager = $this->createMock(FieldValidationManager::class);
        $fieldValidationManager->method('processAll')->willReturn([]);
        $linkCheck = $this->createMock(\Espo\Core\Record\Access\LinkCheck::class);

        $injectableFactory = $this->createMock(InjectableFactory::class);
        $injectableFactory->method('createWithBinding')->willReturnCallback(
            static fn (string $class): object => $class === FieldValidationManager::class
                ? $fieldValidationManager
                : $linkCheck
        );

        $import = $this->createImport(
            aclManager: $aclManager,
            user: $user,
            entityManager: $em,
            recordServiceContainer: $recordServiceContainer,
            injectableFactory: $injectableFactory,
            selectBuilderFactory: $selectBuilderFactory,
        )
            ->setEntityType('Account')
            ->setParams(
                Params::create()
                    ->withAction(Params::ACTION_CREATE_AND_UPDATE)
                    ->withUpdateBy([0])
                    ->withSkipDuplicateChecking()
            );

        $importEntity = $this->createMock(ImportEntity::class);
        $importEntity->method('getId')->willReturn('imp-f5-id');
        $errorIndex = 1;

        $importRow = new ReflectionMethod(Import::class, 'importRow');
        $importRow->invokeArgs($import, [
            ['id', 'name'],
            ['victim-soft-deleted-id', 'Hijack Attempt'],
            1,
            $importEntity,
            &$errorIndex,
        ]);

        $this->assertNotNull($savedEntity);
        $this->assertFalse($savedEntity->hasId(), 'F5: non-admin CREATE_AND_UPDATE must NOT copy caller-supplied ID onto new entity.');

        // ACTION_CREATE processRowItem also refuses explicit ID for non-admin, while allowing admin.
        $createEntity = $this->createEntityWithDefs('Account', [
            'attributes' => ['id' => ['type' => AttributeType::ID]],
        ]);
        $importCreate = $this->createImport(aclManager: $aclManager, user: $user, entityManager: $em)
            ->setEntityType('Account')
            ->setParams(Params::create()->withAction(Params::ACTION_CREATE));

        $processRowItem = new ReflectionMethod(Import::class, 'processRowItem');
        $processRowItem->invoke($importCreate, $createEntity, 'id', 'victim-id', (object) ['id' => 'victim-id'], []);
        $this->assertFalse($createEntity->hasId(), 'F5: non-admin ACTION_CREATE must NOT assign explicit ID.');

        $adminAcl = $this->createMock(AclManager::class);
        $adminAcl->method('checkAdmin')->willReturn(true);
        $adminCreateEntity = $this->createEntityWithDefs('Account', [
            'attributes' => ['id' => ['type' => AttributeType::ID]],
        ]);
        $importAdmin = $this->createImport(aclManager: $adminAcl, user: $user, entityManager: $em)
            ->setEntityType('Account')
            ->setParams(Params::create()->withAction(Params::ACTION_CREATE));
        $processRowItem->invoke($importAdmin, $adminCreateEntity, 'id', 'explicit-admin-id', (object) ['id' => 'explicit-admin-id'], []);
        $this->assertSame('explicit-admin-id', $adminCreateEntity->getId());
    }

    public function testF5HoistsSelectBuilderHandlesPgSqlstate23505PdoLookupErrorAndForeignShadowing(): void
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('u-1');
        $user->method('hasId')->willReturn(true);

        $nameAttr = $this->createMock(AttributeDefs::class);
        $nameAttr->method('getType')->willReturn(AttributeType::VARCHAR);
        $nameAttr->method('isNotStorable')->willReturn(false);

        $foreignAttr = $this->createMock(AttributeDefs::class);
        $foreignAttr->method('getType')->willReturn(AttributeType::FOREIGN);
        $foreignAttr->method('isNotStorable')->willReturn(true);
        $foreignAttr->method('getParam')->willReturnCallback(
            static fn (string $p): mixed => $p === 'relation' ? 'account' : null
        );

        $accountRelation = $this->createMock(RelationDefs::class);
        $accountRelation->method('hasForeignEntityType')->willReturn(true);
        $accountRelation->method('getForeignEntityType')->willReturn('Account');
        $accountRelation->method('getKey')->willReturn('accountId');

        $entityDefs = $this->createMock(EntityDefs::class);
        $entityDefs->method('hasAttribute')->willReturnCallback(
            static fn (string $a): bool => in_array($a, ['name', 'accountName'], true)
        );
        $entityDefs->method('getAttribute')->willReturnCallback(
            static fn (string $a): AttributeDefs => $a === 'accountName' ? $foreignAttr : $nameAttr
        );
        $entityDefs->method('hasRelation')->with('account')->willReturn(true);
        $entityDefs->method('getRelation')->with('account')->willReturn($accountRelation);
        $entityDefs->method('getFieldList')->willReturn([]);

        $defs = $this->createMock(Defs::class);
        $defs->method('getEntity')->with('Contact')->willReturn($entityDefs);

        $scopedQuery = Select::fromRaw(['from' => 'Contact']);
        $selectBuilder = $this->createMock(SelectBuilder::class);
        $selectBuilder->method('forUser')->willReturnSelf();
        $selectBuilder->method('from')->willReturnSelf();
        $selectBuilder->method('withAccessControlFilter')->willReturnSelf();
        $selectBuilder->method('build')->willReturn($scopedQuery);

        // 1. SelectBuilderFactory::create() must be hoisted (invoked ONCE across multiple rows!).
        $selectBuilderFactory = $this->createMock(SelectBuilderFactory::class);
        $selectBuilderFactory->expects($this->once())->method('create')->willReturn($selectBuilder);

        $capturedErrors = [];
        $cloneIdx = 0;

        // Row 1: PDOException during updateBy lookup must be caught cleanly (no batch crash).
        $pdoErrorSb = $this->createMock(RDBSelectBuilder::class);
        $pdoErrorSb->method('where')->willReturnSelf();
        $pdoErrorSb->method('findOne')->willThrowException(new PDOException('invalid input syntax', 0));

        // Row 2: Foreign updateBy shadowing — candidate 1 has unreadable foreign Account, candidate 2 has readable Account.
        $contact1 = $this->createEntityWithDefs('Contact', [
            'attributes' => [
                'id' => ['type' => AttributeType::ID],
                'name' => ['type' => AttributeType::VARCHAR],
                'accountId' => ['type' => AttributeType::FOREIGN_ID],
            ],
        ]);
        $contact1->setMultiple(['id' => 'c-1', 'name' => 'Shadowed', 'accountId' => 'acc-secret']);
        $contact1->setAsNotNew();
        $contact1->setAsFetched();

        $contact2 = $this->createEntityWithDefs('Contact', [
            'attributes' => [
                'id' => ['type' => AttributeType::ID],
                'name' => ['type' => AttributeType::VARCHAR],
                'accountId' => ['type' => AttributeType::FOREIGN_ID],
            ],
        ]);
        $contact2->setMultiple(['id' => 'c-2', 'name' => 'Readable', 'accountId' => 'acc-ok']);
        $contact2->setAsNotNew();
        $contact2->setAsFetched();

        $foreignSb = $this->createMock(RDBSelectBuilder::class);
        $foreignSb->method('where')->willReturnSelf();
        $foreignSb->method('limit')->willReturnSelf();
        $foreignSb->method('find')->willReturn(new EntityCollection([$contact1, $contact2], 'Contact'));
        $foreignSb->method('findOne')->willReturn($contact1);

        $contactRepo = $this->createMock(RDBRepository::class);
        $contactRepo->method('clone')->willReturnCallback(
            function () use (&$cloneIdx, $pdoErrorSb, $foreignSb): RDBSelectBuilder {
                $cloneIdx++;

                return $cloneIdx === 1 ? $pdoErrorSb : $foreignSb;
            }
        );

        $secretAccount = $this->createMock(Entity::class);
        $okAccount = $this->createMock(Entity::class);

        // Save on row 2 throws PostgreSQL unique violation SQLSTATE '23505'.
        $pgEx = new PDOException('SQLSTATE[23505]: Unique violation');
        $codeProp = new \ReflectionProperty(\Exception::class, 'code');
        $codeProp->setValue($pgEx, '23505');

        $em = $this->createMock(EntityManager::class);
        $em->method('getDefs')->willReturn($defs);
        $em->method('getRDBRepository')->with('Contact')->willReturn($contactRepo);
        $em->method('getEntityById')->willReturnCallback(
            static fn (string $t, string $id): ?Entity => match ($id) {
                'acc-secret' => $secretAccount,
                'acc-ok' => $okAccount,
                default => null,
            }
        );
        $em->method('saveEntity')->willThrowException($pgEx);
        $em->method('createEntity')->willReturnCallback(
            function (string $type, array $data) use (&$capturedErrors): Entity {
                if ($type === ImportError::ENTITY_TYPE) {
                    $capturedErrors[] = $data['type'] ?? null;
                }

                return $this->createMock(Entity::class);
            }
        );

        $recordServiceContainer = $this->createMock(RecordServiceContainer::class);
        $recordServiceContainer->method('get')->with('Contact')->willReturn($this->createMock(RecordService::class));

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('getScopeForbiddenAttributeList')->willReturn([]);
        $aclManager->method('tryCheck')->willReturnCallback(
            static fn (User $u, string|Entity $target, ?string $action = null): bool => $target !== $secretAccount
        );
        $aclManager->method('checkEntityEdit')->willReturn(true);
        $aclManager->method('getPermissionLevel')->willReturn(Table::LEVEL_ALL);

        $fieldValidationManager = $this->createMock(FieldValidationManager::class);
        $fieldValidationManager->method('processAll')->willReturn([]);
        $linkCheck = $this->createMock(\Espo\Core\Record\Access\LinkCheck::class);
        $injectableFactory = $this->createMock(InjectableFactory::class);
        $injectableFactory->method('createWithBinding')->willReturnCallback(
            static fn (string $class): object => $class === FieldValidationManager::class
                ? $fieldValidationManager
                : $linkCheck
        );

        $import = $this->createImport(
            aclManager: $aclManager,
            user: $user,
            entityManager: $em,
            recordServiceContainer: $recordServiceContainer,
            injectableFactory: $injectableFactory,
            selectBuilderFactory: $selectBuilderFactory,
        )
            ->setEntityType('Contact')
            ->setParams(
                Params::create()
                    ->withAction(Params::ACTION_UPDATE)
                    ->withUpdateBy([0])
            );

        $importEntity = $this->createMock(ImportEntity::class);
        $importEntity->method('getId')->willReturn('imp-f5-pg');
        $errorIndex = 1;

        $importRow = new ReflectionMethod(Import::class, 'importRow');

        // Row 1: PDO lookup error caught cleanly as row error.
        $res1 = $importRow->invokeArgs($import, [
            ['name'],
            ['Bad'],
            1,
            $importEntity,
            &$errorIndex,
        ]);
        $this->assertSame(['isError' => true], $res1);

        // Row 2: Foreign shadowing bypassed -> matches $contact2 -> saveEntity throws PG 23505 -> TYPE_INTEGRITY_CONSTRAINT_VIOLATION!
        $res2 = $importRow->invokeArgs($import, [
            ['accountName', 'name'],
            ['Acme', 'Updated'],
            2,
            $importEntity,
            &$errorIndex,
        ]);
        $this->assertSame(['isError' => true], $res2);
        $this->assertSame(
            ImportError::TYPE_INTEGRITY_CONSTRAINT_VIOLATION,
            $capturedErrors[1] ?? null,
            'F5: foreign updateBy must find candidate #2 and classify PostgreSQL SQLSTATE 23505 as TYPE_INTEGRITY_CONSTRAINT_VIOLATION.'
        );
    }
}
