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
use Espo\Core\ORM\Type\FieldType;
use Espo\Core\Record\Access\LinkCheck;
use Espo\Core\Record\Access\LinkCheck\WysiwygCheck;
use Espo\Core\Utils\Metadata;
use Espo\Entities\Attachment;
use Espo\Entities\User;
use Espo\ORM\BaseEntity;
use Espo\ORM\Defs;
use Espo\ORM\Defs\EntityDefs;
use Espo\ORM\Entity;
use Espo\ORM\EntityManager;
use Espo\ORM\Repository\RDBRepository;
use Espo\ORM\Type\AttributeType;
use Espo\ORM\Type\RelationType;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class LinkCheckSecurityTest extends TestCase
{
    /** @var Defs&MockObject */
    private Defs $ormDefs;
    /** @var EntityManager&MockObject */
    private EntityManager $entityManager;
    /** @var Acl&MockObject */
    private Acl $acl;
    /** @var Metadata&MockObject */
    private Metadata $metadata;
    /** @var User&MockObject */
    private User $user;
    /** @var WysiwygCheck&MockObject */
    private WysiwygCheck $wysiwygCheck;
    /** @var LinkCheckerFactory&MockObject */
    private LinkCheckerFactory $linkCheckerFactory;

    protected function setUp(): void
    {
        $this->ormDefs = $this->createMock(Defs::class);
        $this->entityManager = $this->createMock(EntityManager::class);
        $this->acl = $this->createMock(Acl::class);
        $this->metadata = $this->createMock(Metadata::class);
        $this->user = $this->createMock(User::class);
        $this->wysiwygCheck = $this->createMock(WysiwygCheck::class);
        $this->linkCheckerFactory = $this->createMock(LinkCheckerFactory::class);

        $this->entityManager
            ->method('getDefs')
            ->willReturn($this->ormDefs);
        $this->entityManager
            ->method('hasRepository')
            ->willReturn(true);
        $this->entityManager
            ->method('getRepository')
            ->willReturn($this->createMock(RDBRepository::class));
        $this->ormDefs
            ->method('hasEntity')
            ->willReturn(true);

        $this->user
            ->method('isPortal')
            ->willReturn(false);

        $this->metadata
            ->method('get')
            ->willReturn(null);
    }

    private function createLinkCheck(): LinkCheck
    {
        return new LinkCheck(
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
     * @param array<string, mixed> $values
     */
    private function createAttachment(string $id, array $values = []): Attachment
    {
        $attachment = new Attachment(
            Attachment::ENTITY_TYPE,
            [
                'attributes' => [
                    'id' => ['type' => AttributeType::ID],
                    'name' => ['type' => AttributeType::VARCHAR],
                    'role' => ['type' => AttributeType::VARCHAR],
                    'parentType' => ['type' => AttributeType::VARCHAR],
                    'parentId' => ['type' => AttributeType::FOREIGN_ID],
                    'relatedType' => ['type' => AttributeType::VARCHAR],
                    'relatedId' => ['type' => AttributeType::FOREIGN_ID],
                    'field' => ['type' => AttributeType::VARCHAR],
                    'isBeingUploaded' => ['type' => AttributeType::BOOL],
                ],
            ],
        );

        $attachment->set(array_merge(['id' => $id], $values));
        $attachment->setAsFetched();

        return $attachment;
    }

    public function testProcessLinkFieldsDoesNotSkipSubsequentRelationsWhenNameAttributeMissing(): void
    {
        $entityDefs = EntityDefs::fromRaw([
            'attributes' => [
                'id' => ['type' => AttributeType::ID],
                'firstRelId' => ['type' => AttributeType::FOREIGN_ID],
                // Intentionally no 'firstRelName' attribute.
                'secondRelId' => ['type' => AttributeType::FOREIGN_ID],
                'secondRelName' => ['type' => AttributeType::FOREIGN, 'notStorable' => true],
            ],
            'relations' => [
                'firstRel' => [
                    'type' => RelationType::BELONGS_TO,
                    'entity' => 'Account',
                ],
                'secondRel' => [
                    'type' => RelationType::BELONGS_TO,
                    'entity' => 'Account',
                ],
            ],
            'fields' => [
                'firstRel' => ['type' => FieldType::LINK],
                'secondRel' => ['type' => FieldType::LINK],
            ],
        ], 'TestEntity');

        $this->ormDefs
            ->method('getEntity')
            ->willReturnCallback(
                fn (string $name): EntityDefs => $name === 'TestEntity'
                    ? $entityDefs
                    : EntityDefs::fromRaw([], $name)
            );

        $firstForeign = new BaseEntity('Account', [
            'attributes' => [
                'id' => ['type' => AttributeType::ID],
                'name' => ['type' => AttributeType::VARCHAR],
            ],
        ]);
        $firstForeign->set(['id' => 'acc-1', 'name' => 'Allowed Account']);
        $firstForeign->setAsFetched();

        $secondForeign = new BaseEntity('Account', [
            'attributes' => [
                'id' => ['type' => AttributeType::ID],
                'name' => ['type' => AttributeType::VARCHAR],
            ],
        ]);
        $secondForeign->set(['id' => 'acc-2', 'name' => 'Forbidden Account']);
        $secondForeign->setAsFetched();

        $this->entityManager
            ->method('getEntityById')
            ->willReturnMap([
                ['Account', 'acc-1', $firstForeign],
                ['Account', 'acc-2', $secondForeign],
            ]);

        $this->acl
            ->method('check')
            ->willReturnCallback(
                fn (Entity $target, ?string $action = null): bool =>
                    $target->getId() === 'acc-1' && $action === AclTable::ACTION_READ
            );

        $this->linkCheckerFactory
            ->method('isCreatable')
            ->willReturn(false);

        $entity = new BaseEntity('TestEntity', [
            'attributes' => [
                'id' => ['type' => AttributeType::ID],
                'firstRelId' => ['type' => AttributeType::FOREIGN_ID],
                'secondRelId' => ['type' => AttributeType::FOREIGN_ID],
                'secondRelName' => ['type' => AttributeType::FOREIGN],
            ],
        ]);
        $entity->set(['id' => 'rec-1']);
        $entity->setAsFetched();
        $entity->set([
            'firstRelId' => 'acc-1',
            'secondRelId' => 'acc-2',
        ]);

        $linkCheck = $this->createLinkCheck();

        $this->expectException(ForbiddenSilent::class);

        $linkCheck->processFields($entity);
    }

    public function testProcessLinkFieldsDoesNotSkipSubsequentAttachmentCheckWhenNameAttributeMissing(): void
    {
        $entityDefs = EntityDefs::fromRaw([
            'attributes' => [
                'id' => ['type' => AttributeType::ID],
                'ownerId' => ['type' => AttributeType::FOREIGN_ID],
                // Intentionally no 'ownerName' attribute.
                'fileId' => ['type' => AttributeType::FOREIGN_ID],
                'fileName' => ['type' => AttributeType::FOREIGN, 'notStorable' => true],
            ],
            'relations' => [
                'owner' => [
                    'type' => RelationType::BELONGS_TO,
                    'entity' => 'Account',
                ],
                'file' => [
                    'type' => RelationType::BELONGS_TO,
                    'entity' => Attachment::ENTITY_TYPE,
                ],
            ],
            'fields' => [
                'owner' => ['type' => FieldType::LINK],
                'file' => ['type' => FieldType::FILE],
            ],
        ], 'TestEntity');

        $this->ormDefs
            ->method('getEntity')
            ->willReturnCallback(
                fn (string $name): EntityDefs => $name === 'TestEntity'
                    ? $entityDefs
                    : EntityDefs::fromRaw([], $name)
            );

        $owner = new BaseEntity('Account', [
            'attributes' => [
                'id' => ['type' => AttributeType::ID],
                'name' => ['type' => AttributeType::VARCHAR],
            ],
        ]);
        $owner->set(['id' => 'acc-1', 'name' => 'Allowed Account']);
        $owner->setAsFetched();

        $stolenAttachment = $this->createAttachment('att-stolen', [
            'name' => 'secret.pdf',
            'role' => Attachment::ROLE_ATTACHMENT,
            'relatedType' => 'TestEntity',
            'relatedId' => 'rec-other',
            'field' => 'file',
            'isBeingUploaded' => false,
        ]);

        $this->entityManager
            ->method('getEntityById')
            ->willReturnMap([
                ['Account', 'acc-1', $owner],
                [Attachment::ENTITY_TYPE, 'att-stolen', $stolenAttachment],
            ]);

        $this->acl
            ->method('check')
            ->willReturn(true);

        $this->linkCheckerFactory
            ->method('isCreatable')
            ->willReturn(false);

        $entity = new BaseEntity('TestEntity', [
            'attributes' => [
                'id' => ['type' => AttributeType::ID],
                'ownerId' => ['type' => AttributeType::FOREIGN_ID],
                'fileId' => ['type' => AttributeType::FOREIGN_ID],
                'fileName' => ['type' => AttributeType::FOREIGN],
            ],
        ]);
        $entity->set(['id' => 'rec-1']);
        $entity->setAsFetched();
        $entity->set([
            'ownerId' => 'acc-1',
            'fileId' => 'att-stolen',
        ]);

        $linkCheck = $this->createLinkCheck();

        $this->expectException(ForbiddenSilent::class);
        $this->expectExceptionMessage('Cannot link attachment (TestEntity:file).');

        $linkCheck->processFields($entity);
    }

    public function testProcessLinkFieldsPopulatesSubsequentForeignNameAfterMissingNameAttribute(): void
    {
        $entityDefs = EntityDefs::fromRaw([
            'attributes' => [
                'id' => ['type' => AttributeType::ID],
                'firstRelId' => ['type' => AttributeType::FOREIGN_ID],
                'secondRelId' => ['type' => AttributeType::FOREIGN_ID],
                'secondRelName' => ['type' => AttributeType::FOREIGN, 'notStorable' => true],
            ],
            'relations' => [
                'firstRel' => [
                    'type' => RelationType::BELONGS_TO,
                    'entity' => 'Account',
                ],
                'secondRel' => [
                    'type' => RelationType::BELONGS_TO,
                    'entity' => 'Account',
                ],
            ],
            'fields' => [
                'firstRel' => ['type' => FieldType::LINK],
                'secondRel' => ['type' => FieldType::LINK],
            ],
        ], 'TestEntity');

        $this->ormDefs
            ->method('getEntity')
            ->willReturnCallback(
                fn (string $name): EntityDefs => $name === 'TestEntity'
                    ? $entityDefs
                    : EntityDefs::fromRaw([], $name)
            );

        $firstForeign = new BaseEntity('Account', [
            'attributes' => [
                'id' => ['type' => AttributeType::ID],
                'name' => ['type' => AttributeType::VARCHAR],
            ],
        ]);
        $firstForeign->set(['id' => 'acc-1', 'name' => 'First Account']);
        $firstForeign->setAsFetched();

        $secondForeign = new BaseEntity('Account', [
            'attributes' => [
                'id' => ['type' => AttributeType::ID],
                'name' => ['type' => AttributeType::VARCHAR],
            ],
        ]);
        $secondForeign->set(['id' => 'acc-2', 'name' => 'Second Account']);
        $secondForeign->setAsFetched();

        $this->entityManager
            ->method('getEntityById')
            ->willReturnMap([
                ['Account', 'acc-1', $firstForeign],
                ['Account', 'acc-2', $secondForeign],
            ]);

        $this->acl
            ->method('check')
            ->willReturn(true);

        $this->linkCheckerFactory
            ->method('isCreatable')
            ->willReturn(false);

        $entity = new BaseEntity('TestEntity', [
            'attributes' => [
                'id' => ['type' => AttributeType::ID],
                'firstRelId' => ['type' => AttributeType::FOREIGN_ID],
                'secondRelId' => ['type' => AttributeType::FOREIGN_ID],
                'secondRelName' => ['type' => AttributeType::FOREIGN],
            ],
        ]);
        $entity->set(['id' => 'rec-1']);
        $entity->setAsFetched();
        $entity->set([
            'firstRelId' => 'acc-1',
            'secondRelId' => 'acc-2',
        ]);

        $linkCheck = $this->createLinkCheck();
        $linkCheck->processFields($entity);

        $this->assertSame('Second Account', $entity->get('secondRelName'));
    }

    public function testProcessLinkFieldsClearsNameAndSkipsLookupForEmptyStringForeignId(): void
    {
        $entityDefs = EntityDefs::fromRaw([
            'attributes' => [
                'id' => ['type' => AttributeType::ID],
                'accountId' => ['type' => AttributeType::FOREIGN_ID],
                'accountName' => ['type' => AttributeType::FOREIGN, 'notStorable' => true],
            ],
            'relations' => [
                'account' => [
                    'type' => RelationType::BELONGS_TO,
                    'entity' => 'Account',
                ],
            ],
            'fields' => [
                'account' => ['type' => FieldType::LINK],
            ],
        ], 'TestEntity');

        $this->ormDefs
            ->method('getEntity')
            ->willReturnCallback(
                fn (string $name): EntityDefs => $name === 'TestEntity'
                    ? $entityDefs
                    : EntityDefs::fromRaw([], $name)
            );

        $this->entityManager
            ->expects($this->never())
            ->method('getEntityById');

        $entity = $this->createMock(Entity::class);
        $entity->method('getEntityType')->willReturn('TestEntity');
        $entity->method('isAttributeChanged')->willReturnCallback(
            fn (string $attr): bool => $attr === 'accountId'
        );
        $entity->method('get')->willReturnCallback(
            fn (string $attr): mixed => $attr === 'accountId' ? '' : null
        );
        $entity->expects($this->once())
            ->method('set')
            ->with('accountName', null);

        $linkCheck = $this->createLinkCheck();
        $linkCheck->processFields($entity);
    }

    #[DataProvider('invalidNonStringForeignIdProvider')]
    public function testProcessLinkFieldsRejectsNonStringForeignId(mixed $invalidId): void
    {
        $entityDefs = EntityDefs::fromRaw([
            'attributes' => [
                'id' => ['type' => AttributeType::ID],
                'accountId' => ['type' => AttributeType::FOREIGN_ID],
                'accountName' => ['type' => AttributeType::FOREIGN, 'notStorable' => true],
            ],
            'relations' => [
                'account' => [
                    'type' => RelationType::BELONGS_TO,
                    'entity' => 'Account',
                ],
            ],
            'fields' => [
                'account' => ['type' => FieldType::LINK],
            ],
        ], 'TestEntity');

        $this->ormDefs
            ->method('getEntity')
            ->willReturnCallback(
                fn (string $name): EntityDefs => $name === 'TestEntity'
                    ? $entityDefs
                    : EntityDefs::fromRaw([], $name)
            );

        $this->entityManager
            ->expects($this->never())
            ->method('getEntityById');

        $entity = $this->createMock(Entity::class);
        $entity->method('getEntityType')->willReturn('TestEntity');
        $entity->method('isAttributeChanged')->willReturnCallback(
            fn (string $attr): bool => $attr === 'accountId'
        );
        $entity->method('get')->willReturnCallback(
            fn (string $attr): mixed => $attr === 'accountId' ? $invalidId : null
        );

        $linkCheck = $this->createLinkCheck();

        $this->expectException(ForbiddenSilent::class);
        $this->expectExceptionMessage("Invalid ID attribute for link 'account'.");

        $linkCheck->processFields($entity);
    }

    /**
     * @return array<string, array{mixed}>
     */
    public static function invalidNonStringForeignIdProvider(): array
    {
        return [
            'int' => [12345],
            'array' => [['acc-1']],
            'bool' => [true],
            'object' => [(object) ['id' => 'acc-1']],
        ];
    }

    public function testGetLinkCheckerCachesByEntityTypeAndLinkWithoutCrossEntityCollision(): void
    {
        $entityA = new BaseEntity('EntityA', ['attributes' => ['id' => ['type' => AttributeType::ID]]]);
        $entityA->set(['id' => 'a-1']);
        $entityA->setAsFetched();

        $entityB = new BaseEntity('EntityB', ['attributes' => ['id' => ['type' => AttributeType::ID]]]);
        $entityB->set(['id' => 'b-1']);
        $entityB->setAsFetched();

        $foreign = new BaseEntity('Account', ['attributes' => ['id' => ['type' => AttributeType::ID]]]);
        $foreign->set(['id' => 'f-1']);
        $foreign->setAsFetched();

        $this->acl
            ->method('check')
            ->willReturn(true);

        $checkerA = $this->createMock(LinkChecker::class);
        $checkerA
            ->expects($this->exactly(2))
            ->method('check')
            ->willReturn(true);

        $checkerB = $this->createMock(LinkChecker::class);
        $checkerB
            ->expects($this->once())
            ->method('check')
            ->willReturn(false);

        $isCreatableCalls = [];
        $this->linkCheckerFactory
            ->method('isCreatable')
            ->willReturnCallback(function (string $scope, string $link) use (&$isCreatableCalls): bool {
                $isCreatableCalls[] = $scope . ':' . $link;

                return true;
            });

        $createCalls = [];
        $this->linkCheckerFactory
            ->method('create')
            ->willReturnCallback(function (string $scope, string $link) use (&$createCalls, $checkerA, $checkerB): LinkChecker {
                $createCalls[] = $scope . ':' . $link;

                return $scope === 'EntityA' ? $checkerA : $checkerB;
            });

        $linkCheck = $this->createLinkCheck();

        // First call for EntityA:parent creates and caches checkerA.
        $linkCheck->processLinkForeign($entityA, 'parent', $foreign);
        // Second call for EntityA:parent MUST hit cache (no second create()).
        $linkCheck->processLinkForeign($entityA, 'parent', $foreign);

        $this->assertSame(['EntityA:parent'], $createCalls);
        $this->assertSame(['EntityA:parent'], $isCreatableCalls);

        // Call for EntityB:parent MUST create checkerB (no collision with EntityA:parent) and deny.
        try {
            $linkCheck->processLinkForeign($entityB, 'parent', $foreign);
            $this->fail('Expected ForbiddenSilent for EntityB:parent.');
        } catch (ForbiddenSilent) {
            // Expected.
        }

        $this->assertSame(['EntityA:parent', 'EntityB:parent'], $createCalls);
    }

    public function testGetLinkCheckerCachesNullWhenNotCreatable(): void
    {
        $entityA = new BaseEntity('EntityA', ['attributes' => ['id' => ['type' => AttributeType::ID]]]);
        $entityA->set(['id' => 'a-1']);
        $entityA->setAsFetched();

        $foreign = new BaseEntity('Account', ['attributes' => ['id' => ['type' => AttributeType::ID]]]);
        $foreign->set(['id' => 'f-1']);
        $foreign->setAsFetched();

        $this->acl
            ->method('check')
            ->willReturn(true);

        $this->linkCheckerFactory
            ->expects($this->once())
            ->method('isCreatable')
            ->with('EntityA', 'items')
            ->willReturn(false);

        $this->linkCheckerFactory
            ->expects($this->never())
            ->method('create');

        $linkCheck = $this->createLinkCheck();

        $linkCheck->processLinkForeign($entityA, 'items', $foreign);
        $linkCheck->processLinkForeign($entityA, 'items', $foreign);
    }
}
