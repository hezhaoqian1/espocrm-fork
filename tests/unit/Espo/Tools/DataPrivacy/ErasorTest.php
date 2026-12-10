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

use Espo\Controllers\DataPrivacy as DataPrivacyController;
use Espo\Core\Acl;
use Espo\Core\Acl\Permission;
use Espo\Core\Acl\Table;
use Espo\Core\AclManager;
use Espo\Core\Api\Request;
use Espo\Core\Api\Response;
use Espo\Core\ApplicationState;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Exceptions\NotFound;
use Espo\Core\FieldProcessing\EmailAddress\AccessChecker as EmailAddressAccessChecker;
use Espo\Core\FieldProcessing\PhoneNumber\AccessChecker as PhoneNumberAccessChecker;
use Espo\Core\FieldProcessing\Relation\LinkMultipleSaver;
use Espo\Core\FieldProcessing\Saver\Params as SaverParams;
use Espo\Core\HookManager;
use Espo\Core\Name\Link;
use Espo\Core\ORM\Entity as CoreEntity;
use Espo\Core\ORM\EntityFactory as CoreEntityFactory;
use Espo\Core\ORM\EntityManager;
use Espo\Core\ORM\Repository\Option\SaveOption;
use Espo\Core\ORM\Type\FieldType;
use Espo\Core\Record\Service as RecordService;
use Espo\Core\Record\ServiceContainer as RecordServiceContainer;
use Espo\Core\Utils\Config;
use Espo\Core\Utils\FieldUtil;
use Espo\Core\Utils\Id\RecordIdGenerator;
use Espo\Core\Utils\Metadata;
use Espo\Core\Utils\SystemUser;
use Espo\Entities\Attachment;
use Espo\Entities\Email;
use Espo\Entities\EmailAddress;
use Espo\Entities\PhoneNumber;
use Espo\Entities\User;
use Espo\ORM\Defs;
use Espo\ORM\Defs\EntityDefs;
use Espo\ORM\Defs\Params\AttributeParam;
use Espo\ORM\Entity;
use Espo\ORM\EntityCollection;
use Espo\ORM\EntityFactory;
use Espo\ORM\Executor\QueryExecutor;
use Espo\ORM\Query\SelectBuilder;
use Espo\ORM\Relation\RelationsMap;
use Espo\ORM\Repository\RDBRelation;
use Espo\ORM\Repository\RDBRelationSelectBuilder;
use Espo\ORM\Repository\RDBRepository;
use Espo\ORM\Repository\RDBSelectBuilder;
use Espo\ORM\SthCollection;
use Espo\Repositories\EmailAddress as EmailAddressRepository;
use Espo\Repositories\PhoneNumber as PhoneNumberRepository;
use Espo\Tools\DataPrivacy\Erasor;
use PDOStatement;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use RuntimeException;
use stdClass;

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
        $this->acl->method('getScopeForbiddenAttributeList')->willReturn([]);
        $this->acl->method('getScopeForbiddenLinkList')->willReturn([]);
        $this->acl->method('check')->willReturn(true);
        $this->acl->method('tryCheck')->willReturn(true);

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

    public function testEraseAttachmentMultipleScopesQueryToFieldMaterializesSthAndDefersRemovalUntilAfterSave(): void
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

        $this->configureMetadata([
            'cFiles' => ['type' => FieldType::ATTACHMENT_MULTIPLE],
        ]);

        $this->fieldUtil->method('getActualAttributeList')
            ->with('Contact', 'cFiles')
            ->willReturn(['cFilesIds']);
        $this->fieldUtil->method('getFieldByTypeList')
            ->with('Contact', FieldType::ATTACHMENT_MULTIPLE)
            ->willReturn(['attachments', 'cFiles']);

        $sthCollection = $this->createSthCollection(Attachment::ENTITY_TYPE, [
            ['id' => 'att-1', 'name' => 'a.pdf', 'field' => 'cFiles'],
            ['id' => 'att-2', 'name' => 'b.pdf', 'field' => 'cFiles'],
        ]);

        $relationBuilder = $this->createMock(RDBRelationSelectBuilder::class);
        $relationBuilder->expects($this->once())->method('find')->willReturn($sthCollection);

        $relation = $this->createMock(RDBRelation::class);
        $relation->expects($this->once())
            ->method('where')
            ->with(['field' => 'cFiles'])
            ->willReturn($relationBuilder);

        $this->entityManager->expects($this->once())
            ->method('getRelation')
            ->with($entity, 'cFiles')
            ->willReturn($relation);

        $eventOrder = [];

        $this->entityManager->expects($this->once())
            ->method('saveEntity')
            ->with(
                $entity,
                $this->callback(
                    fn (array $options): bool =>
                        !empty($options[SaveOption::SKIP_AUDITED]) &&
                        !empty($options[SaveOption::NO_STREAM])
                )
            )
            ->willReturnCallback(function () use (&$eventOrder): void {
                $eventOrder[] = 'saveEntity';
            });

        $removedIds = [];
        $this->entityManager->method('removeEntity')->willReturnCallback(
            function (Entity $removed) use (&$removedIds, &$eventOrder): void {
                if ($this->hasActiveCursor) {
                    $this->ioDuringOpenCursorDetected = true;
                }

                $removedIds[] = $removed->getId();
                $eventOrder[] = 'remove:' . $removed->getId();
            }
        );

        $this->erasor->erase('Contact', 'contact-1', ['cFiles']);

        $this->assertSame(['att-1', 'att-2'], $removedIds);
        $this->assertSame(['saveEntity', 'remove:att-1', 'remove:att-2'], $eventOrder);
        $this->assertFalse(
            $this->ioDuringOpenCursorDetected,
            'Attachment SthCollection must be materialized before calling removeEntity().'
        );
        $this->assertFalse(
            $entity->has('cFilesIds'),
            'cFilesIds must be cleared so LinkMultipleSaver does not re-query or unrelate field IS NULL rows.'
        );
        $this->assertFalse($entity->has('cFilesNames'));
        $this->assertFalse($entity->has('cFilesTypes'));
    }

    public function testEraseAttachmentMultipleDoesNotDeleteFilesWhenSaveEntityThrows(): void
    {
        $entity = $this->createContactEntity('contact-save-fail');
        $entity->setMultiple([
            'cFilesIds' => ['att-1'],
            'cFilesNames' => (object) ['att-1' => 'secret.pdf'],
            'cFilesTypes' => (object) ['att-1' => 'application/pdf'],
        ]);
        $entity->setAsFetched();

        $this->entityManager->method('getEntityById')
            ->with('Contact', 'contact-save-fail')
            ->willReturn($entity);

        $this->configureMetadata([
            'cFiles' => ['type' => FieldType::ATTACHMENT_MULTIPLE],
        ]);
        $this->fieldUtil->method('getFieldByTypeList')
            ->with('Contact', FieldType::ATTACHMENT_MULTIPLE)
            ->willReturn(['attachments', 'cFiles']);

        $this->entityManager->method('saveEntity')
            ->willThrowException(new RuntimeException('DB write failed'));

        $this->entityManager->expects($this->never())->method('getRelation');
        $this->entityManager->expects($this->never())->method('removeEntity');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('DB write failed');

        $this->erasor->erase('Contact', 'contact-save-fail', ['cFiles']);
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

        $this->configureMetadata([
            'virtualFiles' => ['type' => FieldType::ATTACHMENT_MULTIPLE],
        ]);

        $this->fieldUtil->method('getActualAttributeList')
            ->with('Contact', 'virtualFiles')
            ->willReturn(['virtualFilesIds']);

        $this->entityManager->expects($this->never())->method('getRelation');
        $this->entityManager->expects($this->never())->method('removeEntity');
        $this->entityManager->expects($this->once())
            ->method('saveEntity')
            ->with($entity, [SaveOption::SKIP_AUDITED => true, SaveOption::NO_STREAM => true]);

        $this->erasor->erase('Contact', 'contact-1b', ['virtualFiles']);

        $this->assertFalse($entity->has('virtualFilesIds'));
        $this->assertFalse($entity->has('virtualFilesNames'));
        $this->assertFalse($entity->has('virtualFilesTypes'));
    }

    public function testEraseEmailAndPhoneMaterializeSthAndUnrelateUneditableSharedRecords(): void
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

        $this->configureMetadata([
            'emailAddress' => ['type' => FieldType::EMAIL],
            'phoneNumber' => ['type' => FieldType::PHONE],
        ]);

        $this->fieldUtil->method('getActualAttributeList')->willReturn([]);

        $emailSth = $this->createSthCollection(EmailAddress::ENTITY_TYPE, [
            ['id' => 'ea-1', 'name' => 'alice@example.com', 'optOut' => false],
            ['id' => 'ea-2', 'name' => 'shared@example.com', 'optOut' => false],
        ]);
        $phoneSth = $this->createSthCollection(PhoneNumber::ENTITY_TYPE, [
            ['id' => 'pn-1', 'name' => '+1234567890', 'optOut' => false],
            ['id' => 'pn-2', 'name' => '+1999999999', 'optOut' => false],
        ]);

        $unrelatedEmailIds = [];
        $emailRelation = $this->createMock(RDBRelation::class);
        $emailRelation->expects($this->once())->method('find')->willReturn($emailSth);
        $emailRelation->expects($this->once())->method('unrelate')->willReturnCallback(
            function (Entity $e) use (&$unrelatedEmailIds): void {
                if ($this->hasActiveCursor) {
                    $this->ioDuringOpenCursorDetected = true;
                }

                $unrelatedEmailIds[] = $e->getId();
            }
        );

        $unrelatedPhoneIds = [];
        $phoneRelation = $this->createMock(RDBRelation::class);
        $phoneRelation->expects($this->once())->method('find')->willReturn($phoneSth);
        $phoneRelation->expects($this->once())->method('unrelate')->willReturnCallback(
            function (Entity $e) use (&$unrelatedPhoneIds): void {
                if ($this->hasActiveCursor) {
                    $this->ioDuringOpenCursorDetected = true;
                }

                $unrelatedPhoneIds[] = $e->getId();
            }
        );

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
            function (Entity $saved, array $options = []) use (&$savedRecords): void {
                if ($this->hasActiveCursor) {
                    $this->ioDuringOpenCursorDetected = true;
                }

                $savedRecords[] = [
                    'type' => $saved->getEntityType(),
                    'id' => $saved->getId(),
                    'name' => $saved->get('name'),
                    'optOut' => $saved->get('optOut'),
                    'skipAudited' => !empty($options[SaveOption::SKIP_AUDITED]),
                ];
            }
        );

        $this->erasor->erase('Contact', 'contact-2', ['emailAddress', 'phoneNumber']);

        $this->assertFalse(
            $this->ioDuringOpenCursorDetected,
            'Email/Phone SthCollection must be materialized before access checks, unrelate(), and saveEntity().'
        );

        $this->assertSame(['ea-2'], $unrelatedEmailIds);
        $this->assertSame(['pn-2'], $unrelatedPhoneIds);

        $this->assertSame([
            ['type' => 'Contact', 'id' => 'contact-2', 'name' => null, 'optOut' => null, 'skipAudited' => true],
            ['type' => EmailAddress::ENTITY_TYPE, 'id' => 'ea-1', 'name' => 'ERASED:ea-1', 'optOut' => true, 'skipAudited' => false],
            ['type' => PhoneNumber::ENTITY_TYPE, 'id' => 'pn-1', 'name' => 'ERASED:pn-1', 'optOut' => true, 'skipAudited' => false],
        ], $savedRecords);

        $this->assertFalse($entity->has('emailAddress'));
        $this->assertFalse($entity->has('emailAddressData'));
        $this->assertFalse($entity->has('phoneNumber'));
        $this->assertFalse($entity->has('phoneNumberData'));
    }

    public function testEraseEmailAndPhonePromoteRemainingRecordToPrimaryWhenSharedPrimaryIsUnrelated(): void
    {
        $entity = $this->createContactEntity('contact-primary');
        $entity->setMultiple([
            'emailAddress' => 'shared@corp.com',
            'emailAddressData' => [],
            'phoneNumber' => '+1000000000',
            'phoneNumberData' => [],
        ]);
        $entity->setAsFetched();

        $this->entityManager->method('getEntityById')
            ->with('Contact', 'contact-primary')
            ->willReturn($entity);

        $this->configureMetadata([
            'emailAddress' => ['type' => FieldType::EMAIL],
            'phoneNumber' => ['type' => FieldType::PHONE],
        ]);

        $eaSharedPrimary = new EmailAddress(EmailAddress::ENTITY_TYPE, [
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'name' => ['type' => Entity::VARCHAR],
                'optOut' => ['type' => Entity::BOOL],
            ],
        ], $this->entityManager);
        $eaSharedPrimary->setMultiple(['id' => 'ea-primary', 'name' => 'shared@corp.com', 'optOut' => false]);

        $eaEditableSecondary = new EmailAddress(EmailAddress::ENTITY_TYPE, [
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'name' => ['type' => Entity::VARCHAR],
                'optOut' => ['type' => Entity::BOOL],
            ],
        ], $this->entityManager);
        $eaEditableSecondary->setMultiple(['id' => 'ea-secondary', 'name' => 'personal@home.com', 'optOut' => false]);

        $pnSharedPrimary = new PhoneNumber(PhoneNumber::ENTITY_TYPE, [
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'name' => ['type' => Entity::VARCHAR],
                'optOut' => ['type' => Entity::BOOL],
            ],
        ], $this->entityManager);
        $pnSharedPrimary->setMultiple(['id' => 'pn-primary', 'name' => '+1000000000', 'optOut' => false]);

        $pnEditableSecondary = new PhoneNumber(PhoneNumber::ENTITY_TYPE, [
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'name' => ['type' => Entity::VARCHAR],
                'optOut' => ['type' => Entity::BOOL],
            ],
        ], $this->entityManager);
        $pnEditableSecondary->setMultiple(['id' => 'pn-secondary', 'name' => '+12223334444', 'optOut' => false]);

        $emailRelation = $this->createMock(RDBRelation::class);
        $emailRelation->expects($this->once())
            ->method('find')
            ->willReturn(new EntityCollection([$eaSharedPrimary, $eaEditableSecondary], EmailAddress::ENTITY_TYPE));
        $emailRelation->expects($this->once())
            ->method('unrelate')
            ->with($eaSharedPrimary, [SaveOption::NO_STREAM => true]);
        $emailRelation->expects($this->once())
            ->method('getColumn')
            ->with($eaEditableSecondary, 'primary')
            ->willReturn(false);
        $emailRelation->expects($this->once())
            ->method('updateColumns')
            ->with($eaEditableSecondary, ['primary' => true]);

        $phoneRelation = $this->createMock(RDBRelation::class);
        $phoneRelation->expects($this->once())
            ->method('find')
            ->willReturn(new EntityCollection([$pnSharedPrimary, $pnEditableSecondary], PhoneNumber::ENTITY_TYPE));
        $phoneRelation->expects($this->once())
            ->method('unrelate')
            ->with($pnSharedPrimary, [SaveOption::NO_STREAM => true]);
        $phoneRelation->expects($this->once())
            ->method('getColumn')
            ->with($pnEditableSecondary, 'primary')
            ->willReturn(false);
        $phoneRelation->expects($this->once())
            ->method('updateColumns')
            ->with($pnEditableSecondary, ['primary' => true]);

        $this->entityManager->method('getRelation')->willReturnCallback(
            fn (Entity $e, string $link): RDBRelation =>
                $link === Link::EMAIL_ADDRESSES ? $emailRelation : $phoneRelation
        );

        $this->emailAddressAccessChecker->method('checkEdit')->willReturnCallback(
            fn (User $u, EmailAddress $ea): bool => $ea->getId() === 'ea-secondary'
        );
        $this->phoneNumberAccessChecker->method('checkEdit')->willReturnCallback(
            fn (User $u, PhoneNumber $pn): bool => $pn->getId() === 'pn-secondary'
        );

        $this->erasor->erase('Contact', 'contact-primary', ['emailAddress', 'phoneNumber']);
    }

    public function testEraseEmailAttachmentsIncludesNullFieldRowsAndClearsHasAttachmentFlag(): void
    {
        $email = new Email(Email::ENTITY_TYPE, [
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'hasAttachment' => ['type' => Entity::BOOL],
                'attachmentsIds' => ['type' => Entity::JSON_ARRAY, 'notStorable' => true],
                'attachmentsNames' => ['type' => Entity::JSON_OBJECT, 'notStorable' => true],
                'attachmentsTypes' => ['type' => Entity::JSON_OBJECT, 'notStorable' => true],
            ],
            'relations' => [
                'attachments' => ['type' => Entity::HAS_CHILDREN, 'entity' => Attachment::ENTITY_TYPE],
            ],
        ], $this->entityManager);
        $email->setMultiple([
            'id' => 'email-1',
            'hasAttachment' => true,
            'attachmentsIds' => ['att-legacy-null'],
        ]);
        $email->setAsFetched();

        $this->entityManager->method('getEntityById')
            ->with(Email::ENTITY_TYPE, 'email-1')
            ->willReturn($email);

        $this->configureMetadata([
            'attachments' => ['type' => FieldType::ATTACHMENT_MULTIPLE],
        ], Email::ENTITY_TYPE);

        $this->fieldUtil->method('getFieldByTypeList')
            ->with(Email::ENTITY_TYPE, FieldType::ATTACHMENT_MULTIPLE)
            ->willReturn(['attachments']);

        $legacyAtt = new Attachment(Attachment::ENTITY_TYPE, [
            'attributes' => ['id' => ['type' => Entity::ID], 'field' => ['type' => Entity::VARCHAR]],
        ], $this->entityManager);
        $legacyAtt->setMultiple(['id' => 'att-legacy-null', 'field' => null]);

        // Must explicitly filter field = 'attachments' OR field IS NULL (never unfiltered find() which deletes other fields' attachments).
        $relSelect = $this->createMock(RDBRelationSelectBuilder::class);
        $relSelect->expects($this->once())
            ->method('find')
            ->willReturn(new EntityCollection([$legacyAtt], Attachment::ENTITY_TYPE));

        $relation = $this->createMock(RDBRelation::class);
        $relation->expects($this->once())
            ->method('where')
            ->with(['OR' => [['field' => 'attachments'], ['field' => null]]])
            ->willReturn($relSelect);

        $this->entityManager->expects($this->once())
            ->method('getRelation')
            ->with($email, 'attachments')
            ->willReturn($relation);

        $this->entityManager->expects($this->once())
            ->method('saveEntity')
            ->with($email, [SaveOption::SKIP_AUDITED => true, SaveOption::NO_STREAM => true]);

        $this->entityManager->expects($this->once())
            ->method('removeEntity')
            ->with($legacyAtt);

        $this->erasor->erase(Email::ENTITY_TYPE, 'email-1', ['attachments']);

        $this->assertFalse($email->get('hasAttachment'));
    }

    public function testEraseEmailAttachmentsWithOtherAttachmentMultipleFieldDoesNotDeleteOtherFieldsAttachments(): void
    {
        $email = new Email(Email::ENTITY_TYPE, [
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'hasAttachment' => ['type' => Entity::BOOL],
                'attachmentsIds' => ['type' => Entity::JSON_ARRAY, 'notStorable' => true],
                'cConfidentialDocsIds' => ['type' => Entity::JSON_ARRAY, 'notStorable' => true],
            ],
            'relations' => [
                'attachments' => ['type' => Entity::HAS_CHILDREN, 'entity' => Attachment::ENTITY_TYPE],
                'cConfidentialDocs' => ['type' => Entity::HAS_CHILDREN, 'entity' => Attachment::ENTITY_TYPE],
            ],
        ], $this->entityManager);
        $email->setMultiple([
            'id' => 'email-multi-att',
            'hasAttachment' => true,
            'attachmentsIds' => ['att-1'],
            'cConfidentialDocsIds' => ['att-secret'],
        ]);
        $email->setAsFetched();

        $this->entityManager->method('getEntityById')
            ->with(Email::ENTITY_TYPE, 'email-multi-att')
            ->willReturn($email);

        $this->configureMetadata([
            'attachments' => ['type' => FieldType::ATTACHMENT_MULTIPLE],
            'cConfidentialDocs' => ['type' => FieldType::ATTACHMENT_MULTIPLE],
        ], Email::ENTITY_TYPE);

        $this->fieldUtil->method('getFieldByTypeList')
            ->with(Email::ENTITY_TYPE, FieldType::ATTACHMENT_MULTIPLE)
            ->willReturn(['attachments', 'cConfidentialDocs']);

        $att1 = new Attachment(Attachment::ENTITY_TYPE, [
            'attributes' => ['id' => ['type' => Entity::ID], 'field' => ['type' => Entity::VARCHAR]],
        ], $this->entityManager);
        $att1->setMultiple(['id' => 'att-1', 'field' => 'attachments']);

        $relSelect = $this->createMock(RDBRelationSelectBuilder::class);
        $relSelect->expects($this->once())
            ->method('find')
            ->willReturn(new EntityCollection([$att1], Attachment::ENTITY_TYPE));

        $relation = $this->createMock(RDBRelation::class);
        $relation->expects($this->once())
            ->method('where')
            ->with(['OR' => [['field' => 'attachments'], ['field' => null]]])
            ->willReturn($relSelect);

        $this->entityManager->expects($this->once())
            ->method('getRelation')
            ->with($email, 'attachments')
            ->willReturn($relation);

        $this->entityManager->expects($this->once())->method('removeEntity')->with($att1);
        $this->entityManager->expects($this->once())->method('saveEntity');

        $this->erasor->erase(Email::ENTITY_TYPE, 'email-multi-att', ['attachments']);

        $this->assertFalse($email->get('hasAttachment'));
    }

    public function testEraseNotNullJsonObjectWithEmptyOrInvalidDefaultFallsBackToEmptyObject(): void
    {
        $entity = new CoreEntity('Contact', [
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'metaEmpty' => [
                    'type' => Entity::JSON_OBJECT,
                    AttributeParam::NOT_NULL => true,
                    AttributeParam::DEFAULT => '',
                ],
                'metaInvalidList' => [
                    'type' => Entity::JSON_OBJECT,
                    AttributeParam::NOT_NULL => true,
                    AttributeParam::DEFAULT => '[]',
                ],
                'metaValid' => [
                    'type' => Entity::JSON_OBJECT,
                    AttributeParam::NOT_NULL => true,
                    AttributeParam::DEFAULT => '{"ok":true}',
                ],
            ],
            'relations' => [],
        ], $this->entityManager);
        $entity->setMultiple([
            'id' => 'contact-json-not-null',
            'metaEmpty' => (object) ['secret' => 1],
            'metaInvalidList' => (object) ['secret' => 2],
            'metaValid' => (object) ['secret' => 3],
        ]);
        $entity->setAsFetched();

        $this->entityManager->method('getEntityById')
            ->with('Contact', 'contact-json-not-null')
            ->willReturn($entity);

        $this->configureMetadata([
            'metaEmpty' => ['type' => FieldType::JSON_OBJECT, 'notNull' => true, 'default' => ''],
            'metaInvalidList' => ['type' => FieldType::JSON_OBJECT, 'notNull' => true, 'default' => '[]'],
            'metaValid' => ['type' => FieldType::JSON_OBJECT, 'notNull' => true, 'default' => '{"ok":true}'],
        ]);

        $this->fieldUtil->method('getActualAttributeList')->willReturnCallback(
            fn (string $et, string $field): array => [$field]
        );
        $this->fieldUtil->method('getNotActualAttributeList')->willReturn([]);

        $this->entityManager->expects($this->once())->method('saveEntity');

        $this->erasor->erase('Contact', 'contact-json-not-null', ['metaEmpty', 'metaInvalidList', 'metaValid']);

        $this->assertEquals((object) [], $entity->get('metaEmpty'));
        $this->assertEquals((object) [], $entity->get('metaInvalidList'));
        $this->assertEquals((object) ['ok' => true], $entity->get('metaValid'));
    }

    public function testEraseRejectsLinkRestrictedOnlyViaScopeForbiddenLinkList(): void
    {
        $acl = $this->createMock(Acl::class);
        $acl->method('getPermissionLevel')
            ->with(Permission::DATA_PRIVACY)
            ->willReturn(Table::LEVEL_YES);
        $acl->method('tryCheck')->willReturn(true);
        $acl->method('check')->willReturn(true);
        $acl->method('getScopeForbiddenFieldList')
            ->with('User', Table::ACTION_EDIT)
            ->willReturn([]);
        $acl->method('getScopeForbiddenAttributeList')
            ->with('User', Table::ACTION_EDIT)
            ->willReturn([]);
        // Simulates entityAcl.User.links.dashboardTemplate.onlyAdmin = true (not under fields!).
        $acl->method('getScopeForbiddenLinkList')
            ->with('User', Table::ACTION_EDIT)
            ->willReturn(['dashboardTemplate']);

        $this->erasor->setAcl($acl);

        $userEntity = new CoreEntity('User', [
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'dashboardTemplateId' => ['type' => Entity::FOREIGN_ID],
                'dashboardTemplateName' => ['type' => Entity::FOREIGN],
            ],
            'relations' => [
                'dashboardTemplate' => ['type' => Entity::BELONGS_TO, 'entity' => 'Template'],
            ],
        ], $this->entityManager);
        $userEntity->setMultiple(['id' => 'user-self', 'dashboardTemplateId' => 'tpl-1']);
        $userEntity->setAsFetched();

        $this->entityManager->method('getEntityById')
            ->with('User', 'user-self')
            ->willReturn($userEntity);

        $this->configureMetadata([
            'dashboardTemplate' => ['type' => FieldType::LINK],
        ], 'User');

        $this->fieldUtil->method('getAttributeList')
            ->with('User', 'dashboardTemplate')
            ->willReturn(['dashboardTemplateId', 'dashboardTemplateName']);

        $this->entityManager->expects($this->never())->method('saveEntity');

        $this->expectException(Forbidden::class);
        $this->expectExceptionMessage("Field 'dashboardTemplate' is forbidden to edit.");

        $this->erasor->erase('User', 'user-self', ['dashboardTemplate']);
    }

    public function testEraseRejectsEmailAndPhoneFieldsWhenUnderlyingLinksAreForbidden(): void
    {
        $acl = $this->createMock(Acl::class);
        $acl->method('getPermissionLevel')
            ->with(Permission::DATA_PRIVACY)
            ->willReturn(Table::LEVEL_YES);
        $acl->method('tryCheck')->willReturn(true);
        $acl->method('check')->willReturn(true);
        $acl->method('getScopeForbiddenFieldList')->willReturn([]);
        $acl->method('getScopeForbiddenAttributeList')->willReturn([]);
        $acl->method('getScopeForbiddenLinkList')
            ->with('Contact', Table::ACTION_EDIT)
            ->willReturn([Link::EMAIL_ADDRESSES, Link::PHONE_NUMBERS]);

        $this->erasor->setAcl($acl);

        $entity = $this->createContactEntity('contact-forbidden-ep-links');
        $entity->setAsFetched();

        $this->entityManager->method('getEntityById')
            ->with('Contact', 'contact-forbidden-ep-links')
            ->willReturn($entity);

        $this->configureMetadata([
            'emailAddress' => ['type' => FieldType::EMAIL],
            'emailAddressIsOptedOut' => ['type' => FieldType::BOOL],
            'emailAddressIsInvalid' => ['type' => FieldType::BOOL],
            'phoneNumber' => ['type' => FieldType::PHONE],
            'phoneNumberIsOptedOut' => ['type' => FieldType::BOOL],
            'phoneNumberIsInvalid' => ['type' => FieldType::BOOL],
        ]);

        $this->fieldUtil->method('getAttributeList')->willReturnMap([
            ['Contact', 'emailAddress', ['emailAddress', 'emailAddressData', 'emailAddressIsOptedOut', 'emailAddressIsInvalid']],
            ['Contact', 'emailAddressIsOptedOut', ['emailAddressIsOptedOut']],
            ['Contact', 'emailAddressIsInvalid', ['emailAddressIsInvalid']],
            ['Contact', 'phoneNumber', ['phoneNumber', 'phoneNumberData', 'phoneNumberIsOptedOut', 'phoneNumberIsInvalid']],
            ['Contact', 'phoneNumberIsOptedOut', ['phoneNumberIsOptedOut']],
            ['Contact', 'phoneNumberIsInvalid', ['phoneNumberIsInvalid']],
        ]);

        $this->entityManager->expects($this->never())->method('saveEntity');

        foreach (
            [
                'emailAddress',
                'emailAddressIsOptedOut',
                'emailAddressIsInvalid',
                'phoneNumber',
                'phoneNumberIsOptedOut',
                'phoneNumberIsInvalid',
            ] as $field
        ) {
            try {
                $this->erasor->erase('Contact', 'contact-forbidden-ep-links', [$field]);
                $this->fail("Expected Forbidden for '$field' when underlying link is forbidden.");
            } catch (Forbidden $e) {
                $this->assertSame("Field '$field' is forbidden to edit.", $e->getMessage());
            }
        }
    }

    public function testEraseRejectsAliasFieldSharingAttributeWithGenericForbiddenLink(): void
    {
        $acl = $this->createMock(Acl::class);
        $acl->method('getPermissionLevel')
            ->with(Permission::DATA_PRIVACY)
            ->willReturn(Table::LEVEL_YES);
        $acl->method('tryCheck')->willReturn(true);
        $acl->method('check')->willReturn(true);
        $acl->method('getScopeForbiddenFieldList')->willReturn([]);
        $acl->method('getScopeForbiddenAttributeList')->willReturn([]);
        // Link 'account' is forbidden via entityAcl.links, while alias field 'accountIdAlias' shares 'accountId'.
        $acl->method('getScopeForbiddenLinkList')
            ->with('Contact', Table::ACTION_EDIT)
            ->willReturn(['account']);

        $this->erasor->setAcl($acl);

        $entity = $this->createContactEntity('contact-generic-forbidden-link');
        $entity->setAsFetched();

        $this->entityManager->method('getEntityById')
            ->with('Contact', 'contact-generic-forbidden-link')
            ->willReturn($entity);

        $this->configureMetadata([
            'account' => ['type' => FieldType::LINK],
            'accountIdAlias' => ['type' => FieldType::VARCHAR],
        ]);

        $this->fieldUtil->method('getAttributeList')->willReturnMap([
            ['Contact', 'account', ['accountId', 'accountName']],
            ['Contact', 'accountIdAlias', ['accountId']],
        ]);

        $this->entityManager->expects($this->never())->method('saveEntity');

        $this->expectException(Forbidden::class);
        $this->expectExceptionMessage("Field 'accountIdAlias' is forbidden to edit.");

        $this->erasor->erase('Contact', 'contact-generic-forbidden-link', ['accountIdAlias']);
    }

    public function testEraseNotNullDecimalAndDateDefaultsSanitizeInvalidAndPreserveValidValues(): void
    {
        $entity = new CoreEntity('Contact', [
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'decBad' => [
                    'type' => Entity::VARCHAR,
                    AttributeParam::DB_TYPE => 'decimal',
                    AttributeParam::SCALE => 2,
                    AttributeParam::NOT_NULL => true,
                    AttributeParam::DEFAULT => 'not-a-number',
                ],
                'decSpace' => [
                    'type' => Entity::VARCHAR,
                    AttributeParam::DB_TYPE => 'decimal',
                    AttributeParam::SCALE => 2,
                    AttributeParam::NOT_NULL => true,
                    AttributeParam::DEFAULT => '   ',
                ],
                'decPadded' => [
                    'type' => Entity::VARCHAR,
                    AttributeParam::DB_TYPE => 'decimal',
                    AttributeParam::SCALE => 2,
                    AttributeParam::NOT_NULL => true,
                    AttributeParam::DEFAULT => ' 12.3 ',
                ],
                'decSciInt' => [
                    'type' => Entity::VARCHAR,
                    AttributeParam::DB_TYPE => 'decimal',
                    AttributeParam::SCALE => 2,
                    AttributeParam::NOT_NULL => true,
                    AttributeParam::DEFAULT => '1e5',
                ],
                'decSciFrac' => [
                    'type' => Entity::VARCHAR,
                    AttributeParam::DB_TYPE => 'decimal',
                    AttributeParam::SCALE => 2,
                    AttributeParam::NOT_NULL => true,
                    AttributeParam::DEFAULT => '1.5e2',
                ],
                'decInf' => [
                    'type' => Entity::VARCHAR,
                    AttributeParam::DB_TYPE => 'decimal',
                    AttributeParam::SCALE => 2,
                    AttributeParam::NOT_NULL => true,
                    AttributeParam::DEFAULT => INF,
                ],
                'decNan' => [
                    'type' => Entity::VARCHAR,
                    AttributeParam::DB_TYPE => 'decimal',
                    AttributeParam::SCALE => 2,
                    AttributeParam::NOT_NULL => true,
                    AttributeParam::DEFAULT => NAN,
                ],
                'decBool' => [
                    'type' => Entity::VARCHAR,
                    AttributeParam::DB_TYPE => 'decimal',
                    AttributeParam::SCALE => 2,
                    AttributeParam::NOT_NULL => true,
                    AttributeParam::DEFAULT => true,
                ],
                'decValid' => [
                    'type' => Entity::VARCHAR,
                    AttributeParam::DB_TYPE => 'decimal',
                    AttributeParam::SCALE => 2,
                    AttributeParam::NOT_NULL => true,
                    AttributeParam::DEFAULT => '42.5',
                ],
                'dateSpace' => [
                    'type' => Entity::DATE,
                    AttributeParam::NOT_NULL => true,
                    AttributeParam::DEFAULT => '   ',
                ],
                'dateInvalid' => [
                    'type' => Entity::DATE,
                    AttributeParam::NOT_NULL => true,
                    AttributeParam::DEFAULT => '2026-02-30',
                ],
                'dateNonString' => [
                    'type' => Entity::DATE,
                    AttributeParam::NOT_NULL => true,
                    AttributeParam::DEFAULT => false,
                ],
                'dateValid' => [
                    'type' => Entity::DATE,
                    AttributeParam::NOT_NULL => true,
                    AttributeParam::DEFAULT => ' 2026-03-15 ',
                ],
                'dtSpace' => [
                    'type' => Entity::DATETIME,
                    AttributeParam::NOT_NULL => true,
                    AttributeParam::DEFAULT => '  ',
                ],
                'dtDateOnly' => [
                    'type' => Entity::DATETIME,
                    AttributeParam::NOT_NULL => true,
                    AttributeParam::DEFAULT => '2026-01-01',
                ],
                'dtInvalid' => [
                    'type' => Entity::DATETIME,
                    AttributeParam::NOT_NULL => true,
                    AttributeParam::DEFAULT => 'not-a-date',
                ],
                'dtValidShort' => [
                    'type' => Entity::DATETIME,
                    AttributeParam::NOT_NULL => true,
                    AttributeParam::DEFAULT => '2026-03-15 10:30',
                ],
                'floatInf' => [
                    'type' => Entity::FLOAT,
                    AttributeParam::NOT_NULL => true,
                    AttributeParam::DEFAULT => INF,
                ],
                'floatNan' => [
                    'type' => Entity::FLOAT,
                    AttributeParam::NOT_NULL => true,
                    AttributeParam::DEFAULT => NAN,
                ],
                'floatValid' => [
                    'type' => Entity::FLOAT,
                    AttributeParam::NOT_NULL => true,
                    AttributeParam::DEFAULT => 3.5,
                ],
            ],
            'relations' => [],
        ], $this->entityManager);
        $entity->setMultiple([
            'id' => 'contact-dec-date-not-null',
            'decBad' => '12.34',
            'decSpace' => '56.78',
            'decPadded' => '99.99',
            'decSciInt' => '11.11',
            'decSciFrac' => '22.22',
            'decInf' => '33.33',
            'decNan' => '44.44',
            'decBool' => '55.55',
            'decValid' => '66.66',
            'dateSpace' => '2026-01-01',
            'dateInvalid' => '2026-01-02',
            'dateNonString' => '2026-01-03',
            'dateValid' => '2026-01-04',
            'dtSpace' => '2026-01-01 12:00:00',
            'dtDateOnly' => '2026-01-02 12:00:00',
            'dtInvalid' => '2026-01-03 12:00:00',
            'dtValidShort' => '2026-01-04 12:00:00',
            'floatInf' => 1.5,
            'floatNan' => 2.5,
            'floatValid' => 9.5,
        ]);
        $entity->setAsFetched();

        $this->entityManager->method('getEntityById')
            ->with('Contact', 'contact-dec-date-not-null')
            ->willReturn($entity);

        $fields = [
            'decBad' => ['type' => FieldType::VARCHAR, 'notNull' => true, 'default' => 'not-a-number'],
            'decSpace' => ['type' => FieldType::VARCHAR, 'notNull' => true, 'default' => '   '],
            'decPadded' => ['type' => FieldType::VARCHAR, 'notNull' => true, 'default' => ' 12.3 '],
            'decSciInt' => ['type' => FieldType::VARCHAR, 'notNull' => true, 'default' => '1e5'],
            'decSciFrac' => ['type' => FieldType::VARCHAR, 'notNull' => true, 'default' => '1.5e2'],
            'decInf' => ['type' => FieldType::VARCHAR, 'notNull' => true, 'default' => INF],
            'decNan' => ['type' => FieldType::VARCHAR, 'notNull' => true, 'default' => NAN],
            'decBool' => ['type' => FieldType::VARCHAR, 'notNull' => true, 'default' => true],
            'decValid' => ['type' => FieldType::VARCHAR, 'notNull' => true, 'default' => '42.5'],
            'dateSpace' => ['type' => FieldType::DATE, 'notNull' => true, 'default' => '   '],
            'dateInvalid' => ['type' => FieldType::DATE, 'notNull' => true, 'default' => '2026-02-30'],
            'dateNonString' => ['type' => FieldType::DATE, 'notNull' => true, 'default' => false],
            'dateValid' => ['type' => FieldType::DATE, 'notNull' => true, 'default' => ' 2026-03-15 '],
            'dtSpace' => ['type' => FieldType::DATETIME, 'notNull' => true, 'default' => '  '],
            'dtDateOnly' => ['type' => FieldType::DATETIME, 'notNull' => true, 'default' => '2026-01-01'],
            'dtInvalid' => ['type' => FieldType::DATETIME, 'notNull' => true, 'default' => 'not-a-date'],
            'dtValidShort' => ['type' => FieldType::DATETIME, 'notNull' => true, 'default' => '2026-03-15 10:30'],
            'floatInf' => ['type' => FieldType::FLOAT, 'notNull' => true, 'default' => INF],
            'floatNan' => ['type' => FieldType::FLOAT, 'notNull' => true, 'default' => NAN],
            'floatValid' => ['type' => FieldType::FLOAT, 'notNull' => true, 'default' => 3.5],
        ];
        $this->configureMetadata($fields);

        $this->fieldUtil->method('getActualAttributeList')->willReturnCallback(
            fn (string $et, string $field): array => [$field]
        );
        $this->fieldUtil->method('getNotActualAttributeList')->willReturn([]);

        $this->entityManager->expects($this->once())->method('saveEntity');

        $this->erasor->erase('Contact', 'contact-dec-date-not-null', array_keys($fields));

        $this->assertSame('0.00', $entity->get('decBad'));
        $this->assertSame('0.00', $entity->get('decSpace'));
        $this->assertSame('12.30', $entity->get('decPadded'));
        $this->assertSame('0.00', $entity->get('decSciInt'));
        $this->assertSame('0.00', $entity->get('decSciFrac'));
        $this->assertSame('0.00', $entity->get('decInf'));
        $this->assertSame('0.00', $entity->get('decNan'));
        $this->assertSame('0.00', $entity->get('decBool'));
        $this->assertSame('42.50', $entity->get('decValid'));
        $this->assertSame('1970-01-01', $entity->get('dateSpace'));
        $this->assertSame('1970-01-01', $entity->get('dateInvalid'));
        $this->assertSame('1970-01-01', $entity->get('dateNonString'));
        $this->assertSame('2026-03-15', $entity->get('dateValid'));
        $this->assertSame('1970-01-01 00:00:00', $entity->get('dtSpace'));
        $this->assertSame('1970-01-01 00:00:00', $entity->get('dtDateOnly'));
        $this->assertSame('1970-01-01 00:00:00', $entity->get('dtInvalid'));
        $this->assertSame('2026-03-15 10:30:00', $entity->get('dtValidShort'));
        $this->assertSame(0.0, $entity->get('floatInf'));
        $this->assertSame(0.0, $entity->get('floatNan'));
        $this->assertSame(3.5, $entity->get('floatValid'));
    }

    public function testPhoneNumberBeforeSaveClearsNumericForErasedPrefixAndExtractsDigitsOtherwise(): void
    {
        $em = $this->createMock(EntityManager::class);
        $phoneRepo = new PhoneNumberRepository(
            PhoneNumber::ENTITY_TYPE,
            $em,
            $this->createMock(CoreEntityFactory::class),
            $this->createMock(Metadata::class),
            $this->createMock(HookManager::class),
            $this->createMock(ApplicationState::class),
            $this->createMock(RecordIdGenerator::class),
            $this->createMock(SystemUser::class),
            new RelationsMap(),
        );

        $beforeSave = new ReflectionMethod(PhoneNumberRepository::class, 'beforeSave');

        $erasedPhone = new PhoneNumber(PhoneNumber::ENTITY_TYPE, [
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'name' => ['type' => Entity::VARCHAR],
                'numeric' => ['type' => Entity::VARCHAR],
            ],
        ], $em);
        $erasedPhone->setMultiple(['id' => 'pn-1', 'name' => '+15551234567', 'numeric' => '15551234567']);
        $erasedPhone->setAsFetched();
        $erasedPhone->set('name', 'ERASED:12345');

        $beforeSave->invoke($phoneRepo, $erasedPhone, []);
        $this->assertNull($erasedPhone->get('numeric'));

        $normalPhone = new PhoneNumber(PhoneNumber::ENTITY_TYPE, [
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'name' => ['type' => Entity::VARCHAR],
                'numeric' => ['type' => Entity::VARCHAR],
            ],
        ], $em);
        $normalPhone->setMultiple(['id' => 'pn-2', 'name' => '+1 (555) 123-4567']);

        $beforeSave->invoke($phoneRepo, $normalPhone, []);
        $this->assertSame('15551234567', $normalPhone->get('numeric'));
    }

    public function testEraseBlocksCompositeFieldEditAclBypassViaSubFieldAliasing(): void
    {
        $acl = $this->createMock(Acl::class);
        $acl->method('getPermissionLevel')
            ->with(Permission::DATA_PRIVACY)
            ->willReturn(Table::LEVEL_YES);
        $acl->method('tryCheck')->willReturn(true);
        $acl->method('check')->willReturn(true);
        $acl->method('getScopeForbiddenFieldList')
            ->with('Contact', Table::ACTION_EDIT)
            ->willReturn(['address']);
        $acl->method('getScopeForbiddenAttributeList')
            ->with('Contact', Table::ACTION_EDIT)
            ->willReturn(['addressStreet', 'addressCity']);

        $this->erasor->setAcl($acl);
        $this->configureMetadata([
            'addressStreet' => ['type' => FieldType::VARCHAR],
        ]);
        $this->fieldUtil->method('getAttributeList')
            ->with('Contact', 'addressStreet')
            ->willReturn(['addressStreet']);

        $entity = $this->createContactEntity('contact-acl-bypass');
        $this->entityManager->method('getEntityById')->willReturn($entity);
        $this->entityManager->expects($this->never())->method('saveEntity');

        $this->expectException(Forbidden::class);

        $this->erasor->erase('Contact', 'contact-acl-bypass', ['addressStreet']);
    }

    public function testEraseHandlesJavascriptDefaultsDateDecimalAndCompositeSubAttributesSafely(): void
    {
        $entity = new CoreEntity('Contact', [
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'birthDate' => ['type' => Entity::DATE, AttributeParam::NOT_NULL => true],
                'eventAt' => ['type' => Entity::DATETIME, AttributeParam::NOT_NULL => true],
                'strictDecimal' => [
                    'type' => Entity::VARCHAR,
                    AttributeParam::DB_TYPE => 'decimal',
                    AttributeParam::SCALE => 2,
                    AttributeParam::NOT_NULL => true,
                ],
                'amount' => ['type' => Entity::FLOAT, AttributeParam::NOT_NULL => true, AttributeParam::DEFAULT => 0.0],
                'amountCurrency' => ['type' => Entity::VARCHAR],
            ],
            'relations' => [],
        ], $this->entityManager);
        $entity->setMultiple([
            'id' => 'contact-edge-types',
            'birthDate' => '1990-05-15',
            'eventAt' => '2026-01-01 12:00:00',
            'strictDecimal' => '123.45',
            'amount' => 500.0,
            'amountCurrency' => 'USD',
        ]);
        $entity->setAsFetched();

        $this->entityManager->method('getEntityById')
            ->with('Contact', 'contact-edge-types')
            ->willReturn($entity);

        $this->configureMetadata([
            'birthDate' => [
                'type' => FieldType::DATE,
                'notNull' => true,
                'default' => 'javascript: return this.dateTime.getToday();',
            ],
            'eventAt' => [
                'type' => FieldType::DATETIME,
                'notNull' => true,
            ],
            'strictDecimal' => [
                'type' => FieldType::DECIMAL,
                'notNull' => true,
            ],
            'amount' => [
                'type' => FieldType::CURRENCY,
                'notNull' => true,
                'default' => 100,
            ],
        ]);

        $this->fieldUtil->method('getActualAttributeList')->willReturnCallback(
            fn (string $et, string $field): array =>
                $field === 'amount' ? ['amount', 'amountCurrency'] : [$field]
        );

        $this->entityManager->expects($this->once())
            ->method('saveEntity')
            ->with($entity, [SaveOption::SKIP_AUDITED => true, SaveOption::NO_STREAM => true]);

        $this->erasor->erase('Contact', 'contact-edge-types', [
            'birthDate',
            'eventAt',
            'strictDecimal',
            'amount',
        ]);

        $this->assertSame('1970-01-01', $entity->get('birthDate'));
        $this->assertSame('1970-01-01 00:00:00', $entity->get('eventAt'));
        $this->assertSame('0.00', $entity->get('strictDecimal'));
        $this->assertSame(0.0, $entity->get('amount'));
        $this->assertNull(
            $entity->get('amountCurrency'),
            'Parent currency field notNull/default must not bleed onto nullable sub-attribute amountCurrency.'
        );
    }

    public function testEraseNoSaveLinkMultipleUnrelatesAllSilentlyAfterSave(): void
    {
        $entity = $this->createContactEntity('contact-nosave');
        $entity->setAsFetched();

        $this->entityManager->method('getEntityById')
            ->with('Contact', 'contact-nosave')
            ->willReturn($entity);

        $this->configureMetadata([
            'teams' => ['type' => FieldType::LINK_MULTIPLE, 'noSave' => true],
        ]);

        $team = new CoreEntity('Team', ['attributes' => ['id' => ['type' => Entity::ID]]], $this->entityManager);
        $team->set('id', 'team-99');

        $relation = $this->createMock(RDBRelation::class);
        $relation->expects($this->once())
            ->method('find')
            ->willReturn(new EntityCollection([$team], 'Team'));
        $relation->expects($this->once())
            ->method('unrelate')
            ->with($team, [SaveOption::NO_STREAM => true]);

        $this->entityManager->expects($this->once())
            ->method('getRelation')
            ->with($entity, 'teams')
            ->willReturn($relation);

        $this->entityManager->expects($this->once())
            ->method('saveEntity')
            ->with($entity, [SaveOption::SKIP_AUDITED => true, SaveOption::NO_STREAM => true]);

        $this->erasor->erase('Contact', 'contact-nosave', ['teams']);
    }

    public function testLinkMultipleSaverForwardsNoStreamAndSilentOptionsToUnrelateById(): void
    {
        $entity = $this->createContactEntity('contact-lms');
        $entity->setMultiple(['teamsIds' => ['team-1']]);
        $entity->setAsFetched();
        $entity->set('teamsIds', []);

        $team = new CoreEntity('Team', ['attributes' => ['id' => ['type' => Entity::ID]]], $this->entityManager);
        $team->set('id', 'team-1');

        $relation = $this->createMock(RDBRelation::class);
        $relation->expects($this->once())
            ->method('find')
            ->willReturn(new EntityCollection([$team], 'Team'));
        $relation->expects($this->once())
            ->method('unrelateById')
            ->with(
                'team-1',
                $this->callback(
                    fn (array $opts): bool => !empty($opts[SaveOption::NO_STREAM])
                )
            );

        $repo = $this->createMock(RDBRepository::class);
        $repo->method('getRelation')->with($entity, 'teams')->willReturn($relation);

        $entityDefs = EntityDefs::fromRaw([
            'fields' => ['teams' => ['type' => FieldType::LINK_MULTIPLE]],
            'attributes' => ['teamsIds' => ['type' => Entity::JSON_ARRAY, 'isLinkMultipleIdList' => true]],
            'relations' => ['teams' => ['type' => Entity::MANY_MANY, 'entity' => 'Team']],
        ], 'Contact');

        $ormDefs = $this->createMock(Defs::class);
        $ormDefs->method('getEntity')->with('Contact')->willReturn($entityDefs);

        $em = $this->createMock(EntityManager::class);
        $em->method('getDefs')->willReturn($ormDefs);
        $em->method('getRDBRepository')->with('Contact')->willReturn($repo);

        $saver = new LinkMultipleSaver($em);
        $saver->process($entity, 'teams', SaverParams::create()->withRawOptions([SaveOption::NO_STREAM => true]));
    }

    public function testEraseUsesTryCheckSoNonAclScopesThrowForbiddenInsteadOfNotImplemented(): void
    {
        $acl = $this->createMock(Acl::class);
        $acl->method('getPermissionLevel')
            ->with(Permission::DATA_PRIVACY)
            ->willReturn(Table::LEVEL_YES);
        $acl->expects($this->never())->method('check');
        $acl->expects($this->once())
            ->method('tryCheck')
            ->with('Contact', Table::ACTION_EDIT)
            ->willReturn(false);

        $this->erasor->setAcl($acl);
        $this->configureMetadata([]);

        $this->expectException(Forbidden::class);

        $this->erasor->erase('Contact', 'id-1', ['firstName']);
    }

    public function testEraseEmailAndPhoneGuardMissingRelations(): void
    {
        $entity = new CoreEntity('CustomEntity', [
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'emailAddress' => ['type' => Entity::VARCHAR],
                'emailAddressData' => ['type' => Entity::JSON_ARRAY, 'notStorable' => true],
                'phoneNumber' => ['type' => Entity::VARCHAR],
                'phoneNumberData' => ['type' => Entity::JSON_ARRAY, 'notStorable' => true],
            ],
            'relations' => [],
        ], $this->entityManager);
        $entity->setMultiple([
            'id' => 'custom-1',
            'emailAddress' => 'x@example.com',
            'phoneNumber' => '+15551234',
        ]);
        $entity->setAsFetched();

        $this->entityManager->method('getEntityById')
            ->with('CustomEntity', 'custom-1')
            ->willReturn($entity);

        $this->configureMetadata([
            'emailAddress' => ['type' => FieldType::EMAIL],
            'phoneNumber' => ['type' => FieldType::PHONE],
        ], 'CustomEntity');

        $this->fieldUtil->method('getActualAttributeList')->willReturnCallback(
            fn (string $et, string $field): array => [$field]
        );

        $this->entityManager->expects($this->never())->method('getRelation');
        $this->entityManager->expects($this->once())
            ->method('saveEntity')
            ->with($entity, [SaveOption::SKIP_AUDITED => true, SaveOption::NO_STREAM => true]);

        $this->erasor->erase('CustomEntity', 'custom-1', ['emailAddress', 'phoneNumber']);

        $this->assertTrue($entity->has('emailAddress'));
        $this->assertNull($entity->get('emailAddress'));
        $this->assertTrue($entity->has('phoneNumber'));
        $this->assertNull($entity->get('phoneNumber'));
    }

    public function testEraseLinkMultipleSetsEmptyArrayAndClearsNamesAndColumns(): void
    {
        $entity = $this->createContactEntity('contact-lm');
        $entity->setMultiple([
            'teamsIds' => ['team-1', 'team-2'],
            'teamsNames' => (object) ['team-1' => 'Sales', 'team-2' => 'Support'],
            'teamsColumns' => (object) ['team-1' => (object) ['role' => 'Owner']],
        ]);
        $entity->setAsFetched();

        $this->entityManager->method('getEntityById')
            ->with('Contact', 'contact-lm')
            ->willReturn($entity);

        $this->configureMetadata([
            'teams' => ['type' => FieldType::LINK_MULTIPLE],
        ]);

        $this->fieldUtil->method('getActualAttributeList')
            ->with('Contact', 'teams')
            ->willReturn(['teamsIds', 'teamsColumns']);

        $this->entityManager->expects($this->once())
            ->method('saveEntity')
            ->with($entity, [SaveOption::SKIP_AUDITED => true, SaveOption::NO_STREAM => true]);

        $this->erasor->erase('Contact', 'contact-lm', ['teams']);

        $this->assertSame([], $entity->get('teamsIds'));
        $this->assertFalse($entity->has('teamsNames'));
        $this->assertFalse($entity->has('teamsColumns'));
    }

    public function testEraseBoolNotNullAndJsonArrayFieldsUseSafeNonNullValues(): void
    {
        $entity = $this->createContactEntity('contact-types');
        $entity->setMultiple([
            'doNotCall' => true,
            'tags' => ['vip', 'sensitive'],
            'strictCode' => 'SECRET-99',
            'strictCount' => 42,
            'strictDefault' => 'CUSTOM-VALUE',
            'firstName' => 'Alice',
        ]);
        $entity->setAsFetched();

        $this->entityManager->method('getEntityById')
            ->with('Contact', 'contact-types')
            ->willReturn($entity);

        $this->configureMetadata([
            'doNotCall' => ['type' => FieldType::BOOL],
            'tags' => ['type' => FieldType::MULTI_ENUM],
            'strictCode' => ['type' => FieldType::VARCHAR, 'notNull' => true],
            'strictCount' => ['type' => FieldType::INT, 'notNull' => true],
            'strictDefault' => ['type' => FieldType::VARCHAR, 'notNull' => true, 'default' => 'N/A'],
            'firstName' => ['type' => FieldType::VARCHAR],
        ]);

        $this->fieldUtil->method('getActualAttributeList')->willReturnCallback(
            fn (string $et, string $field): array => [$field]
        );

        $this->entityManager->expects($this->once())
            ->method('saveEntity')
            ->with($entity, [SaveOption::SKIP_AUDITED => true, SaveOption::NO_STREAM => true]);

        $this->erasor->erase('Contact', 'contact-types', [
            'doNotCall',
            'tags',
            'strictCode',
            'strictCount',
            'strictDefault',
            'firstName',
        ]);

        $this->assertFalse($entity->get('doNotCall'));
        $this->assertSame([], $entity->get('tags'));
        $this->assertSame('', $entity->get('strictCode'));
        $this->assertSame(0, $entity->get('strictCount'));
        $this->assertSame('N/A', $entity->get('strictDefault'));
        $this->assertNull($entity->get('firstName'));
    }

    public function testEraseFileAndScalarFieldsClearFileNameAndDeferAttachmentRemovalUntilAfterSave(): void
    {
        $entity = $this->createContactEntity('contact-3');
        $entity->setMultiple([
            'firstName' => 'Alice',
            'photoId' => 'att-photo-1',
            'photoName' => 'alice-passport.jpg',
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

        $this->configureMetadata([
            'photo' => ['type' => FieldType::IMAGE],
            'firstName' => ['type' => FieldType::VARCHAR],
        ]);

        $this->fieldUtil->method('getActualAttributeList')->willReturnCallback(
            fn (string $et, string $field): array => $field === 'photo' ? ['photoId'] : [$field]
        );
        $this->fieldUtil->method('getNotActualAttributeList')->willReturnCallback(
            fn (string $et, string $field): array => $field === 'photo' ? ['photoName'] : []
        );

        $order = [];
        $this->entityManager->expects($this->once())
            ->method('saveEntity')
            ->with($entity, [SaveOption::SKIP_AUDITED => true, SaveOption::NO_STREAM => true])
            ->willReturnCallback(function () use (&$order): void {
                $order[] = 'saveEntity';
            });

        $this->entityManager->expects($this->once())
            ->method('removeEntity')
            ->with($attachment)
            ->willReturnCallback(function () use (&$order): void {
                $order[] = 'removeEntity';
            });

        $this->erasor->erase('Contact', 'contact-3', ['photo', 'firstName']);

        $this->assertSame(['saveEntity', 'removeEntity'], $order);
        $this->assertNull($entity->get('photoId'));
        $this->assertFalse($entity->has('photoName'));
        $this->assertNull($entity->get('firstName'));
    }

    public function testEraseDeduplicatesFieldList(): void
    {
        $entity = $this->createContactEntity('contact-dup');
        $entity->setMultiple(['cFilesIds' => ['att-1']]);
        $entity->setAsFetched();

        $this->entityManager->method('getEntityById')
            ->with('Contact', 'contact-dup')
            ->willReturn($entity);

        $this->configureMetadata([
            'cFiles' => ['type' => FieldType::ATTACHMENT_MULTIPLE],
        ]);
        $this->fieldUtil->method('getFieldByTypeList')
            ->with('Contact', FieldType::ATTACHMENT_MULTIPLE)
            ->willReturn(['attachments', 'cFiles']);

        $att = new Attachment(Attachment::ENTITY_TYPE, [
            'attributes' => ['id' => ['type' => Entity::ID]],
        ], $this->entityManager);
        $att->set('id', 'att-1');

        $relationBuilder = $this->createMock(RDBRelationSelectBuilder::class);
        $relationBuilder->expects($this->once())
            ->method('find')
            ->willReturn(new EntityCollection([$att], Attachment::ENTITY_TYPE));

        $relation = $this->createMock(RDBRelation::class);
        $relation->expects($this->once())
            ->method('where')
            ->with(['field' => 'cFiles'])
            ->willReturn($relationBuilder);

        $this->entityManager->expects($this->once())
            ->method('getRelation')
            ->with($entity, 'cFiles')
            ->willReturn($relation);

        $this->entityManager->expects($this->once())
            ->method('saveEntity')
            ->with($entity, [SaveOption::SKIP_AUDITED => true, SaveOption::NO_STREAM => true]);

        $this->entityManager->expects($this->once())
            ->method('removeEntity')
            ->with($att);

        $this->erasor->erase('Contact', 'contact-dup', ['cFiles', 'cFiles']);
    }

    public function testEraseChecksScopeEditAclBeforeFetchingEntity(): void
    {
        $acl = $this->createMock(Acl::class);
        $acl->method('getPermissionLevel')
            ->with(Permission::DATA_PRIVACY)
            ->willReturn(Table::LEVEL_YES);
        $acl->expects($this->once())
            ->method('tryCheck')
            ->with('Contact', Table::ACTION_EDIT)
            ->willReturn(false);

        $this->erasor->setAcl($acl);
        $this->configureMetadata([]);

        $this->entityManager->expects($this->never())->method('getEntityById');

        $this->expectException(Forbidden::class);

        $this->erasor->erase('Contact', 'secret-id', ['firstName']);
    }

    public function testEraseRejectsInvalidEntityTypeWithBadRequest(): void
    {
        $this->metadata->method('get')->willReturn(null);
        $this->entityManager->expects($this->never())->method('getEntityById');

        $this->expectException(BadRequest::class);

        $this->erasor->erase('NonExistentEntity', 'id-1', ['firstName']);
    }

    public function testEraseThrowsNotFoundWhenEntityMissing(): void
    {
        $this->configureMetadata([]);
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
        $acl->method('tryCheck')->willReturn(true);
        $acl->expects($this->once())
            ->method('getScopeForbiddenFieldList')
            ->with('Contact', Table::ACTION_EDIT)
            ->willReturn(['secretField']);
        $acl->method('getScopeForbiddenAttributeList')->willReturn([]);

        $this->erasor->setAcl($acl);
        $this->configureMetadata([]);

        $entity = $this->createContactEntity('contact-4');
        $this->entityManager->method('getEntityById')->willReturn($entity);

        $this->expectException(Forbidden::class);
        $this->expectExceptionMessage("Field 'secretField' is forbidden to edit.");

        $this->erasor->erase('Contact', 'contact-4', ['secretField']);
    }

    public function testEraseRejectsReadOnlyAfterCreateFieldsWithForbidden(): void
    {
        $entity = new CoreEntity('Note', [
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'isInternal' => ['type' => Entity::BOOL, AttributeParam::NOT_NULL => true],
            ],
            'relations' => [],
        ], $this->entityManager);
        $entity->setMultiple(['id' => 'note-internal-1', 'isInternal' => true]);
        $entity->setAsFetched();

        $this->entityManager->method('getEntityById')
            ->with('Note', 'note-internal-1')
            ->willReturn($entity);

        $this->configureMetadata([
            'isInternal' => ['type' => FieldType::BOOL, 'readOnlyAfterCreate' => true],
        ], 'Note');

        $this->entityManager->expects($this->never())->method('saveEntity');

        $this->expectException(Forbidden::class);
        $this->expectExceptionMessage("Field 'isInternal' is forbidden to edit.");

        $this->erasor->erase('Note', 'note-internal-1', ['isInternal']);
    }

    public function testEraseRejectsCompositeSubFieldAliasOfReadOnlyAfterCreateParentField(): void
    {
        $entity = new CoreEntity('Opportunity', [
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'amount' => ['type' => Entity::FLOAT],
                'amountCurrency' => ['type' => Entity::VARCHAR],
            ],
            'relations' => [],
        ], $this->entityManager);
        $entity->setMultiple([
            'id' => 'opp-1',
            'amount' => 1000.0,
            'amountCurrency' => 'USD',
        ]);
        $entity->setAsFetched();

        $this->entityManager->method('getEntityById')
            ->with('Opportunity', 'opp-1')
            ->willReturn($entity);

        // Parent 'amount' has readOnlyAfterCreate=true; generated sub-field 'amountCurrency' does NOT carry the flag.
        $this->configureMetadata([
            'amount' => ['type' => FieldType::CURRENCY, 'readOnlyAfterCreate' => true],
            'amountCurrency' => ['type' => FieldType::ENUM],
        ], 'Opportunity');

        $this->fieldUtil->method('getAttributeList')->willReturnCallback(
            fn (string $et, string $field): array =>
                $field === 'amount' ? ['amount', 'amountCurrency'] : [$field]
        );

        $this->entityManager->expects($this->never())->method('saveEntity');

        $this->expectException(Forbidden::class);
        $this->expectExceptionMessage("Field 'amountCurrency' is forbidden to edit.");

        $this->erasor->erase('Opportunity', 'opp-1', ['amountCurrency']);
    }

    public function testEraseRejectsUnknownFieldWithBadRequest(): void
    {
        $entity = $this->createContactEntity('contact-unknown-field');
        $this->entityManager->method('getEntityById')
            ->with('Contact', 'contact-unknown-field')
            ->willReturn($entity);

        $this->configureMetadata([
            'firstName' => ['type' => FieldType::VARCHAR],
        ]);

        $this->entityManager->expects($this->never())->method('saveEntity');

        $this->expectException(BadRequest::class);

        $this->erasor->erase('Contact', 'contact-unknown-field', ['nonExistentField']);
    }

    public function testControllerRejectsNonStringEntityTypeIdAndFieldListElements(): void
    {
        $controller = new DataPrivacyController($this->erasor, $this->acl);
        $response = $this->createMock(Response::class);

        $invalidPayloads = [
            (object) ['entityType' => ['Contact'], 'id' => 'id-1', 'fieldList' => ['firstName']],
            (object) ['entityType' => 'Contact', 'id' => 12345, 'fieldList' => ['firstName']],
            (object) ['entityType' => 'Contact', 'id' => 'id-1', 'fieldList' => [123]],
            (object) ['entityType' => 'Contact', 'id' => 'id-1', 'fieldList' => ['']],
            (object) ['entityType' => 'Contact', 'id' => 'id-1', 'fieldList' => [['nested']]],
        ];

        foreach ($invalidPayloads as $idx => $payload) {
            $request = $this->createMock(Request::class);
            $request->method('getParsedBody')->willReturn($payload);

            try {
                $controller->postActionErase($request, $response);
                $this->fail("Expected BadRequest for invalid payload #$idx.");
            } catch (BadRequest) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testEmailAddressAccessCheckerAllowsLinkedPortalUserOfContact(): void
    {
        $contact = $this->createContactEntity('contact-portal-1');

        $portalUser = $this->createMock(User::class);
        $portalUser->method('isPortal')->willReturn(true);
        $portalUser->method('get')->willReturnCallback(
            fn (string $attr): mixed => $attr === 'contactId' ? 'contact-portal-1' : null
        );

        $emailAddress = new EmailAddress(EmailAddress::ENTITY_TYPE, [
            'attributes' => ['id' => ['type' => Entity::ID]],
        ], $this->entityManager);
        $emailAddress->set('id', 'ea-portal-1');

        $repo = $this->createMock(EmailAddressRepository::class);
        $repo->method('getEntityListByAddressId')
            ->with('ea-portal-1', $contact)
            ->willReturn([$portalUser]);

        $em = $this->createMock(EntityManager::class);
        $em->method('getRepository')->with('EmailAddress')->willReturn($repo);

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('checkEntityEdit')->willReturn(false);

        $checker = new EmailAddressAccessChecker($em, $aclManager);

        $this->assertTrue(
            $checker->checkEdit($this->user, $emailAddress, $contact),
            'Portal user belonging to the same Contact must not block editing/erasing the Contact email address.'
        );
    }

    public function testEmailAddressAndPhoneNumberRepositoriesDoNotUseSthForBoundedEntityLookups(): void
    {
        $item = new CoreEntity('EntityEmailAddress', [
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'entityType' => ['type' => Entity::VARCHAR],
                'entityId' => ['type' => Entity::ID],
            ],
        ], $this->entityManager);
        $item->setMultiple(['entityType' => 'Contact', 'entityId' => 'c-1']);

        $contact = $this->createContactEntity('c-1');

        // EmailAddressRepository::getEntityListByAddressId
        $emailSelect = $this->createMock(RDBSelectBuilder::class);
        $emailSelect->method('where')->willReturnSelf();
        $emailSelect->method('limit')->willReturnSelf();
        $emailSelect->method('find')->willReturn(new EntityCollection([$item], 'EntityEmailAddress'));

        $emailRelRepo = $this->createMock(RDBRepository::class);
        $emailRelRepo->expects($this->never())->method('sth');
        $emailRelRepo->expects($this->once())->method('select')->with(['entityType', 'entityId'])->willReturn($emailSelect);

        $em1 = $this->createMock(EntityManager::class);
        $em1->method('getRDBRepository')->with(EmailAddress::RELATION_ENTITY_EMAIL_ADDRESS)->willReturn($emailRelRepo);
        $em1->method('hasRepository')->with('Contact')->willReturn(true);
        $em1->method('getEntityById')->with('Contact', 'c-1')->willReturn($contact);

        $emailRepo = new EmailAddressRepository(
            EmailAddress::ENTITY_TYPE,
            $em1,
            $this->createMock(CoreEntityFactory::class),
            $this->createMock(Metadata::class),
            $this->createMock(HookManager::class),
            $this->createMock(ApplicationState::class),
            $this->createMock(RecordIdGenerator::class),
            $this->createMock(SystemUser::class),
            new RelationsMap(),
        );
        $this->assertSame([$contact], $emailRepo->getEntityListByAddressId('ea-1'));

        // EmailAddressRepository::getEntityByAddress
        $emailByAddrSelect = $this->createMock(RDBSelectBuilder::class);
        $emailByAddrSelect->expects($this->never())->method('sth');
        $emailByAddrSelect->method('select')->willReturnSelf();
        $emailByAddrSelect->method('join')->willReturnSelf();
        $emailByAddrSelect->method('where')->willReturnSelf();
        $emailByAddrSelect->method('order')->willReturnSelf();
        $emailByAddrSelect->method('limit')->willReturnSelf();
        $emailByAddrSelect->method('find')->willReturn(new EntityCollection([$item], 'EntityEmailAddress'));

        $emailRelRepo2 = $this->createMock(RDBRepository::class);
        $emailRelRepo2->method('select')->willReturn($emailByAddrSelect);

        $em1b = $this->createMock(EntityManager::class);
        $em1b->method('getRDBRepository')->with(EmailAddress::RELATION_ENTITY_EMAIL_ADDRESS)->willReturn($emailRelRepo2);
        $em1b->method('hasRepository')->with('Contact')->willReturn(true);
        $em1b->method('getEntityById')->with('Contact', 'c-1')->willReturn($contact);

        $emailRepo2 = new EmailAddressRepository(
            EmailAddress::ENTITY_TYPE,
            $em1b,
            $this->createMock(CoreEntityFactory::class),
            $this->createMock(Metadata::class),
            $this->createMock(HookManager::class),
            $this->createMock(ApplicationState::class),
            $this->createMock(RecordIdGenerator::class),
            $this->createMock(SystemUser::class),
            new RelationsMap(),
        );
        $configMock = $this->createMock(Config::class);
        $configMock->method('get')->willReturn(['Contact']);
        $emailRepo2->setConfig($configMock);
        $this->assertSame($contact, $emailRepo2->getEntityByAddress('alice@example.com'));

        // EmailAddressRepository::getEntityByAddressId
        $emailByIdSelect = $this->createMock(RDBSelectBuilder::class);
        $emailByIdSelect->method('where')->willReturnSelf();
        $emailByIdSelect->method('limit')->willReturnSelf();
        $emailByIdSelect->method('order')->willReturnSelf();
        $emailByIdSelect->method('find')->willReturn(new EntityCollection([$item], 'EntityEmailAddress'));

        $emailRelRepo3 = $this->createMock(RDBRepository::class);
        $emailRelRepo3->expects($this->never())->method('sth');
        $emailRelRepo3->expects($this->once())->method('select')->with(['entityType', 'entityId'])->willReturn($emailByIdSelect);

        $em1c = $this->createMock(EntityManager::class);
        $em1c->method('getRDBRepository')->with(EmailAddress::RELATION_ENTITY_EMAIL_ADDRESS)->willReturn($emailRelRepo3);
        $em1c->method('hasRepository')->with('Contact')->willReturn(true);
        $em1c->method('getEntityById')->with('Contact', 'c-1')->willReturn($contact);

        $emailRepo3 = new EmailAddressRepository(
            EmailAddress::ENTITY_TYPE,
            $em1c,
            $this->createMock(CoreEntityFactory::class),
            $this->createMock(Metadata::class),
            $this->createMock(HookManager::class),
            $this->createMock(ApplicationState::class),
            $this->createMock(RecordIdGenerator::class),
            $this->createMock(SystemUser::class),
            new RelationsMap(),
        );
        $this->assertSame($contact, $emailRepo3->getEntityByAddressId('ea-1'));

        // PhoneNumberRepository::getEntityListByPhoneNumberId
        $phoneItem = new CoreEntity('EntityPhoneNumber', [
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'entityType' => ['type' => Entity::VARCHAR],
                'entityId' => ['type' => Entity::ID],
            ],
        ], $this->entityManager);
        $phoneItem->setMultiple(['entityType' => 'Contact', 'entityId' => 'c-1']);

        $phoneSelect = $this->createMock(RDBSelectBuilder::class);
        $phoneSelect->method('where')->willReturnSelf();
        $phoneSelect->method('limit')->willReturnSelf();
        $phoneSelect->method('find')->willReturn(new EntityCollection([$phoneItem], 'EntityPhoneNumber'));

        $phoneRelRepo = $this->createMock(RDBRepository::class);
        $phoneRelRepo->expects($this->never())->method('sth');
        $phoneRelRepo->expects($this->once())->method('select')->with(['entityType', 'entityId'])->willReturn($phoneSelect);

        $em2 = $this->createMock(EntityManager::class);
        $em2->method('getRDBRepository')->with(PhoneNumber::RELATION_ENTITY_PHONE_NUMBER)->willReturn($phoneRelRepo);
        $em2->method('hasRepository')->with('Contact')->willReturn(true);
        $em2->method('getEntityById')->with('Contact', 'c-1')->willReturn($contact);

        $phoneRepo = new PhoneNumberRepository(
            PhoneNumber::ENTITY_TYPE,
            $em2,
            $this->createMock(CoreEntityFactory::class),
            $this->createMock(Metadata::class),
            $this->createMock(HookManager::class),
            $this->createMock(ApplicationState::class),
            $this->createMock(RecordIdGenerator::class),
            $this->createMock(SystemUser::class),
            new RelationsMap(),
        );
        $this->assertSame([$contact], $phoneRepo->getEntityListByPhoneNumberId('pn-1'));

        // PhoneNumberRepository::getEntityByPhoneNumberId
        $phoneByIdSelect = $this->createMock(RDBSelectBuilder::class);
        $phoneByIdSelect->method('where')->willReturnSelf();
        $phoneByIdSelect->method('limit')->willReturnSelf();
        $phoneByIdSelect->method('order')->willReturnSelf();
        $phoneByIdSelect->method('find')->willReturn(new EntityCollection([$phoneItem], 'EntityPhoneNumber'));

        $phoneRelRepo2 = $this->createMock(RDBRepository::class);
        $phoneRelRepo2->expects($this->never())->method('sth');
        $phoneRelRepo2->expects($this->once())->method('select')->with(['entityType', 'entityId'])->willReturn($phoneByIdSelect);

        $em2b = $this->createMock(EntityManager::class);
        $em2b->method('getRDBRepository')->with(PhoneNumber::RELATION_ENTITY_PHONE_NUMBER)->willReturn($phoneRelRepo2);
        $em2b->method('hasRepository')->with('Contact')->willReturn(true);
        $em2b->method('getEntityById')->with('Contact', 'c-1')->willReturn($contact);

        $phoneRepo2 = new PhoneNumberRepository(
            PhoneNumber::ENTITY_TYPE,
            $em2b,
            $this->createMock(CoreEntityFactory::class),
            $this->createMock(Metadata::class),
            $this->createMock(HookManager::class),
            $this->createMock(ApplicationState::class),
            $this->createMock(RecordIdGenerator::class),
            $this->createMock(SystemUser::class),
            new RelationsMap(),
        );
        $phoneRepo2->setConfig($configMock);
        $this->assertSame($contact, $phoneRepo2->getEntityByPhoneNumberId('pn-1'));
    }

    /**
     * @param array<string, array<string, mixed>> $fields
     */
    private function configureMetadata(array $fields, string $entityType = 'Contact'): void
    {
        $this->metadata->method('get')->willReturnCallback(
            function (array $path) use ($fields, $entityType): mixed {
                if ($path === ['scopes', $entityType, 'entity']) {
                    return true;
                }

                if ($path === ['entityDefs', $entityType, 'fields']) {
                    return $fields;
                }

                if (
                    count($path) === 5 &&
                    $path[0] === 'entityDefs' &&
                    $path[1] === $entityType &&
                    $path[2] === 'fields'
                ) {
                    return $fields[$path[3]][$path[4]] ?? null;
                }

                return null;
            }
        );
    }

    private function createContactEntity(string $id): CoreEntity
    {
        $defs = [
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'firstName' => ['type' => Entity::VARCHAR],
                'doNotCall' => ['type' => Entity::BOOL, AttributeParam::NOT_NULL => true, AttributeParam::DEFAULT => false],
                'tags' => ['type' => Entity::JSON_ARRAY],
                'strictCode' => ['type' => Entity::VARCHAR, AttributeParam::NOT_NULL => true],
                'strictCount' => ['type' => Entity::INT, AttributeParam::NOT_NULL => true],
                'strictDefault' => ['type' => Entity::VARCHAR, AttributeParam::NOT_NULL => true, AttributeParam::DEFAULT => 'N/A'],
                'emailAddress' => ['type' => Entity::VARCHAR],
                'emailAddressData' => ['type' => Entity::JSON_ARRAY, 'notStorable' => true],
                'phoneNumber' => ['type' => Entity::VARCHAR],
                'phoneNumberData' => ['type' => Entity::JSON_ARRAY, 'notStorable' => true],
                'photoId' => ['type' => Entity::FOREIGN_ID],
                'photoName' => ['type' => Entity::VARCHAR, 'notStorable' => true],
                'teamsIds' => ['type' => Entity::JSON_ARRAY, 'notStorable' => true, 'isLinkMultipleIdList' => true],
                'teamsNames' => ['type' => Entity::JSON_OBJECT, 'notStorable' => true],
                'teamsColumns' => ['type' => Entity::JSON_OBJECT, 'notStorable' => true],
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
                'teams' => ['type' => Entity::MANY_MANY, 'entity' => 'Team'],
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
                    'field' => ['type' => Entity::VARCHAR],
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
