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
use Espo\Core\Acl\LinkChecker;
use Espo\Core\Acl\LinkChecker\LinkCheckerFactory;
use Espo\Core\Acl\Table as AclTable;
use Espo\Core\Exceptions\ForbiddenSilent;
use Espo\Core\Field\LinkMultiple;
use Espo\Core\Field\LinkMultipleItem;
use Espo\Core\ORM\Entity as CoreEntity;
use Espo\Core\ORM\EntityManager;
use Espo\Core\ORM\Type\FieldType;
use Espo\Core\Record\Access\LinkCheck;
use Espo\Core\Record\Access\LinkCheck\WysiwygCheck;
use Espo\Core\Utils\Metadata;
use Espo\Entities\User;
use Espo\Modules\Crm\Entities\Account;
use Espo\ORM\Defs;
use Espo\ORM\Defs\EntityDefs;
use Espo\ORM\Entity;
use Espo\ORM\Repository\RDBRepository;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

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

    /**
     * @param array<string, EntityDefs> $entityDefsMap
     * @param string[] $extraValidTypes
     */
    private function registerDefs(array $entityDefsMap, array $extraValidTypes = []): void
    {
        foreach ($extraValidTypes as $type) {
            $entityDefsMap[$type] ??= EntityDefs::fromRaw([
                'attributes' => ['id' => ['type' => Entity::ID], 'name' => ['type' => Entity::VARCHAR]],
            ], $type);
        }

        $rdbRepo = $this->createMock(RDBRepository::class);

        $this->ormDefs->method('hasEntity')->willReturnCallback(
            static fn (string $type): bool => array_key_exists($type, $entityDefsMap)
        );
        $this->ormDefs->method('getEntity')->willReturnCallback(
            static fn (string $type): EntityDefs => $entityDefsMap[$type]
        );
        $this->entityManager->method('hasRepository')->willReturnCallback(
            static fn (string $type): bool => array_key_exists($type, $entityDefsMap)
        );
        $this->entityManager->method('getRepository')->willReturn($rdbRepo);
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
        $this->registerDefs(['CustomRecord' => $entityDefs], ['PublicRef', 'Account']);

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
        $this->registerDefs(['CustomRecord' => $entityDefs], ['PublicRef', 'Account']);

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
        $this->registerDefs(['CustomRecord' => $entityDefs], ['PublicRef', 'Account']);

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
        $this->registerDefs(['Task' => $entityDefs], ['Case']);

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
        $this->registerDefs(['Case' => $entityDefs], [Account::ENTITY_TYPE]);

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
}
