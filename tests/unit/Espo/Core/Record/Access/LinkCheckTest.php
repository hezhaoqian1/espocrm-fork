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

namespace tests\unit\Espo\Core\Record\Access;

use Espo\Core\Acl;
use Espo\Core\Acl\Exceptions\NotImplemented;
use Espo\Core\Acl\LinkChecker;
use Espo\Core\Acl\LinkChecker\LinkCheckerFactory;
use Espo\Core\Acl\Table as AclTable;
use Espo\Core\Exceptions\ForbiddenSilent;
use Espo\Core\Field\LinkMultiple;
use Espo\Core\Field\LinkMultipleItem;
use Espo\Core\ORM\Defs\AttributeParam;
use Espo\Core\ORM\Entity as CoreEntity;
use Espo\Core\ORM\EntityManager;
use Espo\Core\ORM\Type\FieldType;
use Espo\Core\Record\Access\LinkCheck;
use Espo\Core\Record\Access\LinkCheck\WysiwygCheck;
use Espo\Core\Record\Service as RecordService;
use Espo\Core\Utils\Metadata;
use Espo\Entities\User;
use Espo\Modules\Crm\Entities\Account;
use Espo\ORM\Defs;
use Espo\ORM\Defs\EntityDefs;
use Espo\ORM\Entity;
use Espo\ORM\EntityCollection;
use Espo\ORM\Name\Attribute;
use Espo\ORM\Repository\RDBRelation;
use Espo\ORM\Repository\RDBRelationSelectBuilder;
use Espo\ORM\Repository\RDBRepository;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use stdClass;

class LinkCheckTest extends TestCase
{
    private Defs&MockObject $ormDefs;
    private EntityManager&MockObject $entityManager;
    private Acl&MockObject $acl;
    private Metadata&MockObject $metadata;
    private User&MockObject $user;
    private WysiwygCheck&MockObject $wysiwygCheck;
    private LinkCheckerFactory&MockObject $linkCheckerFactory;
    private LinkCheck $linkCheck;

    protected function setUp(): void
    {
        $this->ormDefs = $this->createMock(Defs::class);
        $this->entityManager = $this->createMock(EntityManager::class);
        $this->acl = $this->createMock(Acl::class);
        $this->metadata = $this->createMock(Metadata::class);
        $this->user = $this->createMock(User::class);
        $this->wysiwygCheck = $this->createMock(WysiwygCheck::class);
        $this->linkCheckerFactory = $this->createMock(LinkCheckerFactory::class);

        $this->entityManager->method('getDefs')->willReturn($this->ormDefs);
        $this->user->method('isPortal')->willReturn(false);

        $this->linkCheck = new LinkCheck(
            $this->ormDefs,
            $this->entityManager,
            $this->acl,
            $this->metadata,
            $this->user,
            $this->wysiwygCheck,
            $this->linkCheckerFactory,
        );
    }

    public function testProcessLinkFieldsEnforcesAclOnSubsequentRelationsWhenEarlierRelationLacksNameAttribute(): void
    {
        $rawDefs = [
            'fields' => [
                'firstLink' => ['type' => FieldType::LINK],
                'secretAccount' => ['type' => FieldType::LINK],
            ],
            'attributes' => [
                'id' => ['type' => Entity::ID],
                // Deliberately has NO 'firstLinkName' attribute!
                'firstLinkId' => ['type' => Entity::FOREIGN_ID],
                'secretAccountId' => ['type' => Entity::FOREIGN_ID],
                'secretAccountName' => ['type' => Entity::FOREIGN],
            ],
            'relations' => [
                'firstLink' => ['type' => Entity::BELONGS_TO, 'entity' => 'PublicRef'],
                'secretAccount' => ['type' => Entity::BELONGS_TO, 'entity' => 'Account'],
            ],
        ];

        $entityDefs = EntityDefs::fromRaw($rawDefs, 'CustomRecord');
        $this->ormDefs->method('getEntity')->with('CustomRecord')->willReturn($entityDefs);

        $entity = new CoreEntity('CustomRecord', $rawDefs, $this->entityManager);
        $entity->setMultiple(['id' => 'rec-1']);
        $entity->setAsFetched();
        $entity->setMultiple([
            'firstLinkId' => 'pub-1',
            'secretAccountId' => 'acc-secret-1',
        ]);

        $publicRef = new CoreEntity('PublicRef', [
            'attributes' => ['id' => ['type' => Entity::ID], 'name' => ['type' => Entity::VARCHAR]],
        ], $this->entityManager);
        $publicRef->setMultiple(['id' => 'pub-1', 'name' => 'Public Item']);

        $secretAccount = new CoreEntity('Account', [
            'attributes' => ['id' => ['type' => Entity::ID], 'name' => ['type' => Entity::VARCHAR]],
        ], $this->entityManager);
        $secretAccount->setMultiple(['id' => 'acc-secret-1', 'name' => 'Top Secret Account']);

        $this->entityManager->method('getEntityById')->willReturnCallback(
            function (string $type, string $id) use ($publicRef, $secretAccount): ?Entity {
                if ($type === 'PublicRef' && $id === 'pub-1') {
                    return $publicRef;
                }

                if ($type === 'Account' && $id === 'acc-secret-1') {
                    return $secretAccount;
                }

                return null;
            }
        );

        // User CAN read PublicRef, CANNOT read Account (scope read = own so record-level check runs).
        $this->acl->method('checkScope')->willReturn(true);
        $this->acl->method('check')->willReturnCallback(
            fn (Entity $target, ?string $action): bool =>
                $target->getEntityType() === 'PublicRef' && $action === AclTable::ACTION_READ
        );

        $this->expectException(ForbiddenSilent::class);
        $this->expectExceptionMessage('CustomRecord:secretAccount');

        $this->linkCheck->processFields($entity);
    }

    public function testProcessLinkFieldsPopulatesSubsequentNameAttributeWhenEarlierRelationLacksNameAttribute(): void
    {
        $rawDefs = [
            'fields' => [
                'firstLink' => ['type' => FieldType::LINK],
                'account' => ['type' => FieldType::LINK],
            ],
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'firstLinkId' => ['type' => Entity::FOREIGN_ID],
                'accountId' => ['type' => Entity::FOREIGN_ID],
                'accountName' => ['type' => Entity::FOREIGN],
            ],
            'relations' => [
                'firstLink' => ['type' => Entity::BELONGS_TO, 'entity' => 'PublicRef'],
                'account' => ['type' => Entity::BELONGS_TO, 'entity' => 'Account'],
            ],
        ];

        $entityDefs = EntityDefs::fromRaw($rawDefs, 'CustomRecord');
        $this->ormDefs->method('getEntity')->with('CustomRecord')->willReturn($entityDefs);

        $entity = new CoreEntity('CustomRecord', $rawDefs, $this->entityManager);
        $entity->setMultiple(['id' => 'rec-2']);
        $entity->setAsFetched();
        $entity->setMultiple([
            'firstLinkId' => 'pub-1',
            'accountId' => 'acc-1',
        ]);

        $publicRef = new CoreEntity('PublicRef', [
            'attributes' => ['id' => ['type' => Entity::ID], 'name' => ['type' => Entity::VARCHAR]],
        ], $this->entityManager);
        $publicRef->setMultiple(['id' => 'pub-1', 'name' => 'Public Item']);

        $account = new CoreEntity('Account', [
            'attributes' => ['id' => ['type' => Entity::ID], 'name' => ['type' => Entity::VARCHAR]],
        ], $this->entityManager);
        $account->setMultiple(['id' => 'acc-1', 'name' => 'Acme Corp']);

        $this->entityManager->method('getEntityById')->willReturnCallback(
            fn (string $type, string $id): ?Entity =>
                $type === 'PublicRef' ? $publicRef : ($type === 'Account' ? $account : null)
        );
        $this->acl->method('checkScope')->willReturn(true);
        $this->acl->method('check')->willReturn(true);

        $this->linkCheck->processFields($entity);

        $this->assertSame('Acme Corp', $entity->get('accountName'));
    }

    public function testProcessLinkMultipleFieldsComputesRemovedIdsAgainstSetIdsNotAddedIds(): void
    {
        $rawDefs = [
            'fields' => [],
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'itemsIds' => ['type' => Entity::JSON_ARRAY, 'notStorable' => true],
            ],
            'relations' => [
                'items' => ['type' => Entity::MANY_MANY, 'entity' => 'Item'],
            ],
        ];

        $entityDefs = EntityDefs::fromRaw($rawDefs, 'CustomRecord');
        $this->ormDefs->method('getEntity')->with('CustomRecord')->willReturn($entityDefs);

        $entity = new CoreEntity('CustomRecord', $rawDefs, $this->entityManager);
        $entity->setMultiple([
            'id' => 'rec-3',
            'itemsIds' => ['item-1', 'item-2'],
        ]);
        $entity->setAsFetched();

        // Same set of IDs in different order: 0 added, 0 removed -> must skip processCheckLinkWithoutField!
        $entity->set('itemsIds', ['item-2', 'item-1']);

        $this->entityManager->expects($this->never())->method('getEntityById');

        $this->linkCheck->processFields($entity);

        $this->addToAssertionCount(1);
    }

    public function testGetLinkCheckerCachesInstancesPerEntityTypeAndLinkKey(): void
    {
        $caseEntity = new CoreEntity('Case', ['attributes' => ['id' => ['type' => Entity::ID]]], $this->entityManager);
        $caseEntity->set('id', 'case-1');

        $taskEntity = new CoreEntity('Task', ['attributes' => ['id' => ['type' => Entity::ID]]], $this->entityManager);
        $taskEntity->set('id', 'task-1');

        $account = new CoreEntity('Account', ['attributes' => ['id' => ['type' => Entity::ID]]], $this->entityManager);
        $account->set('id', 'acc-1');

        $caseDefs = EntityDefs::fromRaw(['relations' => ['account' => ['type' => Entity::MANY_MANY, 'entity' => 'Account']]], 'Case');
        $taskDefs = EntityDefs::fromRaw(['relations' => ['account' => ['type' => Entity::MANY_MANY, 'entity' => 'Account']]], 'Task');

        $this->ormDefs->method('getEntity')->willReturnCallback(
            fn (string $type): EntityDefs => $type === 'Case' ? $caseDefs : $taskDefs
        );
        $this->acl->method('check')->willReturn(true);

        $caseChecker = $this->createMock(LinkChecker::class);
        $caseChecker->expects($this->exactly(2))->method('check')->willReturn(true);

        $taskChecker = $this->createMock(LinkChecker::class);
        $taskChecker->expects($this->once())->method('check')->willReturn(true);

        $this->linkCheckerFactory->method('isCreatable')->willReturn(true);
        $this->linkCheckerFactory->expects($this->exactly(2))
            ->method('create')
            ->willReturnCallback(
                fn (string $entityType, string $link): LinkChecker =>
                    $entityType === 'Case' ? $caseChecker : $taskChecker
            );

        // Calling twice on Case:account must instantiate Case checker once (cache hit on 2nd call).
        $this->linkCheck->processLinkForeign($caseEntity, 'account', $account);
        $this->linkCheck->processLinkForeign($caseEntity, 'account', $account);

        // Calling on Task:account must NOT collide with Case:account cache entry.
        $this->linkCheck->processLinkForeign($taskEntity, 'account', $account);
    }

    public function testProcessLinkMultipleFieldsRejectsNonStringOrEmptyIdsWithoutFatalError(): void
    {
        $rawDefs = [
            'fields' => [],
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'casesIds' => ['type' => Entity::JSON_ARRAY, 'notStorable' => true],
            ],
            'relations' => [
                'cases' => ['type' => Entity::HAS_MANY, 'entity' => 'Case'],
            ],
        ];

        $entityDefs = EntityDefs::fromRaw($rawDefs, 'Account');
        $this->ormDefs->method('getEntity')->with('Account')->willReturn($entityDefs);

        $malformedPayloads = [
            [(object) ['a' => 1]],
            [null],
            [['nested-id']],
            [''],
            [123],
        ];

        foreach ($malformedPayloads as $idx => $badIds) {
            $entity = new CoreEntity('Account', $rawDefs, $this->entityManager);
            $entity->setMultiple(['id' => 'acc-bad-' . $idx]);
            $entity->setAsFetched();
            $entity->set('casesIds', $badIds);

            try {
                $this->linkCheck->processFields($entity);
                $this->fail("Expected ForbiddenSilent for malformed casesIds payload #$idx.");
            } catch (ForbiddenSilent) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testProcessLinkFieldsRejectsEmptyIdWithoutFatalError(): void
    {
        $rawDefs = [
            'fields' => [
                'account' => ['type' => FieldType::LINK],
            ],
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'accountId' => ['type' => Entity::FOREIGN_ID],
                'accountName' => ['type' => Entity::FOREIGN],
            ],
            'relations' => [
                'account' => ['type' => Entity::BELONGS_TO, 'entity' => 'Account'],
            ],
        ];

        $entityDefs = EntityDefs::fromRaw($rawDefs, 'Contact');
        $this->ormDefs->method('getEntity')->with('Contact')->willReturn($entityDefs);

        $entity = new CoreEntity('Contact', $rawDefs, $this->entityManager);
        $entity->setMultiple(['id' => 'c-empty-link']);
        $entity->setAsFetched();
        $entity->set('accountId', '');

        $this->entityManager->expects($this->never())->method('getEntityById');

        $this->expectException(ForbiddenSilent::class);

        $this->linkCheck->processFields($entity);
    }

    public function testBelongsToParentRejectsNonNullParentIdWithNullOrEmptyParentType(): void
    {
        $rawDefs = [
            'fields' => [
                'parent' => ['type' => FieldType::LINK_PARENT],
            ],
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'parentId' => ['type' => Entity::FOREIGN_ID],
                'parentType' => ['type' => Entity::VARCHAR],
                'parentName' => ['type' => Entity::FOREIGN],
            ],
            'relations' => [
                'parent' => ['type' => Entity::BELONGS_TO_PARENT],
            ],
        ];

        $entityDefs = EntityDefs::fromRaw($rawDefs, 'Task');
        $this->ormDefs->method('getEntity')->with('Task')->willReturn($entityDefs);
        $this->entityManager->expects($this->never())->method('getEntityById');

        foreach ([null, ''] as $badParentType) {
            $entity = new CoreEntity('Task', $rawDefs, $this->entityManager);
            $entity->setMultiple(['id' => 'task-step1']);
            $entity->setAsFetched();
            $entity->setMultiple([
                'parentId' => 'secret-case-1',
                'parentType' => $badParentType,
            ]);

            try {
                $this->linkCheck->processFields($entity);
                $this->fail('Expected ForbiddenSilent when parentId is set with empty/null parentType.');
            } catch (ForbiddenSilent) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testBelongsToParentEnforcesAclWhenOnlyParentTypeChanges(): void
    {
        $rawDefs = [
            'fields' => [
                'parent' => ['type' => FieldType::LINK_PARENT],
            ],
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'parentId' => ['type' => Entity::FOREIGN_ID],
                'parentType' => ['type' => Entity::VARCHAR],
                'parentName' => ['type' => Entity::FOREIGN],
            ],
            'relations' => [
                'parent' => ['type' => Entity::BELONGS_TO_PARENT],
            ],
        ];

        $entityDefs = EntityDefs::fromRaw($rawDefs, 'Task');
        $this->ormDefs->method('getEntity')->with('Task')->willReturn($entityDefs);

        // Existing record already has parentId stored in DB; attacker updates ONLY parentType!
        $entity = new CoreEntity('Task', $rawDefs, $this->entityManager);
        $entity->setMultiple([
            'id' => 'task-step2',
            'parentId' => 'secret-case-1',
            'parentType' => null,
        ]);
        $entity->setAsFetched();
        $entity->set('parentType', 'Case');

        $secretCase = new CoreEntity('Case', [
            'attributes' => ['id' => ['type' => Entity::ID], 'name' => ['type' => Entity::VARCHAR]],
        ], $this->entityManager);
        $secretCase->setMultiple(['id' => 'secret-case-1', 'name' => 'Secret Case']);

        $this->entityManager->method('hasRepository')->with('Case')->willReturn(true);
        $this->entityManager->expects($this->once())
            ->method('getEntityById')
            ->with('Case', 'secret-case-1')
            ->willReturn($secretCase);

        $this->acl->method('checkScope')->with('Case', AclTable::ACTION_READ)->willReturn(true);
        $this->acl->method('check')->willReturn(false);

        $this->expectException(ForbiddenSilent::class);

        $this->linkCheck->processFields($entity);
    }

    public function testBelongsToParentRejectsUnknownParentEntityTypeWithout500(): void
    {
        $rawDefs = [
            'fields' => [
                'parent' => ['type' => FieldType::LINK_PARENT],
            ],
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'parentId' => ['type' => Entity::FOREIGN_ID],
                'parentType' => ['type' => Entity::VARCHAR],
                'parentName' => ['type' => Entity::FOREIGN],
            ],
            'relations' => [
                'parent' => ['type' => Entity::BELONGS_TO_PARENT],
            ],
        ];

        $entityDefs = EntityDefs::fromRaw($rawDefs, 'Task');
        $this->ormDefs->method('getEntity')->with('Task')->willReturn($entityDefs);

        $entity = new CoreEntity('Task', $rawDefs, $this->entityManager);
        $entity->setMultiple(['id' => 'task-bad-type']);
        $entity->setAsFetched();
        $entity->setMultiple([
            'parentId' => 'any-id',
            'parentType' => 'NoSuchEntityType',
        ]);

        $this->entityManager->method('hasRepository')->with('NoSuchEntityType')->willReturn(false);
        $this->entityManager->expects($this->never())->method('getEntityById');

        $this->expectException(ForbiddenSilent::class);

        $this->linkCheck->processFields($entity);
    }

    public function testProcessLinkMultipleFieldsWithNullIdsDoesNotCorruptExistingNames(): void
    {
        $rawDefs = [
            'fields' => [
                'teams' => ['type' => FieldType::LINK_MULTIPLE],
            ],
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'teamsIds' => ['type' => Entity::JSON_ARRAY, 'notStorable' => true],
                'teamsNames' => [
                    'type' => Entity::JSON_OBJECT,
                    'notStorable' => true,
                    'isLinkMultipleNameMap' => true,
                ],
            ],
            'relations' => [
                'teams' => ['type' => Entity::MANY_MANY, 'entity' => 'Team'],
            ],
        ];

        $entityDefs = EntityDefs::fromRaw($rawDefs, 'Account');
        $this->ormDefs->method('getEntity')->with('Account')->willReturn($entityDefs);

        $entity = new CoreEntity('Account', $rawDefs, $this->entityManager);
        $entity->setMultiple([
            'id' => 'acc-null-ids',
            'teamsIds' => ['team-1'],
            'teamsNames' => (object) ['team-1' => 'Sales'],
        ]);
        $entity->setAsFetched();

        // Submitting null (or non-array coerced to null by BaseEntity) is a no-op in LinkMultipleSaver;
        // LinkCheck must not overwrite teamsNames with {}.
        $entity->set('teamsIds', null);

        $this->entityManager->expects($this->never())->method('getEntityById');

        $this->linkCheck->processFields($entity);

        $this->assertEquals((object) ['team-1' => 'Sales'], $entity->get('teamsNames'));
    }

    public function testProcessLinkMultipleFieldsDeduplicatesRepeatedAddedIds(): void
    {
        $rawDefs = [
            'fields' => [
                'teams' => ['type' => FieldType::LINK_MULTIPLE],
            ],
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'teamsIds' => ['type' => Entity::JSON_ARRAY, 'notStorable' => true],
                'teamsNames' => [
                    'type' => Entity::JSON_OBJECT,
                    'notStorable' => true,
                    'isLinkMultipleNameMap' => true,
                ],
            ],
            'relations' => [
                'teams' => ['type' => Entity::MANY_MANY, 'entity' => 'Team'],
            ],
        ];

        $entityDefs = EntityDefs::fromRaw($rawDefs, 'Account');
        $this->ormDefs->method('getEntity')->with('Account')->willReturn($entityDefs);

        $entity = new CoreEntity('Account', $rawDefs, $this->entityManager);
        $entity->setMultiple(['id' => 'acc-dup-ids', 'teamsIds' => []]);
        $entity->setAsFetched();
        $entity->set('teamsIds', ['team-1', 'team-1', 'team-1']);

        $team = new CoreEntity('Team', [
            'attributes' => ['id' => ['type' => Entity::ID], 'name' => ['type' => Entity::VARCHAR]],
        ], $this->entityManager);
        $team->setMultiple(['id' => 'team-1', 'name' => 'Sales']);

        $this->entityManager->expects($this->once())
            ->method('getEntityById')
            ->with('Team', 'team-1')
            ->willReturn($team);
        $this->acl->method('checkScope')->with('Team', AclTable::ACTION_READ)->willReturn(true);
        $this->acl->method('check')->willReturn(true);

        $this->linkCheck->processFields($entity);

        $this->assertEquals((object) ['team-1' => 'Sales'], $entity->get('teamsNames'));
    }

    public function testBelongsToParentWithInternalNonAclEntityThrowsForbiddenNotNotImplemented(): void
    {
        $rawDefs = [
            'fields' => [
                'parent' => ['type' => FieldType::LINK_PARENT],
            ],
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'parentId' => ['type' => Entity::FOREIGN_ID],
                'parentType' => ['type' => Entity::VARCHAR],
                'parentName' => ['type' => Entity::FOREIGN],
            ],
            'relations' => [
                'parent' => ['type' => Entity::BELONGS_TO_PARENT],
            ],
        ];

        $entityDefs = EntityDefs::fromRaw($rawDefs, 'Task');
        $this->ormDefs->method('getEntity')->with('Task')->willReturn($entityDefs);

        $entity = new CoreEntity('Task', $rawDefs, $this->entityManager);
        $entity->setMultiple([
            'id' => 'task-internal-parent',
            'parentType' => 'EntityTeam',
            'parentId' => 'et-1',
        ]);

        $internalRecord = new CoreEntity('EntityTeam', [
            'attributes' => ['id' => ['type' => Entity::ID]],
        ], $this->entityManager);
        $internalRecord->set('id', 'et-1');

        $this->entityManager->method('hasRepository')->with('EntityTeam')->willReturn(true);
        $this->entityManager->method('getEntityById')->with('EntityTeam', 'et-1')->willReturn($internalRecord);
        $this->acl->method('checkScope')->with('EntityTeam', AclTable::ACTION_READ)->willReturn(true);
        $this->acl->expects($this->once())
            ->method('check')
            ->with($internalRecord, AclTable::ACTION_READ)
            ->willThrowException(new NotImplemented('No ACL for EntityTeam'));

        $this->expectException(ForbiddenSilent::class);

        $this->linkCheck->processFields($entity);
    }

    public function testLinkForeignAccessCheckManyWithInternalNonAclEntityThrowsForbiddenNotNotImplemented(): void
    {
        $rawDefs = [
            'fields' => [
                'items' => ['type' => FieldType::LINK_MULTIPLE],
            ],
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'itemsIds' => ['type' => Entity::JSON_ARRAY, 'notStorable' => true],
                'itemsNames' => [
                    'type' => Entity::JSON_OBJECT,
                    'notStorable' => true,
                    'isLinkMultipleNameMap' => true,
                ],
            ],
            'relations' => [
                'items' => ['type' => Entity::MANY_MANY, 'entity' => 'EntityTeam'],
            ],
        ];

        $entityDefs = EntityDefs::fromRaw($rawDefs, 'Account');
        $this->ormDefs->method('getEntity')->with('Account')->willReturn($entityDefs);

        $entity = new CoreEntity('Account', $rawDefs, $this->entityManager);
        $entity->setMultiple(['id' => 'acc-many-nonacl', 'itemsIds' => []]);
        $entity->setAsFetched();
        $entity->set('itemsIds', ['et-1']);

        $internalRecord = new CoreEntity('EntityTeam', [
            'attributes' => ['id' => ['type' => Entity::ID]],
        ], $this->entityManager);
        $internalRecord->set('id', 'et-1');

        $this->entityManager->method('getEntityById')->with('EntityTeam', 'et-1')->willReturn($internalRecord);
        $this->acl->method('checkScope')->with('EntityTeam', AclTable::ACTION_READ)->willReturn(true);
        $this->acl->expects($this->once())
            ->method('check')
            ->with($internalRecord, AclTable::ACTION_READ)
            ->willThrowException(new NotImplemented('No ACL for EntityTeam'));

        $this->expectException(ForbiddenSilent::class);

        $this->linkCheck->processFields($entity);
    }

    public function testBelongsToParentWithInternalNonAclEntityDeniesBeforeDbLookupWithoutExistenceOracle(): void
    {
        $rawDefs = [
            'fields' => [
                'parent' => ['type' => FieldType::LINK_PARENT],
            ],
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'parentId' => ['type' => Entity::FOREIGN_ID],
                'parentType' => ['type' => Entity::VARCHAR],
                'parentName' => ['type' => Entity::FOREIGN],
            ],
            'relations' => [
                'parent' => ['type' => Entity::BELONGS_TO_PARENT],
            ],
        ];

        $entityDefs = EntityDefs::fromRaw($rawDefs, 'Email');
        $this->ormDefs->method('getEntity')->with('Email')->willReturn($entityDefs);

        $this->entityManager->method('hasRepository')->with('AuthToken')->willReturn(true);
        // Critical: DB lookup MUST NOT occur before scope check — prevents existence oracle on internal tables!
        $this->entityManager->expects($this->never())->method('getEntityById');

        $this->acl->method('checkScope')
            ->with('AuthToken', AclTable::ACTION_READ)
            ->willThrowException(new NotImplemented('No ACL for AuthToken'));

        $bodies = [];

        foreach (['existing-token-id', 'missing-token-id'] as $candidateId) {
            $entity = new CoreEntity('Email', $rawDefs, $this->entityManager);
            $entity->setMultiple([
                'id' => 'email-oracle-' . $candidateId,
                'parentType' => 'AuthToken',
                'parentId' => $candidateId,
            ]);

            try {
                $this->linkCheck->processFields($entity);
                $this->fail("Expected ForbiddenSilent for AuthToken:$candidateId.");
            } catch (ForbiddenSilent $e) {
                $body = $e->getBody();
                $this->assertNotNull($body);
                $this->assertStringContainsString('cannotRelateForbidden', $body);
                $this->assertStringNotContainsString('cannotRelateNonExisting', $body);
                $bodies[] = $body;
            }
        }

        $this->assertSame($bodies[0], $bodies[1], 'Existing and missing internal IDs must yield identical error bodies.');
    }

    public function testServiceLinkAndUnlinkPreCheckForeignScopeBeforeGetEntityByIdWithoutOracle(): void
    {
        $rawDefs = [
            'attributes' => ['id' => ['type' => Entity::ID]],
            'relations' => [
                'opportunities' => ['type' => Entity::HAS_MANY, 'entity' => 'Opportunity'],
            ],
        ];
        $entityDefs = EntityDefs::fromRaw($rawDefs, 'Account');
        $this->ormDefs->method('getEntity')->with('Account')->willReturn($entityDefs);

        $account = new CoreEntity('Account', $rawDefs, $this->entityManager);
        $account->setMultiple(['id' => 'acc-1']);
        $account->setAsFetched();

        $repo = $this->createMock(RDBRepository::class);
        $repo->method('getById')->with('acc-1')->willReturn($account);

        $this->acl->method('checkLink')->with('Account', 'opportunities')->willReturn(true);
        $this->acl->method('check')->willReturnCallback(
            fn (string|Entity $subject, ?string $action = null): bool =>
                $subject === 'Account' || $subject === $account
        );
        $this->acl->method('checkScope')->with('Opportunity', AclTable::ACTION_EDIT)->willReturn(false);

        // Critical: getEntityById('Opportunity', ...) must NEVER be called when user lacks Opportunity scope access!
        $this->entityManager->expects($this->never())->method('getEntityById');

        $service = $this->getMockBuilder(RecordService::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getRepository', 'processForbiddenLinkEditCheck'])
            ->getMock();

        (new ReflectionProperty(RecordService::class, 'entityType'))->setValue($service, 'Account');
        (new ReflectionProperty(RecordService::class, 'acl'))->setValue($service, $this->acl);
        (new ReflectionProperty(RecordService::class, 'entityManager'))->setValue($service, $this->entityManager);
        (new ReflectionProperty(RecordService::class, 'linkCheck'))->setValue($service, $this->linkCheck);

        $service->method('getRepository')->willReturn($repo);

        foreach (['link', 'unlink'] as $method) {
            foreach (['existing-opp-id', 'missing-opp-id'] as $candidateId) {
                try {
                    $service->$method('acc-1', 'opportunities', $candidateId);
                    $this->fail("Expected ForbiddenSilent on Service::$method for Opportunity:$candidateId.");
                } catch (ForbiddenSilent $e) {
                    $this->assertStringContainsString('noAccessToForeignRecord', $e->getBody() ?? '');
                }
            }
        }
    }

    public function testNoLoadLinkMultipleFieldLoadsExistingIdsBeforeDiffingAndFieldlessEmptyWipeEnforcesForbiddenLink(): void
    {
        // Part 1: noLoad: true linkMultiple field preserving an already-linked unreadable user must NOT false-403.
        $rawDefs = [
            'fields' => [
                'users' => ['type' => FieldType::LINK_MULTIPLE, 'noLoad' => true],
            ],
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'usersIds' => ['type' => Entity::JSON_ARRAY, 'notStorable' => true],
            ],
            'relations' => [
                'users' => ['type' => Entity::MANY_MANY, 'entity' => 'User'],
            ],
        ];
        $entityDefs = EntityDefs::fromRaw($rawDefs, 'Email');
        $this->ormDefs->method('getEntity')->willReturnCallback(
            function (string $type) use ($entityDefs): EntityDefs {
                if ($type === 'Email') {
                    return $entityDefs;
                }

                return EntityDefs::fromRaw([
                    'fields' => [],
                    'attributes' => [
                        'id' => ['type' => Entity::ID],
                        'casesIds' => ['type' => Entity::JSON_ARRAY, 'notStorable' => true],
                    ],
                    'relations' => [
                        'cases' => ['type' => Entity::HAS_MANY, 'entity' => 'Case'],
                    ],
                ], 'Account');
            }
        );

        // Existing Email where LinkMultiple\Loader skipped usersIds (noLoad: true -> fetched usersIds is null).
        $entity = new CoreEntity('Email', $rawDefs, $this->entityManager);
        $entity->setMultiple(['id' => 'email-noload']);
        $entity->setAsFetched();

        // User submits unchanged ['user-existing'] -> must NOT treat as newly added or fail ACL.
        $entity->set('usersIds', ['user-existing']);

        $existingUser = new CoreEntity('User', ['attributes' => ['id' => ['type' => Entity::ID]]], $this->entityManager);
        $existingUser->set('id', 'user-existing');

        $relSelectBuilder = $this->createMock(RDBRelationSelectBuilder::class);
        $relSelectBuilder->expects($this->once())
            ->method('sth')
            ->willReturnSelf();
        $relSelectBuilder->expects($this->once())
            ->method('find')
            ->willReturn(new EntityCollection([$existingUser], 'User'));

        $relation = $this->createMock(RDBRelation::class);
        $relation->expects($this->once())
            ->method('where')
            ->with([Attribute::ID => ['user-existing']])
            ->willReturn($relSelectBuilder);

        $emailRepo = $this->createMock(RDBRepository::class);
        $emailRepo->expects($this->once())
            ->method('getRelation')
            ->with($entity, 'users')
            ->willReturn($relation);

        $this->entityManager->method('getRDBRepository')->with('Email')->willReturn($emailRepo);
        $this->entityManager->expects($this->never())->method('getEntityById');

        $this->linkCheck->processFields($entity);

        // Part 2: Existing entity with fieldless forbidden link ('cases') where fetched casesIds is null:
        // submitting empty casesIds [] to wipe links must NOT bypass processCheckLinkWithoutField().
        $accountDefs = [
            'fields' => [],
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'casesIds' => ['type' => Entity::JSON_ARRAY, 'notStorable' => true],
            ],
            'relations' => [
                'cases' => ['type' => Entity::HAS_MANY, 'entity' => 'Case'],
            ],
        ];
        $account = new CoreEntity('Account', $accountDefs, $this->entityManager);
        $account->setMultiple(['id' => 'acc-wipe-cases']);
        $account->setAsFetched();
        $account->set('casesIds', []);

        $this->acl->method('getScopeForbiddenLinkList')
            ->with('Account', AclTable::ACTION_EDIT)
            ->willReturn(['cases']);

        $this->expectException(ForbiddenSilent::class);

        $this->linkCheck->processFields($account);
    }

    public function testPortalUserOwnAccountDefaultBypassAndProcessUnlinkForeign(): void
    {
        $portalUser = $this->createMock(User::class);
        $portalUser->method('isPortal')->willReturn(true);
        $portalUser->method('getAccounts')->willReturn(
            new LinkMultiple([LinkMultipleItem::create('portal-acc-1')])
        );

        $portalLinkCheck = new LinkCheck(
            $this->ormDefs,
            $this->entityManager,
            $this->acl,
            $this->metadata,
            $portalUser,
            $this->wysiwygCheck,
            $this->linkCheckerFactory,
        );

        $rawDefs = [
            'fields' => [
                'account' => ['type' => FieldType::LINK],
            ],
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'accountId' => ['type' => Entity::FOREIGN_ID],
                'accountName' => ['type' => Entity::FOREIGN],
            ],
            'relations' => [
                'account' => ['type' => Entity::BELONGS_TO, 'entity' => Account::ENTITY_TYPE],
            ],
        ];
        $entityDefs = EntityDefs::fromRaw($rawDefs, 'Case');
        $this->ormDefs->method('getEntity')->with('Case')->willReturn($entityDefs);

        $case = new CoreEntity('Case', $rawDefs, $this->entityManager);
        $case->setMultiple(['id' => 'case-portal', 'accountId' => 'portal-acc-1']);

        $acc = new CoreEntity(Account::ENTITY_TYPE, [
            'attributes' => ['id' => ['type' => Entity::ID], 'name' => ['type' => Entity::VARCHAR]],
        ], $this->entityManager);
        $acc->setMultiple(['id' => 'portal-acc-1', 'name' => 'Portal Org']);

        $this->entityManager->method('getEntityById')->with(Account::ENTITY_TYPE, 'portal-acc-1')->willReturn($acc);
        // Scope ACL returns false, yet Portal user linking own Account must still succeed via portal bypass.
        $this->acl->method('checkScope')->willReturn(false);

        $portalLinkCheck->processFields($case);
        $this->assertSame('Portal Org', $case->get('accountName'));

        // processUnlinkForeign enforces foreign EDIT ACL and denies when acl->check returns false.
        $this->acl->method('check')->willReturn(false);
        $this->expectException(ForbiddenSilent::class);
        $this->linkCheck->processUnlinkForeign($case, 'account', $acc);
    }

    public function testNoLoadLinkMultiplePopulatesNamesForKeptIdsAndUsesBoundedWhereQuery(): void
    {
        $rawDefs = [
            'fields' => [
                'items' => ['type' => FieldType::LINK_MULTIPLE, 'noLoad' => true],
            ],
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'itemsIds' => ['type' => Entity::JSON_ARRAY, 'notStorable' => true],
                'itemsNames' => [
                    'type' => Entity::JSON_OBJECT,
                    'notStorable' => true,
                    AttributeParam::IS_LINK_MULTIPLE_NAME_MAP => true,
                ],
            ],
            'relations' => [
                'items' => ['type' => Entity::MANY_MANY, 'entity' => 'Item'],
            ],
        ];
        $entityDefs = EntityDefs::fromRaw($rawDefs, 'Account');
        $this->ormDefs->method('getEntity')->with('Account')->willReturn($entityDefs);

        $itemDefs = [
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'name' => ['type' => Entity::VARCHAR],
            ],
        ];

        $item1 = new CoreEntity('Item', $itemDefs, $this->entityManager);
        $item1->setMultiple(['id' => 'item-1', 'name' => 'Item One']);
        $item2 = new CoreEntity('Item', $itemDefs, $this->entityManager);
        $item2->setMultiple(['id' => 'item-2', 'name' => 'Secret Item Two']);
        $item3 = new CoreEntity('Item', $itemDefs, $this->entityManager);
        $item3->setMultiple(['id' => 'item-3', 'name' => 'Item Three']);

        $this->acl->method('checkScope')->willReturn(true);
        $this->acl->method('check')->willReturnCallback(
            fn (string|Entity $subject, ?string $action = null): bool =>
                !$subject instanceof Entity || $subject->getId() !== 'item-2'
        );
        $this->acl->method('tryCheck')->willReturnCallback(
            fn (string|Entity $subject, ?string $action = null): bool =>
                !$subject instanceof Entity || $subject->getId() !== 'item-2'
        );

        $capturedWheres = [];
        $sthCalled = 0;

        $relBuilder = $this->createMock(RDBRelationSelectBuilder::class);
        $relBuilder->method('sth')->willReturnCallback(
            function () use ($relBuilder, &$sthCalled): RDBRelationSelectBuilder {
                $sthCalled++;

                return $relBuilder;
            }
        );
        $relBuilder->method('find')->willReturnCallback(
            function () use (&$capturedWheres, $item1, $item2): EntityCollection {
                $lastWhere = end($capturedWheres);
                $ids = is_array($lastWhere) ? ($lastWhere[Attribute::ID] ?? []) : [];
                $matched = [];

                foreach ([$item1, $item2] as $existing) {
                    if (in_array($existing->getId(), $ids, true)) {
                        $matched[] = $existing;
                    }
                }

                return new EntityCollection($matched, 'Item');
            }
        );

        $relation = $this->createMock(RDBRelation::class);
        $relation->expects($this->exactly(2))
            ->method('where')
            ->willReturnCallback(
                function (array $where) use ($relBuilder, &$capturedWheres): RDBRelationSelectBuilder {
                    $capturedWheres[] = $where;

                    return $relBuilder;
                }
            );
        $relation->expects($this->never())->method('select');

        $repo = $this->createMock(RDBRepository::class);
        $repo->expects($this->exactly(2))
            ->method('getRelation')
            ->willReturn($relation);

        $this->entityManager->method('getRDBRepository')->with('Account')->willReturn($repo);
        $this->entityManager->method('getEntityById')->with('Item', 'item-3')->willReturn($item3);

        // Case 1: Add item-3 while keeping readable item-1 and unreadable item-2.
        $entityAdd = new CoreEntity('Account', $rawDefs, $this->entityManager);
        $entityAdd->setMultiple(['id' => 'acc-1']);
        $entityAdd->setAsFetched();
        $entityAdd->set('itemsIds', ['item-1', 'item-2', 'item-3']);

        $this->linkCheck->processFields($entityAdd);

        $namesAdd = $entityAdd->get('itemsNames');
        $this->assertInstanceOf(stdClass::class, $namesAdd);
        $this->assertSame('Item One', $namesAdd->{'item-1'} ?? null, 'Kept readable item-1 name must be preserved.');
        $this->assertSame('Item Three', $namesAdd->{'item-3'} ?? null, 'Added item-3 name must be populated.');
        $this->assertFalse(property_exists($namesAdd, 'item-2'), 'Unreadable kept item-2 name must not be leaked.');

        // Case 2: Remove item-2, keeping only readable item-1 -> itemsNames must still retain item-1.
        $entityRemove = new CoreEntity('Account', $rawDefs, $this->entityManager);
        $entityRemove->setMultiple(['id' => 'acc-1']);
        $entityRemove->setAsFetched();
        $entityRemove->set('itemsIds', ['item-1']);

        $this->linkCheck->processFields($entityRemove);

        $namesRemove = $entityRemove->get('itemsNames');
        $this->assertInstanceOf(stdClass::class, $namesRemove);
        $this->assertSame('Item One', $namesRemove->{'item-1'} ?? null, 'Kept item-1 name must not be wiped on removal.');

        // Case 3: Clear all links [] -> must NOT query relation at all and must set empty itemsNames.
        $entityClear = new CoreEntity('Account', $rawDefs, $this->entityManager);
        $entityClear->setMultiple(['id' => 'acc-1']);
        $entityClear->setAsFetched();
        $entityClear->set('itemsIds', []);

        $this->linkCheck->processFields($entityClear);

        $namesClear = $entityClear->get('itemsNames');
        $this->assertInstanceOf(stdClass::class, $namesClear);
        $this->assertSame([], (array) $namesClear);

        $this->assertSame(
            [
                [Attribute::ID => ['item-1', 'item-2', 'item-3']],
                [Attribute::ID => ['item-1']],
            ],
            $capturedWheres,
            'noLoad lookup must filter strictly by submitted IDs rather than hydrating the full relation.'
        );
        $this->assertSame(2, $sthCalled, 'noLoad lookup must use sth() streaming cursor.');
    }
}
