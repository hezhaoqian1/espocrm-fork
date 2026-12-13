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

namespace tests\unit\Espo\Tools\ActionHistory;

use Espo\Core\Acl;
use Espo\Core\Acl\Exceptions\NotImplemented;
use Espo\Core\Acl\Table;
use Espo\Core\Api\Request;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\FieldProcessing\ListLoadProcessor;
use Espo\Core\ORM\Entity as CoreEntity;
use Espo\Core\ORM\EntityManager;
use Espo\Core\ORM\Type\FieldType;
use Espo\Core\Record\Collection as RecordCollection;
use Espo\Core\Utils\Config\ApplicationConfig;
use Espo\Core\Utils\Metadata;
use Espo\Entities\ActionHistoryRecord;
use Espo\Entities\Email;
use Espo\Entities\PhoneNumber;
use Espo\Entities\User;
use Espo\ORM\Defs;
use Espo\ORM\Defs\EntityDefs;
use Espo\ORM\Entity;
use Espo\ORM\EntityCollection;
use Espo\ORM\Name\Attribute;
use Espo\ORM\Repository\RDBRepository;
use Espo\ORM\Repository\RDBSelectBuilder;
use Espo\Repositories\EmailAddress as EmailAddressInternalRepository;
use Espo\Repositories\PhoneNumber as PhoneNumberInternalRepository;
use Espo\Tools\ActionHistory\Service as ActionHistoryService;
use Espo\Tools\Email\AddressService;
use Espo\Tools\EmailAddress\Api\GetSearch;
use Espo\Tools\EmailAddress\EntityLookup as EmailAddressEntityLookup;
use Espo\Tools\EmailAddress\Repository as EmailAddressToolRepository;
use Espo\Tools\PhoneNumber\EntityLookup as PhoneNumberEntityLookup;
use Espo\Tools\PhoneNumber\Repository as PhoneNumberToolRepository;
use PHPUnit\Framework\TestCase;

class LastViewedAndLookupSecurityTest extends TestCase
{
    private function makeHistoryRow(string $targetType, string $targetId, int $number = 1): ActionHistoryRecord
    {
        $defs = [
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'targetType' => ['type' => Entity::VARCHAR],
                'targetId' => ['type' => Entity::FOREIGN_ID],
                'targetName' => ['type' => Entity::VARCHAR],
                'number' => ['type' => Entity::INT],
                'createdAt' => ['type' => Entity::DATETIME],
            ],
            'relations' => [],
        ];

        $row = new ActionHistoryRecord(ActionHistoryRecord::ENTITY_TYPE, $defs);
        $row->setMultiple([
            'targetType' => $targetType,
            'targetId' => $targetId,
            'number' => $number,
            'createdAt' => '2026-12-12 10:00:00',
        ]);

        return $row;
    }

    private function makeTargetEntity(string $entityType, string $id, string $name): CoreEntity
    {
        $defs = [
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'name' => ['type' => Entity::VARCHAR],
            ],
            'relations' => [],
        ];

        $entity = new CoreEntity($entityType, $defs);
        $entity->setMultiple(['id' => $id, 'name' => $name]);

        return $entity;
    }

    private function makeUser(string $id = 'user-1'): User
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn($id);

        return $user;
    }

    /**
     * @param array<string, array<string, Entity>> $targetsByType
     * @param list<string> $skipRebuildTypes
     * @param int $batchFetchCallCount
     */
    private function makeTargetRdbEntityManager(
        RDBRepository $historyRepo,
        array $targetsByType,
        array $skipRebuildTypes = [],
        int &$batchFetchCallCount = 0,
    ): EntityManager {
        $reposByType = [];

        foreach ($targetsByType as $type => $entitiesById) {
            $repo = $this->createMock(RDBRepository::class);
            $repo->method('where')->willReturnCallback(
                function (array $where) use ($type, $entitiesById, &$batchFetchCallCount): RDBSelectBuilder {
                    $ids = $where[Attribute::ID] ?? [];
                    $sb = $this->createMock(RDBSelectBuilder::class);
                    $sb->method('find')->willReturnCallback(
                        static function () use ($type, $entitiesById, $ids, &$batchFetchCallCount): EntityCollection {
                            $batchFetchCallCount++;
                            $found = [];

                            foreach ((array) $ids as $id) {
                                if (is_string($id) && isset($entitiesById[$id])) {
                                    $found[] = $entitiesById[$id];
                                }
                            }

                            return new EntityCollection($found, $type);
                        }
                    );

                    return $sb;
                }
            );
            $reposByType[$type] = $repo;
        }

        $defs = $this->createMock(Defs::class);
        $defs->method('tryGetEntity')->willReturnCallback(
            function (string $type) use ($skipRebuildTypes): ?EntityDefs {
                if (!in_array($type, $skipRebuildTypes, true)) {
                    return null;
                }

                $entityDefs = $this->createMock(EntityDefs::class);
                $entityDefs->method('getParam')->willReturnCallback(
                    static fn (string $param): mixed => $param === 'skipRebuild' ? true : null
                );

                return $entityDefs;
            }
        );

        $em = $this->createMock(EntityManager::class);
        $em->method('getRDBRepositoryByClass')->with(ActionHistoryRecord::class)->willReturn($historyRepo);
        $em->method('hasRepository')->willReturnCallback(
            static fn (string $type): bool => isset($reposByType[$type]) || in_array($type, $skipRebuildTypes, true)
        );
        $em->method('getRepository')->willReturnCallback(
            function (string $type) use ($reposByType): RDBRepository {
                return $reposByType[$type] ?? $this->createMock(RDBRepository::class);
            }
        );
        $em->method('getRDBRepository')->willReturnCallback(
            function (string $type) use ($reposByType): RDBRepository {
                return $reposByType[$type] ?? $this->createMock(RDBRepository::class);
            }
        );
        $em->method('getDefs')->willReturn($defs);
        $em->expects($this->never())->method('getEntityById');

        return $em;
    }

    public function testLastViewedExcludesNoReadAndDisabledScopesAndSkipsDbWhenEmpty(): void
    {
        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')->willReturnCallback(static function (mixed $key): mixed {
            if ($key === 'scopes') {
                return [
                    'Account' => ['object' => true],
                    'Opportunity' => ['object' => true],
                    'DisabledObj' => ['object' => true, 'disabled' => true],
                    'CustomNoAcl' => ['lastViewed' => true],
                ];
            }

            return null;
        });

        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')->willReturnCallback(static function (string $scope, ?string $action = null): bool {
            if ($scope === 'CustomNoAcl') {
                throw new NotImplemented();
            }

            return false;
        });

        $em = $this->createMock(EntityManager::class);
        $em->expects($this->never())->method('getRDBRepositoryByClass');

        $processor = $this->createMock(ListLoadProcessor::class);
        $service = new ActionHistoryService($metadata, $em, $this->makeUser(), $processor, $acl);

        $result = $service->getLastViewed(10, 0);

        $this->assertCount(0, $result->getCollection());
        $this->assertSame(RecordCollection::TOTAL_HAS_NO_MORE, $result->getTotal());
    }

    public function testLastViewedBatchFetchesFiltersRevokedDeletedNotImplementedSkipRebuildAndClearsForbiddenNames(): void
    {
        $capturedTargetTypes = null;
        $capturedOrder = null;

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')->willReturnCallback(static function (mixed $key): mixed {
            if ($key === 'scopes') {
                return [
                    'Account' => ['object' => true],
                    'Contact' => ['object' => true],
                    'Lead' => ['object' => true],
                    'CustomScope' => ['lastViewed' => true],
                    'VirtualScope' => ['lastViewed' => true],
                    'Opportunity' => ['object' => true],
                    'DisabledScope' => ['object' => true, 'disabled' => true],
                ];
            }

            if ($key === ['entityDefs', 'Contact', 'fields', 'name', 'type']) {
                return FieldType::PERSON_NAME;
            }

            return null;
        });

        $accAllowed = $this->makeTargetEntity('Account', 'acc-ok', 'Allowed Account');
        $accRevoked = $this->makeTargetEntity('Account', 'acc-revoked', 'CONFIDENTIAL M&A');
        $leadNoName = $this->makeTargetEntity('Lead', 'lead-noname', 'Hidden Lead Name');
        $contactNoLastName = $this->makeTargetEntity('Contact', 'con-nolast', 'Jane SecretLast');
        $customNoEntityAcl = $this->makeTargetEntity('CustomScope', 'cs-1', 'Custom Entity');

        $rows = [
            $this->makeHistoryRow('Account', 'acc-ok', 7),
            $this->makeHistoryRow('Account', 'acc-revoked', 6),
            $this->makeHistoryRow('Account', 'acc-deleted', 5),
            $this->makeHistoryRow('Lead', 'lead-noname', 4),
            $this->makeHistoryRow('Contact', 'con-nolast', 3),
            $this->makeHistoryRow('CustomScope', 'cs-1', 2),
            $this->makeHistoryRow('VirtualScope', 'vs-1', 1),
        ];

        $selectBuilder = $this->createMock(RDBSelectBuilder::class);
        $selectBuilder->method('order')->willReturnCallback(
            static function (mixed $order) use (&$capturedOrder, $selectBuilder): RDBSelectBuilder {
                $capturedOrder = $order;

                return $selectBuilder;
            }
        );
        $selectBuilder->method('select')->willReturnSelf();
        $selectBuilder->method('group')->willReturnSelf();
        $selectBuilder->method('limit')->willReturnSelf();
        $selectBuilder->method('find')->willReturn(new EntityCollection($rows, ActionHistoryRecord::ENTITY_TYPE));

        $historyRepo = $this->createMock(RDBRepository::class);
        $historyRepo->method('where')->willReturnCallback(
            static function (array $where) use (&$capturedTargetTypes, $selectBuilder): RDBSelectBuilder {
                if (isset($where['targetType'])) {
                    $capturedTargetTypes = array_values($where['targetType']);
                }

                return $selectBuilder;
            }
        );

        $batchFetchCallCount = 0;
        $em = $this->makeTargetRdbEntityManager(
            $historyRepo,
            [
                'Account' => [
                    'acc-ok' => $accAllowed,
                    'acc-revoked' => $accRevoked,
                ],
                'Lead' => [
                    'lead-noname' => $leadNoName,
                ],
                'Contact' => [
                    'con-nolast' => $contactNoLastName,
                ],
                'CustomScope' => [
                    'cs-1' => $customNoEntityAcl,
                ],
            ],
            skipRebuildTypes: ['VirtualScope'],
            batchFetchCallCount: $batchFetchCallCount,
        );

        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')->willReturnCallback(
            static fn (string $scope, ?string $action = null): bool =>
                in_array($scope, ['Account', 'Contact', 'Lead', 'CustomScope', 'VirtualScope'], true) &&
                $action === Table::ACTION_READ
        );
        $acl->method('checkEntityRead')->willReturnCallback(
            static function (Entity $e): bool {
                if ($e->getEntityType() === 'CustomScope') {
                    throw new NotImplemented('No entity-level checker.');
                }

                return $e->getId() !== 'acc-revoked';
            }
        );
        $acl->method('checkField')->willReturnCallback(
            static fn (string $scope, string $field, ?string $action = null): bool => match ("{$scope}.{$field}") {
                'Lead.name', 'Contact.lastName' => false,
                default => true,
            }
        );
        $acl->method('getScopeForbiddenFieldList')->willReturnCallback(
            static fn (string $scope): array => match ($scope) {
                'Lead' => ['name'],
                'Contact' => ['lastName'],
                default => [],
            }
        );
        $acl->method('getScopeForbiddenAttributeList')->willReturn([]);

        // With ACL active, ListLoadProcessor must NOT be invoked (avoids 2N redundant LinkParent/TargetLoader DB queries).
        $processor = $this->createMock(ListLoadProcessor::class);
        $processor->expects($this->never())->method('process');

        $service = new ActionHistoryService($metadata, $em, $this->makeUser(), $processor, $acl);
        $result = $service->getLastViewed(10, 0);

        $this->assertSame(['Account', 'Contact', 'Lead', 'CustomScope', 'VirtualScope'], $capturedTargetTypes);
        $this->assertSame(
            [['MAX:createdAt', 'DESC'], ['MAX:number', 'DESC']],
            $capturedOrder,
            'Multi-round scan must include MAX:number DESC tie-breaker for deterministic pagination.'
        );
        $this->assertSame(
            4,
            $batchFetchCallCount,
            'Targets must be batch-fetched once per queryable entity type (4 types: Account/Lead/Contact/CustomScope; VirtualScope skipped).'
        );

        $items = [...$result->getCollection()];
        $this->assertCount(3, $items, 'Revoked, deleted, NotImplemented, and skipRebuild targets must be excluded.');

        $this->assertSame('acc-ok', $items[0]->get('targetId'));
        $this->assertSame('Allowed Account', $items[0]->get('targetName'));

        $this->assertSame('lead-noname', $items[1]->get('targetId'));
        $this->assertNull($items[1]->get('targetName'), 'Non-personName entity with forbidden name field must clear targetName.');

        $this->assertSame('con-nolast', $items[2]->get('targetId'));
        $this->assertNull($items[2]->get('targetName'), 'personName entity with forbidden lastName must clear targetName.');
    }

    public function testLastViewedPreservesAccurateOffsetAndHasMoreAcrossRevokedRows(): void
    {
        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')->willReturnCallback(static fn (mixed $k): mixed => $k === 'scopes' ? ['Account' => ['object' => true]] : null);

        $allRows = [
            $this->makeHistoryRow('Account', 'rev-1', 6),
            $this->makeHistoryRow('Account', 'ok-1', 5),
            $this->makeHistoryRow('Account', 'rev-2', 4),
            $this->makeHistoryRow('Account', 'ok-2', 3),
            $this->makeHistoryRow('Account', 'ok-3', 2),
            $this->makeHistoryRow('Account', 'ok-4', 1),
        ];

        $capturedOffset = 0;
        $capturedLimit = 0;

        $selectBuilder = $this->createMock(RDBSelectBuilder::class);
        $selectBuilder->method('order')->willReturnSelf();
        $selectBuilder->method('select')->willReturnSelf();
        $selectBuilder->method('group')->willReturnSelf();
        $selectBuilder->method('limit')->willReturnCallback(
            static function (?int $offset, ?int $limit) use (&$capturedOffset, &$capturedLimit, $selectBuilder): RDBSelectBuilder {
                $capturedOffset = $offset ?? 0;
                $capturedLimit = $limit ?? 0;

                return $selectBuilder;
            }
        );
        $selectBuilder->method('find')->willReturnCallback(
            static function () use ($allRows, &$capturedOffset, &$capturedLimit): EntityCollection {
                $slice = array_slice($allRows, $capturedOffset, $capturedLimit);

                return new EntityCollection($slice, ActionHistoryRecord::ENTITY_TYPE);
            }
        );

        $historyRepo = $this->createMock(RDBRepository::class);
        $historyRepo->method('where')->willReturn($selectBuilder);

        $targets = [];

        foreach (['rev-1', 'ok-1', 'rev-2', 'ok-2', 'ok-3', 'ok-4'] as $id) {
            $targets[$id] = $this->makeTargetEntity('Account', $id, $id);
        }

        $em = $this->makeTargetRdbEntityManager($historyRepo, ['Account' => $targets]);

        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')->willReturn(true);
        $acl->method('checkEntityRead')->willReturnCallback(
            static fn (Entity $e): bool => str_starts_with($e->getId(), 'ok-')
        );
        $acl->method('checkField')->willReturn(true);
        $acl->method('getScopeForbiddenFieldList')->willReturn([]);
        $acl->method('getScopeForbiddenAttributeList')->willReturn([]);

        $processor = $this->createMock(ListLoadProcessor::class);

        $service = new ActionHistoryService($metadata, $em, $this->makeUser(), $processor, $acl);
        $result = $service->getLastViewed(2, 1);

        $ids = array_map(static fn (Entity $e): string => (string) $e->get('targetId'), [...$result->getCollection()]);
        $this->assertSame(['ok-2', 'ok-3'], $ids);
        $this->assertSame(RecordCollection::TOTAL_HAS_MORE, $result->getTotal());
    }

    public function testLastViewedSupportsDeepPaginationWithoutReturningEmpty(): void
    {
        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')->willReturnCallback(
            static fn (mixed $k): mixed => $k === 'scopes' ? ['Account' => ['object' => true]] : null
        );

        $deepRows = [
            $this->makeHistoryRow('Account', 'deep-1', 3),
            $this->makeHistoryRow('Account', 'deep-2', 2),
            $this->makeHistoryRow('Account', 'deep-3', 1),
        ];

        $capturedOffsets = [];

        $selectBuilder = $this->createMock(RDBSelectBuilder::class);
        $selectBuilder->method('order')->willReturnSelf();
        $selectBuilder->method('select')->willReturnSelf();
        $selectBuilder->method('group')->willReturnSelf();
        $selectBuilder->method('limit')->willReturnCallback(
            static function (?int $offset, ?int $limit) use (&$capturedOffsets, $selectBuilder): RDBSelectBuilder {
                $capturedOffsets[] = $offset ?? 0;

                return $selectBuilder;
            }
        );
        $selectBuilder->method('find')->willReturn(new EntityCollection($deepRows, ActionHistoryRecord::ENTITY_TYPE));

        $historyRepo = $this->createMock(RDBRepository::class);
        $historyRepo->method('where')->willReturn($selectBuilder);

        $em = $this->makeTargetRdbEntityManager($historyRepo, [
            'Account' => [
                'deep-1' => $this->makeTargetEntity('Account', 'deep-1', 'Deep 1'),
                'deep-2' => $this->makeTargetEntity('Account', 'deep-2', 'Deep 2'),
                'deep-3' => $this->makeTargetEntity('Account', 'deep-3', 'Deep 3'),
            ],
        ]);

        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')->willReturn(true);
        $acl->method('checkEntityRead')->willReturn(true);
        $acl->method('checkField')->willReturn(true);
        $acl->method('getScopeForbiddenFieldList')->willReturn([]);
        $acl->method('getScopeForbiddenAttributeList')->willReturn([]);

        $processor = $this->createMock(ListLoadProcessor::class);
        $service = new ActionHistoryService($metadata, $em, $this->makeUser(), $processor, $acl);

        $result = $service->getLastViewed(2, 300);

        $this->assertSame([300], $capturedOffsets, 'Deep pagination must start at DB offset instead of scanning from 0.');
        $ids = array_map(static fn (Entity $e): string => (string) $e->get('targetId'), [...$result->getCollection()]);
        $this->assertSame(['deep-1', 'deep-2'], $ids);
        $this->assertSame(RecordCollection::TOTAL_HAS_MORE, $result->getTotal());
    }

    public function testLastViewedRejectsNegativeOrOverflowPaginationParams(): void
    {
        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')->willReturn(['Account' => ['object' => true]]);

        $em = $this->createMock(EntityManager::class);
        $processor = $this->createMock(ListLoadProcessor::class);
        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')->willReturn(true);

        $service = new ActionHistoryService($metadata, $em, $this->makeUser(), $processor, $acl);

        $badCases = [
            [-1, 0],
            [1001, 0],
            [PHP_INT_MAX, 0],
            [5, -1],
            [200, PHP_INT_MAX],
            [200, PHP_INT_MAX - 1007],
        ];

        foreach ($badCases as [$maxSize, $offset]) {
            try {
                $service->getLastViewed($maxSize, $offset);
                $this->fail("Expected BadRequest for maxSize={$maxSize}, offset={$offset}.");
            } catch (BadRequest) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testEmailAddressEntityLookupFindOneReturnsOrderedResultWithoutDuplicateQuery(): void
    {
        $expectedContact = $this->makeTargetEntity('Contact', 'c-1', 'Alice');

        $internalRepo = $this->createMock(EmailAddressInternalRepository::class);
        $internalRepo->expects($this->once())
            ->method('getEntityByAddress')
            ->with('alice@example.com', null, ['Contact', 'Lead'])
            ->willReturn($expectedContact);

        $em = $this->createMock(EntityManager::class);
        $em->method('getRDBRepository')->willReturn($internalRepo);

        $lookup = new EmailAddressEntityLookup(
            $this->createMock(EmailAddressToolRepository::class),
            $em
        );

        $actual = $lookup->findOne('alice@example.com', ['Contact', 'Lead']);

        $this->assertSame($expectedContact, $actual);
    }

    public function testPhoneNumberEntityLookupFindOneReturnsOrderedResultWithoutDuplicateQuery(): void
    {
        $expectedLead = $this->makeTargetEntity('Lead', 'l-1', 'Lead One');

        $phoneEntity = new PhoneNumber(PhoneNumber::ENTITY_TYPE, [
            'attributes' => ['id' => ['type' => Entity::ID]],
            'relations' => [],
        ]);
        $phoneEntity->set('id', 'pn-1');

        $toolRepo = $this->createMock(PhoneNumberToolRepository::class);
        $toolRepo->method('getByNumber')->with('+15550100')->willReturn($phoneEntity);

        $internalRepo = $this->createMock(PhoneNumberInternalRepository::class);
        $internalRepo->expects($this->once())
            ->method('getEntityByPhoneNumberId')
            ->with('pn-1', null, ['Lead', 'Contact'])
            ->willReturn($expectedLead);

        $em = $this->createMock(EntityManager::class);
        $em->method('getRDBRepository')->willReturn($internalRepo);

        $lookup = new PhoneNumberEntityLookup($toolRepo, $em);

        $actual = $lookup->findOne('+15550100', ['Lead', 'Contact']);

        $this->assertSame($expectedLead, $actual);
    }

    public function testEmailAddressGetSearchClampsMaxSizeTrimsEntityTypeAndHandlesUnknownScope(): void
    {
        $capturedAddressBookLimits = [];
        $capturedEntitySearches = [];

        $addressService = $this->createMock(AddressService::class);
        $addressService->method('searchInAddressBook')->willReturnCallback(
            static function (string $q, int $limit) use (&$capturedAddressBookLimits): array {
                $capturedAddressBookLimits[] = $limit;

                return [];
            }
        );
        $addressService->method('searchInEntityType')->willReturnCallback(
            static function (string $entityType, string $q, int $limit) use (&$capturedEntitySearches): array {
                $capturedEntitySearches[] = [$entityType, $q, $limit];

                return [];
            }
        );

        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')->willReturnCallback(static function (string $scope, ?string $action = null): bool {
            if ($scope === 'NotAnEntity') {
                throw new NotImplemented();
            }

            return in_array($scope, [Email::ENTITY_TYPE, 'Contact'], true);
        });

        $appConfigHigh = $this->createMock(ApplicationConfig::class);
        $appConfigHigh->method('getRecordsPerPage')->willReturn(200);

        $actionHigh = new GetSearch($addressService, $acl, $appConfigHigh);

        // 1. Negative maxSize + whitespace-only entityType -> falls back to address book with capped limit 50.
        $reqNeg = $this->createMock(Request::class);
        $reqNeg->method('getQueryParam')->willReturnCallback(static fn (string $k): ?string => match ($k) {
            'q' => 'alice',
            'maxSize' => '-10',
            'entityType' => '   ',
            default => null,
        });
        $actionHigh->process($reqNeg);

        // 2. Excess maxSize (> 50) caps fallback at 50 even when recordsPerPage is 200.
        $reqHigh = $this->createMock(Request::class);
        $reqHigh->method('getQueryParam')->willReturnCallback(static fn (string $k): ?string => match ($k) {
            'q' => 'alice',
            'maxSize' => '999',
            default => null,
        });
        $actionHigh->process($reqHigh);

        // 3. Padded valid entityType is trimmed before ACL check & searchInEntityType.
        $reqPadded = $this->createMock(Request::class);
        $reqPadded->method('getQueryParam')->willReturnCallback(static fn (string $k): ?string => match ($k) {
            'q' => '  bob  ',
            'entityType' => '  Contact  ',
            'maxSize' => '15',
            default => null,
        });
        $actionHigh->process($reqPadded);

        // 4. Non-positive recordsPerPage (<= 0) falls back to minimum 1 (never 0 or negative).
        $appConfigZero = $this->createMock(ApplicationConfig::class);
        $appConfigZero->method('getRecordsPerPage')->willReturn(0);
        $actionZero = new GetSearch($addressService, $acl, $appConfigZero);

        $reqZeroFallback = $this->createMock(Request::class);
        $reqZeroFallback->method('getQueryParam')->willReturnCallback(static fn (string $k): ?string => match ($k) {
            'q' => 'alice',
            'maxSize' => '0',
            default => null,
        });
        $actionZero->process($reqZeroFallback);

        $this->assertSame([50, 50, 1], $capturedAddressBookLimits);
        $this->assertSame([['Contact', 'bob', 15]], $capturedEntitySearches);

        // 5. Unknown entityType throwing NotImplemented from checkScope must return 403 Forbidden (not 500).
        $reqBadScope = $this->createMock(Request::class);
        $reqBadScope->method('getQueryParam')->willReturnCallback(static fn (string $k): ?string => match ($k) {
            'q' => 'alice',
            'entityType' => 'NotAnEntity',
            default => null,
        });

        $this->expectException(Forbidden::class);
        $actionHigh->process($reqBadScope);
    }
}
