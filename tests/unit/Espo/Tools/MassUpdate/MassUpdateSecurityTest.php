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

namespace tests\unit\Espo\Tools\MassUpdate;

use Espo\Core\Acl;
use Espo\Core\Acl\LinkChecker\LinkCheckerFactory;
use Espo\Core\Acl\Permission;
use Espo\Core\Acl\Table;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\FieldProcessing\LinkMultiple\ListLoader as LinkMultipleLoader;
use Espo\Core\MassAction\Params;
use Espo\Core\MassAction\QueryBuilder;
use Espo\Core\ORM\Repository\Option\SaveOption;
use Espo\Core\ORM\Type\FieldType;
use Espo\Core\Record\Access\LinkCheck;
use Espo\Core\Record\Access\LinkCheck\WysiwygCheck;
use Espo\Core\Record\Service;
use Espo\Core\Record\ServiceFactory;
use Espo\Core\Utils\FieldUtil;
use Espo\Core\Utils\Log;
use Espo\Core\Utils\Metadata;
use Espo\Entities\Attachment;
use Espo\Entities\User;
use Espo\ORM\BaseEntity;
use Espo\ORM\Defs;
use Espo\ORM\Defs\EntityDefs;
use Espo\ORM\Entity;
use Espo\ORM\EntityCollection;
use Espo\ORM\EntityManager;
use Espo\ORM\Query\Select;
use Espo\ORM\Repository\RDBRepository;
use Espo\ORM\Repository\RDBSelectBuilder;
use Espo\ORM\Type\AttributeType;
use Espo\ORM\Type\RelationType;
use Espo\Repositories\Attachment as AttachmentRepository;
use Espo\Tools\MassUpdate\Action;
use Espo\Tools\MassUpdate\Data;
use Espo\Tools\MassUpdate\Processor;
use Espo\Tools\MassUpdate\ValueMapPreparator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use stdClass;
use TypeError;

class MassUpdateSecurityTest extends TestCase
{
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
                    'sourceId' => ['type' => AttributeType::FOREIGN_ID],
                    'storage' => ['type' => AttributeType::VARCHAR],
                    'type' => ['type' => AttributeType::VARCHAR],
                    'size' => ['type' => AttributeType::INT],
                    'createdById' => ['type' => AttributeType::FOREIGN_ID],
                ],
            ],
        );

        $attachment->set(array_merge([
            'id' => $id,
            'name' => $id . '.txt',
            'role' => Attachment::ROLE_ATTACHMENT,
            'isBeingUploaded' => false,
        ], $values));
        $attachment->setAsFetched();

        return $attachment;
    }

    private function createNewAttachment(): Attachment
    {
        return new Attachment(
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
                    'sourceId' => ['type' => AttributeType::FOREIGN_ID],
                    'storage' => ['type' => AttributeType::VARCHAR],
                    'type' => ['type' => AttributeType::VARCHAR],
                    'size' => ['type' => AttributeType::INT],
                    'createdById' => ['type' => AttributeType::FOREIGN_ID],
                ],
            ],
        );
    }

    /**
     * @param array<string, mixed> $values
     */
    private function createTargetEntity(string $id, array $values = []): BaseEntity
    {
        $entity = new BaseEntity('Account', [
            'attributes' => [
                'id' => ['type' => AttributeType::ID],
                'name' => ['type' => AttributeType::VARCHAR],
                'fileId' => ['type' => AttributeType::FOREIGN_ID],
                'fileName' => ['type' => AttributeType::FOREIGN],
                'file2Id' => ['type' => AttributeType::FOREIGN_ID],
                'file2Name' => ['type' => AttributeType::FOREIGN],
                'imageId' => ['type' => AttributeType::FOREIGN_ID],
                'imageName' => ['type' => AttributeType::FOREIGN],
                'attachmentsIds' => ['type' => AttributeType::JSON_ARRAY],
                'attachmentsNames' => ['type' => AttributeType::JSON_OBJECT],
                'attachments2Ids' => ['type' => AttributeType::JSON_ARRAY],
                'attachments2Names' => ['type' => AttributeType::JSON_OBJECT],
            ],
        ]);

        $entity->set(array_merge(['id' => $id], $values));
        $entity->setAsFetched();

        return $entity;
    }

    private function createAccountEntityDefs(): EntityDefs
    {
        return EntityDefs::fromRaw([
            'attributes' => [
                'id' => ['type' => AttributeType::ID],
                'name' => ['type' => AttributeType::VARCHAR],
                'fileId' => ['type' => AttributeType::FOREIGN_ID],
                'fileName' => ['type' => AttributeType::FOREIGN, 'notStorable' => true],
                'file2Id' => ['type' => AttributeType::FOREIGN_ID],
                'file2Name' => ['type' => AttributeType::FOREIGN, 'notStorable' => true],
                'imageId' => ['type' => AttributeType::FOREIGN_ID],
                'imageName' => ['type' => AttributeType::FOREIGN, 'notStorable' => true],
                'attachmentsIds' => ['type' => AttributeType::JSON_ARRAY, 'notStorable' => true],
                'attachmentsNames' => [
                    'type' => AttributeType::JSON_OBJECT,
                    'notStorable' => true,
                    'isLinkMultipleNameMap' => true,
                ],
                'attachments2Ids' => ['type' => AttributeType::JSON_ARRAY, 'notStorable' => true],
                'attachments2Names' => [
                    'type' => AttributeType::JSON_OBJECT,
                    'notStorable' => true,
                    'isLinkMultipleNameMap' => true,
                ],
            ],
            'relations' => [
                'file' => [
                    'type' => RelationType::BELONGS_TO,
                    'entity' => Attachment::ENTITY_TYPE,
                ],
                'file2' => [
                    'type' => RelationType::BELONGS_TO,
                    'entity' => Attachment::ENTITY_TYPE,
                ],
                'image' => [
                    'type' => RelationType::BELONGS_TO,
                    'entity' => Attachment::ENTITY_TYPE,
                ],
                'attachments' => [
                    'type' => RelationType::HAS_CHILDREN,
                    'entity' => Attachment::ENTITY_TYPE,
                    'foreign' => 'parent',
                ],
                'attachments2' => [
                    'type' => RelationType::HAS_CHILDREN,
                    'entity' => Attachment::ENTITY_TYPE,
                    'foreign' => 'parent',
                ],
            ],
            'fields' => [
                'name' => ['type' => FieldType::VARCHAR],
                'file' => ['type' => FieldType::FILE],
                'file2' => ['type' => FieldType::FILE],
                'image' => ['type' => FieldType::IMAGE],
                'attachments' => ['type' => FieldType::ATTACHMENT_MULTIPLE],
                'attachments2' => ['type' => FieldType::ATTACHMENT_MULTIPLE],
            ],
        ], 'Account');
    }

    /**
     * @param Entity[] $records
     * @param array<string, Attachment> $attachmentMap
     * @param ?callable(Entity): void $onSave
     * @param ?callable(Entity): bool $entityEditAcl
     * @param ?callable(Attachment): bool $attachmentReadAcl
     * @param ?callable(Entity, stdClass): void $filterReadOnly
     * @param ?callable(Entity, stdClass): void $onValidate
     * @param ?callable(Entity): bool $onCheckAssignment
     * @param ?callable(Attachment): void $onRemove
     * @return array{
     *   processor: Processor,
     *   copiedAttachments: Attachment[],
     *   removedAttachments: Attachment[],
     *   savedEntities: Entity[],
     *   savedAttachments: list<array{
     *     attachment: Attachment,
     *     targetFieldAtSave: ?string,
     *     options: array<string, mixed>,
     *     createdByIdAtSave: mixed,
     *   }>,
     *   attachmentSaveCounts: array<string, int>,
     * }
     */
    private function buildHarness(
        array $records,
        array &$attachmentMap,
        bool $useRealLinkCheck = false,
        ?callable $onSave = null,
        ?callable $entityEditAcl = null,
        ?callable $attachmentReadAcl = null,
        ?callable $filterReadOnly = null,
        ?callable $onValidate = null,
        ?callable $onCheckAssignment = null,
        ?LinkCheck $customLinkCheck = null,
        ?callable $onRemove = null,
    ): array {
        $copiedAttachments = [];
        $removedAttachments = [];
        $savedEntities = [];
        $savedAttachments = [];
        /** @var array<string, int> $attachmentSaveCounts */
        $attachmentSaveCounts = [];

        $accountDefs = $this->createAccountEntityDefs();
        $attachmentDefs = EntityDefs::fromRaw([
            'attributes' => [
                'id' => ['type' => AttributeType::ID],
                'name' => ['type' => AttributeType::VARCHAR],
            ],
        ], Attachment::ENTITY_TYPE);

        $ormDefs = $this->createMock(Defs::class);
        $ormDefs->method('hasEntity')->willReturnCallback(
            static fn (string $type): bool => in_array($type, ['Account', Attachment::ENTITY_TYPE], true)
        );
        $ormDefs->method('getEntity')->willReturnCallback(
            static fn (string $type): EntityDefs => match ($type) {
                'Account' => $accountDefs,
                Attachment::ENTITY_TYPE => $attachmentDefs,
                default => throw new RuntimeException("Unexpected entity defs: {$type}"),
            }
        );
        $ormDefs->method('tryGetEntity')->willReturnCallback(
            static fn (string $type): ?EntityDefs => match ($type) {
                'Account' => $accountDefs,
                Attachment::ENTITY_TYPE => $attachmentDefs,
                default => null,
            }
        );

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getDefs')->willReturn($ormDefs);
        $entityManager->method('hasRepository')->willReturnCallback(
            static fn (string $type): bool => in_array($type, ['Account', Attachment::ENTITY_TYPE], true)
        );

        $selectBuilder = $this->createMock(RDBSelectBuilder::class);
        $selectBuilder->method('sth')->willReturnSelf();
        $selectBuilder->method('find')->willReturn(new EntityCollection($records, 'Account'));

        $accountRepo = $this->createMock(RDBRepository::class);
        $accountRepo->method('clone')->willReturn($selectBuilder);

        $copySeq = 0;

        /** @var AttachmentRepository&MockObject $attachmentRepo */
        $attachmentRepo = $this->createMock(AttachmentRepository::class);
        $attachmentRepo
            ->method('getById')
            ->willReturnCallback(function (string $id) use (&$attachmentMap): ?Attachment {
                return $attachmentMap[$id] ?? null;
            });
        $attachmentRepo
            ->method('getNew')
            ->willReturnCallback(fn (): Attachment => $this->createNewAttachment());
        $attachmentRepo
            ->method('getCopiedAttachment')
            ->willReturnCallback(function (Attachment $source) use (&$copySeq, &$attachmentMap, &$copiedAttachments, &$attachmentSaveCounts): Attachment {
                $copySeq++;
                $copy = $this->createAttachment('att-copy-' . $copySeq, [
                    'sourceId' => $source->getSourceId(),
                    'storage' => $source->getStorage(),
                    'name' => $source->getName(),
                    'type' => $source->getType(),
                    'size' => $source->getSize(),
                    'role' => $source->getRole(),
                    'parentType' => null,
                    'parentId' => null,
                    'relatedType' => null,
                    'relatedId' => null,
                    'field' => null,
                    'isBeingUploaded' => false,
                    // Mirrors idle job execution where container user is 'system' and getCopiedAttachment() calls save($new) without CREATED_BY_ID.
                    'createdById' => 'system',
                ]);
                $attachmentMap[$copy->getId()] = $copy;
                $copiedAttachments[] = $copy;
                $attachmentSaveCounts[$copy->getId()] = ($attachmentSaveCounts[$copy->getId()] ?? 0) + 1;

                return $copy;
            });

        $entityManager
            ->method('getRDBRepository')
            ->willReturnCallback(function (string $type) use ($accountRepo, $attachmentRepo): RDBRepository {
                return $type === Attachment::ENTITY_TYPE ? $attachmentRepo : $accountRepo;
            });

        $entityManager
            ->method('getRDBRepositoryByClass')
            ->with(Attachment::class)
            ->willReturn($attachmentRepo);

        $entityManager
            ->method('getRepository')
            ->with(Attachment::ENTITY_TYPE)
            ->willReturn($attachmentRepo);

        $entityManager
            ->method('getEntityById')
            ->willReturnCallback(function (string $entityType, string $id) use (&$attachmentMap): ?Entity {
                if ($entityType === Attachment::ENTITY_TYPE) {
                    return $attachmentMap[$id] ?? null;
                }

                return null;
            });

        $entityManager
            ->method('saveEntity')
            ->willReturnCallback(function (Entity $entity, array $options = []) use (
                &$copySeq,
                &$attachmentMap,
                &$copiedAttachments,
                &$savedEntities,
                &$savedAttachments,
                &$attachmentSaveCounts,
                $onSave,
            ): void {
                if ($entity instanceof Attachment && !$entity->hasId()) {
                    $copySeq++;
                    $copyId = 'att-copy-' . $copySeq;
                    $entity->set('id', $copyId);
                    $entity->set('createdById', $options[SaveOption::CREATED_BY_ID] ?? 'system');
                    $entity->setAsFetched();
                    $attachmentMap[$copyId] = $entity;
                    $copiedAttachments[] = $entity;
                }

                if ($onSave !== null) {
                    $onSave($entity);
                }

                $savedEntities[] = $entity;

                if ($entity instanceof Attachment) {
                    $attId = $entity->getId();
                    $attachmentSaveCounts[$attId] = ($attachmentSaveCounts[$attId] ?? 0) + 1;
                    $savedAttachments[] = [
                        'attachment' => $entity,
                        'targetFieldAtSave' => $entity->getTargetField(),
                        'options' => $options,
                        'createdByIdAtSave' => $entity->get('createdById'),
                    ];
                }
            });

        $entityManager
            ->method('removeEntity')
            ->willReturnCallback(function (Entity $entity) use (&$removedAttachments, $onRemove): void {
                if ($entity instanceof Attachment) {
                    $removedAttachments[] = $entity;

                    if ($onRemove !== null) {
                        $onRemove($entity);
                    }
                }
            });

        $acl = $this->createMock(Acl::class);
        $acl->method('getPermissionLevel')
            ->with(Permission::MASS_UPDATE)
            ->willReturn(Table::LEVEL_YES);
        $acl->method('check')
            ->willReturnCallback(function (string|Entity $subject, ?string $action = null) use ($entityEditAcl, $attachmentReadAcl): bool {
                if (is_string($subject)) {
                    return true;
                }

                if ($subject instanceof Attachment) {
                    return $attachmentReadAcl !== null ? $attachmentReadAcl($subject) : true;
                }

                return $entityEditAcl !== null ? $entityEditAcl($subject) : true;
            });
        $acl->method('checkEntityRead')
            ->willReturnCallback(function (Entity $subject) use ($attachmentReadAcl): bool {
                if ($subject instanceof Attachment && $attachmentReadAcl !== null) {
                    return $attachmentReadAcl($subject);
                }

                return true;
            });

        $service = $this->createMock(Service::class);
        $service->method('checkAssignment')
            ->willReturnCallback(fn (Entity $e): bool => $onCheckAssignment !== null ? $onCheckAssignment($e) : true);
        if ($filterReadOnly !== null) {
            $service->method('filterInputReadOnlySaved')->willReturnCallback($filterReadOnly);
        }
        if ($onValidate !== null) {
            $service->method('processValidation')->willReturnCallback($onValidate);
        }

        $serviceFactory = $this->createMock(ServiceFactory::class);
        $serviceFactory->method('createForUser')->willReturn($service);

        $queryBuilder = $this->createMock(QueryBuilder::class);
        $queryBuilder->method('build')->willReturn(Select::fromRaw(['from' => 'Account']));

        $fieldUtil = $this->createMock(FieldUtil::class);
        $fieldUtil->method('getFieldByTypeList')
            ->willReturnCallback(function (string $entityType, string $type): array {
                return match ($type) {
                    FieldType::FILE => ['file', 'file2'],
                    FieldType::IMAGE => ['image'],
                    FieldType::ATTACHMENT_MULTIPLE => ['attachments', 'attachments2'],
                    default => [],
                };
            });
        $fieldUtil->method('getActualAttributeList')
            ->willReturnCallback(function (string $entityType, string $field): array {
                return match ($field) {
                    'file' => ['fileId'],
                    'file2' => ['file2Id'],
                    'image' => ['imageId'],
                    'attachments' => ['attachmentsIds'],
                    'attachments2' => ['attachments2Ids'],
                    default => [$field],
                };
            });
        $fieldUtil->method('getEntityTypeFieldParam')
            ->willReturnCallback(function (string $entityType, string $field, string $param): mixed {
                if ($param === 'type') {
                    return match ($field) {
                        'file', 'file2' => FieldType::FILE,
                        'image' => FieldType::IMAGE,
                        'attachments', 'attachments2' => FieldType::ATTACHMENT_MULTIPLE,
                        default => null,
                    };
                }

                return null;
            });

        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('user-1');
        $user->method('isPortal')->willReturn(false);

        if ($customLinkCheck !== null) {
            $linkCheck = $customLinkCheck;
        } elseif ($useRealLinkCheck) {
            $metadata = $this->createMock(Metadata::class);
            $metadata->method('get')->willReturn(null);
            $wysiwygCheck = $this->createMock(WysiwygCheck::class);
            $linkCheckerFactory = $this->createMock(LinkCheckerFactory::class);
            $linkCheckerFactory->method('isCreatable')->willReturn(false);

            $linkCheck = new LinkCheck(
                $ormDefs,
                $entityManager,
                $acl,
                $metadata,
                $user,
                $wysiwygCheck,
                $linkCheckerFactory,
            );
        } else {
            $linkCheck = $this->createMock(LinkCheck::class);
        }

        $processor = new Processor(
            new ValueMapPreparator($ormDefs),
            $queryBuilder,
            $acl,
            $serviceFactory,
            $entityManager,
            $fieldUtil,
            $user,
            $linkCheck,
            $this->createMock(LinkMultipleLoader::class),
            $this->createMock(Log::class),
        );

        return [
            'processor' => $processor,
            'copiedAttachments' => &$copiedAttachments,
            'removedAttachments' => &$removedAttachments,
            'savedEntities' => &$savedEntities,
            'savedAttachments' => &$savedAttachments,
            'attachmentSaveCounts' => &$attachmentSaveCounts,
        ];
    }

    public function testFileCopyCannotBypassLinkCheckForAttachmentBoundToAnotherRecord(): void
    {
        $attStolen = $this->createAttachment('att-stolen', [
            'relatedType' => 'Account',
            'relatedId' => 'rec-victim',
            'field' => 'file',
        ]);
        $attachmentMap = ['att-stolen' => $attStolen];

        $records = [
            $this->createTargetEntity('rec-0'),
            $this->createTargetEntity('rec-1'),
        ];

        $harness = $this->buildHarness(
            records: $records,
            attachmentMap: $attachmentMap,
            useRealLinkCheck: true,
        );

        $result = $harness['processor']->process(
            Params::createWithIds('Account', ['rec-0', 'rec-1']),
            Data::create()->with('fileId', 'att-stolen', Action::UPDATE),
        );

        $this->assertSame(0, $result->getCount());
        $this->assertSame([], $result->getIds());
        $this->assertCount(0, $harness['copiedAttachments']);
    }

    public function testAttachmentMultipleCopyCannotBypassLinkCheckForAttachmentBoundToAnotherRecord(): void
    {
        $attStolen = $this->createAttachment('att-stolen', [
            'parentType' => 'Account',
            'parentId' => 'rec-victim',
            'field' => 'attachments',
        ]);
        $attachmentMap = ['att-stolen' => $attStolen];

        $records = [
            $this->createTargetEntity('rec-0', ['attachmentsIds' => []]),
            $this->createTargetEntity('rec-1', ['attachmentsIds' => []]),
        ];

        $harness = $this->buildHarness(
            records: $records,
            attachmentMap: $attachmentMap,
            useRealLinkCheck: true,
        );

        $result = $harness['processor']->process(
            Params::createWithIds('Account', ['rec-0', 'rec-1']),
            Data::create()->with('attachmentsIds', ['att-stolen'], Action::UPDATE),
        );

        $this->assertSame(0, $result->getCount());
        $this->assertSame([], $result->getIds());
        $this->assertCount(0, $harness['copiedAttachments']);
    }

    /**
     * @param array<string, mixed> $attOverrides
     */
    #[DataProvider('forbiddenSourceAttachmentAttributesProvider')]
    public function testCopyFileFieldRejectsForbiddenSourceAttachmentAttributes(array $attOverrides): void
    {
        $attBad = $this->createAttachment('att-bad', $attOverrides);
        $attachmentMap = ['att-bad' => $attBad];

        $records = [
            $this->createTargetEntity('rec-0'),
            $this->createTargetEntity('rec-1'),
        ];

        // Even if LinkCheck did not reject rec-0, copyFileField itself MUST validate source attachment before copying.
        $harness = $this->buildHarness(
            records: $records,
            attachmentMap: $attachmentMap,
            useRealLinkCheck: false,
        );

        $result = $harness['processor']->process(
            Params::createWithIds('Account', ['rec-0', 'rec-1']),
            Data::create()->with('fileId', 'att-bad', Action::UPDATE),
        );

        $this->assertSame(1, $result->getCount());
        $this->assertSame(['rec-0'], $result->getIds());
        $this->assertCount(0, $harness['copiedAttachments']);
    }

    /**
     * @param array<string, mixed> $attOverrides
     */
    #[DataProvider('forbiddenSourceAttachmentAttributesProvider')]
    public function testCopyAttachmentMultipleFieldRejectsForbiddenSourceAttachmentAttributes(array $attOverrides): void
    {
        $attBad = $this->createAttachment('att-bad', $attOverrides);
        $attachmentMap = ['att-bad' => $attBad];

        $records = [
            $this->createTargetEntity('rec-0', ['attachmentsIds' => []]),
            $this->createTargetEntity('rec-1', ['attachmentsIds' => []]),
        ];

        $harness = $this->buildHarness(
            records: $records,
            attachmentMap: $attachmentMap,
            useRealLinkCheck: false,
        );

        $result = $harness['processor']->process(
            Params::createWithIds('Account', ['rec-0', 'rec-1']),
            Data::create()->with('attachmentsIds', ['att-bad'], Action::UPDATE),
        );

        $this->assertSame(1, $result->getCount());
        $this->assertSame(['rec-0'], $result->getIds());
        $this->assertCount(0, $harness['copiedAttachments']);
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function forbiddenSourceAttachmentAttributesProvider(): array
    {
        return [
            'isBeingUploaded' => [['isBeingUploaded' => true]],
            'exportFileRole' => [['role' => Attachment::ROLE_EXPORT_FILE]],
            'inlineAttachmentRole' => [['role' => Attachment::ROLE_INLINE_ATTACHMENT]],
            'wrongParentType' => [['parentType' => 'Case']],
            'wrongRelatedType' => [['relatedType' => 'Case']],
            'wrongTargetField' => [['field' => 'otherField']],
            'otherParentId' => [['parentId' => 'rec-other']],
            'otherRelatedId' => [['relatedId' => 'rec-other']],
        ];
    }

    public function testLegitimateMassUpdateCopiesFreshFileBoundToFirstSavedRecord(): void
    {
        $attFresh = $this->createAttachment('att-fresh', [
            'relatedType' => 'Account',
            'relatedId' => null,
            'field' => 'file',
        ]);
        $attachmentMap = ['att-fresh' => $attFresh];

        $records = [
            $this->createTargetEntity('rec-0'),
            $this->createTargetEntity('rec-1'),
            $this->createTargetEntity('rec-2'),
        ];

        $harness = $this->buildHarness(
            records: $records,
            attachmentMap: $attachmentMap,
            useRealLinkCheck: true,
            onSave: function (Entity $entity) use (&$attachmentMap): void {
                $fileId = $entity->get('fileId');
                if (is_string($fileId) && isset($attachmentMap[$fileId])) {
                    $attachmentMap[$fileId]->set([
                        'relatedId' => $entity->getId(),
                        'relatedType' => $entity->getEntityType(),
                    ]);
                }
            },
        );

        $result = $harness['processor']->process(
            Params::createWithIds('Account', ['rec-0', 'rec-1', 'rec-2']),
            Data::create()->with('fileId', 'att-fresh', Action::UPDATE),
        );

        $this->assertSame(3, $result->getCount());
        $this->assertSame(['rec-0', 'rec-1', 'rec-2'], $result->getIds());
        $this->assertCount(2, $harness['copiedAttachments']);
        $this->assertSame('att-fresh', $records[0]->get('fileId'));
        $this->assertSame('att-copy-1', $records[1]->get('fileId'));
        $this->assertSame('att-copy-2', $records[2]->get('fileId'));
    }

    public function testLegitimateMassUpdateUsesOriginalOnSecondRecordWhenFirstRecordFailsEditAcl(): void
    {
        $attFresh = $this->createAttachment('att-fresh', [
            'parentType' => 'Account',
            'parentId' => null,
            'field' => 'attachments',
        ]);
        $attachmentMap = ['att-fresh' => $attFresh];

        $records = [
            $this->createTargetEntity('rec-0', ['attachmentsIds' => []]),
            $this->createTargetEntity('rec-1', ['attachmentsIds' => []]),
            $this->createTargetEntity('rec-2', ['attachmentsIds' => []]),
        ];

        $harness = $this->buildHarness(
            records: $records,
            attachmentMap: $attachmentMap,
            useRealLinkCheck: true,
            entityEditAcl: fn (Entity $e): bool => $e->getId() !== 'rec-0',
            onSave: function (Entity $entity) use (&$attachmentMap): void {
                $ids = $entity->get('attachmentsIds');
                if (is_array($ids)) {
                    foreach ($ids as $id) {
                        if (is_string($id) && isset($attachmentMap[$id])) {
                            $attachmentMap[$id]->set([
                                'parentId' => $entity->getId(),
                                'parentType' => $entity->getEntityType(),
                            ]);
                        }
                    }
                }
            },
        );

        $result = $harness['processor']->process(
            Params::createWithIds('Account', ['rec-0', 'rec-1', 'rec-2']),
            Data::create()->with('attachmentsIds', ['att-fresh'], Action::ADD),
        );

        $this->assertSame(2, $result->getCount());
        $this->assertSame(['rec-1', 'rec-2'], $result->getIds());
        // Original is used for rec-1; only ONE copy is created (for rec-2).
        $this->assertCount(1, $harness['copiedAttachments']);
        $this->assertSame(['att-fresh'], $records[1]->get('attachmentsIds'));
        $this->assertSame(['att-copy-1'], $records[2]->get('attachmentsIds'));
    }

    public function testRemoveActionOnAttachmentMultipleDoesNotCopyAndRemovesOriginal(): void
    {
        $attToRemove = $this->createAttachment('att-remove', [
            'parentType' => 'Account',
            'parentId' => 'rec-0',
            'field' => 'attachments',
        ]);
        $attachmentMap = ['att-remove' => $attToRemove];

        $records = [
            $this->createTargetEntity('rec-0', ['attachmentsIds' => ['att-remove', 'att-keep']]),
            $this->createTargetEntity('rec-1', ['attachmentsIds' => ['att-remove', 'att-keep']]),
        ];

        $harness = $this->buildHarness(
            records: $records,
            attachmentMap: $attachmentMap,
            useRealLinkCheck: true,
        );

        $result = $harness['processor']->process(
            Params::createWithIds('Account', ['rec-0', 'rec-1']),
            Data::create()->with('attachmentsIds', ['att-remove'], Action::REMOVE),
        );

        $this->assertSame(2, $result->getCount());
        $this->assertCount(0, $harness['copiedAttachments']);
        $this->assertSame(['att-keep'], $records[0]->get('attachmentsIds'));
        $this->assertSame(['att-keep'], $records[1]->get('attachmentsIds'));
    }

    #[DataProvider('postCopyFailureModeProvider')]
    public function testOrphanCopiedAttachmentIsRemovedOnPostCopyFailure(string $failureMode): void
    {
        $attFresh = $this->createAttachment('att-fresh', [
            'relatedType' => 'Account',
            'relatedId' => null,
            'field' => 'file',
        ]);
        $attachmentMap = ['att-fresh' => $attFresh];

        $records = [
            $this->createTargetEntity('rec-0'),
            $this->createTargetEntity('rec-1'),
        ];

        $customLinkCheck = null;
        if ($failureMode === 'linkCheck') {
            $customLinkCheck = $this->createMock(LinkCheck::class);
            $customLinkCheck
                ->method('processFields')
                ->willReturnCallback(function (Entity $entity): void {
                    if ($entity->getId() === 'rec-1') {
                        throw new Forbidden('LinkCheck rejected rec-1.');
                    }
                });
        }

        $harness = $this->buildHarness(
            records: $records,
            attachmentMap: $attachmentMap,
            customLinkCheck: $customLinkCheck,
            filterReadOnly: $failureMode === 'readOnlyAll'
                ? function (Entity $entity, stdClass $values): void {
                    if ($entity->getId() === 'rec-1') {
                        unset($values->fileId);
                    }
                }
                : ($failureMode === 'readOnlyPartial'
                    ? function (Entity $entity, stdClass $values): void {
                        if ($entity->getId() === 'rec-1') {
                            unset($values->fileId);
                        }
                    }
                    : null),
            onValidate: $failureMode === 'validation'
                ? function (Entity $entity): void {
                    if ($entity->getId() === 'rec-1') {
                        throw new RuntimeException('Validation failed.');
                    }
                }
                : null,
            onCheckAssignment: $failureMode === 'assignment'
                ? fn (Entity $entity): bool => $entity->getId() !== 'rec-1'
                : null,
            onSave: function (Entity $entity) use (&$attachmentMap, $failureMode): void {
                if ($failureMode === 'save' && $entity->getId() === 'rec-1') {
                    throw new RuntimeException('DB save failed.');
                }

                $fileId = $entity->get('fileId');
                if (is_string($fileId) && isset($attachmentMap[$fileId])) {
                    $attachmentMap[$fileId]->set(['relatedId' => $entity->getId()]);
                }
            },
        );

        $data = Data::create()->with('fileId', 'att-fresh', Action::UPDATE);
        if ($failureMode === 'readOnlyPartial') {
            $data = $data->with('name', 'Updated Name', Action::UPDATE);
        }

        $result = $harness['processor']->process(
            Params::createWithIds('Account', ['rec-0', 'rec-1']),
            $data,
        );

        $expectedCount = $failureMode === 'readOnlyPartial' ? 2 : 1;
        $this->assertSame($expectedCount, $result->getCount());
        $this->assertCount(1, $harness['copiedAttachments']);
        $this->assertCount(1, $harness['removedAttachments']);
        $this->assertSame(
            $harness['copiedAttachments'][0]->getId(),
            $harness['removedAttachments'][0]->getId(),
        );
    }

    /**
     * @return array<string, array{string}>
     */
    public static function postCopyFailureModeProvider(): array
    {
        return [
            'validation' => ['validation'],
            'assignment' => ['assignment'],
            'linkCheck' => ['linkCheck'],
            'save' => ['save'],
            'readOnlyAll' => ['readOnlyAll'],
            'readOnlyPartial' => ['readOnlyPartial'],
        ];
    }

    public function testOrphanCopiedAttachmentIsRemovedOnMidBatchForbiddenInAttachmentMultiple(): void
    {
        $att1 = $this->createAttachment('att-1', [
            'parentType' => 'Account',
            'parentId' => null,
            'field' => 'attachments',
        ]);
        $att2 = $this->createAttachment('att-2', [
            'parentType' => 'Account',
            'parentId' => null,
            'field' => 'attachments',
        ]);
        $attachmentMap = [
            'att-1' => $att1,
            'att-2' => $att2,
        ];

        $records = [
            $this->createTargetEntity('rec-0', ['attachmentsIds' => []]),
            $this->createTargetEntity('rec-1', ['attachmentsIds' => []]),
        ];

        $harness = $this->buildHarness(
            records: $records,
            attachmentMap: $attachmentMap,
            useRealLinkCheck: false,
            attachmentReadAcl: fn (Attachment $a): bool => $a->getId() !== 'att-2',
            onSave: function (Entity $entity) use (&$attachmentMap): void {
                $ids = $entity->get('attachmentsIds');
                if (is_array($ids)) {
                    foreach ($ids as $id) {
                        if (is_string($id) && isset($attachmentMap[$id])) {
                            $attachmentMap[$id]->set(['parentId' => $entity->getId()]);
                        }
                    }
                }
            },
        );

        $result = $harness['processor']->process(
            Params::createWithIds('Account', ['rec-0', 'rec-1']),
            Data::create()->with('attachmentsIds', ['att-1', 'att-2'], Action::UPDATE),
        );

        // rec-0 succeeded; on rec-1 att-1 was copied then att-2 threw Forbidden -> att-1 copy MUST be removed!
        $this->assertSame(1, $result->getCount());
        $this->assertSame(['rec-0'], $result->getIds());
        $this->assertCount(1, $harness['copiedAttachments']);
        $this->assertCount(1, $harness['removedAttachments']);
        $this->assertSame(
            $harness['copiedAttachments'][0]->getId(),
            $harness['removedAttachments'][0]->getId(),
        );
    }

    #[DataProvider('invalidFileIdPayloadProvider')]
    public function testNonStringOrEmptyAttachmentIdInFileFieldIsRejectedWithoutTypeError(mixed $badId): void
    {
        $attachmentMap = [];
        $records = [
            $this->createTargetEntity('rec-0'),
            $this->createTargetEntity('rec-1'),
        ];

        $harness = $this->buildHarness(
            records: $records,
            attachmentMap: $attachmentMap,
            useRealLinkCheck: true,
        );

        $result = $harness['processor']->process(
            Params::createWithIds('Account', ['rec-0', 'rec-1']),
            Data::create()->with('fileId', $badId, Action::UPDATE),
        );

        $this->assertSame(0, $result->getCount());
        $this->assertCount(0, $harness['copiedAttachments']);
    }

    /**
     * @return array<string, array{mixed}>
     */
    public static function invalidFileIdPayloadProvider(): array
    {
        return [
            'int' => [12345],
            'zeroInt' => [0],
            'falseBool' => [false],
            'array' => [['att-1']],
            'emptyString' => [''],
        ];
    }

    #[DataProvider('invalidAttachmentMultiplePayloadProvider')]
    public function testNonStringOrEmptyAttachmentIdInAttachmentMultipleIsRejectedWithoutTypeError(mixed $badPayload): void
    {
        $attachmentMap = [];
        $records = [
            $this->createTargetEntity('rec-0', ['attachmentsIds' => []]),
            $this->createTargetEntity('rec-1', ['attachmentsIds' => []]),
        ];

        $harness = $this->buildHarness(
            records: $records,
            attachmentMap: $attachmentMap,
            useRealLinkCheck: true,
        );

        $result = $harness['processor']->process(
            Params::createWithIds('Account', ['rec-0', 'rec-1']),
            Data::create()->with('attachmentsIds', $badPayload, Action::UPDATE),
        );

        $this->assertSame(0, $result->getCount());
        $this->assertCount(0, $harness['copiedAttachments']);
    }

    /**
     * @return array<string, array{mixed}>
     */
    public static function invalidAttachmentMultiplePayloadProvider(): array
    {
        return [
            'intItem' => [[12345]],
            'emptyStringItem' => [['']],
            'nonArrayPayload' => ['not-an-array'],
        ];
    }

    public function testValueMapPreparatorAddUsesStrictComparisonForNumericLikeStrings(): void
    {
        $preparator = new ValueMapPreparator($this->createMock(Defs::class));

        $entity = $this->createMock(Entity::class);
        $entity->method('has')->willReturn(true);
        $entity->method('get')->willReturn(['0123', '1e3']);

        $data = Data::create()->with('tags', ['123', '1000', '0123'], Action::ADD);

        $values = $preparator->prepare($entity, $data);

        $this->assertSame(['0123', '1e3', '123', '1000'], $values->tags);
    }

    public function testValueMapPreparatorRemoveUsesStrictComparisonForNumericLikeStrings(): void
    {
        $preparator = new ValueMapPreparator($this->createMock(Defs::class));

        $entity = $this->createMock(Entity::class);
        $entity->method('has')->willReturn(true);
        $entity->method('get')->willReturn(['0123', '123', '1e3', '1000']);

        $data = Data::create()->with('tags', ['123', '1000'], Action::REMOVE);

        $values = $preparator->prepare($entity, $data);

        $this->assertSame(['0123', '1e3'], $values->tags);
    }

    public function testMissingSourceAttachmentDuringCopyThrowsForbiddenAndDoesNotClearExistingFile(): void
    {
        $attFresh = $this->createAttachment('att-fresh', [
            'relatedType' => 'Account',
            'relatedId' => null,
            'field' => 'file',
        ]);
        $attachmentMap = ['att-fresh' => $attFresh];

        $records = [
            $this->createTargetEntity('rec-0'),
            $this->createTargetEntity('rec-1', ['fileId' => 'existing-file']),
        ];

        $harness = $this->buildHarness(
            records: $records,
            attachmentMap: $attachmentMap,
            useRealLinkCheck: true,
            onSave: function (Entity $entity) use (&$attachmentMap): void {
                if ($entity->getId() === 'rec-0') {
                    // Simulate source attachment deleted concurrently right after rec-0 saves.
                    unset($attachmentMap['att-fresh']);
                }
            },
        );

        $result = $harness['processor']->process(
            Params::createWithIds('Account', ['rec-0', 'rec-1']),
            Data::create()->with('fileId', 'att-fresh', Action::UPDATE),
        );

        // rec-1 MUST be skipped (not saved with fileId = null!).
        $this->assertSame(1, $result->getCount());
        $this->assertSame(['rec-0'], $result->getIds());
        $this->assertSame('existing-file', $records[1]->get('fileId'));
        $this->assertCount(0, $harness['copiedAttachments']);
    }

    public function testReadOnlyFileOnFirstRecordLeavesOriginalForSecondRecord(): void
    {
        $attFresh = $this->createAttachment('att-fresh', [
            'relatedType' => 'Account',
            'relatedId' => null,
            'field' => 'file',
        ]);
        $attachmentMap = ['att-fresh' => $attFresh];

        $records = [
            $this->createTargetEntity('rec-0'),
            $this->createTargetEntity('rec-1'),
            $this->createTargetEntity('rec-2'),
        ];

        $harness = $this->buildHarness(
            records: $records,
            attachmentMap: $attachmentMap,
            useRealLinkCheck: true,
            filterReadOnly: function (Entity $entity, stdClass $values): void {
                if ($entity->getId() === 'rec-0') {
                    unset($values->fileId);
                }
            },
            onSave: function (Entity $entity) use (&$attachmentMap): void {
                $fileId = $entity->get('fileId');
                if (is_string($fileId) && isset($attachmentMap[$fileId])) {
                    $attachmentMap[$fileId]->set(['relatedId' => $entity->getId()]);
                }
            },
        );

        $result = $harness['processor']->process(
            Params::createWithIds('Account', ['rec-0', 'rec-1', 'rec-2']),
            Data::create()
                ->with('name', 'Updated', Action::UPDATE)
                ->with('fileId', 'att-fresh', Action::UPDATE),
        );

        $this->assertSame(3, $result->getCount());
        $this->assertNull($records[0]->get('fileId'));
        $this->assertSame('att-fresh', $records[1]->get('fileId'));
        $this->assertSame('att-copy-1', $records[2]->get('fileId'));
        $this->assertCount(1, $harness['copiedAttachments']);
    }

    public function testCleanupFailureDoesNotAbortMassUpdateLoop(): void
    {
        $attFresh = $this->createAttachment('att-fresh', [
            'relatedType' => 'Account',
            'relatedId' => null,
            'field' => 'file',
        ]);
        $attachmentMap = ['att-fresh' => $attFresh];

        $records = [
            $this->createTargetEntity('rec-0'),
            $this->createTargetEntity('rec-1'),
            $this->createTargetEntity('rec-2'),
        ];

        $harness = $this->buildHarness(
            records: $records,
            attachmentMap: $attachmentMap,
            useRealLinkCheck: true,
            onValidate: function (Entity $entity): void {
                if ($entity->getId() === 'rec-1') {
                    throw new RuntimeException('Validation failed for rec-1.');
                }
            },
            onSave: function (Entity $entity) use (&$attachmentMap): void {
                $fileId = $entity->get('fileId');
                if (is_string($fileId) && isset($attachmentMap[$fileId])) {
                    $attachmentMap[$fileId]->set(['relatedId' => $entity->getId()]);
                }
            },
            onRemove: function (): void {
                throw new RuntimeException('Simulated cleanup failure.');
            },
        );

        $result = $harness['processor']->process(
            Params::createWithIds('Account', ['rec-0', 'rec-1', 'rec-2']),
            Data::create()->with('fileId', 'att-fresh', Action::UPDATE),
        );

        // rec-0 and rec-2 MUST still succeed even though rec-1 failed validation AND cleanup threw!
        $this->assertSame(2, $result->getCount());
        $this->assertSame(['rec-0', 'rec-2'], $result->getIds());
        $this->assertCount(2, $harness['copiedAttachments']);
        $this->assertCount(1, $harness['removedAttachments']);
    }

    public function testAddActionOnFileFieldDoesNotFalselyBindOrLeakOrphanCopies(): void
    {
        $attFresh = $this->createAttachment('att-fresh', [
            'relatedType' => 'Account',
            'relatedId' => null,
            'field' => 'file',
        ]);
        $attachmentMap = ['att-fresh' => $attFresh];

        $records = [
            $this->createTargetEntity('rec-0', ['fileId' => 'existing-0']),
            $this->createTargetEntity('rec-1', ['fileId' => 'existing-1']),
            $this->createTargetEntity('rec-2', ['fileId' => 'existing-2']),
        ];

        $harness = $this->buildHarness(
            records: $records,
            attachmentMap: $attachmentMap,
            useRealLinkCheck: true,
        );

        $result = $harness['processor']->process(
            Params::createWithIds('Account', ['rec-0', 'rec-1', 'rec-2']),
            Data::create()
                ->with('name', 'Updated', Action::UPDATE)
                ->with('fileId', 'att-fresh', Action::ADD),
        );

        $this->assertSame(3, $result->getCount());
        $this->assertCount(0, $harness['copiedAttachments']);
        $this->assertCount(0, $harness['removedAttachments']);
        $this->assertSame('existing-0', $records[0]->get('fileId'));
        $this->assertSame('existing-1', $records[1]->get('fileId'));
        $this->assertSame('existing-2', $records[2]->get('fileId'));
    }

    public function testAddActionOnImageFieldDoesNotFalselyBindOrLeakOrphanCopies(): void
    {
        $attFresh = $this->createAttachment('att-img', [
            'relatedType' => 'Account',
            'relatedId' => null,
            'field' => 'image',
        ]);
        $attachmentMap = ['att-img' => $attFresh];

        $records = [
            $this->createTargetEntity('rec-0', ['imageId' => 'existing-img-0']),
            $this->createTargetEntity('rec-1', ['imageId' => 'existing-img-1']),
            $this->createTargetEntity('rec-2', ['imageId' => 'existing-img-2']),
        ];

        $harness = $this->buildHarness(
            records: $records,
            attachmentMap: $attachmentMap,
            useRealLinkCheck: true,
        );

        $result = $harness['processor']->process(
            Params::createWithIds('Account', ['rec-0', 'rec-1', 'rec-2']),
            Data::create()
                ->with('name', 'Updated', Action::UPDATE)
                ->with('imageId', 'att-img', Action::ADD),
        );

        $this->assertSame(3, $result->getCount());
        $this->assertCount(0, $harness['copiedAttachments']);
        $this->assertCount(0, $harness['removedAttachments']);
        $this->assertSame('existing-img-0', $records[0]->get('imageId'));
        $this->assertSame('existing-img-1', $records[1]->get('imageId'));
        $this->assertSame('existing-img-2', $records[2]->get('imageId'));
    }

    public function testUnretainedAttachmentIdsInValuesAreCleanedUpAndNotBound(): void
    {
        $att1 = $this->createAttachment('att-1', [
            'parentType' => 'Account',
            'parentId' => null,
            'field' => 'attachments',
        ]);
        $att2 = $this->createAttachment('att-2', [
            'parentType' => 'Account',
            'parentId' => null,
            'field' => 'attachments',
        ]);
        $attachmentMap = [
            'att-1' => $att1,
            'att-2' => $att2,
        ];

        $records = [
            $this->createTargetEntity('rec-0', ['attachmentsIds' => []]),
            $this->createTargetEntity('rec-1', ['attachmentsIds' => []]),
            $this->createTargetEntity('rec-2', ['attachmentsIds' => []]),
        ];

        $harness = $this->buildHarness(
            records: $records,
            attachmentMap: $attachmentMap,
            useRealLinkCheck: true,
            filterReadOnly: function (Entity $entity, stdClass $values): void {
                // Keep property_exists($values, 'attachmentsIds') === true, but drop specific IDs!
                if ($entity->getId() === 'rec-0' && isset($values->attachmentsIds) && is_array($values->attachmentsIds)) {
                    // Drop att-2 on rec-0: att-2 MUST NOT be bound to rec-0.
                    $values->attachmentsIds = array_values(array_filter(
                        $values->attachmentsIds,
                        static fn (mixed $id): bool => $id !== 'att-2'
                    ));
                }

                if ($entity->getId() === 'rec-1' && isset($values->attachmentsIds) && is_array($values->attachmentsIds)) {
                    // Drop the copied attachment (att-copy-1) on rec-1 while keeping att-2:
                    // att-copy-1 MUST be cleaned up even though property_exists($values, 'attachmentsIds') is true!
                    $values->attachmentsIds = array_values(array_filter(
                        $values->attachmentsIds,
                        static fn (mixed $id): bool => $id === 'att-2'
                    ));
                }
            },
            onSave: function (Entity $entity) use (&$attachmentMap): void {
                $ids = $entity->get('attachmentsIds');
                if (is_array($ids)) {
                    foreach ($ids as $id) {
                        if (is_string($id) && isset($attachmentMap[$id])) {
                            $attachmentMap[$id]->set([
                                'parentId' => $entity->getId(),
                                'parentType' => $entity->getEntityType(),
                            ]);
                        }
                    }
                }
            },
        );

        $result = $harness['processor']->process(
            Params::createWithIds('Account', ['rec-0', 'rec-1', 'rec-2']),
            Data::create()->with('attachmentsIds', ['att-1', 'att-2'], Action::UPDATE),
        );

        $this->assertSame(3, $result->getCount());
        $this->assertSame(['att-1'], $records[0]->get('attachmentsIds'));
        // On rec-1, att-2 was NOT bound on rec-0 so original att-2 is used; att-1 copy (att-copy-1) was stripped & removed!
        $this->assertSame(['att-2'], $records[1]->get('attachmentsIds'));
        // On rec-2, both att-1 (bound to rec-0) and att-2 (bound to rec-1) are copied as att-copy-2 and att-copy-3.
        $this->assertSame(['att-copy-2', 'att-copy-3'], $records[2]->get('attachmentsIds'));
        $this->assertCount(3, $harness['copiedAttachments']);
        $this->assertCount(1, $harness['removedAttachments']);
        $this->assertSame('att-copy-1', $harness['removedAttachments'][0]->getId());
    }

    public function testDuplicateAttachmentIdsInAttachmentMultipleAreDeduplicatedWithoutExtraCopies(): void
    {
        $att1 = $this->createAttachment('att-1', [
            'parentType' => 'Account',
            'parentId' => null,
            'field' => 'attachments',
        ]);
        $attachmentMap = ['att-1' => $att1];

        $records = [
            $this->createTargetEntity('rec-0', ['attachmentsIds' => []]),
            $this->createTargetEntity('rec-1', ['attachmentsIds' => []]),
            $this->createTargetEntity('rec-2', ['attachmentsIds' => []]),
        ];

        $harness = $this->buildHarness(
            records: $records,
            attachmentMap: $attachmentMap,
            useRealLinkCheck: true,
            onSave: function (Entity $entity) use (&$attachmentMap): void {
                $ids = $entity->get('attachmentsIds');
                if (is_array($ids)) {
                    foreach ($ids as $id) {
                        if (is_string($id) && isset($attachmentMap[$id])) {
                            $attachmentMap[$id]->set([
                                'parentId' => $entity->getId(),
                                'parentType' => $entity->getEntityType(),
                            ]);
                        }
                    }
                }
            },
        );

        $result = $harness['processor']->process(
            Params::createWithIds('Account', ['rec-0', 'rec-1', 'rec-2']),
            Data::create()->with('attachmentsIds', ['att-1', 'att-1', 'att-1'], Action::UPDATE),
        );

        $this->assertSame(3, $result->getCount());
        $this->assertSame(['att-1'], $records[0]->get('attachmentsIds'));
        $this->assertSame(['att-copy-1'], $records[1]->get('attachmentsIds'));
        $this->assertSame(['att-copy-2'], $records[2]->get('attachmentsIds'));
        // Only ONE copy per subsequent record (2 total, NOT 6!).
        $this->assertCount(2, $harness['copiedAttachments']);
    }

    public function testDuplicateAttachmentIdsInAttachmentMultipleWithAddActionAreDeduplicated(): void
    {
        $att1 = $this->createAttachment('att-1', [
            'parentType' => 'Account',
            'parentId' => null,
            'field' => 'attachments',
        ]);
        $attachmentMap = ['att-1' => $att1];

        $records = [
            $this->createTargetEntity('rec-0', ['attachmentsIds' => []]),
            $this->createTargetEntity('rec-1', ['attachmentsIds' => []]),
        ];

        $harness = $this->buildHarness(
            records: $records,
            attachmentMap: $attachmentMap,
            useRealLinkCheck: true,
            onSave: function (Entity $entity) use (&$attachmentMap): void {
                $ids = $entity->get('attachmentsIds');
                if (is_array($ids)) {
                    foreach ($ids as $id) {
                        if (is_string($id) && isset($attachmentMap[$id])) {
                            $attachmentMap[$id]->set([
                                'parentId' => $entity->getId(),
                                'parentType' => $entity->getEntityType(),
                            ]);
                        }
                    }
                }
            },
        );

        $result = $harness['processor']->process(
            Params::createWithIds('Account', ['rec-0', 'rec-1']),
            Data::create()->with('attachmentsIds', ['att-1', 'att-1'], Action::ADD),
        );

        $this->assertSame(2, $result->getCount());
        $this->assertSame(['att-1'], $records[0]->get('attachmentsIds'));
        $this->assertSame(['att-copy-1'], $records[1]->get('attachmentsIds'));
        $this->assertCount(1, $harness['copiedAttachments']);
    }

    public function testCopiedAttachmentsSetAndPersistTargetFieldForFileImageAndAttachmentMultiple(): void
    {
        $attFile = $this->createAttachment('att-file', [
            'relatedType' => 'Account',
            'relatedId' => null,
            'field' => 'file',
        ]);
        $attImage = $this->createAttachment('att-image', [
            'relatedType' => 'Account',
            'relatedId' => null,
            'field' => 'image',
        ]);
        $attMulti = $this->createAttachment('att-multi', [
            'parentType' => 'Account',
            'parentId' => null,
            'field' => 'attachments',
        ]);
        $attachmentMap = [
            'att-file' => $attFile,
            'att-image' => $attImage,
            'att-multi' => $attMulti,
        ];

        $records = [
            $this->createTargetEntity('rec-0', ['attachmentsIds' => []]),
            $this->createTargetEntity('rec-1', ['attachmentsIds' => []]),
        ];

        $harness = $this->buildHarness(
            records: $records,
            attachmentMap: $attachmentMap,
            useRealLinkCheck: true,
            onSave: function (Entity $entity) use (&$attachmentMap): void {
                foreach (['fileId', 'imageId'] as $attr) {
                    $fileId = $entity->get($attr);
                    if (is_string($fileId) && isset($attachmentMap[$fileId])) {
                        $attachmentMap[$fileId]->set([
                            'relatedId' => $entity->getId(),
                            'relatedType' => $entity->getEntityType(),
                        ]);
                    }
                }
                $ids = $entity->get('attachmentsIds');
                if (is_array($ids)) {
                    foreach ($ids as $id) {
                        if (is_string($id) && isset($attachmentMap[$id])) {
                            $attachmentMap[$id]->set([
                                'parentId' => $entity->getId(),
                                'parentType' => $entity->getEntityType(),
                            ]);
                        }
                    }
                }
            },
        );

        $result = $harness['processor']->process(
            Params::createWithIds('Account', ['rec-0', 'rec-1']),
            Data::create()
                ->with('fileId', 'att-file', Action::UPDATE)
                ->with('imageId', 'att-image', Action::UPDATE)
                ->with('attachmentsIds', ['att-multi'], Action::UPDATE),
        );

        $this->assertSame(2, $result->getCount());
        $this->assertCount(3, $harness['copiedAttachments']);
        $this->assertCount(3, $harness['savedAttachments']);

        $expectedFields = ['file', 'image', 'attachments'];
        foreach ($expectedFields as $idx => $expectedField) {
            $this->assertSame($expectedField, $harness['copiedAttachments'][$idx]->getTargetField());
            $this->assertSame(
                $harness['copiedAttachments'][$idx]->getId(),
                $harness['savedAttachments'][$idx]['attachment']->getId(),
            );
            $this->assertSame($expectedField, $harness['savedAttachments'][$idx]['targetFieldAtSave']);
        }
    }

    public function testMultiFieldMassUpdateSharingSameAttachmentIdDoesNotAliasOnFirstRecord(): void
    {
        $attFresh = $this->createAttachment('att-fresh', [
            'relatedType' => 'Account',
            'relatedId' => null,
            'parentType' => 'Account',
            'parentId' => null,
            'field' => null,
        ]);
        $attachmentMap = ['att-fresh' => $attFresh];

        $records = [
            $this->createTargetEntity('rec-0', ['attachmentsIds' => [], 'attachments2Ids' => []]),
            $this->createTargetEntity('rec-1', ['attachmentsIds' => [], 'attachments2Ids' => []]),
        ];

        $harness = $this->buildHarness(
            records: $records,
            attachmentMap: $attachmentMap,
            useRealLinkCheck: true,
            onSave: function (Entity $entity) use (&$attachmentMap): void {
                foreach (['fileId', 'file2Id'] as $attr) {
                    $fileId = $entity->get($attr);
                    if (is_string($fileId) && isset($attachmentMap[$fileId])) {
                        $attachmentMap[$fileId]->set([
                            'relatedId' => $entity->getId(),
                            'relatedType' => $entity->getEntityType(),
                        ]);
                    }
                }
                foreach (['attachmentsIds', 'attachments2Ids'] as $attr) {
                    $ids = $entity->get($attr);
                    if (is_array($ids)) {
                        foreach ($ids as $id) {
                            if (is_string($id) && isset($attachmentMap[$id])) {
                                $attachmentMap[$id]->set([
                                    'parentId' => $entity->getId(),
                                    'parentType' => $entity->getEntityType(),
                                ]);
                            }
                        }
                    }
                }
            },
        );

        $result = $harness['processor']->process(
            Params::createWithIds('Account', ['rec-0', 'rec-1']),
            Data::create()
                ->with('fileId', 'att-fresh', Action::UPDATE)
                ->with('file2Id', 'att-fresh', Action::UPDATE)
                ->with('attachmentsIds', ['att-fresh'], Action::UPDATE)
                ->with('attachments2Ids', ['att-fresh'], Action::UPDATE),
        );

        $this->assertSame(2, $result->getCount());

        // On rec-0, ONLY the first field (file) gets the original 'att-fresh';
        // file2, attachments, and attachments2 MUST each get their own independent copy with targetField set!
        $rec0Ids = [
            $records[0]->get('fileId'),
            $records[0]->get('file2Id'),
            $records[0]->get('attachmentsIds')[0] ?? null,
            $records[0]->get('attachments2Ids')[0] ?? null,
        ];
        $this->assertSame('att-fresh', $rec0Ids[0]);
        $this->assertCount(4, array_unique($rec0Ids));

        $rec1Ids = [
            $records[1]->get('fileId'),
            $records[1]->get('file2Id'),
            $records[1]->get('attachmentsIds')[0] ?? null,
            $records[1]->get('attachments2Ids')[0] ?? null,
        ];
        $this->assertCount(4, array_unique($rec1Ids));
        $this->assertCount(8, array_unique(array_merge($rec0Ids, $rec1Ids)));

        // 3 copies for rec-0 + 4 copies for rec-1 = 7 copies, each persisted with its targetField.
        $this->assertCount(7, $harness['copiedAttachments']);
        $this->assertSame('file2', $attachmentMap[$rec0Ids[1]]->getTargetField());
        $this->assertSame('attachments', $attachmentMap[$rec0Ids[2]]->getTargetField());
        $this->assertSame('attachments2', $attachmentMap[$rec0Ids[3]]->getTargetField());
        $this->assertSame('file', $attachmentMap[$rec1Ids[0]]->getTargetField());
        $this->assertSame('file2', $attachmentMap[$rec1Ids[1]]->getTargetField());
        $this->assertSame('attachments', $attachmentMap[$rec1Ids[2]]->getTargetField());
        $this->assertSame('attachments2', $attachmentMap[$rec1Ids[3]]->getTargetField());
    }

    public function testValueMapPreparatorIgnoresAddAndRemoveOnScalarAttributes(): void
    {
        $ormDefs = $this->createMock(Defs::class);
        $preparator = new ValueMapPreparator($ormDefs);

        $entity = $this->createTargetEntity('rec-0', [
            'fileId' => null,
            'file2Id' => null,
            'imageId' => 'existing-img',
            'name' => null,
            'attachmentsIds' => null,
            'attachmentsNames' => null,
        ]);

        $data = Data::create()
            ->with('fileId', ['att-1'], Action::ADD)
            ->with('file2Id', ['att-1'], Action::REMOVE)
            ->with('imageId', (object) ['k' => 'v'], Action::ADD)
            ->with('name', ['foo'], Action::ADD)
            ->with('attachmentsIds', ['att-1'], Action::ADD)
            ->with('attachmentsNames', (object) ['att-1' => 'a.txt'], Action::ADD);

        $values = $preparator->prepare($entity, $data);

        $this->assertFalse(property_exists($values, 'fileId'));
        $this->assertFalse(property_exists($values, 'file2Id'));
        $this->assertFalse(property_exists($values, 'imageId'));
        $this->assertFalse(property_exists($values, 'name'));
        $this->assertSame(['att-1'], $values->attachmentsIds);
        $this->assertEquals((object) ['att-1' => 'a.txt'], $values->attachmentsNames);

        // Also verify mismatched payload types on JSON_ARRAY / JSON_OBJECT and stdClass REMOVE on scalar null.
        $dataMismatched = Data::create()
            ->with('fileId', (object) ['k' => 'v'], Action::REMOVE)
            ->with('file2Id', 'att-1', Action::ADD)
            ->with('attachmentsIds', (object) ['k' => 'v'], Action::ADD)
            ->with('attachmentsNames', ['not-an-object'], Action::ADD);

        $valuesMismatched = $preparator->prepare($entity, $dataMismatched);

        $this->assertFalse(property_exists($valuesMismatched, 'fileId'));
        $this->assertFalse(property_exists($valuesMismatched, 'file2Id'));
        $this->assertFalse(property_exists($valuesMismatched, 'attachmentsIds'));
        $this->assertFalse(property_exists($valuesMismatched, 'attachmentsNames'));
    }

    public function testValueMapPreparatorUsesOrmDefsFallbackWhenEntityAttributeTypeReturnsNull(): void
    {
        $accountDefs = $this->createAccountEntityDefs();
        $ormDefs = $this->createMock(Defs::class);
        $ormDefs->method('tryGetEntity')->with('Account')->willReturn($accountDefs);

        $preparator = new ValueMapPreparator($ormDefs);

        $entity = $this->createMock(Entity::class);
        $entity->method('getEntityType')->willReturn('Account');
        $entity->method('getAttributeType')->willReturn(null);
        $entity->method('has')->willReturn(true);
        $entity->method('get')->willReturn(null);

        $data = Data::create()
            ->with('fileId', ['att-1'], Action::ADD)
            ->with('file2Id', ['att-1'], Action::REMOVE)
            ->with('attachmentsIds', ['att-1'], Action::ADD);

        $values = $preparator->prepare($entity, $data);

        $this->assertFalse(property_exists($values, 'fileId'));
        $this->assertFalse(property_exists($values, 'file2Id'));
        $this->assertSame(['att-1'], $values->attachmentsIds);
    }

    public function testProcessorDoesNotCorruptNullFileIdOnArrayAddOrRemove(): void
    {
        $attachmentMap = [];
        $records = [
            $this->createTargetEntity('rec-0', ['fileId' => null, 'file2Id' => null]),
        ];

        $harness = $this->buildHarness(
            records: $records,
            attachmentMap: $attachmentMap,
            useRealLinkCheck: true,
            onValidate: function (Entity $entity): void {
                // Simulate LinkType::checkPattern() requiring ?string on FOREIGN_ID attributes.
                $fileId = $entity->get('fileId');
                $file2Id = $entity->get('file2Id');
                if ($fileId !== null && !is_string($fileId)) {
                    throw new TypeError('fileId must be ?string');
                }
                if ($file2Id !== null && !is_string($file2Id)) {
                    throw new TypeError('file2Id must be ?string');
                }
            },
        );

        $result = $harness['processor']->process(
            Params::createWithIds('Account', ['rec-0']),
            Data::create()
                ->with('name', 'Updated', Action::UPDATE)
                ->with('fileId', ['att-1'], Action::ADD)
                ->with('file2Id', ['att-1'], Action::REMOVE),
        );

        $this->assertSame(1, $result->getCount());
        $this->assertNull($records[0]->get('fileId'));
        $this->assertNull($records[0]->get('file2Id'));
        $this->assertSame('Updated', $records[0]->get('name'));
        $this->assertCount(0, $harness['copiedAttachments']);
    }

    public function testReplacedFileIdInValuesIsNeitherBoundNorLeaked(): void
    {
        $attFresh = $this->createAttachment('att-fresh', [
            'relatedType' => 'Account',
            'relatedId' => null,
            'field' => 'file',
        ]);
        $attOther = $this->createAttachment('att-other', [
            'relatedType' => 'Account',
            'relatedId' => null,
            'field' => 'file',
        ]);
        $attachmentMap = [
            'att-fresh' => $attFresh,
            'att-other' => $attOther,
        ];

        $records = [
            $this->createTargetEntity('rec-0'),
            $this->createTargetEntity('rec-1'),
            $this->createTargetEntity('rec-2'),
        ];

        $harness = $this->buildHarness(
            records: $records,
            attachmentMap: $attachmentMap,
            useRealLinkCheck: false,
            filterReadOnly: function (Entity $entity, stdClass $values): void {
                // Keep property_exists($values, 'fileId') === true with a DIFFERENT string value!
                if ($entity->getId() === 'rec-0' || $entity->getId() === 'rec-2') {
                    $values->fileId = 'att-other';
                }
            },
            onSave: function (Entity $entity) use (&$attachmentMap): void {
                $fileId = $entity->get('fileId');
                if (is_string($fileId) && isset($attachmentMap[$fileId])) {
                    $attachmentMap[$fileId]->set([
                        'relatedId' => $entity->getId(),
                        'relatedType' => $entity->getEntityType(),
                    ]);
                }
            },
        );

        $result = $harness['processor']->process(
            Params::createWithIds('Account', ['rec-0', 'rec-1', 'rec-2']),
            Data::create()->with('fileId', 'att-fresh', Action::UPDATE),
        );

        $this->assertSame(3, $result->getCount());
        $this->assertSame('att-other', $records[0]->get('fileId'));
        // rec-0 did NOT retain att-fresh, so rec-1 uses original att-fresh (not a copy!).
        $this->assertSame('att-fresh', $records[1]->get('fileId'));
        // rec-2 copied att-fresh to att-copy-1, then values->fileId was replaced -> att-copy-1 MUST be cleaned up!
        $this->assertSame('att-other', $records[2]->get('fileId'));
        $this->assertCount(1, $harness['copiedAttachments']);
        $this->assertCount(1, $harness['removedAttachments']);
        $this->assertSame(
            $harness['copiedAttachments'][0]->getId(),
            $harness['removedAttachments'][0]->getId(),
        );
    }

    public function testMultiFieldSharingFieldScopedAttachmentIsRejectedOnFirstRecord(): void
    {
        $attScoped = $this->createAttachment('att-scoped', [
            'relatedType' => 'Account',
            'relatedId' => null,
            'field' => 'file',
        ]);
        $attachmentMap = ['att-scoped' => $attScoped];

        $records = [
            $this->createTargetEntity('rec-0'),
        ];

        $harness = $this->buildHarness(
            records: $records,
            attachmentMap: $attachmentMap,
            useRealLinkCheck: true,
        );

        $result = $harness['processor']->process(
            Params::createWithIds('Account', ['rec-0']),
            Data::create()
                ->with('fileId', 'att-scoped', Action::UPDATE)
                ->with('file2Id', 'att-scoped', Action::UPDATE),
        );

        // file claims att-scoped; file2 attempts to copy it and fetchAndCheckSourceAttachment rejects targetField !== 'file2'.
        $this->assertSame(0, $result->getCount());
        $this->assertCount(0, $harness['copiedAttachments']);
    }

    public function testDuplicateAttachmentMultipleWithInvalidItemRejectsBeforeCopying(): void
    {
        $att1 = $this->createAttachment('att-1', [
            'parentType' => 'Account',
            'parentId' => null,
            'field' => 'attachments',
        ]);
        $attachmentMap = ['att-1' => $att1];

        $records = [
            $this->createTargetEntity('rec-0', ['attachmentsIds' => []]),
            $this->createTargetEntity('rec-1', ['attachmentsIds' => []]),
        ];

        $harness = $this->buildHarness(
            records: $records,
            attachmentMap: $attachmentMap,
            useRealLinkCheck: true,
        );

        $result = $harness['processor']->process(
            Params::createWithIds('Account', ['rec-0', 'rec-1']),
            Data::create()->with('attachmentsIds', ['att-1', 'att-1', 123], Action::UPDATE),
        );

        $this->assertSame(0, $result->getCount());
        $this->assertCount(0, $harness['copiedAttachments']);
    }

    public function testIdleNonAdminCopiedFileAttachmentSetsCreatedByIdAndPersistsOnce(): void
    {
        $attFresh = $this->createAttachment('att-fresh', [
            'relatedType' => 'Account',
            'relatedId' => null,
            'field' => 'file',
            'storage' => 'EspoUploadDir',
            'type' => 'text/plain',
            'size' => 42,
            'role' => Attachment::ROLE_ATTACHMENT,
            'createdById' => 'user-1',
        ]);
        $attachmentMap = ['att-fresh' => $attFresh];

        $records = [
            $this->createTargetEntity('rec-0'),
            $this->createTargetEntity('rec-1'),
        ];

        $harness = $this->buildHarness(
            records: $records,
            attachmentMap: $attachmentMap,
            useRealLinkCheck: true,
            // Mirrors Attachment\AccessChecker for non-admin users on unbound attachments: createdById must match $user->getId().
            attachmentReadAcl: static fn (Attachment $a): bool =>
                $a->getRelatedId() !== null ||
                $a->getParentId() !== null ||
                $a->get('createdById') === 'user-1',
            onSave: function (Entity $entity) use (&$attachmentMap): void {
                $fileId = $entity->get('fileId');
                if (is_string($fileId) && isset($attachmentMap[$fileId])) {
                    $attachmentMap[$fileId]->set([
                        'relatedId' => $entity->getId(),
                        'relatedType' => $entity->getEntityType(),
                    ]);
                }
            },
        );

        $result = $harness['processor']->process(
            Params::createWithIds('Account', ['rec-0', 'rec-1']),
            Data::create()->with('fileId', 'att-fresh', Action::UPDATE),
        );

        $this->assertSame(2, $result->getCount());
        $this->assertSame(['rec-0', 'rec-1'], $result->getIds());
        $this->assertCount(1, $harness['copiedAttachments']);
        $this->assertCount(1, $harness['savedAttachments']);
        $this->assertSame(1, $harness['attachmentSaveCounts']['att-copy-1'] ?? 0);
        $this->assertSame([SaveOption::CREATED_BY_ID => 'user-1'], $harness['savedAttachments'][0]['options']);
        $this->assertSame('user-1', $harness['savedAttachments'][0]['createdByIdAtSave']);
        $this->assertSame('file', $harness['savedAttachments'][0]['targetFieldAtSave']);

        $copy = $harness['copiedAttachments'][0];
        $this->assertSame('att-fresh', $copy->getSourceId());
        $this->assertSame('EspoUploadDir', $copy->getStorage());
        $this->assertSame('att-fresh.txt', $copy->getName());
        $this->assertSame('text/plain', $copy->getType());
        $this->assertSame(42, $copy->getSize());
        $this->assertSame(Attachment::ROLE_ATTACHMENT, $copy->getRole());
        $this->assertSame('file', $copy->getTargetField());
        $this->assertSame('user-1', $copy->get('createdById'));
    }

    public function testIdleNonAdminCopiedAttachmentMultipleSetsCreatedByIdAndPersistsOnce(): void
    {
        $attFresh = $this->createAttachment('att-fresh', [
            'parentType' => 'Account',
            'parentId' => null,
            'field' => 'attachments',
            'storage' => 'EspoUploadDir',
            'type' => 'application/pdf',
            'size' => 1024,
            'role' => Attachment::ROLE_ATTACHMENT,
            'createdById' => 'user-1',
        ]);
        $attachmentMap = ['att-fresh' => $attFresh];

        $records = [
            $this->createTargetEntity('rec-0', ['attachmentsIds' => []]),
            $this->createTargetEntity('rec-1', ['attachmentsIds' => []]),
        ];

        $harness = $this->buildHarness(
            records: $records,
            attachmentMap: $attachmentMap,
            useRealLinkCheck: true,
            attachmentReadAcl: static fn (Attachment $a): bool =>
                $a->getRelatedId() !== null ||
                $a->getParentId() !== null ||
                $a->get('createdById') === 'user-1',
            onSave: function (Entity $entity) use (&$attachmentMap): void {
                $ids = $entity->get('attachmentsIds');
                if (is_array($ids)) {
                    foreach ($ids as $id) {
                        if (is_string($id) && isset($attachmentMap[$id])) {
                            $attachmentMap[$id]->set([
                                'parentId' => $entity->getId(),
                                'parentType' => $entity->getEntityType(),
                            ]);
                        }
                    }
                }
            },
        );

        $result = $harness['processor']->process(
            Params::createWithIds('Account', ['rec-0', 'rec-1']),
            Data::create()->with('attachmentsIds', ['att-fresh'], Action::UPDATE),
        );

        $this->assertSame(2, $result->getCount());
        $this->assertSame(['rec-0', 'rec-1'], $result->getIds());
        $this->assertCount(1, $harness['copiedAttachments']);
        $this->assertCount(1, $harness['savedAttachments']);
        $this->assertSame(1, $harness['attachmentSaveCounts']['att-copy-1'] ?? 0);
        $this->assertSame([SaveOption::CREATED_BY_ID => 'user-1'], $harness['savedAttachments'][0]['options']);
        $this->assertSame('user-1', $harness['savedAttachments'][0]['createdByIdAtSave']);
        $this->assertSame('attachments', $harness['savedAttachments'][0]['targetFieldAtSave']);

        $copy = $harness['copiedAttachments'][0];
        $this->assertSame('att-fresh', $copy->getSourceId());
        $this->assertSame('EspoUploadDir', $copy->getStorage());
        $this->assertSame('att-fresh.txt', $copy->getName());
        $this->assertSame('application/pdf', $copy->getType());
        $this->assertSame(1024, $copy->getSize());
        $this->assertSame(Attachment::ROLE_ATTACHMENT, $copy->getRole());
        $this->assertSame('attachments', $copy->getTargetField());
        $this->assertSame('user-1', $copy->get('createdById'));
    }
}
