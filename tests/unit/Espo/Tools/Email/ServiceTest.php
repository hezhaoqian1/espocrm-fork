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

namespace tests\unit\Espo\Tools\Email;

use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Exceptions\NotFound;
use Espo\Core\Record\Service as RecordService;
use Espo\Core\Record\ServiceContainer;
use Espo\Entities\Attachment;
use Espo\Entities\Email;
use Espo\ORM\EntityCollection;
use Espo\ORM\EntityManager;
use Espo\ORM\Name\Attribute;
use Espo\ORM\Repository\RDBSelectBuilder;
use Espo\ORM\Type\AttributeType;
use Espo\Repositories\Attachment as AttachmentRepository;
use Espo\Tools\Attachment\AccessChecker as AttachmentAccessChecker;
use Espo\Tools\Attachment\FieldData;
use Espo\Tools\Email\Service;
use PHPUnit\Framework\TestCase;

class ServiceTest extends TestCase
{
    /**
     * @return array<string, mixed>
     */
    private function getAttachmentDefs(): array
    {
        return [
            'attributes' => [
                'id' => ['type' => AttributeType::ID],
                'name' => ['type' => AttributeType::VARCHAR],
                'type' => ['type' => AttributeType::VARCHAR],
                'size' => ['type' => AttributeType::INT],
                'sourceId' => ['type' => AttributeType::FOREIGN_ID],
                'parentType' => ['type' => AttributeType::VARCHAR],
                'relatedType' => ['type' => AttributeType::VARCHAR],
                'field' => ['type' => AttributeType::VARCHAR],
                'role' => ['type' => AttributeType::VARCHAR],
            ],
            'relations' => [],
        ];
    }

    private function createAttachment(string $id, string $name): Attachment
    {
        $attachment = new Attachment(Attachment::ENTITY_TYPE, $this->getAttachmentDefs());
        $attachment->set('id', $id);
        $attachment->set('name', $name);
        $attachment->set('type', 'application/pdf');
        $attachment->set('size', 1024);
        $attachment->set('role', Attachment::ROLE_INLINE_ATTACHMENT);

        return $attachment;
    }

    /**
     * @param string[] $attachmentIdList
     * @param array<string, Attachment> $storedAttachments
     * @param array<string, mixed> $state
     */
    private function createServiceEnvironment(
        ?array $attachmentIdList,
        array $storedAttachments = [],
        bool $forbidAccess = false,
        array &$state = [],
    ): Service {
        $state = [
            'getByIdCalls' => 0,
            'whereChunks' => [],
            'copiedSequence' => [],
            'savedAttachments' => [],
            'accessCheckCalls' => 0,
            'copyCounter' => 0,
        ];

        $email = null;

        if ($attachmentIdList !== null) {
            $email = $this->createMock(Email::class);
            $email->method('getAttachmentIdList')->willReturn($attachmentIdList);
        }

        $recordService = $this->createMock(RecordService::class);
        $recordService->method('getEntity')->willReturn($email);

        $serviceContainer = $this->createMock(ServiceContainer::class);
        $serviceContainer->method('get')
            ->with(Email::ENTITY_TYPE)
            ->willReturn($recordService);

        $accessChecker = $this->createMock(AttachmentAccessChecker::class);
        $accessChecker->method('check')->willReturnCallback(
            static function () use ($forbidAccess, &$state): void {
                $state['accessCheckCalls']++;

                if ($forbidAccess) {
                    throw new Forbidden();
                }
            }
        );

        $attachmentRepo = $this->createMock(AttachmentRepository::class);

        $attachmentRepo->method('getById')->willReturnCallback(
            static function (string $id) use ($storedAttachments, &$state): ?Attachment {
                $state['getByIdCalls']++;

                return $storedAttachments["\0" . $id] ?? null;
            }
        );

        $attachmentRepo->method('where')->willReturnCallback(
            function (array $where) use ($storedAttachments, &$state): RDBSelectBuilder {
                $ids = $where[Attribute::ID] ?? [];
                $this->assertIsArray($ids);
                $state['whereChunks'][] = $ids;

                $found = [];

                // Return in reverse order to prove caller restores original attachmentIdList order.
                foreach (array_reverse($ids) as $id) {
                    if (is_string($id) && isset($storedAttachments["\0" . $id])) {
                        $found[] = $storedAttachments["\0" . $id];
                    }
                }

                $selectBuilder = $this->createMock(RDBSelectBuilder::class);
                $selectBuilder->method('find')->willReturn(
                    new EntityCollection($found, Attachment::ENTITY_TYPE)
                );

                return $selectBuilder;
            }
        );

        $attachmentRepo->method('getCopiedAttachment')->willReturnCallback(
            function (Attachment $source) use (&$state): Attachment {
                $state['copyCounter']++;
                $copyNum = $state['copyCounter'];

                $copied = new Attachment(Attachment::ENTITY_TYPE, $this->getAttachmentDefs());
                $copied->set('id', 'copy-' . $copyNum . '-of-' . $source->getId());
                $copied->set('sourceId', $source->getSourceId());
                $copied->set('name', $source->getName());
                $copied->set('type', $source->getType());
                $copied->set('size', $source->getSize());

                $state['copiedSequence'][] = $source->getId();

                return $copied;
            }
        );

        $attachmentRepo->method('save')->willReturnCallback(
            static function (Attachment $entity) use (&$state): void {
                $state['savedAttachments'][] = $entity;
            }
        );

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getRDBRepositoryByClass')
            ->with(Attachment::class)
            ->willReturn($attachmentRepo);
        $entityManager->method('getRepositoryByClass')
            ->with(Attachment::class)
            ->willReturn($attachmentRepo);

        return new Service($entityManager, $accessChecker, $serviceContainer);
    }

    public function testCopyAttachmentsBatchesLookupAndPreservesOrderDuplicatesMissingAndZeroId(): void
    {
        $stored = [
            "\0att-1" => $this->createAttachment('att-1', 'first.pdf'),
            "\0att-2" => $this->createAttachment('att-2', 'second.pdf'),
            "\0" . '0' => $this->createAttachment('0', 'zero.pdf'),
            "\0" . '01' => $this->createAttachment('01', 'leading-zero.pdf'),
            "\0" . '1' => $this->createAttachment('1', 'one.pdf'),
        ];

        $state = [];
        $service = $this->createServiceEnvironment(
            attachmentIdList: ['att-2', '0', 'missing-id', 'att-1', '0', '01', '1', ''],
            storedAttachments: $stored,
            state: $state,
        );

        $fieldData = new FieldData('attachments', 'Email', 'Note');

        $result = $service->copyAttachments('email-1', $fieldData);

        $this->assertSame(1, $state['accessCheckCalls']);

        // Must NOT perform per-ID getById() N+1 queries.
        $this->assertSame(0, $state['getByIdCalls']);

        // Exactly 1 batched WHERE id IN (...) query with deduplicated non-empty string IDs.
        $this->assertCount(1, $state['whereChunks']);
        $this->assertSame(['att-2', '0', 'missing-id', 'att-1', '01', '1'], $state['whereChunks'][0]);

        // Exact original order preserved, missing and empty skipped, duplicate '0' copied twice, '01' != '1'.
        $this->assertSame(['att-2', '0', 'att-1', '0', '01', '1'], $state['copiedSequence']);
        $this->assertCount(6, $result);
        $this->assertCount(6, $state['savedAttachments']);

        // Verify duplicate '0' produced two distinct copied attachment instances.
        $this->assertNotSame($result[1], $result[3]);
        $this->assertSame('copy-2-of-0', $result[1]->getId());
        $this->assertSame('copy-4-of-0', $result[3]->getId());

        // Verify distinct names for '01' and '1'.
        $this->assertSame('leading-zero.pdf', $result[4]->getName());
        $this->assertSame('one.pdf', $result[5]->getName());

        // Verify every copied attachment received exact fieldData & role and was saved.
        foreach ($result as $index => $copied) {
            $this->assertSame('Email', $copied->get('parentType'));
            $this->assertSame('Note', $copied->get('relatedType'));
            $this->assertSame('attachments', $copied->getTargetField());
            $this->assertSame(Attachment::ROLE_ATTACHMENT, $copied->getRole());
            $this->assertSame($copied, $state['savedAttachments'][$index]);
        }
    }

    public function testCopyAttachmentsChunksAt200Boundary(): void
    {
        $attachmentIdList = [];
        $stored = [];

        for ($i = 1; $i <= 205; $i++) {
            $id = 'att-' . $i;
            $attachmentIdList[] = $id;
            $stored["\0" . $id] = $this->createAttachment($id, "file-{$i}.txt");
        }

        // Append duplicates to confirm deduplication happens before 200-ID chunking.
        $attachmentIdList[] = 'att-1';
        $attachmentIdList[] = 'att-200';
        $attachmentIdList[] = 'att-205';

        $state = [];
        $service = $this->createServiceEnvironment(
            attachmentIdList: $attachmentIdList,
            storedAttachments: $stored,
            state: $state,
        );

        $result = $service->copyAttachments('email-big', new FieldData('attachments', 'Email', null));

        $this->assertSame(0, $state['getByIdCalls']);
        $this->assertCount(2, $state['whereChunks']);
        $this->assertSame([200, 5], array_map('count', $state['whereChunks']));
        $this->assertCount(208, $result);
        $this->assertSame($attachmentIdList, $state['copiedSequence']);
    }

    public function testCopyAttachmentsEmptyListChecksAccessAndMakesZeroAttachmentQueries(): void
    {
        $state = [];
        $service = $this->createServiceEnvironment(
            attachmentIdList: [],
            storedAttachments: [],
            state: $state,
        );

        $result = $service->copyAttachments('email-empty', new FieldData('attachments', 'Email', null));

        $this->assertSame([], $result);
        $this->assertSame(1, $state['accessCheckCalls']);
        $this->assertSame(0, $state['getByIdCalls']);
        $this->assertCount(0, $state['whereChunks']);
        $this->assertCount(0, $state['savedAttachments']);
    }

    public function testCopyAttachmentsThrowsNotFoundWhenEmailMissing(): void
    {
        $state = [];
        $service = $this->createServiceEnvironment(
            attachmentIdList: null,
            state: $state,
        );

        $this->expectException(NotFound::class);

        try {
            $service->copyAttachments('missing-email', new FieldData('attachments', 'Email', null));
        } finally {
            $this->assertSame(0, $state['accessCheckCalls']);
            $this->assertSame(0, $state['getByIdCalls']);
            $this->assertCount(0, $state['whereChunks']);
        }
    }

    public function testCopyAttachmentsPropagatesForbiddenWithoutQueryingAttachments(): void
    {
        $state = [];
        $service = $this->createServiceEnvironment(
            attachmentIdList: ['att-1'],
            storedAttachments: ["\0att-1" => $this->createAttachment('att-1', 'secret.pdf')],
            forbidAccess: true,
            state: $state,
        );

        $this->expectException(Forbidden::class);

        try {
            $service->copyAttachments('email-1', new FieldData('attachments', 'Email', null));
        } finally {
            $this->assertSame(1, $state['accessCheckCalls']);
            $this->assertSame(0, $state['getByIdCalls']);
            $this->assertCount(0, $state['whereChunks']);
            $this->assertCount(0, $state['savedAttachments']);
        }
    }

    public function testCopyAttachmentsIgnoresNonStringIdsWithoutCollidingWithZeroId(): void
    {
        $stored = [
            "\0" . '0' => $this->createAttachment('0', 'zero.pdf'),
            "\0att-1" => $this->createAttachment('att-1', 'one.pdf'),
        ];

        /** @var mixed $rawIds */
        $rawIds = [null, false, 0, 123, 1.5, [], (object) [], '', '0', 'att-1', '0'];
        /** @var string[] $rawIds */

        $state = [];
        $service = $this->createServiceEnvironment(
            attachmentIdList: $rawIds,
            storedAttachments: $stored,
            state: $state,
        );

        $result = $service->copyAttachments('email-1', new FieldData('attachments', 'Email', null));

        $this->assertSame(0, $state['getByIdCalls']);
        $this->assertCount(1, $state['whereChunks']);
        $this->assertSame(['0', 'att-1'], $state['whereChunks'][0]);
        $this->assertSame(['0', 'att-1', '0'], $state['copiedSequence']);
        $this->assertCount(3, $result);
    }
}
