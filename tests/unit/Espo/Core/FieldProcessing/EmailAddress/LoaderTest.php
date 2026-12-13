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

namespace tests\unit\Espo\Core\FieldProcessing\EmailAddress;

use Espo\Core\FieldProcessing\BatchLoader;
use Espo\Core\FieldProcessing\EmailAddress\Loader;
use Espo\Core\FieldProcessing\Loader\Params;
use Espo\Core\ORM\Entity as CoreEntity;
use Espo\Core\ORM\EntityManager;
use Espo\Core\ORM\Type\FieldType;
use Espo\ORM\Defs as OrmDefs;
use Espo\ORM\Defs\EntityDefs;
use Espo\ORM\Repository\Repository;
use Espo\ORM\Type\AttributeType;
use Espo\Repositories\EmailAddress as EmailAddressRepository;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class LoaderTest extends TestCase
{
    /** @var array<string, EntityDefs> */
    private array $defsMap = [];
    /** @var OrmDefs&MockObject */
    private OrmDefs $ormDefs;
    /** @var EntityManager&MockObject */
    private EntityManager $entityManager;
    private Loader $loader;

    protected function setUp(): void
    {
        $this->defsMap = [
            'Contact' => EntityDefs::fromRaw([
                'fields' => [
                    'emailAddress' => ['type' => FieldType::EMAIL],
                ],
                'attributes' => [
                    'id' => ['type' => AttributeType::ID],
                    'emailAddressData' => ['type' => AttributeType::JSON_ARRAY, 'notStorable' => true],
                ],
            ], 'Contact'),
            'Account' => EntityDefs::fromRaw([
                'fields' => [
                    'emailAddress' => ['type' => FieldType::EMAIL],
                ],
                'attributes' => [
                    'id' => ['type' => AttributeType::ID],
                    'emailAddressData' => ['type' => AttributeType::JSON_ARRAY, 'notStorable' => true],
                ],
            ], 'Account'),
            'Task' => EntityDefs::fromRaw([
                'fields' => [
                    'name' => ['type' => FieldType::VARCHAR],
                ],
                'attributes' => [
                    'id' => ['type' => AttributeType::ID],
                ],
            ], 'Task'),
            'Note' => EntityDefs::fromRaw([
                'fields' => [
                    'emailAddress' => ['type' => FieldType::VARCHAR],
                ],
                'attributes' => [
                    'id' => ['type' => AttributeType::ID],
                    'emailAddressData' => ['type' => AttributeType::JSON_ARRAY, 'notStorable' => true],
                ],
            ], 'Note'),
        ];

        $this->ormDefs = $this->createMock(OrmDefs::class);
        $this->ormDefs
            ->method('hasEntity')
            ->willReturnCallback(fn (string $type): bool => isset($this->defsMap[$type]));
        $this->ormDefs
            ->method('getEntity')
            ->willReturnCallback(fn (string $type): EntityDefs => $this->defsMap[$type]);

        $this->entityManager = $this->createMock(EntityManager::class);
        $this->loader = new Loader($this->ormDefs, $this->entityManager);
    }

    private function createEntity(string $entityType, mixed $id = null): CoreEntity
    {
        $entity = new CoreEntity($entityType, [
            'attributes' => [
                'id' => ['type' => AttributeType::ID],
                'emailAddressData' => ['type' => AttributeType::JSON_ARRAY, 'notStorable' => true],
            ],
        ]);

        if ($id !== null) {
            $entity->set('id', $id);
            $entity->setAsNotNew();
            $entity->setAsFetched();
        }

        return $entity;
    }

    public function testImplementsBatchLoader(): void
    {
        $this->assertInstanceOf(BatchLoader::class, $this->loader);
    }

    public function testProcessSingleEntityParity(): void
    {
        $contact = $this->createEntity('Contact', 'c1');
        $expected = [
            (object) [
                'emailAddress' => 'alice@example.com',
                'lower' => 'alice@example.com',
                'primary' => true,
                'optOut' => false,
                'invalid' => false,
            ],
        ];

        $repo = $this->createMock(EmailAddressRepository::class);
        $repo->expects($this->once())
            ->method('getEmailAddressData')
            ->with($contact)
            ->willReturn($expected);

        $this->entityManager
            ->expects($this->once())
            ->method('getRepository')
            ->with('EmailAddress')
            ->willReturn($repo);

        $this->loader->process($contact, Params::create());

        $this->assertEquals($expected, $contact->get('emailAddressData'));
        $this->assertEquals($expected, $contact->getFetched('emailAddressData'));
    }

    public function testProcessBatchEmptyListDoesNotQuery(): void
    {
        $this->entityManager->expects($this->never())->method('getRepository');

        $this->loader->processBatch([], Params::create());
    }

    public function testProcessBatchGroupsByEntityTypeDeduplicatesAndSetsFetched(): void
    {
        $c1 = $this->createEntity('Contact', 'c1');
        $c1Dup = $this->createEntity('Contact', 'c1');
        $c2 = $this->createEntity('Contact', 'c2');
        $a1 = $this->createEntity('Account', 'a1');
        $task = $this->createEntity('Task', 't1');
        $note = $this->createEntity('Note', 'n1');

        $itemC1 = (object) [
            'emailAddress' => 'Alice@Example.com',
            'lower' => 'alice@example.com',
            'primary' => true,
            'optOut' => false,
            'invalid' => false,
        ];
        $itemA1 = (object) [
            'emailAddress' => 'info@acme.test',
            'lower' => 'info@acme.test',
            'primary' => true,
            'optOut' => true,
            'invalid' => false,
        ];

        /** @var array<string, list<string[]>> $calls */
        $calls = [];

        $repo = $this->createMock(EmailAddressRepository::class);
        $repo->expects($this->never())->method('getEmailAddressData');
        $repo->expects($this->exactly(2))
            ->method('getEmailAddressDataByEntityIdList')
            ->willReturnCallback(function (string $entityType, array $ids) use (&$calls, $itemC1, $itemA1): array {
                $calls[$entityType][] = $ids;

                if ($entityType === 'Contact') {
                    return ['c1' => [$itemC1]];
                }

                if ($entityType === 'Account') {
                    return ['a1' => [$itemA1]];
                }

                return [];
            });

        $this->entityManager
            ->method('getRepository')
            ->with('EmailAddress')
            ->willReturn($repo);

        $this->loader->processBatch([$c1, $c1Dup, $c2, $a1, $task, $note], Params::create());

        $this->assertSame([['c1', 'c2']], $calls['Contact']);
        $this->assertSame([['a1']], $calls['Account']);
        $this->assertArrayNotHasKey('Task', $calls);
        $this->assertArrayNotHasKey('Note', $calls);

        $this->assertEquals([$itemC1], $c1->get('emailAddressData'));
        $this->assertEquals([$itemC1], $c1->getFetched('emailAddressData'));
        $this->assertEquals([$itemC1], $c1Dup->get('emailAddressData'));
        $this->assertNotSame($c1->get('emailAddressData')[0], $c1Dup->get('emailAddressData')[0]);

        $this->assertSame([], $c2->get('emailAddressData'));
        $this->assertSame([], $c2->getFetched('emailAddressData'));

        $this->assertEquals([$itemA1], $a1->get('emailAddressData'));
        $this->assertEquals([$itemA1], $a1->getFetched('emailAddressData'));

        $this->assertFalse($task->has('emailAddressData'));
        $this->assertFalse($note->has('emailAddressData'));
    }

    public function testProcessBatchPreservesNumericStringIdsZeroLeadingZerosAndHandlesMissingIds(): void
    {
        $cZero = $this->createEntity('Contact', '0');
        $cLeading = $this->createEntity('Contact', '01');
        $cOne = $this->createEntity('Contact', '1');
        $cNoId = $this->createEntity('Contact', null);
        $cEmpty = $this->createEntity('Contact', '');

        $itemZero = (object) [
            'emailAddress' => 'zero@example.com',
            'lower' => 'zero@example.com',
            'primary' => true,
            'optOut' => false,
            'invalid' => false,
        ];
        $itemLeading = (object) [
            'emailAddress' => '01@example.com',
            'lower' => '01@example.com',
            'primary' => true,
            'optOut' => false,
            'invalid' => false,
        ];
        $itemOne = (object) [
            'emailAddress' => '1@example.com',
            'lower' => '1@example.com',
            'primary' => true,
            'optOut' => false,
            'invalid' => false,
        ];

        $capturedIds = [];

        $repo = $this->createMock(EmailAddressRepository::class);
        $repo->expects($this->once())
            ->method('getEmailAddressDataByEntityIdList')
            ->willReturnCallback(function (string $type, array $ids) use (
                &$capturedIds,
                $itemZero,
                $itemLeading,
                $itemOne,
            ): array {
                $capturedIds = $ids;

                return [
                    '0' => [$itemZero],
                    '01' => [$itemLeading],
                    '1' => [$itemOne],
                ];
            });

        $this->entityManager->method('getRepository')->with('EmailAddress')->willReturn($repo);

        $this->loader->processBatch([$cZero, $cLeading, $cOne, $cNoId, $cEmpty], Params::create());

        $this->assertSame(['0', '01', '1'], $capturedIds);
        $this->assertEquals([$itemZero], $cZero->get('emailAddressData'));
        $this->assertEquals([$itemLeading], $cLeading->get('emailAddressData'));
        $this->assertEquals([$itemOne], $cOne->get('emailAddressData'));

        // Missing ID matches process(): empty array + fetched, no DB query
        $this->assertSame([], $cNoId->get('emailAddressData'));
        $this->assertSame([], $cNoId->getFetched('emailAddressData'));
        // Invalid empty string ID skipped without querying DB
        $this->assertFalse($cEmpty->has('emailAddressData'));
    }

    public function testProcessBatchChunksAt500Ids(): void
    {
        $entities = [];

        for ($i = 1; $i <= 505; $i++) {
            $entities[] = $this->createEntity('Contact', 'c' . $i);
        }

        $chunkSizes = [];

        $repo = $this->createMock(EmailAddressRepository::class);
        $repo->expects($this->exactly(2))
            ->method('getEmailAddressDataByEntityIdList')
            ->willReturnCallback(function (string $type, array $ids) use (&$chunkSizes): array {
                $chunkSizes[] = count($ids);

                return [];
            });

        $this->entityManager->method('getRepository')->with('EmailAddress')->willReturn($repo);

        $this->loader->processBatch($entities, Params::create());

        $this->assertSame([500, 5], $chunkSizes);
    }

    public function testProcessBatchHandlesMariaDbCaseInsensitiveMatchAndPreservesPgCaseSensitivity(): void
    {
        // Case 1: MariaDB CI-collation returns 'abc1' for entity 'AbC1'
        $ciEntity = $this->createEntity('Contact', 'AbC1');
        $ciItem = (object) [
            'emailAddress' => 'ci@example.com',
            'lower' => 'ci@example.com',
            'primary' => true,
            'optOut' => false,
            'invalid' => false,
        ];

        $repo1 = $this->createMock(EmailAddressRepository::class);
        $repo1->expects($this->once())
            ->method('getEmailAddressDataByEntityIdList')
            ->willReturn(['abc1' => [$ciItem]]);

        $em1 = $this->createMock(EntityManager::class);
        $em1->method('getRepository')->with('EmailAddress')->willReturn($repo1);

        (new Loader($this->ormDefs, $em1))->processBatch([$ciEntity], Params::create());
        $this->assertEquals([$ciItem], $ciEntity->get('emailAddressData'));

        // Case 2: PostgreSQL case-sensitive batch with BOTH 'AbC1' and 'abc1' -> no cross-contamination
        $upper = $this->createEntity('Contact', 'AbC1');
        $lower = $this->createEntity('Contact', 'abc1');

        $repo2 = $this->createMock(EmailAddressRepository::class);
        $repo2->expects($this->once())
            ->method('getEmailAddressDataByEntityIdList')
            ->willReturn(['abc1' => [$ciItem]]);

        $em2 = $this->createMock(EntityManager::class);
        $em2->method('getRepository')->with('EmailAddress')->willReturn($repo2);

        (new Loader($this->ormDefs, $em2))->processBatch([$upper, $lower], Params::create());
        $this->assertSame([], $upper->get('emailAddressData'));
        $this->assertEquals([$ciItem], $lower->get('emailAddressData'));
    }

    public function testProcessBatchResolvesCaseInsensitiveRowsPerChunkWithoutCrossChunkPollution(): void
    {
        $firstChunkEntity = $this->createEntity('Contact', 'AbC1');
        $entities = [$firstChunkEntity];

        for ($i = 1; $i <= 499; $i++) {
            $entities[] = $this->createEntity('Contact', 'pad_' . $i);
        }

        $secondChunkEntity = $this->createEntity('Contact', 'abc1');
        $entities[] = $secondChunkEntity;

        $ciItem = (object) [
            'emailAddress' => 'chunk1@example.com',
            'lower' => 'chunk1@example.com',
            'primary' => true,
            'optOut' => false,
            'invalid' => false,
        ];

        $callIndex = 0;

        $repo = $this->createMock(EmailAddressRepository::class);
        $repo->expects($this->exactly(2))
            ->method('getEmailAddressDataByEntityIdList')
            ->willReturnCallback(function () use (&$callIndex, $ciItem): array {
                $callIndex++;

                // Chunk 1 queries 'AbC1' (not 'abc1'); MariaDB CI returns 'abc1' -> must match 'AbC1' in chunk 1,
                // NOT bleed into 'abc1' in chunk 2!
                if ($callIndex === 1) {
                    return ['abc1' => [$ciItem]];
                }

                return [];
            });

        $this->entityManager->method('getRepository')->with('EmailAddress')->willReturn($repo);

        $this->loader->processBatch($entities, Params::create());

        $this->assertEquals([$ciItem], $firstChunkEntity->get('emailAddressData'));
        $this->assertSame([], $secondChunkEntity->get('emailAddressData'));
    }

    public function testProcessBatchFallsBackToPerEntityWhenCustomRepository(): void
    {
        $c1 = $this->createEntity('Contact', 'c1');
        $c2 = $this->createEntity('Contact', 'c2');

        $customRepo = new class () implements Repository {
            /** @var string[] */
            public array $calledIds = [];

            /** @return array<int, \stdClass> */
            public function getEmailAddressData(\Espo\ORM\Entity $entity): array
            {
                $this->calledIds[] = $entity->getId();

                return [
                    (object) [
                        'emailAddress' => $entity->getId() . '@custom.test',
                        'lower' => $entity->getId() . '@custom.test',
                        'primary' => true,
                        'optOut' => false,
                        'invalid' => false,
                    ],
                ];
            }

            public function getById(string $id): ?\Espo\ORM\Entity
            {
                return null;
            }

            public function getNew(): \Espo\ORM\Entity
            {
                throw new \LogicException('Not used');
            }

            public function save(\Espo\ORM\Entity $entity, array $options = []): void
            {}

            public function remove(\Espo\ORM\Entity $entity, array $options = []): void
            {}

            public function get(): ?\Espo\ORM\Entity
            {
                return null;
            }
        };

        $this->entityManager->method('getRepository')->with('EmailAddress')->willReturn($customRepo);

        $this->loader->processBatch([$c1, $c2], Params::create());

        $this->assertSame(['c1', 'c2'], $customRepo->calledIds);
        $this->assertSame('c1@custom.test', $c1->get('emailAddressData')[0]->emailAddress);
        $this->assertSame('c2@custom.test', $c2->get('emailAddressData')[0]->emailAddress);
    }
}
