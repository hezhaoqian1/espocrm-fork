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

namespace tests\unit\Espo\Core\Record\ConcurrencyControl;

use Espo\Core\Acl;
use Espo\Core\Acl\Table as AclTable;
use Espo\Core\Binding\BindingContainer;
use Espo\Core\Exceptions\ConflictSilent;
use Espo\Core\Exceptions\ForbiddenSilent;
use Espo\Core\InjectableFactory;
use Espo\Core\ORM\Entity as CoreEntity;
use Espo\Core\ORM\EntityManager;
use Espo\Core\ORM\Type\FieldType;
use Espo\Core\Record\Access\LinkCheck;
use Espo\Core\Record\ConcurrencyControl\Optimistic\Result;
use Espo\Core\Record\ConcurrencyControl\OptimisticProcessor;
use Espo\Core\Record\Output\Filter as OutputFilter;
use Espo\Core\Record\Output\FilterProvider as OutputFilterProvider;
use Espo\Core\Record\Service as RecordService;
use Espo\Core\Record\UpdateParams;
use Espo\Core\Utils\FieldUtil;
use Espo\Entities\User;
use Espo\ORM\Defs;
use Espo\ORM\Defs\EntityDefs;
use Espo\ORM\Entity;
use Espo\ORM\EntityFactory;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use ReflectionProperty;
use stdClass;

class OptimisticProcessorTest extends TestCase
{
    private EntityManager&MockObject $entityManager;
    private FieldUtil&MockObject $fieldUtil;
    private Acl&MockObject $acl;
    private OutputFilterProvider&MockObject $outputFilterProvider;

    /** @var array<string, array<string, mixed>> */
    private array $entityDefsRawMap = [];

    protected function setUp(): void
    {
        $this->entityManager = $this->createMock(EntityManager::class);
        $this->fieldUtil = $this->createMock(FieldUtil::class);
        $this->acl = $this->createMock(Acl::class);
        $this->outputFilterProvider = $this->createMock(OutputFilterProvider::class);

        $this->entityDefsRawMap = [
            'Account' => [
                'attributes' => [
                    'id' => ['type' => Entity::ID],
                    'name' => ['type' => Entity::VARCHAR],
                    'sicCode' => ['type' => Entity::VARCHAR],
                    'description' => ['type' => Entity::TEXT],
                    'billingAddressStreet' => ['type' => Entity::VARCHAR],
                    'billingAddressCity' => ['type' => Entity::VARCHAR],
                    'billingAddressState' => ['type' => Entity::VARCHAR],
                    'billingAddressCountry' => ['type' => Entity::VARCHAR],
                    'billingAddressPostalCode' => ['type' => Entity::VARCHAR],
                    'assignedUserId' => ['type' => Entity::FOREIGN_ID],
                    'assignedUserName' => ['type' => Entity::FOREIGN],
                    'parentCode' => ['type' => Entity::FOREIGN],
                    'emailAddress' => ['type' => Entity::VARCHAR],
                    'emailAddressData' => ['type' => Entity::JSON_ARRAY, 'notStorable' => true],
                    'versionNumber' => ['type' => Entity::INT],
                ],
                'fields' => [
                    'name' => ['type' => 'varchar'],
                    'sicCode' => ['type' => 'varchar'],
                    'description' => ['type' => 'text'],
                    'billingAddress' => ['type' => 'address'],
                    'assignedUser' => ['type' => 'link'],
                    'parentCode' => ['type' => FieldType::FOREIGN],
                    'emailAddress' => ['type' => 'email'],
                    'versionNumber' => ['type' => 'int', 'readOnly' => true],
                ],
            ],
            'Case' => [
                'attributes' => [
                    'id' => ['type' => Entity::ID],
                    'name' => ['type' => Entity::VARCHAR],
                    'description' => ['type' => Entity::TEXT],
                    'assignedUserId' => ['type' => Entity::FOREIGN_ID],
                    'assignedUserName' => ['type' => Entity::FOREIGN],
                    'versionNumber' => ['type' => Entity::INT],
                ],
                'fields' => [
                    'name' => ['type' => 'varchar'],
                    'description' => ['type' => 'text'],
                    'assignedUser' => ['type' => 'link'],
                    'versionNumber' => ['type' => 'int', 'readOnly' => true],
                ],
            ],
            'User' => [
                'attributes' => [
                    'id' => ['type' => Entity::ID],
                    'userName' => ['type' => Entity::VARCHAR],
                    'password' => ['type' => Entity::VARCHAR],
                    'apiKey' => ['type' => Entity::VARCHAR],
                    'secretKey' => ['type' => Entity::VARCHAR],
                    'versionNumber' => ['type' => Entity::INT],
                ],
                'fields' => [
                    'userName' => ['type' => 'varchar'],
                    'password' => ['type' => 'password'],
                    'apiKey' => ['type' => 'varchar'],
                    'secretKey' => ['type' => 'varchar'],
                    'versionNumber' => ['type' => 'int', 'readOnly' => true],
                ],
            ],
            'Note' => [
                'attributes' => [
                    'id' => ['type' => Entity::ID],
                    'post' => ['type' => Entity::TEXT],
                    'data' => ['type' => Entity::JSON_OBJECT],
                    'versionNumber' => ['type' => Entity::INT],
                ],
                'fields' => [
                    'post' => ['type' => 'text'],
                    'data' => ['type' => 'jsonObject'],
                    'versionNumber' => ['type' => 'int', 'readOnly' => true],
                ],
            ],
        ];

        $ormDefs = $this->createMock(Defs::class);
        $ormDefs->method('getEntity')->willReturnCallback(
            fn (string $entityType): EntityDefs => EntityDefs::fromRaw(
                $this->entityDefsRawMap[$entityType],
                $entityType
            )
        );

        $entityFactory = $this->createMock(EntityFactory::class);
        $entityFactory->method('create')->willReturnCallback(
            fn (string $entityType): CoreEntity => new CoreEntity(
                $entityType,
                $this->entityDefsRawMap[$entityType],
                $this->entityManager
            )
        );

        $this->entityManager->method('getDefs')->willReturn($ormDefs);
        $this->entityManager->method('getEntityFactory')->willReturn($entityFactory);

        $this->fieldUtil->method('getActualAttributeList')->willReturnCallback(
            function (string $entityType, string $field): array {
                if ($field === 'billingAddress') {
                    return [
                        'billingAddressStreet',
                        'billingAddressCity',
                        'billingAddressState',
                        'billingAddressCountry',
                        'billingAddressPostalCode',
                    ];
                }

                if ($field === 'assignedUser') {
                    return ['assignedUserId'];
                }

                if ($field === 'emailAddress') {
                    return ['emailAddress', 'emailAddressData'];
                }

                return [$field];
            }
        );

        $this->fieldUtil->method('getAttributeList')->willReturnCallback(
            function (string $entityType, string $field): array {
                if ($field === 'billingAddress') {
                    return [
                        'billingAddressStreet',
                        'billingAddressCity',
                        'billingAddressState',
                        'billingAddressCountry',
                        'billingAddressPostalCode',
                    ];
                }

                if ($field === 'assignedUser') {
                    return ['assignedUserId', 'assignedUserName'];
                }

                if ($field === 'emailAddress') {
                    return ['emailAddress', 'emailAddressData'];
                }

                return [$field];
            }
        );

        $this->outputFilterProvider->method('get')->willReturn([]);
    }

    public function testCompositeFieldReadForbiddenSubAttributeIsOmittedFromConflictValues(): void
    {
        $this->acl->method('tryCheck')->willReturn(true);
        $this->acl->method('getScopeForbiddenAttributeList')
            ->with('Account', AclTable::ACTION_READ)
            ->willReturn(['billingAddressStreet']);

        $account = $this->createFetchedEntity('Account', [
            'id' => 'acc-1',
            'billingAddressStreet' => '742 Secret Vault Ln',
            'billingAddressCity' => 'Metropolis',
            'billingAddressState' => null,
            'billingAddressCountry' => null,
            'billingAddressPostalCode' => null,
            'versionNumber' => 5,
        ]);

        // Attacker edits readable billingAddressCity with stale version 1.
        $account->setMultiple(['billingAddressCity' => 'Gotham']);

        $result = $this->createProcessor()->process($account, 1);

        $this->assertNotNull($result);
        $this->assertSame(['billingAddress'], $result->fieldList);
        $this->assertSame(5, $result->versionNumber);
        $this->assertObjectNotHasProperty(
            'billingAddressStreet',
            $result->values,
            'Read-forbidden composite sub-attribute must never leak in 409 conflict values.'
        );
        $this->assertSame('Metropolis', $result->values->billingAddressCity);
        $this->assertNull($result->values->billingAddressState);
    }

    public function testReadForbiddenEditableFieldDoesNotLeakAndHasNoBooleanOracle(): void
    {
        $this->acl->method('tryCheck')->willReturn(true);
        $this->acl->method('getScopeForbiddenAttributeList')
            ->with('Account', AclTable::ACTION_READ)
            ->willReturn(['sicCode']);

        // Wrong guess must trigger a redacted 409 conflict (no silent OCC bypass),
        // never leak sicCode, and match the exact-guess response (no boolean oracle).
        $wrongGuess = $this->createFetchedEntity('Account', [
            'id' => 'acc-1',
            'sicCode' => 'SECRET-SIC-998877',
            'versionNumber' => 5,
        ]);
        $wrongGuess->setMultiple(['sicCode' => 'WRONG-GUESS']);

        $wrongResult = $this->createProcessor()->process($wrongGuess, 1);

        $this->assertNotNull(
            $wrongResult,
            'Stale update to read-forbidden field must return a redacted conflict (preventing silent lost update).'
        );
        $this->assertSame([], $wrongResult->fieldList);
        $this->assertSame([], get_object_vars($wrongResult->values));
        $this->assertSame(5, $wrongResult->versionNumber);

        // Exact guess must produce an identical redacted conflict (zero 409-vs-200 boolean oracle).
        $exactGuess = $this->createFetchedEntity('Account', [
            'id' => 'acc-1',
            'sicCode' => 'SECRET-SIC-998877',
            'versionNumber' => 5,
        ]);
        $exactGuess->setMultiple(['sicCode' => 'SECRET-SIC-998877']);

        $exactResult = $this->createProcessor()->process($exactGuess, 1);

        $this->assertNotNull($exactResult);
        $this->assertSame($wrongResult->fieldList, $exactResult->fieldList);
        $this->assertSame(get_object_vars($wrongResult->values), get_object_vars($exactResult->values));
        $this->assertSame($wrongResult->versionNumber, $exactResult->versionNumber);

        // Submitting only an untouched/unchanged readable field (not sicCode) still auto-merges cleanly.
        $untouchedForbidden = $this->createFetchedEntity('Account', [
            'id' => 'acc-1',
            'name' => 'Acme',
            'sicCode' => 'SECRET-SIC-998877',
            'versionNumber' => 5,
        ]);
        $untouchedForbidden->setMultiple(['name' => 'Acme']);

        $this->assertNull(
            $this->createProcessor()->process($untouchedForbidden, 1, ['name']),
            'Unmodified readable update that did not submit read-forbidden sicCode must still return null.'
        );
    }

    public function testInternalFieldLikePasswordNeverLeaksOrActsAsBooleanOracle(): void
    {
        $this->acl->method('tryCheck')->willReturn(true);
        // GlobalRestriction::TYPE_INTERNAL places User.password in getScopeForbiddenAttributeList(..., ACTION_READ).
        $this->acl->method('getScopeForbiddenAttributeList')
            ->with('User', AclTable::ACTION_READ)
            ->willReturn(['password']);

        $userWrong = $this->createFetchedEntity('User', [
            'id' => 'user-1',
            'userName' => 'admin',
            'password' => '$2y$10$secretHashValue',
            'versionNumber' => 2,
        ]);
        $userWrong->setMultiple(['password' => 'new-plaintext-guess']);

        $wrongResult = $this->createProcessor()->process($userWrong, 1);

        $this->assertNotNull($wrongResult);
        $this->assertSame([], $wrongResult->fieldList);
        $this->assertSame([], get_object_vars($wrongResult->values));
        $this->assertSame(2, $wrongResult->versionNumber);

        $userExact = $this->createFetchedEntity('User', [
            'id' => 'user-1',
            'userName' => 'admin',
            'password' => '$2y$10$secretHashValue',
            'versionNumber' => 2,
        ]);
        $userExact->setMultiple(['password' => '$2y$10$secretHashValue']);

        $exactResult = $this->createProcessor()->process($userExact, 1);

        $this->assertNotNull($exactResult);
        $this->assertSame($wrongResult->fieldList, $exactResult->fieldList);
        $this->assertSame(get_object_vars($wrongResult->values), get_object_vars($exactResult->values));
        $this->assertSame($wrongResult->versionNumber, $exactResult->versionNumber);
    }

    public function testMixedReadableAndForbiddenFieldsOnlyReturnReadableValues(): void
    {
        $this->acl->method('tryCheck')->willReturn(true);
        $this->acl->method('getScopeForbiddenAttributeList')
            ->with('Account', AclTable::ACTION_READ)
            ->willReturn(['sicCode']);

        $account = $this->createFetchedEntity('Account', [
            'id' => 'acc-1',
            'name' => 'Acme Corp',
            'sicCode' => 'SECRET-SIC-998877',
            'versionNumber' => 5,
        ]);
        $account->setMultiple([
            'name' => 'Renamed Corp',
            'sicCode' => 'PROBE-SIC',
        ]);

        $result = $this->createProcessor()->process($account, 1);

        $this->assertNotNull($result);
        $this->assertSame(['name'], $result->fieldList);
        $this->assertSame('Acme Corp', $result->values->name);
        $this->assertObjectNotHasProperty('sicCode', $result->values);
    }

    public function testRecordLevelReadDeniedChecksFetchedSnapshotPreventingOwnershipSpoofing(): void
    {
        $checkedAssignedUserId = null;

        $this->acl->method('tryCheck')->willReturnCallback(
            function (string|Entity $subject, ?string $action) use (&$checkedAssignedUserId): bool {
                if (is_string($subject)) {
                    return true;
                }

                $checkedAssignedUserId = $subject->get('assignedUserId');

                // Simulates read=own for attacker-1: only returns true if record owner is attacker-1.
                return $action === AclTable::ACTION_READ && $checkedAssignedUserId === 'attacker-1';
            }
        );
        $this->acl->method('getScopeForbiddenAttributeList')->willReturn([]);

        $case = $this->createFetchedEntity('Case', [
            'id' => 'case-1',
            'name' => 'CEO Acquisition Plan',
            'description' => 'CONFIDENTIAL-DEAL-42B',
            'assignedUserId' => 'admin-1',
            'assignedUserName' => 'Admin Owner',
            'versionNumber' => 3,
        ]);

        // Service::update() calls setMultiple($data) BEFORE processConcurrencyControl():
        // attacker spoofs assignedUserId to themselves while probing name & description.
        $case->setMultiple([
            'assignedUserId' => 'attacker-1',
            'name' => 'PROBE',
            'description' => 'PROBE',
        ]);

        $result = $this->createProcessor()->process($case, 1);

        $this->assertSame(
            'admin-1',
            $checkedAssignedUserId,
            'Record-level read ACL must be checked against fetched DB snapshot, not caller-mutated entity.'
        );
        $this->assertNotNull(
            $result,
            'User without record-level read access must still hit redacted 409 on stale update (no silent lost update).'
        );
        $this->assertSame([], $result->fieldList);
        $this->assertSame([], get_object_vars($result->values));
        $this->assertSame(3, $result->versionNumber);
    }

    public function testScopeLevelReadDeniedReturnsRedactedConflictWithoutLeakingValues(): void
    {
        $this->acl->expects($this->once())
            ->method('tryCheck')
            ->with('Account', AclTable::ACTION_READ)
            ->willReturn(false);

        $account = $this->createFetchedEntity('Account', [
            'id' => 'acc-1',
            'name' => 'Secret Account',
            'versionNumber' => 5,
        ]);
        $account->setMultiple(['name' => 'Probe']);

        $result = $this->createProcessor()->process($account, 1);

        $this->assertNotNull(
            $result,
            'Scope-level read-denied entity with stale submitted write must return redacted 409, not silently overwrite.'
        );
        $this->assertSame([], $result->fieldList);
        $this->assertSame([], get_object_vars($result->values));
        $this->assertSame(5, $result->versionNumber);
    }

    public function testScopeLevelReadDeniedWithNoSubmittedWritableAttributesReturnsNull(): void
    {
        $this->acl->expects($this->once())
            ->method('tryCheck')
            ->with('Account', AclTable::ACTION_READ)
            ->willReturn(false);

        $account = $this->createFetchedEntity('Account', [
            'id' => 'acc-1',
            'name' => 'Secret Account',
            'versionNumber' => 5,
        ]);

        $this->assertNull($this->createProcessor()->process($account, 1, []));
    }

    public function testOutputFilterClearedAttributeReturnsRedactedConflictWithoutLeakOrOracle(): void
    {
        $this->acl->method('tryCheck')->willReturn(true);
        $this->acl->method('getScopeForbiddenAttributeList')->willReturn([]);

        $apiKeyClearingFilter = new class implements OutputFilter {
            public function filter(Entity $entity): void
            {
                $entity->clear('apiKey');
                $entity->clear('secretKey');
            }
        };

        $filterProvider = $this->createMock(OutputFilterProvider::class);
        $filterProvider->method('get')->with('User')->willReturn([$apiKeyClearingFilter]);

        $userWrong = $this->createFetchedEntity('User', [
            'id' => 'api-user-1',
            'userName' => 'bot',
            'apiKey' => 'REAL-API-KEY-123',
            'secretKey' => 'REAL-SECRET-KEY-456',
            'versionNumber' => 4,
        ]);
        $userWrong->setMultiple(['apiKey' => 'WRONG-KEY']);

        $processor = new OptimisticProcessor(
            $this->entityManager,
            $this->fieldUtil,
            $this->acl,
            $filterProvider,
        );

        $wrongResult = $processor->process($userWrong, 1);

        $this->assertNotNull(
            $wrongResult,
            'Stale update to Output\\Filter-cleared attribute must return redacted 409 instead of silently overwriting.'
        );
        $this->assertSame([], $wrongResult->fieldList);
        $this->assertSame([], get_object_vars($wrongResult->values));
        $this->assertSame(4, $wrongResult->versionNumber);

        $userExact = $this->createFetchedEntity('User', [
            'id' => 'api-user-1',
            'userName' => 'bot',
            'apiKey' => 'REAL-API-KEY-123',
            'secretKey' => 'REAL-SECRET-KEY-456',
            'versionNumber' => 4,
        ]);
        $userExact->setMultiple(['apiKey' => 'REAL-API-KEY-123']);

        $exactResult = $processor->process($userExact, 1);

        $this->assertNotNull($exactResult);
        $this->assertSame($wrongResult->fieldList, $exactResult->fieldList);
        $this->assertSame(get_object_vars($wrongResult->values), get_object_vars($exactResult->values));
        $this->assertSame($wrongResult->versionNumber, $exactResult->versionNumber);
    }

    public function testOutputFilterRedactedAttributeReturnsRedactedValueWithoutOracle(): void
    {
        $this->acl->method('tryCheck')->willReturn(true);
        $this->acl->method('getScopeForbiddenAttributeList')->willReturn([]);

        $redactingFilter = new class implements OutputFilter {
            public function filter(Entity $entity): void
            {
                $data = $entity->get('data');

                if ($data instanceof stdClass) {
                    $redacted = clone $data;
                    unset($redacted->secretField);
                    $entity->set('data', $redacted);
                }
            }
        };

        $filterProvider = $this->createMock(OutputFilterProvider::class);
        $filterProvider->method('get')->with('Note')->willReturn([$redactingFilter]);

        $processor = new OptimisticProcessor(
            $this->entityManager,
            $this->fieldUtil,
            $this->acl,
            $filterProvider,
        );

        // Submitting the redacted value must NOT differ from filtered snapshot (no oracle on secretField).
        $noteSameVisible = $this->createFetchedEntity('Note', [
            'id' => 'note-1',
            'data' => (object) ['publicField' => 'ok', 'secretField' => 'TOP-SECRET'],
            'versionNumber' => 2,
        ]);
        $noteSameVisible->setMultiple(['data' => (object) ['publicField' => 'ok']]);

        $this->assertNull($processor->process($noteSameVisible, 1));

        // Submitting a genuinely different publicField triggers 409 with ONLY the redacted data.
        $noteDifferentVisible = $this->createFetchedEntity('Note', [
            'id' => 'note-1',
            'data' => (object) ['publicField' => 'ok', 'secretField' => 'TOP-SECRET'],
            'versionNumber' => 2,
        ]);
        $noteDifferentVisible->setMultiple(['data' => (object) ['publicField' => 'changed']]);

        $result = $processor->process($noteDifferentVisible, 1);

        $this->assertNotNull($result);
        $this->assertSame(['data'], $result->fieldList);
        $this->assertSame('ok', $result->values->data->publicField);
        $this->assertObjectNotHasProperty('secretField', $result->values->data);
    }

    public function testRedactingOutputFilterDoesNotCauseFalseConflictOnLoaderPopulatedUntouchedField(): void
    {
        $this->acl->method('tryCheck')->willReturn(true);
        $this->acl->method('getScopeForbiddenAttributeList')->willReturn([]);

        $maskingFilter = new class implements OutputFilter {
            public function filter(Entity $entity): void
            {
                if ($entity->has('emailAddressData')) {
                    $entity->set('emailAddressData', [
                        (object) ['emailAddress' => '***@example.com', 'primary' => true],
                    ]);
                }
            }
        };

        $filterProvider = $this->createMock(OutputFilterProvider::class);
        $filterProvider->method('get')->with('Account')->willReturn([$maskingFilter]);

        $account = $this->createFetchedEntity('Account', [
            'id' => 'acc-loader-1',
            'description' => 'Unchanged',
            'emailAddress' => 'ceo@example.com',
            'versionNumber' => 5,
        ]);

        // Simulates EmailAddress\Loader::process() calling set() + setFetched(), polluting writtenMap!
        $loadedData = [(object) ['emailAddress' => 'ceo@example.com', 'primary' => true]];
        $account->set('emailAddressData', $loadedData);
        $account->setFetched('emailAddressData', $loadedData);

        // User only submitted unchanged description (did NOT submit emailAddressData).
        $account->setMultiple(['description' => 'Unchanged']);

        $processor = new OptimisticProcessor(
            $this->entityManager,
            $this->fieldUtil,
            $this->acl,
            $filterProvider,
        );

        $this->assertNull(
            $processor->process($account, 1, ['description']),
            'Loader-populated untouched emailAddressData must not trigger a false 409 conflict when an Output\\Filter transforms it.'
        );
    }

    public function testLegitimateReadableConflictPreservesNullAndNotActualAttributesAndMatchingVersionReturnsNull(): void
    {
        $this->acl->method('tryCheck')->willReturn(true);
        $this->acl->method('getScopeForbiddenAttributeList')->willReturn([]);

        $account = $this->createFetchedEntity('Account', [
            'id' => 'acc-1',
            'description' => null,
            'assignedUserId' => 'user-2',
            'assignedUserName' => 'Bob',
            'versionNumber' => 5,
        ]);
        $account->setMultiple([
            'description' => 'Updated',
            'assignedUserId' => 'user-3',
        ]);

        // Matching version -> no conflict.
        $this->assertNull($this->createProcessor()->process($account, 5));

        // Stale version -> full readable conflict preserved (including null and assignedUserName).
        $result = $this->createProcessor()->process($account, 4);

        $this->assertNotNull($result);
        $this->assertSame(['description', 'assignedUser'], $result->fieldList);
        $this->assertSame(5, $result->versionNumber);
        $this->assertTrue(property_exists($result->values, 'description'));
        $this->assertNull($result->values->description);
        $this->assertSame('user-2', $result->values->assignedUserId);
        $this->assertSame('Bob', $result->values->assignedUserName);
    }

    public function testRecordServiceBindsUserAndAclForOptimisticProcessorAndOutputFilterProvider(): void
    {
        $boundUser = $this->createMock(User::class);
        $boundAcl = $this->createMock(Acl::class);
        $injectableFactory = $this->createMock(InjectableFactory::class);

        $mockProcessor = $this->createMock(OptimisticProcessor::class);
        $mockProcessor->expects($this->once())
            ->method('process')
            ->with($this->isInstanceOf(Entity::class), 1, ['name'])
            ->willReturn(new Result(['name'], (object) ['name' => 'Old'], 5));

        $mockFilterProvider = $this->createMock(OutputFilterProvider::class);
        $mockFilterProvider->expects($this->once())
            ->method('get')
            ->with('Account')
            ->willReturn([]);

        $injectableFactory->expects($this->never())->method('create');
        $injectableFactory->expects($this->exactly(2))
            ->method('createWithBinding')
            ->willReturnCallback(
                function (string $className, BindingContainer $binding) use ($mockProcessor, $mockFilterProvider, $boundUser, $boundAcl): object {
                    $this->assertTrue($binding->hasByInterface(User::class));
                    $this->assertTrue($binding->hasByInterface(Acl::class));
                    $this->assertSame($boundUser, $binding->getByInterface(User::class)->getValue());
                    $this->assertSame($boundAcl, $binding->getByInterface(Acl::class)->getValue());

                    if ($className === OptimisticProcessor::class) {
                        return $mockProcessor;
                    }

                    if ($className === OutputFilterProvider::class) {
                        return $mockFilterProvider;
                    }

                    $this->fail("Unexpected class instantiated: $className");
                }
            );

        /** @var RecordService<Entity> $service */
        $service = (new \ReflectionClass(RecordService::class))->newInstanceWithoutConstructor();
        (new ReflectionProperty(RecordService::class, 'entityType'))->setValue($service, 'Account');
        (new ReflectionProperty(RecordService::class, 'user'))->setValue($service, $boundUser);
        (new ReflectionProperty(RecordService::class, 'acl'))->setValue($service, $boundAcl);
        (new ReflectionProperty(RecordService::class, 'injectableFactory'))->setValue($service, $injectableFactory);

        $entity = $this->createFetchedEntity('Account', ['id' => 'acc-1', 'name' => 'Old', 'versionNumber' => 5]);

        $ccMethod = new ReflectionMethod(RecordService::class, 'processConcurrencyControl');

        try {
            $ccMethod->invoke($service, $entity, 1, (object) ['name' => 'New']);
            $this->fail('Expected ConflictSilent to be thrown.');
        } catch (ConflictSilent) {
            $this->addToAssertionCount(1);
        }

        $filterMethod = new ReflectionMethod(RecordService::class, 'getOutputFilterList');
        $this->assertSame([], $filterMethod->invoke($service));
    }

    public function testForeignFieldWithoutReadOnlyFlagIsIgnoredByOptimisticProcessor(): void
    {
        $this->acl->method('tryCheck')->willReturn(true);
        $this->acl->method('getScopeForbiddenAttributeList')->willReturn([]);

        // parentCode is type: foreign WITHOUT readOnly: true (like PipelineStage.entityType).
        // Even if sanitizeInputForeign() wrote parentCode into $data (and thus $writtenAttributeList),
        // OptimisticProcessor must ignore FieldType::FOREIGN and not leak or trigger 409.
        $account = $this->createFetchedEntity('Account', [
            'id' => 'acc-foreign',
            'parentCode' => 'SECRET-PARENT-CODE',
            'versionNumber' => 5,
        ]);
        $account->setMultiple(['parentCode' => 'OTHER-PARENT-CODE']);

        $result = $this->createProcessor()->process($account, 1, ['parentCode']);

        $this->assertNull($result, 'FieldType::FOREIGN must never trigger OCC 409 even without explicit readOnly: true.');
    }

    public function testServiceUpdateRunsLinkCheckBeforeOptimisticConcurrencyControl(): void
    {
        $account = $this->createFetchedEntity('Account', [
            'id' => 'acc-order',
            'name' => 'Old Name',
            'assignedUserId' => 'u-1',
            'versionNumber' => 5,
        ]);

        $linkCheck = $this->createMock(LinkCheck::class);
        $linkCheck->expects($this->once())
            ->method('processFields')
            ->willThrowException(new ForbiddenSilent('Unauthorized foreign link'));

        $injectableFactory = $this->createMock(InjectableFactory::class);
        // Critical: OptimisticProcessor must NOT even be instantiated/run before LinkCheck rejects unauthorized link!
        $injectableFactory->expects($this->never())->method('createWithBinding');

        $acl = $this->createMock(Acl::class);
        $acl->method('check')->willReturn(true);

        $service = $this->getMockBuilder(RecordService::class)
            ->disableOriginalConstructor()
            ->onlyMethods([
                'filterUpdateInput',
                'sanitizeInput',
                'getEntity',
                'filterInputReadOnlySaved',
                'processValidation',
                'processAssignmentCheck',
            ])
            ->getMock();

        (new ReflectionProperty(RecordService::class, 'entityType'))->setValue($service, 'Account');
        (new ReflectionProperty(RecordService::class, 'acl'))->setValue($service, $acl);
        (new ReflectionProperty(RecordService::class, 'user'))->setValue($service, $this->createMock(User::class));
        (new ReflectionProperty(RecordService::class, 'injectableFactory'))->setValue($service, $injectableFactory);
        (new ReflectionProperty(RecordService::class, 'getEntityBeforeUpdate'))->setValue($service, true);
        (new ReflectionProperty(RecordService::class, 'linkCheck'))->setValue($service, $linkCheck);
        (new ReflectionProperty(RecordService::class, 'recordHookManager'))->setValue(
            $service,
            $this->createMock(\Espo\Core\Record\HookManager::class)
        );

        $service->method('getEntity')->with('acc-order')->willReturn($account);

        $this->expectException(ForbiddenSilent::class);
        $this->expectExceptionMessage('Unauthorized foreign link');

        $service->update(
            'acc-order',
            (object) ['name' => 'Probe', 'assignedUserId' => 'secret-user'],
            UpdateParams::create()->withVersionNumber(1)
        );
    }

    private function createProcessor(): OptimisticProcessor
    {
        return new OptimisticProcessor(
            $this->entityManager,
            $this->fieldUtil,
            $this->acl,
            $this->outputFilterProvider,
        );
    }

    /**
     * @param array<string, mixed> $values
     */
    private function createFetchedEntity(string $entityType, array $values): CoreEntity
    {
        $entity = new CoreEntity($entityType, $this->entityDefsRawMap[$entityType], $this->entityManager);
        $entity->setMultiple($values);
        $entity->setAsFetched();

        return $entity;
    }
}
