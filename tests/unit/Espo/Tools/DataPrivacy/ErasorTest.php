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

namespace tests\unit\Espo\Tools\DataPrivacy;

use Espo\Core\Acl;
use Espo\Core\Acl\Permission;
use Espo\Core\Acl\Table;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Exceptions\NotFound;
use Espo\Core\FieldProcessing\EmailAddress\AccessChecker as EmailAddressAccessChecker;
use Espo\Core\FieldProcessing\PhoneNumber\AccessChecker as PhoneNumberAccessChecker;
use Espo\Core\Name\Link;
use Espo\Core\ORM\Entity as CoreEntity;
use Espo\Core\ORM\EntityManager;
use Espo\Core\ORM\Type\FieldType;
use Espo\Core\Record\Service as RecordService;
use Espo\Core\Record\ServiceContainer as RecordServiceContainer;
use Espo\Core\Utils\FieldUtil;
use Espo\Core\Utils\Metadata;
use Espo\Entities\Attachment;
use Espo\Entities\EmailAddress;
use Espo\Entities\PhoneNumber;
use Espo\Entities\User;
use Espo\ORM\Entity;
use Espo\ORM\EntityFactory;
use Espo\ORM\Executor\QueryExecutor;
use Espo\ORM\Query\SelectBuilder;
use Espo\ORM\Relation\RelationsMap;
use Espo\ORM\Repository\RDBRelation;
use Espo\ORM\SthCollection;
use Espo\Tools\DataPrivacy\Erasor;
use PDOStatement;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class ErasorTest extends TestCase
{
    private EntityManager&MockObject $entityManager;
    private Acl&MockObject $acl;
    private Metadata&MockObject $metadata;
    private FieldUtil&MockObject $fieldUtil;
    private RecordServiceContainer&MockObject $recordServiceContainer;
    private RecordService&MockObject $recordService;
    private EmailAddressAccessChecker&MockObject $emailAddressAccessChecker;
    private PhoneNumberAccessChecker&MockObject $phoneNumberAccessChecker;
    private User $user;
    private Erasor $erasor;

    private bool $hasActiveCursor = false;
    private bool $ioDuringOpenCursorDetected = false;

    protected function setUp(): void
    {
        $this->hasActiveCursor = false;
        $this->ioDuringOpenCursorDetected = false;

        $this->entityManager = $this->createMock(EntityManager::class);
        $this->acl = $this->createMock(Acl::class);
        $this->metadata = $this->createMock(Metadata::class);
        $this->fieldUtil = $this->createMock(FieldUtil::class);
        $this->recordServiceContainer = $this->createMock(RecordServiceContainer::class);
        $this->recordService = $this->createMock(RecordService::class);
        $this->emailAddressAccessChecker = $this->createMock(EmailAddressAccessChecker::class);
        $this->phoneNumberAccessChecker = $this->createMock(PhoneNumberAccessChecker::class);

        $this->user = $this->createMock(User::class);
        $this->user->method('getId')->willReturn('user-1');

        $this->recordServiceContainer->method('get')->willReturn($this->recordService);
        $this->acl->method('getPermissionLevel')
            ->with(Permission::DATA_PRIVACY)
            ->willReturn(Table::LEVEL_YES);
        $this->acl->method('getScopeForbiddenFieldList')->willReturn([]);
        $this->acl->method('check')->willReturn(true);

        $this->erasor = new Erasor(
            $this->recordServiceContainer,
            $this->emailAddressAccessChecker,
            $this->phoneNumberAccessChecker,
        );
        $this->erasor->setAcl($this->acl);
        $this->erasor->setMetadata($this->metadata);
        $this->erasor->setEntityManager($this->entityManager);
        $this->erasor->setFieldUtil($this->fieldUtil);
        $this->erasor->setUser($this->user);
    }

    public function testEraseAttachmentMultipleRemovesAllRelatedAttachmentsAndMaterializesSthCollection(): void
    {
        $entity = $this->createContactEntity('contact-1');
        $entity->setMultiple([
            'cFilesIds' => ['att-1', 'att-2'],
            'cFilesNames' => (object) ['att-1' => 'a.pdf', 'att-2' => 'b.pdf'],
            'cFilesTypes' => (object) ['att-1' => 'application/pdf', 'att-2' => 'application/pdf'],
        ]);
        $entity->setAsFetched();

        $this->entityManager->method('getEntityById')
            ->with('Contact', 'contact-1')
            ->willReturn($entity);

        $this->metadata->method('get')->willReturnCallback(function (array $path): mixed {
            if ($path === ['entityDefs', 'Contact', 'fields', 'cFiles', 'type']) {
                return FieldType::ATTACHMENT_MULTIPLE;
            }

            return null;
        });

        $this->fieldUtil->method('getActualAttributeList')
            ->with('Contact', 'cFiles')
            ->willReturn(['cFilesIds']);

        $sthCollection = $this->createSthCollection(Attachment::ENTITY_TYPE, [
            ['id' => 'att-1', 'name' => 'a.pdf'],
            ['id' => 'att-2', 'name' => 'b.pdf'],
        ]);

        $relation = $this->createMock(RDBRelation::class);
        $relation->expects($this->once())->method('find')->willReturn($sthCollection);

        $this->entityManager->expects($this->once())
            ->method('getRelation')
            ->with($entity, 'cFiles')
            ->willReturn($relation);

        $removedIds = [];
        $this->entityManager->method('removeEntity')->willReturnCallback(
            function (Entity $removed) use (&$removedIds): void {
                if ($this->hasActiveCursor) {
                    $this->ioDuringOpenCursorDetected = true;
                }

                $removedIds[] = $removed->getId();
            }
        );

        $this->entityManager->expects($this->once())
            ->method('saveEntity')
            ->with($entity);

        $this->erasor->erase('Contact', 'contact-1', ['cFiles']);

        $this->assertSame(['att-1', 'att-2'], $removedIds);
        $this->assertFalse(
            $this->ioDuringOpenCursorDetected,
            'Attachment SthCollection must be materialized before calling removeEntity().'
        );
        $this->assertSame([], $entity->get('cFilesIds'));
        $this->assertFalse($entity->has('cFilesNames'));
        $this->assertFalse($entity->has('cFilesTypes'));
    }

    public function testEraseAttachmentMultipleWithoutRelationClearsAttributesWithoutQueryingRelation(): void
    {
        $entity = $this->createContactEntity('contact-1b');
        $entity->setMultiple([
            'virtualFilesIds' => ['att-9'],
            'virtualFilesNames' => (object) ['att-9' => 'v.pdf'],
            'virtualFilesTypes' => (object) ['att-9' => 'application/pdf'],
        ]);
        $entity->setAsFetched();

        $this->entityManager->method('getEntityById')
            ->with('Contact', 'contact-1b')
            ->willReturn($entity);

        $this->metadata->method('get')->willReturnCallback(function (array $path): mixed {
            if ($path === ['entityDefs', 'Contact', 'fields', 'virtualFiles', 'type']) {
                return FieldType::ATTACHMENT_MULTIPLE;
            }

            return null;
        });

        $this->fieldUtil->method('getActualAttributeList')
            ->with('Contact', 'virtualFiles')
            ->willReturn(['virtualFilesIds']);

        $this->entityManager->expects($this->never())->method('getRelation');
        $this->entityManager->expects($this->never())->method('removeEntity');
        $this->entityManager->expects($this->once())->method('saveEntity')->with($entity);

        $this->erasor->erase('Contact', 'contact-1b', ['virtualFiles']);

        $this->assertSame([], $entity->get('virtualFilesIds'));
        $this->assertFalse($entity->has('virtualFilesNames'));
        $this->assertFalse($entity->has('virtualFilesTypes'));
    }

    public function testEraseEmailAndPhoneMaterializeSthCollectionBeforeCheckingAndSaving(): void
    {
        $entity = $this->createContactEntity('contact-2');
        $entity->setMultiple([
            'emailAddress' => 'alice@example.com',
            'emailAddressData' => [],
            'phoneNumber' => '+1234567890',
            'phoneNumberData' => [],
        ]);
        $entity->setAsFetched();

        $this->entityManager->method('getEntityById')
            ->with('Contact', 'contact-2')
            ->willReturn($entity);

        $this->metadata->method('get')->willReturnCallback(function (array $path): mixed {
            if ($path === ['entityDefs', 'Contact', 'fields', 'emailAddress', 'type']) {
                return FieldType::EMAIL;
            }

            if ($path === ['entityDefs', 'Contact', 'fields', 'phoneNumber', 'type']) {
                return FieldType::PHONE;
            }

            return null;
        });

        $this->fieldUtil->method('getActualAttributeList')->willReturn([]);

        $emailSth = $this->createSthCollection(EmailAddress::ENTITY_TYPE, [
            ['id' => 'ea-1', 'name' => 'alice@example.com', 'optOut' => false],
            ['id' => 'ea-2', 'name' => 'shared@example.com', 'optOut' => false],
        ]);
        $phoneSth = $this->createSthCollection(PhoneNumber::ENTITY_TYPE, [
            ['id' => 'pn-1', 'name' => '+1234567890', 'optOut' => false],
            ['id' => 'pn-2', 'name' => '+1999999999', 'optOut' => false],
        ]);

        $emailRelation = $this->createMock(RDBRelation::class);
        $emailRelation->expects($this->once())->method('find')->willReturn($emailSth);

        $phoneRelation = $this->createMock(RDBRelation::class);
        $phoneRelation->expects($this->once())->method('find')->willReturn($phoneSth);

        $this->entityManager->method('getRelation')->willReturnCallback(
            function (Entity $e, string $link) use ($emailRelation, $phoneRelation): RDBRelation {
                if ($link === Link::EMAIL_ADDRESSES) {
                    return $emailRelation;
                }

                if ($link === Link::PHONE_NUMBERS) {
                    return $phoneRelation;
                }

                $this->fail("Unexpected relation requested: $link");
            }
        );

        $this->emailAddressAccessChecker->method('checkEdit')->willReturnCallback(
            function (User $u, EmailAddress $ea): bool {
                if ($this->hasActiveCursor) {
                    $this->ioDuringOpenCursorDetected = true;
                }

                return $ea->getId() === 'ea-1';
            }
        );

        $this->phoneNumberAccessChecker->method('checkEdit')->willReturnCallback(
            function (User $u, PhoneNumber $pn): bool {
                if ($this->hasActiveCursor) {
                    $this->ioDuringOpenCursorDetected = true;
                }

                return $pn->getId() === 'pn-1';
            }
        );

        $savedRecords = [];
        $this->entityManager->method('saveEntity')->willReturnCallback(
            function (Entity $saved) use (&$savedRecords): void {
                if ($this->hasActiveCursor) {
                    $this->ioDuringOpenCursorDetected = true;
                }

                $savedRecords[] = [
                    'type' => $saved->getEntityType(),
                    'id' => $saved->getId(),
                    'name' => $saved->get('name'),
                    'optOut' => $saved->get('optOut'),
                ];
            }
        );

        $this->erasor->erase('Contact', 'contact-2', ['emailAddress', 'phoneNumber']);

        $this->assertFalse(
            $this->ioDuringOpenCursorDetected,
            'Email/Phone SthCollection must be materialized before access checks and saveEntity().'
        );

        $this->assertSame([
            ['type' => EmailAddress::ENTITY_TYPE, 'id' => 'ea-1', 'name' => 'ERASED:ea-1', 'optOut' => true],
            ['type' => PhoneNumber::ENTITY_TYPE, 'id' => 'pn-1', 'name' => 'ERASED:pn-1', 'optOut' => true],
            ['type' => 'Contact', 'id' => 'contact-2', 'name' => null, 'optOut' => null],
        ], $savedRecords);

        $this->assertFalse($entity->has('emailAddress'));
        $this->assertFalse($entity->has('emailAddressData'));
        $this->assertFalse($entity->has('phoneNumber'));
        $this->assertFalse($entity->has('phoneNumberData'));
    }

    public function testEraseFileAndScalarFields(): void
    {
        $entity = $this->createContactEntity('contact-3');
        $entity->setMultiple([
            'firstName' => 'Alice',
            'photoId' => 'att-photo-1',
        ]);
        $entity->setAsFetched();

        $attachment = new Attachment('Attachment', [
            'attributes' => ['id' => ['type' => Entity::ID]],
        ], $this->entityManager);
        $attachment->set('id', 'att-photo-1');

        $this->entityManager->method('getEntityById')->willReturnCallback(
            function (string $type, string $id) use ($entity, $attachment): ?Entity {
                if ($type === 'Contact' && $id === 'contact-3') {
                    return $entity;
                }

                if ($type === Attachment::ENTITY_TYPE && $id === 'att-photo-1') {
                    return $attachment;
                }

                return null;
            }
        );

        $this->metadata->method('get')->willReturnCallback(function (array $path): mixed {
            if ($path === ['entityDefs', 'Contact', 'fields', 'photo', 'type']) {
                return FieldType::IMAGE;
            }

            if ($path === ['entityDefs', 'Contact', 'fields', 'firstName', 'type']) {
                return FieldType::VARCHAR;
            }

            return null;
        });

        $this->fieldUtil->method('getActualAttributeList')->willReturnCallback(
            fn (string $et, string $field): array => $field === 'photo' ? ['photoId'] : [$field]
        );

        $this->entityManager->expects($this->once())
            ->method('removeEntity')
            ->with($attachment);

        $this->entityManager->expects($this->once())
            ->method('saveEntity')
            ->with($entity);

        $this->erasor->erase('Contact', 'contact-3', ['photo', 'firstName']);

        $this->assertNull($entity->get('photoId'));
        $this->assertNull($entity->get('firstName'));
    }

    public function testEraseThrowsNotFoundWhenEntityMissing(): void
    {
        $this->entityManager->method('getEntityById')->willReturn(null);

        $this->expectException(NotFound::class);

        $this->erasor->erase('Contact', 'missing-id', ['firstName']);
    }

    public function testEraseThrowsForbiddenWhenFieldForbiddenToEdit(): void
    {
        $acl = $this->createMock(Acl::class);
        $acl->method('getPermissionLevel')
            ->with(Permission::DATA_PRIVACY)
            ->willReturn(Table::LEVEL_YES);
        $acl->method('check')->willReturn(true);
        $acl->method('getScopeForbiddenFieldList')
            ->with('Contact', Table::ACTION_EDIT)
            ->willReturn(['secretField']);

        $this->erasor->setAcl($acl);

        $entity = $this->createContactEntity('contact-4');
        $this->entityManager->method('getEntityById')->willReturn($entity);

        $this->expectException(Forbidden::class);

        $this->erasor->erase('Contact', 'contact-4', ['secretField']);
    }

    private function createContactEntity(string $id): CoreEntity
    {
        $defs = [
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'firstName' => ['type' => Entity::VARCHAR],
                'emailAddress' => ['type' => Entity::VARCHAR],
                'emailAddressData' => ['type' => Entity::JSON_ARRAY, 'notStorable' => true],
                'phoneNumber' => ['type' => Entity::VARCHAR],
                'phoneNumberData' => ['type' => Entity::JSON_ARRAY, 'notStorable' => true],
                'photoId' => ['type' => Entity::FOREIGN_ID],
                'cFilesIds' => ['type' => Entity::JSON_ARRAY, 'notStorable' => true],
                'cFilesNames' => ['type' => Entity::JSON_OBJECT, 'notStorable' => true],
                'cFilesTypes' => ['type' => Entity::JSON_OBJECT, 'notStorable' => true],
                'virtualFilesIds' => ['type' => Entity::JSON_ARRAY, 'notStorable' => true],
                'virtualFilesNames' => ['type' => Entity::JSON_OBJECT, 'notStorable' => true],
                'virtualFilesTypes' => ['type' => Entity::JSON_OBJECT, 'notStorable' => true],
            ],
            'relations' => [
                Link::EMAIL_ADDRESSES => ['type' => Entity::MANY_MANY, 'entity' => EmailAddress::ENTITY_TYPE],
                Link::PHONE_NUMBERS => ['type' => Entity::MANY_MANY, 'entity' => PhoneNumber::ENTITY_TYPE],
                'cFiles' => ['type' => Entity::HAS_CHILDREN, 'entity' => Attachment::ENTITY_TYPE],
            ],
        ];

        $entity = new CoreEntity('Contact', $defs, $this->entityManager);
        $entity->set('id', $id);

        return $entity;
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     * @return SthCollection<Entity>
     */
    private function createSthCollection(string $entityType, array $rows): SthCollection
    {
        $index = 0;
        $total = count($rows);

        $sth = $this->createMock(PDOStatement::class);
        $sth->method('fetch')->willReturnCallback(function () use ($rows, &$index, $total) {
            if ($index >= $total) {
                $this->hasActiveCursor = false;

                return false;
            }

            $row = $rows[$index++];

            return $row;
        });

        $queryExecutor = $this->createMock(QueryExecutor::class);
        $queryExecutor->method('execute')->willReturnCallback(function () use ($sth, $total): PDOStatement {
            if ($total > 0) {
                $this->hasActiveCursor = true;
            }

            return $sth;
        });

        $entityFactory = $this->createMock(EntityFactory::class);
        $entityFactory->method('create')->willReturnCallback(function (string $type): Entity {
            if ($type === EmailAddress::ENTITY_TYPE) {
                return new EmailAddress($type, [
                    'attributes' => [
                        'id' => ['type' => Entity::ID],
                        'name' => ['type' => Entity::VARCHAR],
                        'optOut' => ['type' => Entity::BOOL],
                    ],
                ], $this->entityManager);
            }

            if ($type === PhoneNumber::ENTITY_TYPE) {
                return new PhoneNumber($type, [
                    'attributes' => [
                        'id' => ['type' => Entity::ID],
                        'name' => ['type' => Entity::VARCHAR],
                        'optOut' => ['type' => Entity::BOOL],
                    ],
                ], $this->entityManager);
            }

            return new Attachment($type, [
                'attributes' => [
                    'id' => ['type' => Entity::ID],
                    'name' => ['type' => Entity::VARCHAR],
                ],
            ], $this->entityManager);
        });

        $em = $this->createMock(EntityManager::class);
        $em->method('getQueryExecutor')->willReturn($queryExecutor);
        $em->method('getEntityFactory')->willReturn($entityFactory);

        $query = SelectBuilder::create()->from($entityType)->build();

        return SthCollection::fromQuery($query, $em, new RelationsMap());
    }
}
