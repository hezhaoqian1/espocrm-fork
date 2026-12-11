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

namespace tests\unit\Espo\Tools\Stream;

use Espo\Core\FieldProcessing\LinkMultiple\ListLoader as LinkMultipleListLoader;
use Espo\Core\FieldProcessing\LinkParent\Loader as LinkParentLoader;
use Espo\Core\FieldProcessing\Loader\Params as LoaderParams;
use Espo\Entities\Attachment;
use Espo\Entities\Note;
use Espo\ORM\Entity;
use Espo\ORM\EntityCollection;
use Espo\ORM\EntityManager;
use Espo\ORM\Repository\RDBRepository;
use Espo\ORM\Repository\RDBSelectBuilder;
use Espo\ORM\Type\AttributeType;
use Espo\Tools\Stream\NoteBatchLoader;
use PDO;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class NoteBatchLoaderTest extends TestCase
{
    /** @var EntityManager&MockObject */
    private EntityManager $entityManager;
    /** @var LinkMultipleListLoader&MockObject */
    private LinkMultipleListLoader $linkMultipleListLoader;
    /** @var LinkParentLoader&MockObject */
    private LinkParentLoader $linkParentLoader;
    private NoteBatchLoader $loader;

    protected function setUp(): void
    {
        $this->entityManager = $this->createMock(EntityManager::class);
        $this->linkMultipleListLoader = $this->createMock(LinkMultipleListLoader::class);
        $this->linkParentLoader = $this->createMock(LinkParentLoader::class);

        $this->loader = new NoteBatchLoader(
            $this->entityManager,
            $this->linkMultipleListLoader,
            $this->linkParentLoader,
        );
    }

    /**
     * @param array<string, mixed> $values
     */
    private function createNote(string $id, array $values = []): Note
    {
        $defs = [
            'attributes' => [
                'id' => ['type' => AttributeType::ID],
                'type' => ['type' => AttributeType::VARCHAR],
                'targetType' => ['type' => AttributeType::VARCHAR],
                'parentId' => ['type' => AttributeType::FOREIGN_ID],
                'parentType' => ['type' => AttributeType::FOREIGN_TYPE],
                'parentName' => ['type' => AttributeType::VARCHAR, 'notStorable' => true],
                'relatedId' => ['type' => AttributeType::FOREIGN_ID],
                'relatedType' => ['type' => AttributeType::FOREIGN_TYPE],
                'relatedName' => ['type' => AttributeType::VARCHAR, 'notStorable' => true],
                'isGlobal' => ['type' => AttributeType::BOOL],
                'data' => ['type' => AttributeType::JSON_OBJECT],
                'attachmentsIds' => ['type' => AttributeType::JSON_ARRAY, 'notStorable' => true],
                'attachmentsNames' => ['type' => AttributeType::JSON_OBJECT, 'notStorable' => true],
                'attachmentsTypes' => ['type' => AttributeType::JSON_OBJECT, 'notStorable' => true],
            ],
        ];

        $note = new Note(Note::ENTITY_TYPE, $defs, $this->entityManager);
        $note->set('id', $id);
        $note->setMultiple($values);
        $note->setAsNotNew();
        $note->setAsFetched();

        return $note;
    }

    private function createAttachment(string $id, string $name, string $type, ?string $createdAt): Attachment
    {
        $defs = [
            'attributes' => [
                'id' => ['type' => AttributeType::ID],
                'name' => ['type' => AttributeType::VARCHAR],
                'type' => ['type' => AttributeType::VARCHAR],
                'createdAt' => ['type' => AttributeType::DATETIME],
            ],
        ];

        $attachment = new Attachment(Attachment::ENTITY_TYPE, $defs, $this->entityManager);
        $attachment->setMultiple([
            'id' => $id,
            'name' => $name,
            'type' => $type,
            'createdAt' => $createdAt,
        ]);
        $attachment->setAsNotNew();
        $attachment->setAsFetched();

        return $attachment;
    }

    public function testLoadAdditionalFieldsEmptyCollectionIsNoOp(): void
    {
        $this->entityManager->expects($this->never())->method('getRDBRepository');
        $this->linkMultipleListLoader->expects($this->never())->method('loadFieldForEntities');
        $this->linkParentLoader->expects($this->never())->method('processBatch');

        $this->loader->loadAdditionalFields([]);
    }

    public function testLoadAdditionalFieldsPartitionsAttachmentsBetweenDataIdsAndHasChildren(): void
    {
        $postNoData = $this->createNote('n1', [
            'type' => Note::TYPE_POST,
            'parentId' => 'acc1',
            'parentType' => 'Account',
        ]);
        $emailNoData = $this->createNote('n2', [
            'type' => Note::TYPE_EMAIL_RECEIVED,
            'parentId' => 'acc1',
            'parentType' => 'Account',
            'data' => (object) ['attachmentsIds' => []],
        ]);
        $emailWithData = $this->createNote('n3', [
            'type' => Note::TYPE_EMAIL_SENT,
            'parentId' => 'acc1',
            'parentType' => 'Account',
            'data' => (object) ['attachmentsIds' => ['a2', 'a1', 'a1', 'deletedId']],
        ]);
        $postWithData = $this->createNote('n4', [
            'type' => Note::TYPE_POST,
            'parentId' => 'acc1',
            'parentType' => 'Account',
            'data' => (object) ['attachmentsIds' => ['a3', 'a1']],
        ]);
        $updateNote = $this->createNote('n5', [
            'type' => Note::TYPE_UPDATE,
            'parentId' => 'acc1',
            'parentType' => 'Account',
        ]);

        // 1 hasChildren batch call for n1 + n2 only.
        $this->linkMultipleListLoader
            ->expects($this->once())
            ->method('loadFieldForEntities')
            ->with(
                Note::ENTITY_TYPE,
                [$postNoData, $emailNoData],
                Note::FIELD_ATTACHMENTS,
            );

        // 1 Attachment batch query for unique IDs ['a2', 'a1', 'deletedId', 'a3'] ordered by createdAt.
        $att1 = $this->createAttachment('a1', 'first.pdf', 'application/pdf', '2026-01-01 10:00:00');
        $att2 = $this->createAttachment('a2', 'second.png', 'image/png', '2026-01-02 10:00:00');
        $att3 = $this->createAttachment('a3', 'third.txt', 'text/plain', '2026-01-03 10:00:00');

        $selectBuilder = $this->createMock(RDBSelectBuilder::class);
        $selectBuilder->method('order')->with('createdAt')->willReturnSelf();
        $selectBuilder
            ->expects($this->once())
            ->method('where')
            ->with($this->callback(function (array $where): bool {
                $ids = $where['id'] ?? [];
                sort($ids);

                return $ids === ['a1', 'a2', 'a3', 'deletedId'];
            }))
            ->willReturnSelf();
        $selectBuilder->method('sth')->willReturnSelf();
        $selectBuilder->method('find')->willReturn(new EntityCollection([$att1, $att2, $att3]));

        $attachmentRepo = $this->createMock(RDBRepository::class);
        $attachmentRepo
            ->expects($this->once())
            ->method('select')
            ->with(['id', 'name', 'type', 'createdAt'])
            ->willReturn($selectBuilder);

        $this->entityManager
            ->expects($this->once())
            ->method('getRDBRepository')
            ->with(Attachment::ENTITY_TYPE)
            ->willReturn($attachmentRepo);

        $this->linkParentLoader->expects($this->once())->method('processBatch');

        $this->loader->loadAdditionalFields([
            $postNoData,
            $emailNoData,
            $emailWithData,
            $postWithData,
            $updateNote,
        ]);

        // n3: DB order (a1 before a2), deduplicated, missing deletedId omitted.
        $this->assertSame(['a1', 'a2'], $emailWithData->get('attachmentsIds'));
        $this->assertSame('first.pdf', $emailWithData->get('attachmentsNames')->a1);
        $this->assertSame('second.png', $emailWithData->get('attachmentsNames')->a2);
        $this->assertObjectNotHasProperty('deletedId', $emailWithData->get('attachmentsNames'));
        $this->assertSame('application/pdf', $emailWithData->get('attachmentsTypes')->a1);
        $this->assertSame('image/png', $emailWithData->get('attachmentsTypes')->a2);

        // n4: shared a1 before a3.
        $this->assertSame(['a1', 'a3'], $postWithData->get('attachmentsIds'));
        $this->assertSame('first.pdf', $postWithData->get('attachmentsNames')->a1);
        $this->assertSame('third.txt', $postWithData->get('attachmentsNames')->a3);
        $this->assertSame('text/plain', $postWithData->get('attachmentsTypes')->a3);

        // n5 (Update): attachments untouched.
        $this->assertFalse($updateNote->has('attachmentsIds'));
    }

    public function testLoadAdditionalFieldsDataAttachmentsChunksOver1000AndOrdersAcrossChunks(): void
    {
        $ids = [];

        for ($i = 1; $i <= 1005; $i++) {
            $ids[] = 'att-' . $i;
        }

        $note = $this->createNote('n1', [
            'type' => Note::TYPE_EMAIL_RECEIVED,
            'parentId' => 'acc1',
            'parentType' => 'Account',
            'data' => (object) ['attachmentsIds' => $ids],
        ]);

        $chunkCalls = [];
        $selectBuilder = $this->createMock(RDBSelectBuilder::class);
        $selectBuilder->method('order')->with('createdAt')->willReturnSelf();
        $selectBuilder
            ->expects($this->exactly(2))
            ->method('where')
            ->willReturnCallback(function (array $where) use (&$chunkCalls, $selectBuilder): RDBSelectBuilder {
                $chunkCalls[] = count($where['id']);

                return $selectBuilder;
            });
        $selectBuilder->method('sth')->willReturnSelf();
        $selectBuilder
            ->expects($this->exactly(2))
            ->method('find')
            ->willReturnOnConsecutiveCalls(
                // Chunk 1 returns att-1 with later createdAt.
                new EntityCollection([
                    $this->createAttachment('att-1', 'later.txt', 'text/plain', '2026-02-01 00:00:00'),
                ]),
                // Chunk 2 returns att-1005 with earlier createdAt.
                new EntityCollection([
                    $this->createAttachment('att-1005', 'earlier.txt', 'text/plain', '2026-01-01 00:00:00'),
                ]),
            );

        $attachmentRepo = $this->createMock(RDBRepository::class);
        $attachmentRepo->method('select')->willReturn($selectBuilder);

        $this->entityManager
            ->method('getRDBRepository')
            ->with(Attachment::ENTITY_TYPE)
            ->willReturn($attachmentRepo);

        $this->loader->loadAdditionalFields([$note]);

        $this->assertSame([1000, 5], $chunkCalls);
        $this->assertSame(['att-1005', 'att-1'], $note->get('attachmentsIds'));
        $this->assertSame('earlier.txt', $note->get('attachmentsNames')->{'att-1005'});
        $this->assertSame('later.txt', $note->get('attachmentsNames')->{'att-1'});
    }

    public function testLoadAdditionalFieldsDataAttachmentsOnlyInvalidIdsSkipsQuery(): void
    {
        $note = $this->createNote('n1', [
            'type' => Note::TYPE_EMAIL_SENT,
            'parentId' => 'acc1',
            'parentType' => 'Account',
            'data' => (object) ['attachmentsIds' => ['', null]],
        ]);

        $this->entityManager->expects($this->never())->method('getRDBRepository');
        $this->linkMultipleListLoader->expects($this->never())->method('loadFieldForEntities');

        $this->loader->loadAdditionalFields([$note]);

        $this->assertSame([], $note->get('attachmentsIds'));
        $this->assertEquals((object) [], $note->get('attachmentsNames'));
        $this->assertEquals((object) [], $note->get('attachmentsTypes'));
    }

    public function testLoadAdditionalFieldsLoadsParentAndRelatedViaLinkParentLoaderOnlyWhenSet(): void
    {
        $n1 = $this->createNote('n1', [
            'type' => Note::TYPE_UPDATE,
            'parentId' => 'acc1',
            'parentType' => 'Account',
        ]);
        $n2 = $this->createNote('n2', [
            'type' => Note::TYPE_CREATE_RELATED,
            'parentId' => 'acc2',
            'parentType' => 'Account',
            'relatedId' => 'c1',
            'relatedType' => 'Case',
        ]);
        $n3 = $this->createNote('n3', [
            'type' => Note::TYPE_UPDATE,
            'parentId' => null,
            'parentType' => null,
            'relatedId' => null,
            'relatedType' => null,
        ]);

        /** @var array<int, array{Entity[], ?string[]}> $calls */
        $calls = [];

        $this->linkParentLoader
            ->expects($this->exactly(2))
            ->method('processBatch')
            ->willReturnCallback(function (array $entities, LoaderParams $params) use (&$calls): void {
                $calls[] = [$entities, $params->getSelect()];
            });

        $this->loader->loadAdditionalFields([$n1, $n2, $n3]);

        $this->assertCount(2, $calls);
        $this->assertSame([$n1, $n2], $calls[0][0]);
        $this->assertSame(['parentName'], $calls[0][1]);
        $this->assertSame([$n2], $calls[1][0]);
        $this->assertSame(['relatedName'], $calls[1][1]);
    }

    public function testLoadAdditionalFieldsBatchesStandalonePostTargetsWithExactTargetTypeParity(): void
    {
        $legacyPost = $this->createNote('p-legacy', [
            'type' => Note::TYPE_POST,
            'parentId' => null,
            'isGlobal' => false,
            'targetType' => null,
        ]);
        $usersPost = $this->createNote('p-users', [
            'type' => Note::TYPE_POST,
            'parentId' => null,
            'isGlobal' => false,
            'targetType' => Note::TARGET_USERS,
        ]);
        $selfPost = $this->createNote('p-self', [
            'type' => Note::TYPE_POST,
            'parentId' => null,
            'isGlobal' => false,
            'targetType' => Note::TARGET_SELF,
        ]);
        $teamsPost = $this->createNote('p-teams', [
            'type' => Note::TYPE_POST,
            'parentId' => null,
            'isGlobal' => false,
            'targetType' => Note::TARGET_TEAMS,
        ]);
        $portalsPost = $this->createNote('p-portals', [
            'type' => Note::TYPE_POST,
            'parentId' => null,
            'isGlobal' => false,
            'targetType' => Note::TARGET_PORTALS,
        ]);
        $allPost = $this->createNote('p-all', [
            'type' => Note::TYPE_POST,
            'parentId' => null,
            'isGlobal' => false,
            'targetType' => Note::TARGET_ALL,
        ]);
        $globalPost = $this->createNote('p-global', [
            'type' => Note::TYPE_POST,
            'parentId' => null,
            'isGlobal' => true,
            'targetType' => Note::TARGET_USERS,
        ]);
        $recordPost = $this->createNote('p-record', [
            'type' => Note::TYPE_POST,
            'parentId' => 'acc1',
            'parentType' => 'Account',
            'isGlobal' => false,
            'targetType' => Note::TARGET_USERS,
        ]);
        $nonPost = $this->createNote('u1', [
            'type' => Note::TYPE_UPDATE,
            'parentId' => null,
            'isGlobal' => false,
            'targetType' => Note::TARGET_USERS,
        ]);

        /** @var array<string, Entity[]> $callsByField */
        $callsByField = [];

        $this->linkMultipleListLoader
            ->expects($this->exactly(4))
            ->method('loadFieldForEntities')
            ->willReturnCallback(function (string $entityType, array $entities, string $field) use (&$callsByField): void {
                $this->assertSame(Note::ENTITY_TYPE, $entityType);
                $callsByField[$field] = $entities;
            });

        $this->loader->loadAdditionalFields([
            $legacyPost,
            $usersPost,
            $selfPost,
            $teamsPost,
            $portalsPost,
            $allPost,
            $globalPost,
            $recordPost,
            $nonPost,
        ]);

        $this->assertSame(
            [$legacyPost, $usersPost, $selfPost],
            $callsByField[Note::LINK_USERS],
        );
        $this->assertSame(
            [$legacyPost, $teamsPost],
            $callsByField['teams'],
        );
        $this->assertSame(
            [$portalsPost],
            $callsByField[Note::LINK_PORTALS],
        );
        $this->assertCount(8, $callsByField[Note::FIELD_ATTACHMENTS]);
    }

    public function testLoadForRecordSkipsMatchingParentAndDoesNotLoadStandaloneTargets(): void
    {
        $sameParentPost = $this->createNote('n1', [
            'type' => Note::TYPE_POST,
            'parentType' => 'Account',
            'parentId' => 'acc1',
        ]);
        $childParentNote = $this->createNote('n2', [
            'type' => Note::TYPE_CREATE_RELATED,
            'parentType' => 'Case',
            'parentId' => 'case1',
            'relatedType' => 'Contact',
            'relatedId' => 'c1',
        ]);
        $otherIdSameScopeNote = $this->createNote('n3', [
            'type' => Note::TYPE_UPDATE,
            'parentType' => 'Account',
            'parentId' => 'acc2',
        ]);
        $standalonePost = $this->createNote('n4', [
            'type' => Note::TYPE_POST,
            'parentId' => null,
            'isGlobal' => false,
            'targetType' => Note::TARGET_USERS,
        ]);

        // Only attachments should be loaded via LinkMultiple (NO users/teams/portals).
        $this->linkMultipleListLoader
            ->expects($this->once())
            ->method('loadFieldForEntities')
            ->with(
                Note::ENTITY_TYPE,
                [$sameParentPost, $standalonePost],
                Note::FIELD_ATTACHMENTS,
            );

        /** @var array<int, array{Entity[], ?string[]}> $parentCalls */
        $parentCalls = [];

        $this->linkParentLoader
            ->expects($this->exactly(2))
            ->method('processBatch')
            ->willReturnCallback(function (array $entities, LoaderParams $params) use (&$parentCalls): void {
                $parentCalls[] = [$entities, $params->getSelect()];
            });

        $this->loader->loadForRecord(
            [$sameParentPost, $childParentNote, $otherIdSameScopeNote, $standalonePost],
            'Account',
            'acc1',
        );

        $this->assertCount(2, $parentCalls);
        // n1 (Account/acc1) excluded; n2 (Case/case1) and n3 (Account/acc2) included.
        $this->assertSame([$childParentNote, $otherIdSameScopeNote], $parentCalls[0][0]);
        $this->assertSame(['parentName'], $parentCalls[0][1]);
        // Only n2 has related.
        $this->assertSame([$childParentNote], $parentCalls[1][0]);
        $this->assertSame(['relatedName'], $parentCalls[1][1]);
    }

    public function testEmptyDataAttachmentsIdsRoutesToHasChildrenMatchingNoteLoadAttachments(): void
    {
        $note = $this->createNote('n-empty-data', [
            'type' => Note::TYPE_POST,
            'parentType' => 'Account',
            'parentId' => 'acc-1',
            'data' => (object) ['attachmentsIds' => []],
        ]);

        // Upstream Note::loadAttachments() checks empty($data->attachmentsIds) and
        // falls back to loadLinkMultipleField('attachments').
        $this->linkMultipleListLoader
            ->expects($this->once())
            ->method('loadFieldForEntities')
            ->with(
                Note::ENTITY_TYPE,
                [$note],
                Note::FIELD_ATTACHMENTS,
            );

        $this->linkParentLoader
            ->expects($this->once())
            ->method('processBatch');

        $this->entityManager
            ->expects($this->never())
            ->method('getRDBRepository');

        $this->loader->loadAdditionalFields([$note]);
    }

    public function testLoadAdditionalFieldsDataAttachmentsOver1000OrdersNullCreatedAtLastOnPostgresql(): void
    {
        $ids = ['att-null-b', 'att-later'];

        for ($i = 3; $i <= 1003; $i++) {
            $ids[] = 'att-' . $i;
        }

        $ids[] = 'att-null-a';
        $ids[] = 'att-earlier';

        $note = $this->createNote('n1', [
            'type' => Note::TYPE_EMAIL_RECEIVED,
            'parentId' => 'acc1',
            'parentType' => 'Account',
            'data' => (object) ['attachmentsIds' => $ids],
        ]);

        $pdo = $this->createMock(PDO::class);
        $pdo->method('getAttribute')
            ->with(PDO::ATTR_DRIVER_NAME)
            ->willReturn('pgsql');

        $this->entityManager
            ->method('getPDO')
            ->willReturn($pdo);

        $selectBuilder = $this->createMock(RDBSelectBuilder::class);
        $selectBuilder->method('order')->with('createdAt')->willReturnSelf();
        $selectBuilder->expects($this->exactly(2))->method('where')->willReturnSelf();
        $selectBuilder->method('sth')->willReturnSelf();
        $selectBuilder
            ->expects($this->exactly(2))
            ->method('find')
            ->willReturnOnConsecutiveCalls(
                new EntityCollection([
                    $this->createAttachment('att-later', 'later.txt', 'text/plain', '2026-02-01 00:00:00'),
                    $this->createAttachment('att-null-b', 'null-b.txt', 'text/plain', null),
                ]),
                new EntityCollection([
                    $this->createAttachment('att-earlier', 'earlier.txt', 'text/plain', '2026-01-01 00:00:00'),
                    $this->createAttachment('att-null-a', 'null-a.txt', 'text/plain', null),
                ]),
            );

        $attachmentRepo = $this->createMock(RDBRepository::class);
        $attachmentRepo->method('select')->willReturn($selectBuilder);

        $this->entityManager
            ->method('getRDBRepository')
            ->with(Attachment::ENTITY_TYPE)
            ->willReturn($attachmentRepo);

        $this->loader->loadAdditionalFields([$note]);

        // PostgreSQL ORDER BY created_at ASC places NULLS LAST (tie-broken by id).
        $this->assertSame(
            ['att-earlier', 'att-later', 'att-null-a', 'att-null-b'],
            $note->get('attachmentsIds'),
        );
    }

    public function testLoadAdditionalFieldsDataAttachmentsOver1000OrdersNullCreatedAtFirstOnMysql(): void
    {
        $ids = ['att-null-b', 'att-later'];

        for ($i = 3; $i <= 1003; $i++) {
            $ids[] = 'att-' . $i;
        }

        $ids[] = 'att-null-a';
        $ids[] = 'att-earlier';

        $note = $this->createNote('n1', [
            'type' => Note::TYPE_EMAIL_RECEIVED,
            'parentId' => 'acc1',
            'parentType' => 'Account',
            'data' => (object) ['attachmentsIds' => $ids],
        ]);

        $pdo = $this->createMock(PDO::class);
        $pdo->method('getAttribute')
            ->with(PDO::ATTR_DRIVER_NAME)
            ->willReturn('mysql');

        $this->entityManager
            ->method('getPDO')
            ->willReturn($pdo);

        $selectBuilder = $this->createMock(RDBSelectBuilder::class);
        $selectBuilder->method('order')->with('createdAt')->willReturnSelf();
        $selectBuilder->expects($this->exactly(2))->method('where')->willReturnSelf();
        $selectBuilder->method('sth')->willReturnSelf();
        $selectBuilder
            ->expects($this->exactly(2))
            ->method('find')
            ->willReturnOnConsecutiveCalls(
                new EntityCollection([
                    $this->createAttachment('att-null-b', 'null-b.txt', 'text/plain', null),
                    $this->createAttachment('att-later', 'later.txt', 'text/plain', '2026-02-01 00:00:00'),
                ]),
                new EntityCollection([
                    $this->createAttachment('att-null-a', 'null-a.txt', 'text/plain', null),
                    $this->createAttachment('att-earlier', 'earlier.txt', 'text/plain', '2026-01-01 00:00:00'),
                ]),
            );

        $attachmentRepo = $this->createMock(RDBRepository::class);
        $attachmentRepo->method('select')->willReturn($selectBuilder);

        $this->entityManager
            ->method('getRDBRepository')
            ->with(Attachment::ENTITY_TYPE)
            ->willReturn($attachmentRepo);

        $this->loader->loadAdditionalFields([$note]);

        // MariaDB/MySQL ORDER BY created_at ASC places NULLS FIRST (tie-broken by id).
        $this->assertSame(
            ['att-null-a', 'att-null-b', 'att-earlier', 'att-later'],
            $note->get('attachmentsIds'),
        );
    }

    public function testLoadAdditionalFieldsAndLoadForRecordPreserveZeroStringParentAndRelatedIds(): void
    {
        $note1 = $this->createNote('n-zero-1', [
            'type' => Note::TYPE_UPDATE,
            'parentId' => '0',
            'parentType' => 'Account',
            'relatedId' => '0',
            'relatedType' => 'Case',
        ]);

        $note2 = $this->createNote('n-zero-2', [
            'type' => Note::TYPE_UPDATE,
            'parentId' => '0',
            'parentType' => 'Account',
            'relatedId' => '0',
            'relatedType' => 'Case',
        ]);

        $capturedSelects = [];
        $capturedNoteIds = [];

        $this->linkParentLoader
            ->expects($this->exactly(4))
            ->method('processBatch')
            ->willReturnCallback(
                function (array $notes, LoaderParams $params) use (&$capturedSelects, &$capturedNoteIds): void {
                    $capturedSelects[] = $params->getSelect();
                    $capturedNoteIds[] = array_map(static fn (Note $n): string => $n->getId(), $notes);
                }
            );

        $this->loader->loadAdditionalFields([$note1]);
        $this->loader->loadForRecord([$note2], 'Account', '1');

        $this->assertSame(
            [['parentName'], ['relatedName'], ['parentName'], ['relatedName']],
            $capturedSelects,
        );
        $this->assertSame(
            [['n-zero-1'], ['n-zero-1'], ['n-zero-2'], ['n-zero-2']],
            $capturedNoteIds,
        );
    }
}
