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
use Espo\Core\Acl\Permission;
use Espo\Core\Acl\Table;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\FieldProcessing\LinkMultiple\ListLoader as LinkMultipleLoader;
use Espo\Core\FieldProcessing\ReadLoadProcessor;
use Espo\Core\InjectableFactory;
use Espo\Core\MassAction\Params;
use Espo\Core\MassAction\QueryBuilder;
use Espo\Core\ORM\Type\FieldType;
use Espo\Core\Record\Access\LinkCheck;
use Espo\Core\Record\Service;
use Espo\Core\Record\ServiceFactory;
use Espo\Core\Select\SelectBuilderFactory;
use Espo\Core\Utils\FieldUtil;
use Espo\Core\Utils\Log;
use Espo\Entities\Attachment;
use Espo\Entities\User;
use Espo\ORM\BaseEntity;
use Espo\ORM\Defs;
use Espo\ORM\Defs\EntityDefs;
use Espo\ORM\Entity;
use Espo\ORM\EntityCollection;
use Espo\ORM\EntityManager;
use Espo\ORM\Name\Attribute;
use Espo\ORM\Query\Select;
use Espo\ORM\Repository\RDBRepository;
use Espo\ORM\Repository\RDBSelectBuilder;
use Espo\ORM\SthCollection;
use Espo\Repositories\Attachment as AttachmentRepository;
use Espo\Services\Record as RecordService;
use Espo\Tools\MassUpdate\Data;
use Espo\Tools\MassUpdate\Processor;
use Espo\Tools\MassUpdate\ValueMapPreparator;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use stdClass;

class ProcessorTest extends TestCase
{
    private function createAccount(string $id): Entity
    {
        $entity = new BaseEntity('Account', [
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'name' => ['type' => Entity::VARCHAR],
                'fileId' => ['type' => Entity::VARCHAR],
                'attachmentsIds' => ['type' => Entity::JSON_ARRAY],
            ],
        ]);
        $entity->set('id', $id);

        return $entity;
    }

    private function createAttachment(string $id): Attachment
    {
        $attachment = $this->createMock(Attachment::class);
        $attachment->method('getId')->willReturn($id);

        return $attachment;
    }

    /**
     * @param callable(): \Generator<int, Entity> $generatorFactory
     * @return SthCollection<Entity>
     */
    private function createStreamingSthCollection(callable $generatorFactory): SthCollection
    {
        $sth = $this->createMock(SthCollection::class);
        $sth->method('getIterator')->willReturnCallback($generatorFactory);

        return $sth;
    }

    /**
     * @return Service<Entity>
     */
    private function createBaseService(
        InjectableFactory $injectableFactory,
        Acl $acl,
        User $user,
        string $entityType = 'Account',
    ): Service {
        $service = new class ($this->createMock(SelectBuilderFactory::class), $entityType) extends Service {
            public function filterUpdateInput(stdClass $data): void {}
            public function sanitizeInput(stdClass $data): void {}
            public function filterInputReadOnlySaved(Entity $entity, stdClass $data): void {}
            public function processValidation(Entity $entity, stdClass $data): void {}
            public function checkAssignment(Entity $entity): bool
            {
                return true;
            }
            public function processEarlyBeforeMassUpdate(Entity $entity): void {}
            public function processBeforeMassUpdate(Entity $entity, stdClass $data): void {}
            public function processAfterMassUpdate(Entity $entity, stdClass $data): void {}
            public function processActionHistoryRecord(string $action, Entity $entity): void {}
        };

        $service->setInjectableFactory($injectableFactory);
        $service->setAcl($acl);
        $service->setUser($user);

        return $service;
    }

    /**
     * @return RecordService<Entity>
     */
    private function createEspoRecordService(
        InjectableFactory $injectableFactory,
        Acl $acl,
        User $user,
        string $entityType = 'Account',
    ): RecordService {
        $service = new class ($this->createMock(SelectBuilderFactory::class), $entityType) extends RecordService {
            public function filterUpdateInput(stdClass $data): void {}
            public function sanitizeInput(stdClass $data): void {}
            public function filterInputReadOnlySaved(Entity $entity, stdClass $data): void {}
            public function processValidation(Entity $entity, stdClass $data): void {}
            public function checkAssignment(Entity $entity): bool
            {
                return true;
            }
            public function processEarlyBeforeMassUpdate(Entity $entity): void {}
            public function processBeforeMassUpdate(Entity $entity, stdClass $data): void {}
            public function processAfterMassUpdate(Entity $entity, stdClass $data): void {}
            public function processActionHistoryRecord(string $action, Entity $entity): void {}
        };

        $service->setInjectableFactory($injectableFactory);
        $service->setAcl($acl);
        $service->setUser($user);

        return $service;
    }

    /**
     * @param string[] $perEntityLoadedIds
     * @param string[] $batchLoadedChunks
     * @return Service<Entity>
     */
    private function createOverridingService(
        array &$perEntityLoadedIds,
        array &$batchLoadedChunks,
        string $entityType = 'Account',
    ): Service {
        return new class (
            $this->createMock(SelectBuilderFactory::class),
            $entityType,
            $perEntityLoadedIds,
            $batchLoadedChunks,
        ) extends Service {
            /**
             * @param string[] $perEntityLoadedIds
             * @param string[] $batchLoadedChunks
             */
            public function __construct(
                SelectBuilderFactory $selectBuilderFactory,
                string $entityType,
                private array &$perEntityLoadedIds,
                private array &$batchLoadedChunks,
            ) {
                parent::__construct($selectBuilderFactory, $entityType);
            }

            public function loadAdditionalFields(Entity $entity): void
            {
                $this->perEntityLoadedIds[] = $entity->getId();
            }

            public function loadAdditionalFieldsForCollection(iterable $collection): void
            {
                $ids = [];

                foreach ($collection as $entity) {
                    $ids[] = $entity->getId();
                }

                $this->batchLoadedChunks[] = implode(',', $ids);
            }

            public function filterUpdateInput(stdClass $data): void {}
            public function sanitizeInput(stdClass $data): void {}
            public function filterInputReadOnlySaved(Entity $entity, stdClass $data): void {}
            public function processValidation(Entity $entity, stdClass $data): void {}
            public function checkAssignment(Entity $entity): bool
            {
                return true;
            }
            public function processEarlyBeforeMassUpdate(Entity $entity): void {}
            public function processBeforeMassUpdate(Entity $entity, stdClass $data): void {}
            public function processAfterMassUpdate(Entity $entity, stdClass $data): void {}
            public function processActionHistoryRecord(string $action, Entity $entity): void {}
        };
    }

    /**
     * @param SthCollection<Entity> $sthCollection
     * @param Service<Entity> $service
     * @param array<string, mixed> $options
     */
    private function createProcessor(
        SthCollection $sthCollection,
        Service $service,
        Acl $acl,
        User $user,
        array $options = [],
    ): Processor {
        $entityType = $options['entityType'] ?? 'Account';

        $query = Select::fromRaw(['from' => $entityType]);

        $queryBuilder = $this->createMock(QueryBuilder::class);
        $queryBuilder->method('build')->willReturn($query);

        $selectBuilder = $this->createMock(RDBSelectBuilder::class);
        $selectBuilder->method('sth')->willReturnSelf();
        $selectBuilder->method('find')->willReturn($sthCollection);

        $entityRepository = $this->createMock(RDBRepository::class);
        $entityRepository->method('clone')->with($query)->willReturn($selectBuilder);

        $defs = $this->createMock(Defs::class);
        $defs
            ->method('getEntity')
            ->with($entityType)
            ->willReturn(EntityDefs::fromRaw(['fields' => []], $entityType));

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getDefs')->willReturn($defs);
        $entityManager->method('getRDBRepository')->with($entityType)->willReturn($entityRepository);

        if (isset($options['attachmentRdbRepository'])) {
            $entityManager
                ->method('getRDBRepositoryByClass')
                ->with(Attachment::class)
                ->willReturn($options['attachmentRdbRepository']);
        }

        if (isset($options['attachmentRepository'])) {
            $entityManager
                ->method('getRepository')
                ->with(Attachment::ENTITY_TYPE)
                ->willReturn($options['attachmentRepository']);
        }

        if (isset($options['onSave'])) {
            $entityManager->method('saveEntity')->willReturnCallback($options['onSave']);
        }

        $serviceFactory = $this->createMock(ServiceFactory::class);
        $serviceFactory->method('createForUser')->with($entityType, $user)->willReturn($service);

        $fieldUtil = $options['fieldUtil'] ?? $this->createDefaultFieldUtil();
        $log = $options['log'] ?? $this->createMock(Log::class);

        return new Processor(
            new ValueMapPreparator($defs),
            $queryBuilder,
            $acl,
            $serviceFactory,
            $entityManager,
            $fieldUtil,
            $user,
            $this->createMock(LinkCheck::class),
            $this->createMock(LinkMultipleLoader::class),
            $log,
        );
    }

    private function createDefaultFieldUtil(): FieldUtil
    {
        $fieldUtil = $this->createMock(FieldUtil::class);
        $fieldUtil->method('getFieldByTypeList')->willReturn([]);

        return $fieldUtil;
    }

    private function createAllowingAcl(?callable $checkEntityRead = null): Acl
    {
        $acl = $this->createMock(Acl::class);
        $acl->method('check')->willReturn(true);
        $acl->method('getPermissionLevel')->with(Permission::MASS_UPDATE)->willReturn(Table::LEVEL_YES);

        if ($checkEntityRead !== null) {
            $acl->method('checkEntityRead')->willReturnCallback($checkEntityRead);
        }

        return $acl;
    }

    public function testStreamsInChunksOf200AndBatchLoadsAdditionalFields(): void
    {
        $yieldedCount = 0;
        $batchSizes = [];
        $yieldedAtBatchStart = [];
        $savedIds = [];

        $readLoadProcessor = $this->createMock(ReadLoadProcessor::class);
        $readLoadProcessor->expects($this->never())->method('process');
        $readLoadProcessor
            ->expects($this->exactly(3))
            ->method('processCollection')
            ->willReturnCallback(function (iterable $chunk) use (&$batchSizes, &$yieldedAtBatchStart, &$yieldedCount): void {
                $entities = is_array($chunk) ? $chunk : iterator_to_array($chunk);
                $batchSizes[] = count($entities);
                $yieldedAtBatchStart[] = $yieldedCount;
            });

        $injectableFactory = $this->createMock(InjectableFactory::class);
        $injectableFactory
            ->expects($this->once())
            ->method('createWithBinding')
            ->with(ReadLoadProcessor::class, $this->anything())
            ->willReturn($readLoadProcessor);

        $acl = $this->createAllowingAcl(static fn (): bool => true);
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('user-1');

        $service = $this->createBaseService($injectableFactory, $acl, $user);

        $sth = $this->createStreamingSthCollection(function () use (&$yieldedCount): \Generator {
            for ($i = 0; $i < 405; $i++) {
                $yieldedCount++;

                yield $this->createAccount('acc-' . $i);
            }
        });

        $processor = $this->createProcessor($sth, $service, $acl, $user, [
            'onSave' => function (Entity $entity) use (&$savedIds): void {
                $savedIds[] = $entity->getId();
            },
        ]);

        $result = $processor->process(
            Params::createWithIds('Account', ['acc-0']),
            Data::create()->with('name', 'Updated')
        );

        $this->assertSame(405, $result->getCount());
        $this->assertCount(405, $result->getIds());
        $this->assertSame('acc-0', $result->getIds()[0]);
        $this->assertSame('acc-404', $result->getIds()[404]);
        $this->assertSame($result->getIds(), $savedIds);

        // Exactly 3 chunks: 200, 200, 5.
        $this->assertSame([200, 200, 5], $batchSizes);

        // Streaming guarantee: chunk 0 processes when only 200 items have been yielded, not all 405!
        $this->assertSame([200, 400, 405], $yieldedAtBatchStart);
    }

    public function testEspoServicesRecordSubclassWithoutOverrideUsesBatchPath(): void
    {
        $batchSizes = [];

        $readLoadProcessor = $this->createMock(ReadLoadProcessor::class);
        $readLoadProcessor->expects($this->never())->method('process');
        $readLoadProcessor
            ->expects($this->once())
            ->method('processCollection')
            ->willReturnCallback(function (iterable $chunk) use (&$batchSizes): void {
                $batchSizes[] = count(is_array($chunk) ? $chunk : iterator_to_array($chunk));
            });

        $injectableFactory = $this->createMock(InjectableFactory::class);
        $injectableFactory
            ->expects($this->once())
            ->method('createWithBinding')
            ->with(ReadLoadProcessor::class, $this->anything())
            ->willReturn($readLoadProcessor);

        $acl = $this->createAllowingAcl(static fn (): bool => true);
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('user-1');

        $service = $this->createEspoRecordService($injectableFactory, $acl, $user);

        $sth = $this->createStreamingSthCollection(function (): \Generator {
            yield $this->createAccount('a1');
            yield $this->createAccount('a2');
            yield $this->createAccount('a3');
        });

        $processor = $this->createProcessor($sth, $service, $acl, $user);
        $result = $processor->process(
            Params::createWithIds('Account', ['a1', 'a2', 'a3']),
            Data::create()->with('name', 'Updated')
        );

        $this->assertSame(3, $result->getCount());
        $this->assertSame([3], $batchSizes);
    }

    public function testCustomServiceOverridingLoadAdditionalFieldsFallsBackToPerEntity(): void
    {
        $perEntityLoadedIds = [];
        $batchLoadedChunks = [];

        $acl = $this->createAllowingAcl(static fn (): bool => true);
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('user-1');

        $service = $this->createOverridingService($perEntityLoadedIds, $batchLoadedChunks);

        $sth = $this->createStreamingSthCollection(function (): \Generator {
            yield $this->createAccount('a1');
            yield $this->createAccount('a2');
            yield $this->createAccount('a3');
        });

        $processor = $this->createProcessor($sth, $service, $acl, $user);
        $result = $processor->process(
            Params::createWithIds('Account', ['a1', 'a2', 'a3']),
            Data::create()->with('name', 'Updated')
        );

        $this->assertSame(3, $result->getCount());
        $this->assertSame(['a1', 'a2', 'a3'], $perEntityLoadedIds);
        $this->assertSame([], $batchLoadedChunks);
    }

    public function testCopyFileFieldCachesSourceAttachmentAndReadAclAcrossChunksWhilePreservingGlobalIndex(): void
    {
        $sourceAttachment = $this->createAttachment('src-file-1');

        $attachmentRdbRepo = $this->createMock(RDBRepository::class);
        $attachmentRdbRepo
            ->expects($this->once())
            ->method('getById')
            ->with('src-file-1')
            ->willReturn($sourceAttachment);

        $copySeq = 0;
        $attachmentRepo = $this->createMock(AttachmentRepository::class);
        $attachmentRepo
            ->expects($this->exactly(201))
            ->method('getCopiedAttachment')
            ->with($sourceAttachment)
            ->willReturnCallback(function () use (&$copySeq): Attachment {
                $copySeq++;

                return $this->createAttachment('copy-' . $copySeq);
            });

        $aclCheckCount = 0;
        $acl = $this->createAllowingAcl(function (Entity $entity) use ($sourceAttachment, &$aclCheckCount): bool {
            $this->assertSame($sourceAttachment, $entity);
            $aclCheckCount++;

            return true;
        });

        $readLoadProcessor = $this->createMock(ReadLoadProcessor::class);
        $readLoadProcessor->expects($this->exactly(2))->method('processCollection');

        $injectableFactory = $this->createMock(InjectableFactory::class);
        $injectableFactory->method('createWithBinding')->willReturn($readLoadProcessor);

        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('user-1');

        $service = $this->createBaseService($injectableFactory, $acl, $user);

        $fieldUtil = $this->createMock(FieldUtil::class);
        $fieldUtil
            ->method('getFieldByTypeList')
            ->willReturnCallback(fn (string $et, string $type): array => $type === FieldType::FILE ? ['file'] : []);
        $fieldUtil
            ->method('getActualAttributeList')
            ->with('Account', 'file')
            ->willReturn(['fileId']);
        $fieldUtil
            ->method('getEntityTypeFieldParam')
            ->with('Account', 'file', 'type')
            ->willReturn(FieldType::FILE);

        $savedFileIds = [];
        $sth = $this->createStreamingSthCollection(function (): \Generator {
            for ($i = 0; $i < 202; $i++) {
                yield $this->createAccount('acc-' . $i);
            }
        });

        $processor = $this->createProcessor($sth, $service, $acl, $user, [
            'attachmentRdbRepository' => $attachmentRdbRepo,
            'attachmentRepository' => $attachmentRepo,
            'fieldUtil' => $fieldUtil,
            'onSave' => function (Entity $entity) use (&$savedFileIds): void {
                $savedFileIds[$entity->getId()] = $entity->get('fileId');
            },
        ]);

        $result = $processor->process(
            Params::createWithIds('Account', ['acc-0']),
            Data::create()->with('fileId', 'src-file-1')
        );

        $this->assertSame(202, $result->getCount());
        $this->assertSame(1, $aclCheckCount, 'Source attachment read ACL must be checked only once per run.');
        // Index 0 keeps original source attachment ID.
        $this->assertSame('src-file-1', $savedFileIds['acc-0']);
        // Index 1 gets copy-1.
        $this->assertSame('copy-1', $savedFileIds['acc-1']);
        // Index 200 (first record of chunk 1!) MUST still be copied, not treated as i === 0!
        $this->assertSame('copy-200', $savedFileIds['acc-200']);
        $this->assertSame('copy-201', $savedFileIds['acc-201']);
    }

    public function testCopyAttachmentMultipleBatchPreloadsAndCachesAttachmentsAndAcl(): void
    {
        $attNumeric = $this->createAttachment('123');
        $attSecond = $this->createAttachment('att-2');

        $attachmentSelectBuilder = $this->createMock(RDBSelectBuilder::class);
        $attachmentSelectBuilder
            ->expects($this->once())
            ->method('find')
            ->willReturn(new EntityCollection([$attNumeric, $attSecond], Attachment::ENTITY_TYPE));

        $attachmentRdbRepo = $this->createMock(RDBRepository::class);
        $attachmentRdbRepo
            ->expects($this->once())
            ->method('getById')
            ->with('missing-att')
            ->willReturn(null);
        $attachmentRdbRepo
            ->expects($this->once())
            ->method('where')
            ->with([Attribute::ID => ['123', 'att-2', 'missing-att']])
            ->willReturn($attachmentSelectBuilder);

        $copySeq = 0;
        $attachmentRepo = $this->createMock(AttachmentRepository::class);
        $attachmentRepo
            ->expects($this->exactly(9))
            ->method('getCopiedAttachment')
            ->willReturnCallback(function (Attachment $src) use (&$copySeq): Attachment {
                $copySeq++;

                return $this->createAttachment('copy-' . $src->getId() . '-' . $copySeq);
            });

        $aclCheckedIds = [];
        $acl = $this->createAllowingAcl(function (Entity $entity) use (&$aclCheckedIds): bool {
            $aclCheckedIds[] = $entity->getId();

            return true;
        });

        $readLoadProcessor = $this->createMock(ReadLoadProcessor::class);
        $injectableFactory = $this->createMock(InjectableFactory::class);
        $injectableFactory->method('createWithBinding')->willReturn($readLoadProcessor);

        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('user-1');

        $service = $this->createBaseService($injectableFactory, $acl, $user);

        $fieldUtil = $this->createMock(FieldUtil::class);
        $fieldUtil
            ->method('getFieldByTypeList')
            ->willReturnCallback(
                fn (string $et, string $type): array => $type === FieldType::ATTACHMENT_MULTIPLE ? ['attachments'] : []
            );
        $fieldUtil
            ->method('getActualAttributeList')
            ->with('Account', 'attachments')
            ->willReturn(['attachmentsIds']);
        $fieldUtil
            ->method('getEntityTypeFieldParam')
            ->with('Account', 'attachments', 'type')
            ->willReturn(FieldType::ATTACHMENT_MULTIPLE);

        $savedAttachments = [];
        $sth = $this->createStreamingSthCollection(function (): \Generator {
            yield $this->createAccount('acc-0');
            yield $this->createAccount('acc-1');
            yield $this->createAccount('acc-2');
            yield $this->createAccount('acc-3');
        });

        $processor = $this->createProcessor($sth, $service, $acl, $user, [
            'attachmentRdbRepository' => $attachmentRdbRepo,
            'attachmentRepository' => $attachmentRepo,
            'fieldUtil' => $fieldUtil,
            'onSave' => function (Entity $entity) use (&$savedAttachments): void {
                $savedAttachments[$entity->getId()] = $entity->get('attachmentsIds');
            },
        ]);

        $inputIds = ['123', 'att-2', 'missing-att', '', '123'];
        $result = $processor->process(
            Params::createWithIds('Account', ['acc-0', 'acc-1', 'acc-2', 'acc-3']),
            Data::create()->with('attachmentsIds', $inputIds)
        );

        $this->assertSame(4, $result->getCount());
        // Read ACL checked exactly once per existing source attachment.
        $this->assertSame(['123', 'att-2'], $aclCheckedIds);

        // Index 0 retains original value unchanged.
        $this->assertSame($inputIds, $savedAttachments['acc-0']);
        // Indices 1..3 each receive fresh copies (skipping missing-att and empty string).
        $this->assertSame(['copy-123-1', 'copy-att-2-2', 'copy-123-3'], $savedAttachments['acc-1']);
        $this->assertSame(['copy-123-4', 'copy-att-2-5', 'copy-123-6'], $savedAttachments['acc-2']);
        $this->assertSame(['copy-123-7', 'copy-att-2-8', 'copy-123-9'], $savedAttachments['acc-3']);
    }

    public function testCopyFileFieldNegativeCachesMissingAndCachesForbiddenAcl(): void
    {
        // Part 1: Missing attachment is negative-cached.
        $missingRdbRepo = $this->createMock(RDBRepository::class);
        $missingRdbRepo
            ->expects($this->once())
            ->method('getById')
            ->with('missing-1')
            ->willReturn(null);

        $aclMissing = $this->createMock(Acl::class);
        $aclMissing->method('check')->willReturn(true);
        $aclMissing->method('getPermissionLevel')->with(Permission::MASS_UPDATE)->willReturn(Table::LEVEL_YES);
        $aclMissing->expects($this->never())->method('checkEntityRead');

        $readLoadProcessor = $this->createMock(ReadLoadProcessor::class);
        $injectableFactory = $this->createMock(InjectableFactory::class);
        $injectableFactory->method('createWithBinding')->willReturn($readLoadProcessor);

        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('user-1');

        $fieldUtil = $this->createMock(FieldUtil::class);
        $fieldUtil
            ->method('getFieldByTypeList')
            ->willReturnCallback(fn (string $et, string $type): array => $type === FieldType::FILE ? ['file'] : []);
        $fieldUtil->method('getActualAttributeList')->with('Account', 'file')->willReturn(['fileId']);
        $fieldUtil->method('getEntityTypeFieldParam')->with('Account', 'file', 'type')->willReturn(FieldType::FILE);

        $savedFileIds = [];
        $sthMissing = $this->createStreamingSthCollection(function (): \Generator {
            yield $this->createAccount('m0');
            yield $this->createAccount('m1');
            yield $this->createAccount('m2');
            yield $this->createAccount('m3');
        });

        $processorMissing = $this->createProcessor(
            $sthMissing,
            $this->createBaseService($injectableFactory, $aclMissing, $user),
            $aclMissing,
            $user,
            [
                'attachmentRdbRepository' => $missingRdbRepo,
                'fieldUtil' => $fieldUtil,
                'onSave' => function (Entity $entity) use (&$savedFileIds): void {
                    $savedFileIds[$entity->getId()] = $entity->get('fileId');
                },
            ]
        );

        $missingResult = $processorMissing->process(
            Params::createWithIds('Account', ['m0', 'm1', 'm2', 'm3']),
            Data::create()->with('fileId', 'missing-1')
        );

        $this->assertSame(4, $missingResult->getCount());
        $this->assertSame('missing-1', $savedFileIds['m0']);
        $this->assertNull($savedFileIds['m1']);
        $this->assertNull($savedFileIds['m2']);
        $this->assertNull($savedFileIds['m3']);

        // Part 2: Forbidden attachment read-ACL denial is cached and throws exact Forbidden message.
        $secretAttachment = $this->createAttachment('secret-1');
        $forbiddenRdbRepo = $this->createMock(RDBRepository::class);
        $forbiddenRdbRepo
            ->expects($this->once())
            ->method('getById')
            ->with('secret-1')
            ->willReturn($secretAttachment);

        $aclForbiddenCount = 0;
        $aclForbidden = $this->createAllowingAcl(function () use (&$aclForbiddenCount): bool {
            $aclForbiddenCount++;

            return false;
        });

        $loggedMessages = [];
        $log = $this->createMock(Log::class);
        $log
            ->expects($this->exactly(3))
            ->method('notice')
            ->willReturnCallback(function (string $message, array $context) use (&$loggedMessages): void {
                $this->assertInstanceOf(Forbidden::class, $context['exception']);
                $loggedMessages[] = $context['exception']->getMessage();
            });

        $sthForbidden = $this->createStreamingSthCollection(function (): \Generator {
            yield $this->createAccount('f0');
            yield $this->createAccount('f1');
            yield $this->createAccount('f2');
            yield $this->createAccount('f3');
        });

        $processorForbidden = $this->createProcessor(
            $sthForbidden,
            $this->createBaseService($injectableFactory, $aclForbidden, $user),
            $aclForbidden,
            $user,
            [
                'attachmentRdbRepository' => $forbiddenRdbRepo,
                'fieldUtil' => $fieldUtil,
                'log' => $log,
            ]
        );

        $forbiddenResult = $processorForbidden->process(
            Params::createWithIds('Account', ['f0', 'f1', 'f2', 'f3']),
            Data::create()->with('fileId', 'secret-1')
        );

        // Only index 0 succeeds (copy is skipped for i === 0); f1..f3 fail with exact Forbidden message.
        $this->assertSame(1, $forbiddenResult->getCount());
        $this->assertSame(['f0'], $forbiddenResult->getIds());
        $this->assertSame(1, $aclForbiddenCount, 'Forbidden read-ACL result must be cached across entities in a run.');
        $this->assertSame(
            [
                'No access to attachment secret-1.',
                'No access to attachment secret-1.',
                'No access to attachment secret-1.',
            ],
            $loggedMessages
        );
    }

    public function testSourceAttachmentCacheIsClearedAfterEveryProcessRunIncludingExceptions(): void
    {
        $sourceAttachment = $this->createAttachment('src-1');

        $attachmentRdbRepo = $this->createMock(RDBRepository::class);
        $attachmentRdbRepo
            ->expects($this->exactly(3))
            ->method('getById')
            ->with('src-1')
            ->willReturn($sourceAttachment);

        $copySeq = 0;
        $failOnSecondCopy = false;
        $attachmentRepo = $this->createMock(AttachmentRepository::class);
        $attachmentRepo
            ->method('getCopiedAttachment')
            ->willReturnCallback(function () use (&$copySeq, &$failOnSecondCopy): Attachment {
                $copySeq++;

                if ($failOnSecondCopy) {
                    throw new RuntimeException('Simulated failure mid-run');
                }

                return $this->createAttachment('copy-' . $copySeq);
            });

        $aclCheckCount = 0;
        $acl = $this->createAllowingAcl(function () use (&$aclCheckCount): bool {
            $aclCheckCount++;

            return true;
        });

        $readLoadProcessor = $this->createMock(ReadLoadProcessor::class);
        $injectableFactory = $this->createMock(InjectableFactory::class);
        $injectableFactory->method('createWithBinding')->willReturn($readLoadProcessor);

        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('user-1');

        $service = $this->createBaseService($injectableFactory, $acl, $user);

        $fieldUtil = $this->createMock(FieldUtil::class);
        $fieldUtil
            ->method('getFieldByTypeList')
            ->willReturnCallback(fn (string $et, string $type): array => $type === FieldType::FILE ? ['file'] : []);
        $fieldUtil->method('getActualAttributeList')->with('Account', 'file')->willReturn(['fileId']);
        $fieldUtil->method('getEntityTypeFieldParam')->with('Account', 'file', 'type')->willReturn(FieldType::FILE);

        $sth = $this->createStreamingSthCollection(function (): \Generator {
            yield $this->createAccount('a0');
            yield $this->createAccount('a1');
            yield $this->createAccount('a2');
        });

        $processor = $this->createProcessor($sth, $service, $acl, $user, [
            'attachmentRdbRepository' => $attachmentRdbRepo,
            'attachmentRepository' => $attachmentRepo,
            'fieldUtil' => $fieldUtil,
        ]);

        // Run 1: normal completion -> cached for a1 & a2 (1 lookup, 1 ACL check), then cleared in finally.
        $processor->process(
            Params::createWithIds('Account', ['a0', 'a1', 'a2']),
            Data::create()->with('fileId', 'src-1')
        );

        // Run 2: exception thrown mid-run -> re-fetched (not stale from Run 1), still cleared in finally.
        $failOnSecondCopy = true;

        try {
            $processor->process(
                Params::createWithIds('Account', ['a0', 'a1', 'a2']),
                Data::create()->with('fileId', 'src-1')
            );
            $this->fail('Expected RuntimeException to propagate.');
        } catch (RuntimeException $e) {
            $this->assertSame('Simulated failure mid-run', $e->getMessage());
        }

        // Run 3: must NOT reuse stale cache from Run 1 or Run 2, and caches within Run 3 (a1 & a2).
        $failOnSecondCopy = false;
        $processor->process(
            Params::createWithIds('Account', ['a0', 'a1', 'a2']),
            Data::create()->with('fileId', 'src-1')
        );

        $this->assertSame(3, $aclCheckCount, 'ACL cache must be cleared after every process() run.');
    }

    public function testCopyAttachmentMultipleCachesForbiddenAclAndThrowsExactMessage(): void
    {
        $secretAttachment = $this->createAttachment('secret-multi-1');

        $attachmentSelectBuilder = $this->createMock(RDBSelectBuilder::class);
        $attachmentSelectBuilder
            ->expects($this->once())
            ->method('find')
            ->willReturn(new EntityCollection([$secretAttachment], Attachment::ENTITY_TYPE));

        $attachmentRdbRepo = $this->createMock(RDBRepository::class);
        $attachmentRdbRepo->expects($this->never())->method('getById');
        $attachmentRdbRepo
            ->expects($this->once())
            ->method('where')
            ->with([Attribute::ID => ['secret-multi-1']])
            ->willReturn($attachmentSelectBuilder);

        $attachmentRepo = $this->createMock(AttachmentRepository::class);
        $attachmentRepo->expects($this->never())->method('getCopiedAttachment');

        $aclCheckCount = 0;
        $acl = $this->createAllowingAcl(function () use (&$aclCheckCount): bool {
            $aclCheckCount++;

            return false;
        });

        $loggedMessages = [];
        $log = $this->createMock(Log::class);
        $log
            ->expects($this->exactly(3))
            ->method('notice')
            ->willReturnCallback(function (string $message, array $context) use (&$loggedMessages): void {
                $this->assertInstanceOf(Forbidden::class, $context['exception']);
                $loggedMessages[] = $context['exception']->getMessage();
            });

        $readLoadProcessor = $this->createMock(ReadLoadProcessor::class);
        $injectableFactory = $this->createMock(InjectableFactory::class);
        $injectableFactory->method('createWithBinding')->willReturn($readLoadProcessor);

        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('user-1');

        $fieldUtil = $this->createMock(FieldUtil::class);
        $fieldUtil
            ->method('getFieldByTypeList')
            ->willReturnCallback(
                fn (string $et, string $type): array => $type === FieldType::ATTACHMENT_MULTIPLE ? ['attachments'] : []
            );
        $fieldUtil->method('getActualAttributeList')->with('Account', 'attachments')->willReturn(['attachmentsIds']);
        $fieldUtil
            ->method('getEntityTypeFieldParam')
            ->with('Account', 'attachments', 'type')
            ->willReturn(FieldType::ATTACHMENT_MULTIPLE);

        $sth = $this->createStreamingSthCollection(function (): \Generator {
            yield $this->createAccount('fm0');
            yield $this->createAccount('fm1');
            yield $this->createAccount('fm2');
            yield $this->createAccount('fm3');
        });

        $processor = $this->createProcessor(
            $sth,
            $this->createBaseService($injectableFactory, $acl, $user),
            $acl,
            $user,
            [
                'attachmentRdbRepository' => $attachmentRdbRepo,
                'attachmentRepository' => $attachmentRepo,
                'fieldUtil' => $fieldUtil,
                'log' => $log,
            ]
        );

        $result = $processor->process(
            Params::createWithIds('Account', ['fm0', 'fm1', 'fm2', 'fm3']),
            Data::create()->with('attachmentsIds', ['secret-multi-1'])
        );

        $this->assertSame(1, $result->getCount());
        $this->assertSame(['fm0'], $result->getIds());
        $this->assertSame(1, $aclCheckCount);
        $this->assertSame(
            [
                'No access to attachment secret-multi-1.',
                'No access to attachment secret-multi-1.',
                'No access to attachment secret-multi-1.',
            ],
            $loggedMessages
        );
    }

    public function testCopyAttachmentMultipleCollationMismatchPreservesCopyAndForbiddenAclOnMariadbAndPg17(): void
    {
        $attLower = $this->createAttachment('att1');

        // Case 1 (MariaDB CI / PAD-SPACE): ['att1', 'ATT1', 'att1 '] -> batch query returns only canonical 'att1'.
        // 'ATT1' and 'att1 ' must NOT be poisoned as null; each falls back ONCE to getById() and gets cached!
        $selectBuilderCi = $this->createMock(RDBSelectBuilder::class);
        $selectBuilderCi
            ->expects($this->once())
            ->method('find')
            ->willReturn(new EntityCollection([$attLower], Attachment::ENTITY_TYPE));

        $getByIdCallsCi = [];
        $rdbRepoCi = $this->createMock(RDBRepository::class);
        $rdbRepoCi
            ->expects($this->once())
            ->method('where')
            ->with([Attribute::ID => ['att1', 'ATT1', 'att1 ']])
            ->willReturn($selectBuilderCi);
        $rdbRepoCi
            ->expects($this->exactly(2))
            ->method('getById')
            ->willReturnCallback(function (string $id) use ($attLower, &$getByIdCallsCi): ?Attachment {
                $getByIdCallsCi[] = $id;

                return $attLower;
            });

        $copySeq = 0;
        $attachmentRepoCi = $this->createMock(AttachmentRepository::class);
        $attachmentRepoCi
            ->expects($this->exactly(6))
            ->method('getCopiedAttachment')
            ->willReturnCallback(function (Attachment $src) use (&$copySeq): Attachment {
                $copySeq++;

                return $this->createAttachment('copy-' . $src->getId() . '-' . $copySeq);
            });

        $aclAllow = $this->createAllowingAcl(fn (): bool => true);
        $readLoadProcessor = $this->createMock(ReadLoadProcessor::class);
        $injectableFactory = $this->createMock(InjectableFactory::class);
        $injectableFactory->method('createWithBinding')->willReturn($readLoadProcessor);

        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('user-1');

        $fieldUtil = $this->createMock(FieldUtil::class);
        $fieldUtil
            ->method('getFieldByTypeList')
            ->willReturnCallback(
                fn (string $et, string $type): array => $type === FieldType::ATTACHMENT_MULTIPLE ? ['attachments'] : []
            );
        $fieldUtil->method('getActualAttributeList')->with('Account', 'attachments')->willReturn(['attachmentsIds']);
        $fieldUtil
            ->method('getEntityTypeFieldParam')
            ->with('Account', 'attachments', 'type')
            ->willReturn(FieldType::ATTACHMENT_MULTIPLE);

        $savedCi = [];
        $sthCi = $this->createStreamingSthCollection(function (): \Generator {
            yield $this->createAccount('ci-0');
            yield $this->createAccount('ci-1');
            yield $this->createAccount('ci-2');
        });

        $processorCi = $this->createProcessor(
            $sthCi,
            $this->createBaseService($injectableFactory, $aclAllow, $user),
            $aclAllow,
            $user,
            [
                'attachmentRdbRepository' => $rdbRepoCi,
                'attachmentRepository' => $attachmentRepoCi,
                'fieldUtil' => $fieldUtil,
                'onSave' => function (Entity $entity) use (&$savedCi): void {
                    $savedCi[$entity->getId()] = $entity->get('attachmentsIds');
                },
            ]
        );

        $resultCi = $processorCi->process(
            Params::createWithIds('Account', ['ci-0', 'ci-1', 'ci-2']),
            Data::create()->with('attachmentsIds', ['att1', 'ATT1', 'att1 '])
        );

        $this->assertSame(3, $resultCi->getCount());
        $this->assertSame(['ATT1', 'att1 '], $getByIdCallsCi);
        $this->assertSame(['copy-att1-1', 'copy-att1-2', 'copy-att1-3'], $savedCi['ci-1']);
        $this->assertSame(['copy-att1-4', 'copy-att1-5', 'copy-att1-6'], $savedCi['ci-2']);

        // Case 2 (MariaDB CI + ACL Forbidden): ['ATT1'] returns canonical 'att1'; user lacks read ACL.
        // Must throw Forbidden("No access to attachment ATT1.") rather than silently dropping & saving!
        $selectBuilderForbid = $this->createMock(RDBSelectBuilder::class);
        $selectBuilderForbid
            ->expects($this->once())
            ->method('find')
            ->willReturn(new EntityCollection([$attLower], Attachment::ENTITY_TYPE));

        $rdbRepoForbid = $this->createMock(RDBRepository::class);
        $rdbRepoForbid
            ->expects($this->once())
            ->method('where')
            ->with([Attribute::ID => ['ATT1']])
            ->willReturn($selectBuilderForbid);
        $rdbRepoForbid
            ->expects($this->once())
            ->method('getById')
            ->with('ATT1')
            ->willReturn($attLower);

        $attachmentRepoForbid = $this->createMock(AttachmentRepository::class);
        $attachmentRepoForbid->expects($this->never())->method('getCopiedAttachment');

        $aclDeny = $this->createAllowingAcl(fn (): bool => false);
        $forbiddenMessages = [];
        $logForbid = $this->createMock(Log::class);
        $logForbid
            ->expects($this->exactly(2))
            ->method('notice')
            ->willReturnCallback(function (string $message, array $context) use (&$forbiddenMessages): void {
                $this->assertInstanceOf(Forbidden::class, $context['exception']);
                $forbiddenMessages[] = $context['exception']->getMessage();
            });

        $sthForbid = $this->createStreamingSthCollection(function (): \Generator {
            yield $this->createAccount('fb-0');
            yield $this->createAccount('fb-1');
            yield $this->createAccount('fb-2');
        });

        $processorForbid = $this->createProcessor(
            $sthForbid,
            $this->createBaseService($injectableFactory, $aclDeny, $user),
            $aclDeny,
            $user,
            [
                'attachmentRdbRepository' => $rdbRepoForbid,
                'attachmentRepository' => $attachmentRepoForbid,
                'fieldUtil' => $fieldUtil,
                'log' => $logForbid,
            ]
        );

        $resultForbid = $processorForbid->process(
            Params::createWithIds('Account', ['fb-0', 'fb-1', 'fb-2']),
            Data::create()->with('attachmentsIds', ['ATT1'])
        );

        $this->assertSame(1, $resultForbid->getCount());
        $this->assertSame(['fb-0'], $resultForbid->getIds());
        $this->assertSame(
            [
                'No access to attachment ATT1.',
                'No access to attachment ATT1.',
            ],
            $forbiddenMessages
        );

        // Case 3 (PostgreSQL 17 CS): ['att1', 'ATT1'] -> DB returns only 'att1'; native getById('ATT1') returns null.
        // Must NOT falsely alias 'ATT1' -> 'att1' on PG 17!
        $selectBuilderPg = $this->createMock(RDBSelectBuilder::class);
        $selectBuilderPg
            ->expects($this->once())
            ->method('find')
            ->willReturn(new EntityCollection([$attLower], Attachment::ENTITY_TYPE));

        $rdbRepoPg = $this->createMock(RDBRepository::class);
        $rdbRepoPg
            ->expects($this->once())
            ->method('where')
            ->with([Attribute::ID => ['att1', 'ATT1']])
            ->willReturn($selectBuilderPg);
        $rdbRepoPg
            ->expects($this->once())
            ->method('getById')
            ->with('ATT1')
            ->willReturn(null);

        $pgCopySeq = 0;
        $attachmentRepoPg = $this->createMock(AttachmentRepository::class);
        $attachmentRepoPg
            ->expects($this->exactly(2))
            ->method('getCopiedAttachment')
            ->willReturnCallback(function (Attachment $src) use (&$pgCopySeq): Attachment {
                $pgCopySeq++;

                return $this->createAttachment('pg-copy-' . $src->getId() . '-' . $pgCopySeq);
            });

        $savedPg = [];
        $sthPg = $this->createStreamingSthCollection(function (): \Generator {
            yield $this->createAccount('pg-0');
            yield $this->createAccount('pg-1');
            yield $this->createAccount('pg-2');
        });

        $processorPg = $this->createProcessor(
            $sthPg,
            $this->createBaseService($injectableFactory, $aclAllow, $user),
            $aclAllow,
            $user,
            [
                'attachmentRdbRepository' => $rdbRepoPg,
                'attachmentRepository' => $attachmentRepoPg,
                'fieldUtil' => $fieldUtil,
                'onSave' => function (Entity $entity) use (&$savedPg): void {
                    $savedPg[$entity->getId()] = $entity->get('attachmentsIds');
                },
            ]
        );

        $resultPg = $processorPg->process(
            Params::createWithIds('Account', ['pg-0', 'pg-1', 'pg-2']),
            Data::create()->with('attachmentsIds', ['att1', 'ATT1'])
        );

        $this->assertSame(3, $resultPg->getCount());
        $this->assertSame(['pg-copy-att1-1'], $savedPg['pg-1']);
        $this->assertSame(['pg-copy-att1-2'], $savedPg['pg-2']);

        // Case 4 (MariaDB 11.4 AI / UCA accent-insensitive): ['att1', 'átt1'] -> DB returns only 'att1'.
        // 'átt1' must NOT be poisoned as null; falls back ONCE to getById('átt1') and copies both!
        $selectBuilderAi = $this->createMock(RDBSelectBuilder::class);
        $selectBuilderAi
            ->expects($this->once())
            ->method('find')
            ->willReturn(new EntityCollection([$attLower], Attachment::ENTITY_TYPE));

        $rdbRepoAi = $this->createMock(RDBRepository::class);
        $rdbRepoAi
            ->expects($this->once())
            ->method('where')
            ->with([Attribute::ID => ['att1', 'átt1']])
            ->willReturn($selectBuilderAi);
        $rdbRepoAi
            ->expects($this->once())
            ->method('getById')
            ->with('átt1')
            ->willReturn($attLower);

        $aiCopySeq = 0;
        $attachmentRepoAi = $this->createMock(AttachmentRepository::class);
        $attachmentRepoAi
            ->expects($this->exactly(4))
            ->method('getCopiedAttachment')
            ->willReturnCallback(function (Attachment $src) use (&$aiCopySeq): Attachment {
                $aiCopySeq++;

                return $this->createAttachment('ai-copy-' . $src->getId() . '-' . $aiCopySeq);
            });

        $savedAi = [];
        $sthAi = $this->createStreamingSthCollection(function (): \Generator {
            yield $this->createAccount('ai-0');
            yield $this->createAccount('ai-1');
            yield $this->createAccount('ai-2');
        });

        $processorAi = $this->createProcessor(
            $sthAi,
            $this->createBaseService($injectableFactory, $aclAllow, $user),
            $aclAllow,
            $user,
            [
                'attachmentRdbRepository' => $rdbRepoAi,
                'attachmentRepository' => $attachmentRepoAi,
                'fieldUtil' => $fieldUtil,
                'onSave' => function (Entity $entity) use (&$savedAi): void {
                    $savedAi[$entity->getId()] = $entity->get('attachmentsIds');
                },
            ]
        );

        $resultAi = $processorAi->process(
            Params::createWithIds('Account', ['ai-0', 'ai-1', 'ai-2']),
            Data::create()->with('attachmentsIds', ['att1', 'átt1'])
        );

        $this->assertSame(3, $resultAi->getCount());
        $this->assertSame(['ai-copy-att1-1', 'ai-copy-att1-2'], $savedAi['ai-1']);
        $this->assertSame(['ai-copy-att1-3', 'ai-copy-att1-4'], $savedAi['ai-2']);

        // Case 5 (No O(N) repeated preload when earlier ID throws Forbidden):
        // ['secret-att1', 'SECRET-ATT1'] across 4 records -> where()->find() MUST run ONLY ONCE!
        $secretAtt = $this->createAttachment('secret-att1');
        $selectBuilderNoLoop = $this->createMock(RDBSelectBuilder::class);
        $selectBuilderNoLoop
            ->expects($this->once())
            ->method('find')
            ->willReturn(new EntityCollection([$secretAtt], Attachment::ENTITY_TYPE));

        $rdbRepoNoLoop = $this->createMock(RDBRepository::class);
        $rdbRepoNoLoop
            ->expects($this->once())
            ->method('where')
            ->with([Attribute::ID => ['secret-att1', 'SECRET-ATT1']])
            ->willReturn($selectBuilderNoLoop);
        $rdbRepoNoLoop->expects($this->never())->method('getById');

        $attachmentRepoNoLoop = $this->createMock(AttachmentRepository::class);
        $attachmentRepoNoLoop->expects($this->never())->method('getCopiedAttachment');

        $logNoLoop = $this->createMock(Log::class);
        $logNoLoop->expects($this->exactly(3))->method('notice');

        $sthNoLoop = $this->createStreamingSthCollection(function (): \Generator {
            yield $this->createAccount('nl-0');
            yield $this->createAccount('nl-1');
            yield $this->createAccount('nl-2');
            yield $this->createAccount('nl-3');
        });

        $processorNoLoop = $this->createProcessor(
            $sthNoLoop,
            $this->createBaseService($injectableFactory, $aclDeny, $user),
            $aclDeny,
            $user,
            [
                'attachmentRdbRepository' => $rdbRepoNoLoop,
                'attachmentRepository' => $attachmentRepoNoLoop,
                'fieldUtil' => $fieldUtil,
                'log' => $logNoLoop,
            ]
        );

        $resultNoLoop = $processorNoLoop->process(
            Params::createWithIds('Account', ['nl-0', 'nl-1', 'nl-2', 'nl-3']),
            Data::create()->with('attachmentsIds', ['secret-att1', 'SECRET-ATT1'])
        );

        $this->assertSame(1, $resultNoLoop->getCount());
        $this->assertSame(['nl-0'], $resultNoLoop->getIds());

        // Case 6 (All missing batch -> 0 rows returned -> negative-cached directly with ZERO getById calls!):
        $selectBuilderAllMissing = $this->createMock(RDBSelectBuilder::class);
        $selectBuilderAllMissing
            ->expects($this->once())
            ->method('find')
            ->willReturn(new EntityCollection([], Attachment::ENTITY_TYPE));

        $rdbRepoAllMissing = $this->createMock(RDBRepository::class);
        $rdbRepoAllMissing
            ->expects($this->once())
            ->method('where')
            ->with([Attribute::ID => ['none-1', 'none-2']])
            ->willReturn($selectBuilderAllMissing);
        $rdbRepoAllMissing->expects($this->never())->method('getById');

        $attachmentRepoAllMissing = $this->createMock(AttachmentRepository::class);
        $attachmentRepoAllMissing->expects($this->never())->method('getCopiedAttachment');

        $savedAllMissing = [];
        $sthAllMissing = $this->createStreamingSthCollection(function (): \Generator {
            yield $this->createAccount('am-0');
            yield $this->createAccount('am-1');
            yield $this->createAccount('am-2');
        });

        $processorAllMissing = $this->createProcessor(
            $sthAllMissing,
            $this->createBaseService($injectableFactory, $aclAllow, $user),
            $aclAllow,
            $user,
            [
                'attachmentRdbRepository' => $rdbRepoAllMissing,
                'attachmentRepository' => $attachmentRepoAllMissing,
                'fieldUtil' => $fieldUtil,
                'onSave' => function (Entity $entity) use (&$savedAllMissing): void {
                    $savedAllMissing[$entity->getId()] = $entity->get('attachmentsIds');
                },
            ]
        );

        $resultAllMissing = $processorAllMissing->process(
            Params::createWithIds('Account', ['am-0', 'am-1', 'am-2']),
            Data::create()->with('attachmentsIds', ['none-1', 'none-2'])
        );

        $this->assertSame(3, $resultAllMissing->getCount());
        $this->assertSame([], $savedAllMissing['am-1']);
        $this->assertSame([], $savedAllMissing['am-2']);
    }

    public function testPreloadUncachedSourceAttachmentsChunksOver200IdsAndNegativeCachesPerChunk(): void
    {
        $ids = [];
        $chunk1Entities = [];

        for ($i = 0; $i < 250; $i++) {
            $id = 'att-' . $i;
            $ids[] = $id;

            // First 200 exist; remaining 50 (chunk 2) are all missing.
            if ($i < 200) {
                $chunk1Entities[] = $this->createAttachment($id);
            }
        }

        $whereChunks = [];
        $rdbRepo = $this->createMock(RDBRepository::class);
        $rdbRepo->method('where')->willReturnCallback(
            function (array $where) use (&$whereChunks, $chunk1Entities): RDBSelectBuilder {
                /** @var list<string> $chunkIds */
                $chunkIds = $where[Attribute::ID];
                $whereChunks[] = count($chunkIds);

                $sb = $this->createMock(RDBSelectBuilder::class);
                $sb->method('find')->willReturn(
                    count($whereChunks) === 1
                        ? new EntityCollection($chunk1Entities, Attachment::ENTITY_TYPE)
                        : new EntityCollection([], Attachment::ENTITY_TYPE)
                );

                return $sb;
            }
        );
        // Chunk 2 had 0 returned rows -> MUST negative-cache directly with ZERO getById() calls!
        $rdbRepo->expects($this->never())->method('getById');

        $attachmentRepo = $this->createMock(AttachmentRepository::class);
        $attachmentRepo->method('getCopiedAttachment')->willReturnCallback(
            fn (Attachment $src): Attachment => $this->createAttachment('copy-' . $src->getId())
        );

        $readLoadProcessor = $this->createMock(ReadLoadProcessor::class);
        $injectableFactory = $this->createMock(InjectableFactory::class);
        $injectableFactory->method('createWithBinding')->willReturn($readLoadProcessor);

        $fieldUtil = $this->createMock(FieldUtil::class);
        $fieldUtil
            ->method('getFieldByTypeList')
            ->willReturnCallback(
                fn (string $et, string $type): array => $type === FieldType::ATTACHMENT_MULTIPLE ? ['attachments'] : []
            );
        $fieldUtil
            ->method('getActualAttributeList')
            ->with('Account', 'attachments')
            ->willReturn(['attachmentsIds']);
        $fieldUtil
            ->method('getEntityTypeFieldParam')
            ->with('Account', 'attachments', 'type')
            ->willReturn(FieldType::ATTACHMENT_MULTIPLE);

        $acl = $this->createAllowingAcl(static fn (): bool => true);
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('user-1');

        $savedCounts = [];
        $sth = $this->createStreamingSthCollection(function (): \Generator {
            yield $this->createAccount('chunk-0');
            yield $this->createAccount('chunk-1');
        });

        $processor = $this->createProcessor(
            $sth,
            $this->createBaseService($injectableFactory, $acl, $user),
            $acl,
            $user,
            [
                'attachmentRdbRepository' => $rdbRepo,
                'attachmentRepository' => $attachmentRepo,
                'fieldUtil' => $fieldUtil,
                'onSave' => function (Entity $entity) use (&$savedCounts): void {
                    $savedCounts[$entity->getId()] = count($entity->get('attachmentsIds') ?? []);
                },
            ]
        );

        $result = $processor->process(
            Params::createWithIds('Account', ['chunk-0', 'chunk-1']),
            Data::create()->with('attachmentsIds', $ids)
        );

        $this->assertSame(2, $result->getCount());
        $this->assertSame([200, 50], $whereChunks, 'preloadUncachedSourceAttachments() must chunk IN (...) queries at BATCH_SIZE=200.');
        $this->assertSame(200, $savedCounts['chunk-1']);
    }
}
