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

namespace tests\unit\Espo\Modules\Crm\Tools\Meeting;

use Espo\Core\Acl;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\HookManager;
use Espo\Core\Utils\Metadata;
use Espo\Entities\User;
use Espo\Modules\Crm\Entities\Call;
use Espo\Modules\Crm\Entities\Meeting;
use Espo\Modules\Crm\Tools\Meeting\Service;
use Espo\ORM\Entity;
use Espo\ORM\EntityCollection;
use Espo\ORM\EntityManager;
use Espo\ORM\Name\Attribute;
use Espo\ORM\Repository\RDBRepository;
use Espo\ORM\Repository\RDBSelectBuilder;
use Espo\ORM\Type\AttributeType;
use PHPUnit\Framework\TestCase;

class ServiceTest extends TestCase
{
    public function testMassSetHeldBatchesSelectQueriesAndPreservesOrderAclAndHooks(): void
    {
        $entities = [
            'm1' => $this->createMeetingEntity('m1', Meeting::STATUS_PLANNED),
            'm2' => $this->createMeetingEntity('m2', Meeting::STATUS_PLANNED),
            'm4' => $this->createMeetingEntity('m4', Meeting::STATUS_HELD),
            '0' => $this->createMeetingEntity('0', Meeting::STATUS_NOT_HELD),
        ];

        $batchQueries = [];
        $saved = [];

        $service = $this->createServiceHarness(
            entitiesById: $entities,
            editableIds: ['m1', 'm4', '0'],
            batchQueries: $batchQueries,
            saved: $saved,
        );

        $service->massSetHeld(Meeting::ENTITY_TYPE, ['m1', 'm2', 'm3-missing', 'm4', '0', '', 'm1']);

        // Exactly 1 batch SELECT with deduplicated non-empty IDs (including '0').
        $this->assertCount(1, $batchQueries);
        $this->assertSame(Meeting::ENTITY_TYPE, $batchQueries[0]['entityType']);
        $this->assertSame(['m1', 'm2', 'm3-missing', 'm4', '0'], $batchQueries[0]['ids']);

        // Exact input order preserved; m2 (ACL denied) untouched; m4 (already Held) still saved for hooks; duplicate m1 saved twice.
        $this->assertSame(
            [
                ['id' => 'm1', 'status' => Meeting::STATUS_HELD],
                ['id' => 'm4', 'status' => Meeting::STATUS_HELD],
                ['id' => '0', 'status' => Meeting::STATUS_HELD],
                ['id' => 'm1', 'status' => Meeting::STATUS_HELD],
            ],
            $saved,
        );

        // ACL-denied m2 status must NOT be mutated.
        $this->assertSame(Meeting::STATUS_PLANNED, $entities['m2']->get(Meeting::FIELD_STATUS));
    }

    public function testMassSetNotHeldWorksForCallEntityType(): void
    {
        $entities = [
            'c1' => $this->createCallEntity('c1', Call::STATUS_PLANNED),
            'c2' => $this->createCallEntity('c2', Call::STATUS_HELD),
        ];

        $batchQueries = [];
        $saved = [];

        $service = $this->createServiceHarness(
            entitiesById: $entities,
            editableIds: ['c1', 'c2'],
            batchQueries: $batchQueries,
            saved: $saved,
        );

        $service->massSetNotHeld(Call::ENTITY_TYPE, ['c1', 'c2']);

        $this->assertCount(1, $batchQueries);
        $this->assertSame(Call::ENTITY_TYPE, $batchQueries[0]['entityType']);
        $this->assertSame(['c1', 'c2'], $batchQueries[0]['ids']);
        $this->assertSame(
            [
                ['id' => 'c1', 'status' => Call::STATUS_NOT_HELD],
                ['id' => 'c2', 'status' => Call::STATUS_NOT_HELD],
            ],
            $saved,
        );
    }

    public function testMassSetChunksAt200AndShortCircuitsEmptyIds(): void
    {
        $entities = [];
        $ids = [];

        for ($i = 1; $i <= 450; $i++) {
            $id = "m{$i}";
            $ids[] = $id;
            $entities[$id] = $this->createMeetingEntity($id, Meeting::STATUS_PLANNED);
        }

        $batchQueries = [];
        $saved = [];

        $service = $this->createServiceHarness(
            entitiesById: $entities,
            editableIds: $ids,
            batchQueries: $batchQueries,
            saved: $saved,
        );

        // Empty array issues 0 queries.
        $service->massSetHeld(Meeting::ENTITY_TYPE, []);
        $service->massSetNotHeld(Meeting::ENTITY_TYPE, ['']);
        $this->assertCount(0, $batchQueries);
        $this->assertCount(0, $saved);

        // 450 IDs -> 3 chunks (200 + 200 + 50).
        $service->massSetHeld(Meeting::ENTITY_TYPE, $ids);

        $this->assertCount(3, $batchQueries);
        $this->assertCount(200, $batchQueries[0]['ids']);
        $this->assertCount(200, $batchQueries[1]['ids']);
        $this->assertCount(50, $batchQueries[2]['ids']);
        $this->assertCount(450, $saved);
        $this->assertSame('m1', $saved[0]['id']);
        $this->assertSame('m450', $saved[449]['id']);
    }

    public function testMassSetThrowsForbiddenWhenScopeEditDeniedEvenWithEmptyIds(): void
    {
        $batchQueries = [];
        $saved = [];

        $service = $this->createServiceHarness(
            entitiesById: [],
            editableIds: [],
            batchQueries: $batchQueries,
            saved: $saved,
            scopeEditAllowed: false,
        );

        try {
            $service->massSetHeld(Meeting::ENTITY_TYPE, []);
            $this->fail('Expected Forbidden when scope edit denied.');
        } catch (Forbidden) {
            $this->assertCount(0, $batchQueries);
        }

        $this->expectException(Forbidden::class);
        $service->massSetNotHeld(Meeting::ENTITY_TYPE, ['m1']);
    }

    public function testMassSetThrowsForbiddenWithExactMessageWhenStatusFieldEditDenied(): void
    {
        $batchQueries = [];
        $saved = [];

        $service = $this->createServiceHarness(
            entitiesById: [],
            editableIds: [],
            batchQueries: $batchQueries,
            saved: $saved,
            scopeEditAllowed: true,
            statusFieldEditAllowed: false,
        );

        try {
            $service->massSetHeld(Meeting::ENTITY_TYPE, ['m1']);
            $this->fail('Expected Forbidden when status field edit denied.');
        } catch (Forbidden $e) {
            $this->assertSame("No edit access to 'status' field.", $e->getMessage());
            $this->assertCount(0, $batchQueries);
        }

        try {
            $service->massSetNotHeld(Call::ENTITY_TYPE, []);
            $this->fail('Expected Forbidden when status field edit denied on empty IDs.');
        } catch (Forbidden $e) {
            $this->assertSame("No edit access to 'status' field.", $e->getMessage());
            $this->assertCount(0, $batchQueries);
        }
    }

    public function testMassSetIgnoresNonStringIdsWithoutCollidingWithZeroId(): void
    {
        $entitiesById = [
            '0' => $this->createMeetingEntity('0', Meeting::STATUS_PLANNED),
            'm1' => $this->createMeetingEntity('m1', Meeting::STATUS_PLANNED),
        ];

        $batchQueries = [];
        $saved = [];

        $service = $this->createServiceHarness(
            entitiesById: $entitiesById,
            editableIds: ['0', 'm1'],
            batchQueries: $batchQueries,
            saved: $saved,
        );

        /** @var mixed $rawIds */
        $rawIds = [null, 0, false, 123, 1.5, [], (object) [], '', '0', 'm1'];
        /** @var string[] $rawIds */
        $service->massSetHeld(Meeting::ENTITY_TYPE, $rawIds);

        $this->assertCount(1, $batchQueries);
        $this->assertSame(['0', 'm1'], $batchQueries[0]['ids']);
        $this->assertSame(
            [
                ['id' => '0', 'status' => Meeting::STATUS_HELD],
                ['id' => 'm1', 'status' => Meeting::STATUS_HELD],
            ],
            $saved,
        );
    }

    public function testMassSetStatusHandlesMariaDbCiPadSpaceAndPreservesPgCsIsolation(): void
    {
        // Case A: MariaDB CI/PAD-SPACE — batch IN(['M1', 'm2 ']) returns Meeting('m1') and Meeting('m2').
        // Must resolve via DB-native getEntityById() fallback and update/save both instead of dropping!
        $m1 = $this->createMeetingEntity('m1', Meeting::STATUS_PLANNED);
        $m2 = $this->createMeetingEntity('m2', Meeting::STATUS_PLANNED);
        $savedCi = [];
        $getByIdCallsCi = [];

        $aclCi = $this->createMock(Acl::class);
        $aclCi->method('checkScope')->willReturn(true);
        $aclCi->method('checkField')->willReturn(true);
        $aclCi->method('checkEntityEdit')->willReturn(true);

        $emCi = $this->createMock(EntityManager::class);
        $emCi->method('getRDBRepository')->willReturnCallback(function () use ($m1, $m2): RDBRepository {
            $builder = $this->createMock(RDBSelectBuilder::class);
            $builder->method('find')->willReturn(new EntityCollection([$m1, $m2]));

            $repo = $this->createMock(RDBRepository::class);
            $repo->method('where')->willReturn($builder);

            return $repo;
        });
        $emCi->method('getEntityById')->willReturnCallback(
            static function (string $entityType, string $id) use ($m1, $m2, &$getByIdCallsCi): ?Entity {
                $getByIdCallsCi[] = [$entityType, $id];

                return match ($id) {
                    'M1' => $m1,
                    'm2 ' => $m2,
                    default => null,
                };
            }
        );
        $emCi->method('saveEntity')->willReturnCallback(static function (Entity $e) use (&$savedCi): void {
            $savedCi[] = ['id' => $e->getId(), 'status' => $e->get(Meeting::FIELD_STATUS)];
        });

        $serviceCi = new Service(
            $this->createMock(User::class),
            $emCi,
            $this->createMock(HookManager::class),
            $aclCi,
            $this->createMock(Metadata::class),
        );
        $serviceCi->massSetHeld(Meeting::ENTITY_TYPE, ['M1', 'm2 ']);

        $this->assertSame(
            [
                ['id' => 'm1', 'status' => Meeting::STATUS_HELD],
                ['id' => 'm2', 'status' => Meeting::STATUS_HELD],
            ],
            $savedCi,
        );
        $this->assertSame([[Meeting::ENTITY_TYPE, 'M1'], [Meeting::ENTITY_TYPE, 'm2 ']], $getByIdCallsCi);

        // Case B: PostgreSQL CS — ['m1', 'M1'] where DB only has 'm1' and getEntityById('M1') returns null.
        // Only 'm1' is saved once; 'M1' is NOT cross-matched to 'm1'.
        $m1Pg = $this->createMeetingEntity('m1', Meeting::STATUS_PLANNED);
        $savedPg = [];
        $getByIdCallsPg = [];

        $emPg = $this->createMock(EntityManager::class);
        $emPg->method('getRDBRepository')->willReturnCallback(function () use ($m1Pg): RDBRepository {
            $builder = $this->createMock(RDBSelectBuilder::class);
            $builder->method('find')->willReturn(new EntityCollection([$m1Pg]));

            $repo = $this->createMock(RDBRepository::class);
            $repo->method('where')->willReturn($builder);

            return $repo;
        });
        $emPg->method('getEntityById')->willReturnCallback(
            static function (string $entityType, string $id) use (&$getByIdCallsPg): ?Entity {
                $getByIdCallsPg[] = [$entityType, $id];

                return null;
            }
        );
        $emPg->method('saveEntity')->willReturnCallback(static function (Entity $e) use (&$savedPg): void {
            $savedPg[] = ['id' => $e->getId(), 'status' => $e->get(Meeting::FIELD_STATUS)];
        });

        $servicePg = new Service(
            $this->createMock(User::class),
            $emPg,
            $this->createMock(HookManager::class),
            $aclCi,
            $this->createMock(Metadata::class),
        );
        $servicePg->massSetHeld(Meeting::ENTITY_TYPE, ['m1', 'M1']);

        $this->assertSame([['id' => 'm1', 'status' => Meeting::STATUS_HELD]], $savedPg);
        $this->assertSame([[Meeting::ENTITY_TYPE, 'M1']], $getByIdCallsPg);
    }

    /**
     * @param array<string, Entity> $entitiesById
     * @param string[] $editableIds
     * @param array<int, array{entityType: string, ids: string[]}> $batchQueries
     * @param array<int, array{id: string, status: ?string}> $saved
     */
    private function createServiceHarness(
        array $entitiesById,
        array $editableIds,
        array &$batchQueries,
        array &$saved,
        bool $scopeEditAllowed = true,
        bool $statusFieldEditAllowed = true,
    ): Service {
        $editableMap = array_fill_keys($editableIds, true);

        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')->willReturn($scopeEditAllowed);
        $acl->method('checkField')->willReturn($statusFieldEditAllowed);
        $acl->method('checkEntityEdit')->willReturnCallback(
            static fn (Entity $entity): bool => isset($editableMap[$entity->getId()])
        );

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->expects($this->never())->method('getEntityById');

        $entityManager->method('getRDBRepository')->willReturnCallback(
            function (string $entityType) use ($entitiesById, &$batchQueries): RDBRepository {
                $repo = $this->createMock(RDBRepository::class);
                $repo->method('where')->willReturnCallback(
                    function (array $where) use ($entityType, $entitiesById, &$batchQueries): RDBSelectBuilder {
                        $builder = $this->createMock(RDBSelectBuilder::class);
                        $builder->method('find')->willReturnCallback(
                            static function () use ($entityType, $where, $entitiesById, &$batchQueries): EntityCollection {
                                $ids = $where[Attribute::ID] ?? [];
                                $batchQueries[] = [
                                    'entityType' => $entityType,
                                    'ids' => $ids,
                                ];

                                $found = [];

                                foreach ($ids as $id) {
                                    if (isset($entitiesById[$id])) {
                                        $found[] = $entitiesById[$id];
                                    }
                                }

                                return new EntityCollection($found);
                            }
                        );

                        return $builder;
                    }
                );

                return $repo;
            }
        );

        $entityManager->method('saveEntity')->willReturnCallback(
            static function (Entity $entity) use (&$saved): void {
                $saved[] = [
                    'id' => $entity->getId(),
                    'status' => $entity->get(Meeting::FIELD_STATUS),
                ];
            }
        );

        return new Service(
            $this->createMock(User::class),
            $entityManager,
            $this->createMock(HookManager::class),
            $acl,
            $this->createMock(Metadata::class),
        );
    }

    private function createMeetingEntity(string $id, string $status): Meeting
    {
        $entity = new Meeting(Meeting::ENTITY_TYPE, [
            'attributes' => [
                'id' => ['type' => AttributeType::ID],
                'status' => ['type' => AttributeType::VARCHAR],
            ],
        ]);
        $entity->set(Attribute::ID, $id);
        $entity->set(Meeting::FIELD_STATUS, $status);
        $entity->setAsFetched();

        return $entity;
    }

    private function createCallEntity(string $id, string $status): Call
    {
        $entity = new Call(Call::ENTITY_TYPE, [
            'attributes' => [
                'id' => ['type' => AttributeType::ID],
                'status' => ['type' => AttributeType::VARCHAR],
            ],
        ]);
        $entity->set(Attribute::ID, $id);
        $entity->set(Meeting::FIELD_STATUS, $status);
        $entity->setAsFetched();

        return $entity;
    }
}
