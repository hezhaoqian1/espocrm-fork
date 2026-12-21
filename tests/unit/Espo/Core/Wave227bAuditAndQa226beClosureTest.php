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

namespace tests\unit\Espo\Core;

use DateTimeImmutable;
use Espo\Core\Acl;
use Espo\Core\Acl\Table;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\FieldProcessing\Relation\LinkMultipleSaver;
use Espo\Core\FieldProcessing\Reminder\Saver as ReminderSaver;
use Espo\Core\FieldProcessing\Saver\Params as SaverParams;
use Espo\Core\FieldValidation\Validator\Data as ValidatorData;
use Espo\Core\FileStorage\Manager as FileStorageManager;
use Espo\Core\FileStorage\Storages\EspoUploadDir;
use Espo\Core\HookManager;
use Espo\Core\InjectableFactory;
use Espo\Core\ORM\Entity as CoreEntity;
use Espo\Core\ORM\EntityManager;
use Espo\Core\Record\Deleted\DefaultRestorer;
use Espo\Core\Record\Deleted\RestorerFactory;
use Espo\Core\Utils\DateTime\Clock;
use Espo\Core\Utils\File\Manager as FileManager;
use Espo\Core\Utils\Id\RecordIdGenerator;
use Espo\Core\Utils\Metadata;
use Espo\Entities\Attachment;
use Espo\Entities\Preferences;
use Espo\Entities\User;
use Espo\Hooks\Attachment\RemoveFile;
use Espo\Modules\Crm\Classes\FieldValidators\Event\Reminders\Valid as RemindersValidator;
use Espo\Modules\Crm\Entities\Reminder;
use Espo\Modules\Crm\Entities\TargetList;
use Espo\Modules\Crm\Tools\Opportunity\Report\Util as ReportUtil;
use Espo\Modules\Crm\Tools\TargetList\MetadataProvider as TargetListMetadataProvider;
use Espo\Modules\Crm\Tools\TargetList\RecordService as TargetListRecordService;
use Espo\ORM\Defs;
use Espo\ORM\Defs\EntityDefs;
use Espo\ORM\Defs\FieldDefs;
use Espo\ORM\Defs\RelationDefs;
use Espo\ORM\Entity;
use Espo\ORM\EntityCollection;
use Espo\ORM\EntityFactory;
use Espo\ORM\Executor\QueryExecutor;
use Espo\ORM\Metadata as OrmMetadata;
use Espo\ORM\MetadataDataProvider;
use Espo\ORM\Query\Delete;
use Espo\ORM\Query\Insert;
use Espo\ORM\Query\Part\Join\JoinType;
use Espo\ORM\Query\Select;
use Espo\ORM\Query\SelectBuilder;
use Espo\ORM\QueryBuilder;
use Espo\ORM\QueryComposer\MysqlQueryComposer;
use Espo\ORM\QueryComposer\PostgresqlQueryComposer;
use Espo\ORM\Repository\Option\RemoveOptions;
use Espo\ORM\Repository\RDBRelation;
use Espo\ORM\Repository\RDBRelationSelectBuilder;
use Espo\ORM\Repository\RDBRepository;
use Espo\ORM\Repository\RDBSelectBuilder;
use Espo\ORM\TransactionManager;
use Espo\ORM\Type\AttributeType;
use Espo\Repositories\Attachment as AttachmentRepository;
use PDO;
use PDOStatement;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;
use RuntimeException;

/**
 * Wave #227b: Closes 100% of post-#226b/#226e 6-class audit findings (3cf40df2, 5 findings)
 * and QA [03:48] red-team findings (W226BE-01..06).
 */
class Wave227bAuditAndQa226beClosureTest extends TestCase
{
    public function testLinkMultipleSaverDoesNotFabricateEmptyFetchedOnSkippedReadAndLoadsForReminderEntities(): void
    {
        // 3cf40df2 #1: Existing Meeting has persisted attendees [U1, U2], where U1 has 0 reminders.
        // Saving usersIds=['U1', 'U3'] with skipLinkMultipleRemove=true + skipLinkMultipleUpdate=true
        // MUST NOT write fabricated setFetched('usersIds', []) and MUST preserve existing U1 so Reminder\Saver
        // does not inject default reminders for U1.
        $meetingDefs = EntityDefs::fromRaw([
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'usersIds' => ['type' => Entity::JSON_ARRAY],
                'reminders' => ['type' => Entity::JSON_ARRAY, 'notStorable' => true],
            ],
            'fields' => [
                'users' => ['type' => 'linkMultiple'],
                'reminders' => ['type' => 'reminders'],
            ],
            'relations' => [
                'users' => ['type' => Entity::MANY_MANY, 'entity' => 'User'],
            ],
        ], 'Meeting');

        $emailDefs = EntityDefs::fromRaw([
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'usersIds' => ['type' => Entity::JSON_ARRAY],
            ],
            'fields' => [
                'users' => ['type' => 'linkMultiple'],
            ],
            'relations' => [
                'users' => ['type' => Entity::MANY_MANY, 'entity' => 'User'],
            ],
        ], 'Email');

        $ormDefs = $this->createMock(Defs::class);
        $ormDefs->method('getEntity')->willReturnCallback(
            static fn (string $e): EntityDefs => $e === 'Meeting' ? $meetingDefs : $emailDefs
        );

        $u1 = new CoreEntity('User', ['attributes' => ['id' => ['type' => Entity::ID]]]);
        $u1->set('id', 'U1');
        $u2 = new CoreEntity('User', ['attributes' => ['id' => ['type' => Entity::ID]]]);
        $u2->set('id', 'U2');

        $relatedCalls = [];
        $meetingFindCalls = 0;
        $emailFindCalls = 0;

        $meetingRel = $this->createMock(RDBRelation::class);
        $meetingRel->method('find')->willReturnCallback(
            static function () use ($u1, $u2, &$meetingFindCalls): EntityCollection {
                $meetingFindCalls++;

                return new EntityCollection([$u1, $u2]);
            }
        );
        $meetingRel->method('relateById')->willReturnCallback(
            static function (string $id) use (&$relatedCalls): void {
                $relatedCalls[] = $id;
            }
        );

        $emailRel = $this->createMock(RDBRelation::class);
        $emailRel->method('find')->willReturnCallback(
            static function () use (&$emailFindCalls): EntityCollection {
                $emailFindCalls++;

                return new EntityCollection([]);
            }
        );
        $emailRel->method('relateById');

        $meetingRepo = $this->createMock(RDBRepository::class);
        $meetingRepo->method('getRelation')->willReturn($meetingRel);

        $emailRepo = $this->createMock(RDBRepository::class);
        $emailRepo->method('getRelation')->willReturn($emailRel);

        $em = $this->createMock(EntityManager::class);
        $em->method('getDefs')->willReturn($ormDefs);
        $em->method('getRDBRepository')->willReturnCallback(
            static fn (string $e): RDBRepository => $e === 'Meeting' ? $meetingRepo : $emailRepo
        );

        $saver = new LinkMultipleSaver($em);
        $params = SaverParams::create()->withRawOptions([
            'skipLinkMultipleRemove' => true,
            'skipLinkMultipleUpdate' => true,
        ]);

        // Case A: Non-reminder entity (Email) skips DB read AND must NOT fabricate setFetched('usersIds', []).
        $email = new CoreEntity('Email', [
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'usersIds' => ['type' => Entity::JSON_ARRAY, 'isLinkMultipleIdList' => true],
            ],
            'relations' => [
                'users' => ['type' => Entity::MANY_MANY, 'entity' => 'User'],
            ],
        ]);
        $email->set('id', 'e-1');
        $email->setAsFetched();
        $email->set('usersIds', ['U1', 'U3']);

        $saver->process($email, 'users', $params);
        $this->assertSame(0, $emailFindCalls, 'Non-reminder entity with skipRemove+skipUpdate must still skip full relation find().');
        $this->assertFalse(
            $email->hasFetched('usersIds'),
            '3cf40df2 #1: LinkMultipleSaver must NOT write fabricated empty [] to fetched(usersIds) when DB read was skipped.'
        );

        // Case B: Reminder entity (Meeting) loads persisted attendees before relateById() so fetched(usersIds)=['U1','U2'].
        $meeting = new CoreEntity('Meeting', [
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'usersIds' => ['type' => Entity::JSON_ARRAY, 'isLinkMultipleIdList' => true],
                'reminders' => ['type' => Entity::JSON_ARRAY, 'notStorable' => true],
            ],
            'relations' => [
                'users' => ['type' => Entity::MANY_MANY, 'entity' => 'User'],
            ],
        ]);
        $meeting->set('id', 'm-1');
        $meeting->setAsFetched();
        $meeting->set('usersIds', ['U1', 'U3']);

        $saver->process($meeting, 'users', $params);
        $this->assertSame(1, $meetingFindCalls, 'Meeting with reminders must load pre-existing attendees before mutating.');
        $this->assertSame(['U1', 'U2'], $meeting->getFetched('usersIds'), '3cf40df2 #1: Meeting fetched(usersIds) must reflect true persisted [U1, U2].');
        $this->assertSame(['U3'], $relatedCalls, 'Already-linked U1 should not be re-related; only U3 is new.');
    }

    public function testReminderSaverAndValidatorEnforceSkipCreateInt32CapDedupNegativeYearSafetyAndCallTaskCoverage(): void
    {
        // 3cf40df2 #2 + #3 + W226BE-05 + W226BE-06
        $remTypeField = $this->createMock(FieldDefs::class);
        $remTypeField->method('getParam')->with('options')->willReturn([Reminder::TYPE_POPUP, Reminder::TYPE_EMAIL]);
        $remDefs = $this->createMock(EntityDefs::class);
        $remDefs->method('getField')->with('type')->willReturn($remTypeField);
        $ormDefs = $this->createMock(Defs::class);
        $ormDefs->method('getEntity')->with(Reminder::ENTITY_TYPE)->willReturn($remDefs);

        $validator = new RemindersValidator($ormDefs);
        $meetingEntity = new CoreEntity('Meeting', ['attributes' => ['reminders' => ['type' => Entity::JSON_ARRAY]]]);

        // 1. Validator rejects seconds > 2147483647 (INT32 max) and accepts 2147483647.
        $meetingEntity->set('reminders', [(object) ['type' => Reminder::TYPE_POPUP, 'seconds' => 2147483648]]);
        $this->assertNotNull(
            $validator->validate($meetingEntity, 'reminders', new ValidatorData(new \stdClass())),
            '3cf40df2 #3 / W226BE-05: Event\Reminders\Valid must reject seconds > 2147483647 (INT32 max).'
        );
        $meetingEntity->set('reminders', [(object) ['type' => Reminder::TYPE_POPUP, 'seconds' => 64000000000]]);
        $this->assertNotNull($validator->validate($meetingEntity, 'reminders', new ValidatorData(new \stdClass())));
        $meetingEntity->set('reminders', [(object) ['type' => Reminder::TYPE_POPUP, 'seconds' => 2147483647]]);
        $this->assertNull($validator->validate($meetingEntity, 'reminders', new ValidatorData(new \stdClass())));

        // 2. Reminder\Saver: skipLinkMultipleCreate, INT32 cap, negative-year catch, (type, seconds) dedup, and Call/Task.
        $inserts = [];
        $persistedUsers = ['U1'];
        $saver = $this->createReminderSaver(
            currentUserId: 'U1',
            persistedUserIds: $persistedUsers,
            preferencesMap: [
                'U1' => [(object) ['type' => Reminder::TYPE_POPUP, 'seconds' => 300]],
                'U2' => [(object) ['type' => Reminder::TYPE_POPUP, 'seconds' => 300]],
            ],
            inserts: $inserts,
        );

        // 2a. skipLinkMultipleCreate on existing Call: usersIds=['U1', 'U2'] while persisted DB is ['U1'] ->
        //     MUST NOT create reminder for unlinked U2!
        $call = new CoreEntity('Call', [
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'status' => ['type' => Entity::VARCHAR],
                'dateStart' => ['type' => Entity::DATETIME],
                'usersIds' => ['type' => Entity::JSON_ARRAY, 'isLinkMultipleIdList' => true],
                'reminders' => ['type' => Entity::JSON_ARRAY, 'notStorable' => true],
            ],
            'relations' => [
                'users' => ['type' => Entity::MANY_MANY, 'entity' => 'User'],
            ],
        ]);
        $call->set([
            'id' => 'call-1',
            'status' => 'Planned',
            'dateStart' => '2030-07-02 10:00:00',
            'usersIds' => ['U1'],
        ]);
        $call->setAsFetched();
        $call->set('usersIds', ['U1', 'U2']);

        $saver->process($call, SaverParams::create()->withRawOptions(['skipLinkMultipleCreate' => true]));
        $insertedUserIds = array_column($inserts, 'userId');
        $this->assertNotContains(
            'U2',
            $insertedUserIds,
            '3cf40df2 #2 / W226BE-05: skipLinkMultipleCreate must NOT create orphan reminders for non-attendee U2.'
        );

        // 2b. sanitizeList() caps seconds <= 2147483647 AND deduplicates (type, seconds) on Task (assignedUserId),
        //     and assignedUsers linkMultiple coverage (W226BE-06).
        $inserts = [];
        $task = new CoreEntity('Task', [
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'status' => ['type' => Entity::VARCHAR],
                'dateEnd' => ['type' => Entity::DATETIME],
                'assignedUserId' => ['type' => Entity::FOREIGN_ID],
                'reminders' => ['type' => Entity::JSON_ARRAY, 'notStorable' => true],
            ],
            'relations' => [],
        ]);
        $task->set([
            'id' => 'task-1',
            'status' => 'Not Started',
            'dateEnd' => '2100-01-01 00:00:00',
            'assignedUserId' => 'U1',
            'reminders' => [
                (object) ['type' => Reminder::TYPE_POPUP, 'seconds' => 600],
                (object) ['type' => Reminder::TYPE_POPUP, 'seconds' => 600], // duplicate!
                (object) ['type' => Reminder::TYPE_POPUP, 'seconds' => 2147483648], // INT32 overflow!
                (object) ['type' => Reminder::TYPE_EMAIL, 'seconds' => 600],
            ],
        ]);

        $saver->process($task, SaverParams::create());
        $this->assertCount(
            2,
            $inserts,
            '3cf40df2 #3 / W226BE-05: sanitizeList() must drop seconds > 2147483647 and deduplicate (type, seconds).'
        );

        // 2b-ii. assignedUsers linkMultiple with skipLinkMultipleCreate must NOT insert reminder for unlinked U2.
        $inserts = [];
        $customEvent = new CoreEntity('CustomEvent', [
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'status' => ['type' => Entity::VARCHAR],
                'dateStart' => ['type' => Entity::DATETIME],
                'assignedUsersIds' => ['type' => Entity::JSON_ARRAY, 'isLinkMultipleIdList' => true],
                'reminders' => ['type' => Entity::JSON_ARRAY, 'notStorable' => true],
            ],
            'relations' => [
                'assignedUsers' => ['type' => Entity::MANY_MANY, 'entity' => 'User'],
            ],
        ]);
        $customEvent->set([
            'id' => 'ce-1',
            'status' => 'Planned',
            'dateStart' => '2030-07-02 10:00:00',
            'assignedUsersIds' => ['U1'],
        ]);
        $customEvent->setAsFetched();
        $customEvent->set('assignedUsersIds', ['U1', 'U2']);
        $saver->process($customEvent, SaverParams::create()->withRawOptions(['skipLinkMultipleCreate' => true]));
        $this->assertNotContains(
            'U2',
            array_column($inserts, 'userId'),
            'W226BE-06: assignedUsers linkMultiple with skipLinkMultipleCreate must not create reminders for unlinked U2.'
        );

        // 2c. createReminder() catches InvalidArgumentException on negative-year underflow instead of crashing 500.
        $createReminder = new ReflectionMethod(ReminderSaver::class, 'createReminder');
        $earlyDate = \Espo\Core\Field\DateTime::fromString('0001-01-01 00:00:00');
        $created = $createReminder->invoke($saver, $task, 'U1', $earlyDate, [
            'type' => Reminder::TYPE_POPUP,
            'seconds' => 2147483647,
        ]);
        $this->assertFalse(
            $created,
            '3cf40df2 #3: createReminder() must catch DateTime negative-year InvalidArgumentException and return false.'
        );
    }

    public function testRemoveFileAndAttachmentRepositoryScopeStorageCatchThrowableAndProtectSharedThumbs(): void
    {
        // W226BE-01 + W226BE-06
        $attDefs = [
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'sourceId' => ['type' => Entity::VARCHAR],
                'storage' => ['type' => Entity::VARCHAR],
                'storageFilePath' => ['type' => Entity::VARCHAR],
                'type' => ['type' => Entity::VARCHAR],
            ],
        ];

        // 1. RemoveFile catches non-FileError Throwable (e.g. RuntimeException from AwsS3 SDK or removeThumbs)
        //    so afterCommit callbacks are never aborted after DB commit.
        $s3Image = new Attachment('Attachment', $attDefs);
        $s3Image->set([
            'id' => 'att-s3-1',
            'sourceId' => '2026/01/doc1',
            'storage' => 'AwsS3',
            'type' => 'image/png',
        ]);

        $capturedWheres = [];
        $countCall = 0;

        $attRepo = $this->createMock(RDBRepository::class);
        $attRepo->method('where')->willReturnCallback(
            function (array $where) use (&$capturedWheres, &$countCall): RDBSelectBuilder {
                $capturedWheres[] = $where;
                $sb = $this->createMock(RDBSelectBuilder::class);
                $sb->method('count')->willReturnCallback(static function () use (&$countCall): int {
                    $countCall++;

                    // Call 1 (storage-scoped refCount) = 0; Call 2 (shared thumb check) = 1 (another attachment shares 'doc1'!)
                    return $countCall === 1 ? 0 : 1;
                });

                return $sb;
            }
        );

        $tm = $this->createMock(TransactionManager::class);
        $tm->method('isStarted')->willReturn(false);

        $em = $this->createMock(EntityManager::class);
        $em->method('getRDBRepositoryByClass')->with(Attachment::class)->willReturn($attRepo);
        $em->method('getTransactionManager')->willReturn($tm);

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')->willReturnCallback(static fn (array $p): mixed => match (implode('.', $p)) {
            'app.image.resizableFileTypeList' => ['image/png', 'image/jpeg'],
            'app.image.sizes' => ['small' => [128, 128]],
            default => null,
        });

        $fileManager = $this->createMock(FileManager::class);
        $fileManager->expects($this->never())->method('removeFile');

        $storageManager = $this->createMock(FileStorageManager::class);
        $storageManager->method('exists')->willReturn(true);
        $storageManager->expects($this->once())->method('unlink');

        $hook = new RemoveFile($metadata, $em, $fileManager, $storageManager);
        $hook->afterRemove($s3Image, RemoveOptions::fromAssoc([]));

        // Verify storage-scoped DB refCount query for AwsS3.
        $this->assertSame(
            'AwsS3',
            $capturedWheres[0]['storage'] ?? null,
            'W226BE-01: RemoveFile refCount query must scope by storage for non-EspoUploadDir storages.'
        );
        $this->assertGreaterThanOrEqual(
            2,
            $countCall,
            'W226BE-01: RemoveFile::removeThumbs() must check cross-storage/hierarchical thumb basename references before deleting flat thumb.'
        );

        // 2. Non-FileError RuntimeException from fileStorageManager->exists()/unlink() must be caught (no 500 / no aborted callbacks)
        //    and must not proceed to unlink() or removeThumbs().
        $failingStorage = $this->createMock(FileStorageManager::class);
        $failingStorage->expects($this->once())->method('exists')->willThrowException(new RuntimeException('S3 SDK transient failure'));
        $failingStorage->expects($this->never())->method('unlink');
        $countCall = 0;
        $hookFailing = new RemoveFile($metadata, $em, $fileManager, $failingStorage);
        $hookFailing->afterRemove($s3Image, RemoveOptions::fromAssoc([]));
        $this->assertSame(1, $countCall, 'W227B-07: RemoveFile must stop after storage exists() failure without reaching removeThumbs().');

        // 3. Repositories\Attachment::assertNoExistingStoredFileConflict() checks explicit PK globally
        //    while scoping sourceId/storageFilePath by storage (W226BE-01 + W227B-05)!
        $capturedRepoWheres = [];
        $repoEm = $this->createMock(EntityManager::class);
        $repoTm = $this->createMock(TransactionManager::class);
        $repoTm->method('isStarted')->willReturn(false);
        $repoEm->method('getTransactionManager')->willReturn($repoTm);

        $repoSb = $this->createMock(RDBSelectBuilder::class);
        $repoSb->method('limit')->willReturnSelf();
        $repoSb->method('findOne')->willReturn(null);

        $repoInner = $this->createMock(RDBRepository::class);
        $repoInner->method('clone')->willReturnCallback(
            static function (Select $q) use (&$capturedRepoWheres, $repoSb): RDBSelectBuilder {
                $capturedRepoWheres[] = $q->getWhere()->getRaw();

                return $repoSb;
            }
        );
        $repoEm->method('getRDBRepositoryByClass')->with(Attachment::class)->willReturn($repoInner);

        $repoStorage = $this->createMock(FileStorageManager::class);
        $repoStorage->method('exists')->willReturn(false);

        $refRepo = new ReflectionClass(AttachmentRepository::class);
        /** @var AttachmentRepository $attRepository */
        $attRepository = $refRepo->newInstanceWithoutConstructor();
        (new \ReflectionProperty(\Espo\ORM\Repository\RDBRepository::class, 'entityManager'))->setValue($attRepository, $repoEm);
        (new \ReflectionProperty(AttachmentRepository::class, 'fileStorageManager'))->setValue($attRepository, $repoStorage);

        $assertNoConflict = new ReflectionMethod(AttachmentRepository::class, 'assertNoExistingStoredFileConflict');
        $assertNoConflict->invoke($attRepository, $s3Image);

        $this->assertSame(
            'AwsS3',
            $capturedRepoWheres[0]['storage'] ?? null,
            'W226BE-01: Repositories\Attachment sourceId/storageFilePath conflict query must scope by storage.'
        );
        $this->assertSame(
            ['id' => $s3Image->getId()],
            $capturedRepoWheres[1] ?? null,
            'W227B-05: Explicit Attachment PK must be checked globally via O(1) indexed lookup across all storages.'
        );
    }

    public function testTargetListRecordServiceCreateLinkCheckFailsClosedWhenInjectableFactorySetAndUserUnresolved(): void
    {
        // W226BE-02 + W226BE-06
        $acl = $this->createMock(Acl::class);
        $acl->method('checkEntity')->willReturn(true);
        $acl->method('checkLink')->willReturn(true);
        $acl->method('checkField')->willReturn(true);
        $acl->method('getScopeForbiddenLinkList')->willReturn([]);

        $em = $this->createMock(EntityManager::class);
        $metaProvider = $this->createMock(TargetListMetadataProvider::class);
        $metaProvider->method('getTargetLinkList')->willReturn(['contacts']);
        $hookManager = $this->createMock(HookManager::class);
        $injectableFactory = $this->createMock(InjectableFactory::class);

        // User is null AND Acl mock has no user property -> $effectiveUser === null while $injectableFactory !== null!
        $service = new TargetListRecordService(
            $em,
            $acl,
            $hookManager,
            $metaProvider,
            $injectableFactory,
            $this->createMock(Metadata::class),
            null,
        );

        $createLinkCheck = new ReflectionMethod(TargetListRecordService::class, 'createLinkCheck');

        $threwForbidden = false;
        try {
            $createLinkCheck->invoke($service, null);
        } catch (Forbidden) {
            $threwForbidden = true;
        }

        $this->assertTrue(
            $threwForbidden,
            'W226BE-02: createLinkCheck(null) MUST throw Forbidden when InjectableFactory is available instead of failing open.'
        );
    }

    public function testOpportunityReportUtilAvoidsFalsePositiveJoinsPreservesOrderAndTransitiveForeignOnJoins(): void
    {
        // 3cf40df2 #4, #5 + W226BE-03
        $ormRaw = [
            'Opportunity' => [
                'attributes' => [
                    'id' => ['type' => Entity::ID],
                    'deleted' => ['type' => Entity::BOOL],
                    'stage' => ['type' => Entity::VARCHAR],
                    'leadSource' => ['type' => Entity::VARCHAR],
                    'amountWeightedConverted' => ['type' => Entity::FLOAT],
                    'accountId' => ['type' => Entity::FOREIGN_ID],
                    'accountName' => [
                        'type' => Entity::FOREIGN,
                        'relation' => 'account',
                        'foreign' => 'name',
                    ],
                ],
                'relations' => [
                    'account' => ['type' => Entity::BELONGS_TO, 'entity' => 'Account', 'key' => 'accountId', 'foreignKey' => 'id'],
                    'teams' => ['type' => Entity::MANY_MANY, 'entity' => 'Team', 'relationName' => 'entityTeam', 'midKeys' => ['entityId', 'teamId']],
                ],
            ],
        ];
        $ormRaw['Opportunity']['fields'] = $ormRaw['Opportunity']['attributes'];
        $ormDataProvider = $this->createMock(MetadataDataProvider::class);
        $ormDataProvider->method('get')->willReturn($ormRaw);
        $ormDefs = (new OrmMetadata($ormDataProvider))->getDefs();

        $em = $this->createMock(EntityManager::class);
        $em->method('getDefs')->willReturn($ormDefs);

        $refUtil = new ReflectionClass(ReportUtil::class);
        /** @var ReportUtil $util */
        $util = $refUtil->newInstanceWithoutConstructor();
        (new \ReflectionProperty(ReportUtil::class, 'entityManager'))->setValue($util, $em);

        // 1. Non-LATERAL subquery join with local 'teams' alias + scalar literal 'teams.web' in havingClause
        //    + single-quoted literal 'teams.stage' in POSITION_IN_LIST orderBy + legacy 'order' => 'DESC'
        //    + _prefixed retained join whose ON condition references FOREIGN attr `accountName`!
        $nonLateralSub = SelectBuilder::create()
            ->from('Note')
            ->select(['parentId', ['COUNT:id', 'cnt']])
            ->leftJoin('teams')
            ->where(['teams.deleted' => false])
            ->build();

        $qb = SelectBuilder::create()
            ->clone(Select::fromRaw([
                'from' => 'Opportunity',
                'distinct' => true,
                'select' => [
                    'stage',
                    ['SUM:amountWeightedConverted', 'teams.total'], // output alias must NOT trigger 'teams' join!
                    ['MAX:_noteStats.cnt', 'maxNotes'],
                ],
                'joins' => [
                    'teams',
                    [$nonLateralSub, '_noteStats', ['_noteStats.parentId:' => 'id', 'accountName:' => '_noteStats.label'], ['type' => JoinType::left]],
                    ['account', 'account', null, ['type' => JoinType::left]],
                ],
                'whereClause' => ['teams.id' => ['t1', 't2']],
                'groupBy' => ['stage'],
                'havingClause' => ['MAX:leadSource' => 'teams.web'], // string literal RHS, NOT an alias!
                'orderBy' => "POSITION_IN_LIST:(stage, 'teams.stage', 'Closed Won')",
                'order' => 'DESC',
            ]));

        $util->handleDistinctReportQueryBuilder($qb, []);
        $outerRaw = $qb->build()->getRaw();

        $keptAliases = array_map(
            static fn (mixed $j): string => is_array($j) ? (string) ($j[1] ?? $j[0]) : (string) $j,
            $outerRaw['joins'] ?? []
        );

        $this->assertNotContains(
            'teams',
            $keptAliases,
            '3cf40df2 #4 / W226BE-03: Inner-only 1-to-N `teams` join must NOT be retained from non-LATERAL local alias, output alias, havingClause scalar literal, or single-quoted SQL literal.'
        );
        $this->assertContains(
            '_noteStats',
            $keptAliases,
            'W226BE-03: Underscore-prefixed retained alias `_noteStats` must be preserved.'
        );
        $this->assertContains(
            'account',
            $keptAliases,
            'W226BE-03: Transitive FOREIGN attribute (`accountName`) referenced in retained join ON condition must keep `account` join.'
        );
        $this->assertSame(
            'DESC',
            $outerRaw['order'] ?? null,
            '3cf40df2 #5 / W226BE-03: Legacy `order` key must be preserved in outer query.'
        );

        // 2. LATERAL subquery join DOES pull outer join alias `outerRef` while excluding its own local `teams` alias.
        $lateralSub = SelectBuilder::create()
            ->from('Note', 'n')
            ->select(['n.id'])
            ->leftJoin('teams')
            ->where(['n.parentId:' => 'outerRef.id', 'teams.deleted' => false])
            ->build();

        $qbLat = SelectBuilder::create()
            ->clone(Select::fromRaw([
                'from' => 'Opportunity',
                'distinct' => true,
                'select' => ['stage', ['MAX:latSub.id', 'maxId']],
                'joins' => [
                    'teams',
                    ['Account', 'outerRef', ['outerRef.id:' => 'accountId'], ['type' => JoinType::left]],
                    [$lateralSub, 'latSub', ['latSub.id!=' => null], ['type' => JoinType::left, 'isLateral' => true]],
                ],
                'whereClause' => ['teams.id' => ['t1']],
                'groupBy' => ['stage'],
            ]));

        $util->handleDistinctReportQueryBuilder($qbLat, []);
        $latAliases = array_map(
            static fn (mixed $j): string => is_array($j) ? (string) ($j[1] ?? $j[0]) : (string) $j,
            $qbLat->build()->getRaw()['joins'] ?? []
        );
        $this->assertContains('latSub', $latAliases);
        $this->assertContains('outerRef', $latAliases, 'LATERAL subquery referencing outer alias must retain `outerRef`.');
        $this->assertNotContains('teams', $latAliases, 'LATERAL subquery local `teams` alias must NOT retain outer 1-to-N `teams` join.');
    }

    public function testDefaultRestorerPlatformExplicitDisableOverridesLegacyMapAndExtraOrmFunctions(): void
    {
        // W226BE-04
        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')->willReturnCallback(static fn (array $path): mixed => match (implode('.', $path)) {
            'app.orm.platforms.Mysql.functionConverterClassNameMap' => [
                'DISABLED_FN' => '',
                'LOWER' => '',
                'CURRENCY_RATE' => null,
                'VALID_CUSTOM' => 'Custom\\Fn',
            ],
            'app.orm.functionConverterClassNameMap_Mysql' => [
                'DISABLED_FN' => 'Legacy\\ShouldNotFallback',
            ],
            default => null,
        });

        $pdo = $this->createMock(PDO::class);
        $pdo->method('getAttribute')->with(PDO::ATTR_DRIVER_NAME)->willReturn('mysql');
        $em = $this->createMock(EntityManager::class);
        $em->method('getPDO')->willReturn($pdo);

        $restorer = new DefaultRestorer(
            $em,
            $metadata,
            $this->createMock(RestorerFactory::class),
        );

        $isAllowed = new ReflectionMethod(DefaultRestorer::class, 'isAllowedOrmFunction');

        $this->assertFalse(
            $isAllowed->invoke($restorer, 'DISABLED_FN'),
            'W226BE-04: Platform map explicit empty string must disable function without falling back to legacy map.'
        );
        $this->assertTrue(
            $isAllowed->invoke($restorer, 'LOWER'),
            'W227B-04/07: Built-in Functions::FUNCTION_LIST (LOWER) takes precedence over converter map matching BaseQueryComposer.'
        );
        $this->assertFalse(
            $isAllowed->invoke($restorer, 'CURRENCY_RATE'),
            'W226BE-04: Explicit null/empty platform override must win over EXTRA_ORM_FUNCTIONS.'
        );
        $this->assertTrue(
            $isAllowed->invoke($restorer, 'VALID_CUSTOM'),
            'Valid uppercase platform custom function remains allowed.'
        );
    }

    public function testWave227bR1FindingsLikeEscapeIntKeyedExprAndRawSubquerySkipCreateAndPostCommitCount(): void
    {
        // R1 #1: RemoveFile::removeThumbs() must use '%\\\\' . $escapedBase so backslash is literal in LIKE/ILIKE!
        $ormRaw = [
            'Attachment' => [
                'attributes' => [
                    'id' => ['type' => Entity::ID],
                    'deleted' => ['type' => Entity::BOOL],
                    'sourceId' => ['type' => Entity::VARCHAR],
                    'storage' => ['type' => Entity::VARCHAR],
                    'storageFilePath' => ['type' => Entity::VARCHAR],
                    'type' => ['type' => Entity::VARCHAR],
                ],
            ],
        ];
        $ormRaw['Attachment']['fields'] = $ormRaw['Attachment']['attributes'];
        $ormProvider = $this->createMock(MetadataDataProvider::class);
        $ormProvider->method('get')->willReturn($ormRaw);
        $ormMeta = new OrmMetadata($ormProvider);
        $pdoPg = $this->createMock(PDO::class);
        $pdoPg->method('quote')->willReturnCallback(static fn (string $v): string => "'" . str_replace("'", "''", $v) . "'");
        $pdoMysql = $this->createMock(PDO::class);
        $pdoMysql->method('quote')->willReturnCallback(static fn (string $v): string => "'" . str_replace(['\\', "'"], ['\\\\', "\\'"], $v) . "'");
        $ef = $this->createMock(EntityFactory::class);
        $ef->method('create')->willReturnCallback(static fn (string $e): Entity => new CoreEntity($e, $ormMeta->get($e) ?? []));
        $mysql = new MysqlQueryComposer($pdoMysql, $ef, $ormMeta);
        $pgsql = new PostgresqlQueryComposer($pdoPg, $ef, $ormMeta);

        $s3Under = new Attachment('Attachment', $ormRaw['Attachment']);
        $s3Under->set(['id' => 'att-u1', 'sourceId' => '2026/01/_img1', 'storage' => 'AwsS3', 'type' => 'image/png']);

        $thumbWheres = [];
        $cCalls = 0;
        $attRepo = $this->createMock(RDBRepository::class);
        $attRepo->method('where')->willReturnCallback(
            function (array $w) use (&$thumbWheres, &$cCalls): RDBSelectBuilder {
                $thumbWheres[] = $w;
                $sb = $this->createMock(RDBSelectBuilder::class);
                $sb->method('count')->willReturnCallback(static function () use (&$cCalls): int {
                    $cCalls++;

                    return $cCalls === 1 ? 0 : 1;
                });

                return $sb;
            }
        );
        $tm = $this->createMock(TransactionManager::class);
        $tm->method('isStarted')->willReturn(false);
        $em = $this->createMock(EntityManager::class);
        $em->method('getRDBRepositoryByClass')->with(Attachment::class)->willReturn($attRepo);
        $em->method('getTransactionManager')->willReturn($tm);
        $meta = $this->createMock(Metadata::class);
        $meta->method('get')->willReturnCallback(static fn (array $p): mixed => match (implode('.', $p)) {
            'app.image.resizableFileTypeList' => ['image/png'],
            'app.image.sizes' => ['small' => [128, 128]],
            default => null,
        });
        $fm = $this->createMock(FileManager::class);
        $sm = $this->createMock(FileStorageManager::class);
        $sm->method('exists')->willReturn(false);

        (new RemoveFile($meta, $em, $fm, $sm))->afterRemove($s3Under, RemoveOptions::fromAssoc([]));

        $thumbSelect = SelectBuilder::create()->from('Attachment')->select(['id'])->where($thumbWheres[1])->build();
        $pgThumbSql = $pgsql->composeSelect($thumbSelect);
        $this->assertStringContainsString(
            "ILIKE '%\\\\\\_img1'",
            $pgThumbSql,
            'R1 #1: RemoveFile::removeThumbs() must escape backslash as %\\\\ so PostgreSQL ILIKE treats both \\ and _ literally.'
        );
        $this->assertStringContainsString(
            "LIKE '%\\\\\\\\\\\\_img1'",
            $mysql->composeSelect($thumbSelect),
            'R1 #1 / W227B-07: Under real MySQL PDO::quote backslash escaping, RemoveFile::removeThumbs() emits literal \\ and _ in MariaDB LIKE.'
        );

        // R1 #4 / W227B-07: Post-commit DB count() Throwable in RemoveFile::removeFileIfUnreferenced()
        // must be caught and MUST NEVER call exists() or unlink()!
        $throwRepo = $this->createMock(RDBRepository::class);
        $throwSb = $this->createMock(RDBSelectBuilder::class);
        $throwSb->method('count')->willThrowException(new RuntimeException('Post-commit transient DB error'));
        $throwRepo->method('where')->willReturn($throwSb);
        $throwEm = $this->createMock(EntityManager::class);
        $throwEm->method('getRDBRepositoryByClass')->with(Attachment::class)->willReturn($throwRepo);
        $throwEm->method('getTransactionManager')->willReturn($tm);
        $throwSm = $this->createMock(FileStorageManager::class);
        $throwSm->expects($this->never())->method('exists');
        $throwSm->expects($this->never())->method('unlink');
        (new RemoveFile($meta, $throwEm, $fm, $throwSm))->afterRemove($s3Under, RemoveOptions::fromAssoc([]));

        // R1 #2: Opportunity\Report\Util must retain joins referenced in int-keyed ORM expression strings
        //        AND raw-array EXISTS / =s subqueries in havingClause & join ON conditions!
        $oppRaw = [
            'Opportunity' => [
                'attributes' => [
                    'id' => ['type' => Entity::ID],
                    'stage' => ['type' => Entity::VARCHAR],
                ],
                'relations' => [],
            ],
        ];
        $oppRaw['Opportunity']['fields'] = $oppRaw['Opportunity']['attributes'];
        $oppProv = $this->createMock(MetadataDataProvider::class);
        $oppProv->method('get')->willReturn($oppRaw);
        $oppDefs = (new OrmMetadata($oppProv))->getDefs();
        $oppEm = $this->createMock(EntityManager::class);
        $oppEm->method('getDefs')->willReturn($oppDefs);
        $refUtil = new ReflectionClass(ReportUtil::class);
        /** @var ReportUtil $util */
        $util = $refUtil->newInstanceWithoutConstructor();
        (new \ReflectionProperty(ReportUtil::class, 'entityManager'))->setValue($util, $oppEm);

        $qbExpr = SelectBuilder::create()->clone(Select::fromRaw([
            'from' => 'Opportunity',
            'distinct' => true,
            'select' => ['stage', ['MAX:n.id', 'maxN']],
            'joins' => [
                'teams',
                ['Account', 'accRev', ['accRev.id:' => 'accountId'], ['type' => JoinType::left]],
                ['Note', 'n', ['EQUAL:(n.parentId, accOn.id)'], ['type' => JoinType::left]],
                ['Account', 'accOn', ['accOn.id:' => 'accountId'], ['type' => JoinType::left]],
                ['Account', 'outerRef', ['outerRef.id:' => 'accountId'], ['type' => JoinType::left]],
            ],
            'whereClause' => ['teams.id' => ['t1']],
            'groupBy' => ['stage'],
            'havingClause' => [
                'GREATER_THAN:(MAX:accRev.annualRevenue, 0)',
                'EXISTS' => [
                    'from' => 'Note',
                    'whereClause' => ['note.parentId:' => 'outerRef.id'],
                ],
            ],
        ]));
        $util->handleDistinctReportQueryBuilder($qbExpr, []);
        $exprAliases = array_map(
            static fn (mixed $j): string => is_array($j) ? (string) ($j[1] ?? $j[0]) : (string) $j,
            $qbExpr->build()->getRaw()['joins'] ?? []
        );
        $this->assertContains('accRev', $exprAliases, 'R1 #2: Int-keyed complex expression in havingClause must retain accRev.');
        $this->assertContains('accOn', $exprAliases, 'R1 #2: Int-keyed complex expression in join[2] ON must retain accOn.');
        $this->assertContains('outerRef', $exprAliases, 'R1 #2: Raw-array EXISTS subquery in havingClause must retain outerRef.');
        $this->assertNotContains('teams', $exprAliases);

        // R1 #3A & #3B: Reminder\Saver skipLinkMultipleCreate on NEW entity & existing no-op entity (0-reminder U1).
        $inserts = [];
        $saver = $this->createReminderSaver(
            currentUserId: 'U2',
            persistedUserIds: ['U1'],
            preferencesMap: [
                'U1' => [(object) ['type' => Reminder::TYPE_POPUP, 'seconds' => 300]],
                'U2' => [(object) ['type' => Reminder::TYPE_POPUP, 'seconds' => 300]],
            ],
            inserts: $inserts,
        );

        // 3A: NEW Meeting with skipLinkMultipleCreate=true (persisted relation empty on new entity!) -> 0 inserts!
        $insertsEmpty = [];
        $saverNew = $this->createReminderSaver(
            currentUserId: 'U1',
            persistedUserIds: [],
            preferencesMap: ['U1' => [(object) ['type' => Reminder::TYPE_POPUP, 'seconds' => 300]]],
            inserts: $insertsEmpty,
        );
        $newMeeting = new CoreEntity('Meeting', [
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'status' => ['type' => Entity::VARCHAR],
                'dateStart' => ['type' => Entity::DATETIME],
                'usersIds' => ['type' => Entity::JSON_ARRAY, 'isLinkMultipleIdList' => true],
                'reminders' => ['type' => Entity::JSON_ARRAY, 'notStorable' => true],
            ],
            'relations' => ['users' => ['type' => Entity::MANY_MANY, 'entity' => 'User']],
        ]);
        $newMeeting->set([
            'id' => 'm-new-1',
            'status' => 'Planned',
            'dateStart' => '2030-07-02 10:00:00',
            'usersIds' => ['U1', 'U2'],
        ]);
        $saverNew->process($newMeeting, SaverParams::create()->withRawOptions(['skipLinkMultipleCreate' => true]));
        $this->assertSame([], $insertsEmpty, 'R1 #3A: NEW event with skipLinkMultipleCreate=true must not insert orphan reminders.');

        // 3B: Existing Meeting (usersIds not fetched), persisted U1 has 0 reminders, saved with skipCreate+skipRemove+skipUpdate ->
        //     U1 must be recognized as pre-existing so default reminders are NOT injected!
        $existingNoOp = new CoreEntity('Meeting', [
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'status' => ['type' => Entity::VARCHAR],
                'dateStart' => ['type' => Entity::DATETIME],
                'usersIds' => ['type' => Entity::JSON_ARRAY, 'isLinkMultipleIdList' => true],
                'reminders' => ['type' => Entity::JSON_ARRAY, 'notStorable' => true],
            ],
            'relations' => ['users' => ['type' => Entity::MANY_MANY, 'entity' => 'User']],
        ]);
        $existingNoOp->set([
            'id' => 'm-noop-1',
            'status' => 'Planned',
            'dateStart' => '2030-07-02 10:00:00',
        ]);
        $existingNoOp->setAsFetched();
        $existingNoOp->set('usersIds', ['U1', 'U2']);
        $saver->process($existingNoOp, SaverParams::create()->withRawOptions([
            'skipLinkMultipleCreate' => true,
            'skipLinkMultipleRemove' => true,
            'skipLinkMultipleUpdate' => true,
        ]));
        $this->assertSame([], $inserts, 'R1 #3B: Existing 0-reminder U1 must not get default reminders on skipCreate+skipRemove+skipUpdate no-op save.');

        // Bonus R1 note: verify EXTRA_ORM_FUNCTIONS member ('ABS') disabled in platform map returns false.
        $metaAbs = $this->createMock(Metadata::class);
        $metaAbs->method('get')->willReturnCallback(static fn (array $p): mixed => match (implode('.', $p)) {
            'app.orm.platforms.Mysql.functionConverterClassNameMap' => ['ABS' => ''],
            default => null,
        });
        $pdoAbs = $this->createMock(PDO::class);
        $pdoAbs->method('getAttribute')->with(PDO::ATTR_DRIVER_NAME)->willReturn('mysql');
        $emAbs = $this->createMock(EntityManager::class);
        $emAbs->method('getPDO')->willReturn($pdoAbs);
        $restorerAbs = new DefaultRestorer($emAbs, $metaAbs, $this->createMock(RestorerFactory::class));
        $isAllowed = new ReflectionMethod(DefaultRestorer::class, 'isAllowedOrmFunction');
        $this->assertFalse($isAllowed->invoke($restorerAbs, 'ABS'));
    }

    /**
     * @param string[] $persistedUserIds
     * @param array<string, object[]> $preferencesMap
     * @param array<int, array<string, mixed>> $inserts
     */
    private function createReminderSaver(
        string $currentUserId,
        array $persistedUserIds,
        array $preferencesMap,
        array &$inserts,
    ): ReminderSaver {
        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')->willReturnCallback(static function (string|array $p): mixed {
            $k = is_array($p) ? implode('.', $p) : $p;

            return match ($k) {
                'scopes.Call.completedStatusList', 'scopes.Meeting.completedStatusList', 'scopes.CustomEvent.completedStatusList' => ['Held'],
                'scopes.Call.canceledStatusList', 'scopes.Meeting.canceledStatusList', 'scopes.CustomEvent.canceledStatusList' => ['Not Held'],
                'scopes.Task.completedStatusList' => ['Completed'],
                'scopes.Task.canceledStatusList' => ['Canceled'],
                default => null,
            };
        });

        $defsMap = [
            'Call' => EntityDefs::fromRaw([
                'fields' => ['reminders' => ['type' => 'reminders', 'dateField' => 'dateStart']],
            ], 'Call'),
            'Meeting' => EntityDefs::fromRaw([
                'fields' => ['reminders' => ['type' => 'reminders', 'dateField' => 'dateStart']],
            ], 'Meeting'),
            'CustomEvent' => EntityDefs::fromRaw([
                'fields' => ['reminders' => ['type' => 'reminders', 'dateField' => 'dateStart']],
            ], 'CustomEvent'),
            'Task' => EntityDefs::fromRaw([
                'fields' => ['reminders' => ['type' => 'reminders', 'dateField' => 'dateEnd']],
            ], 'Task'),
            Reminder::ENTITY_TYPE => EntityDefs::fromRaw([
                'fields' => ['type' => ['options' => [Reminder::TYPE_POPUP, Reminder::TYPE_EMAIL]]],
            ], Reminder::ENTITY_TYPE),
        ];
        $ormDefs = $this->createMock(Defs::class);
        $ormDefs->method('getEntity')->willReturnCallback(static fn (string $e): EntityDefs => $defsMap[$e]);

        $em = $this->createMock(EntityManager::class);
        $em->method('getDefs')->willReturn($ormDefs);
        $queryBuilder = new QueryBuilder();
        $em->method('getQueryBuilder')->willReturn($queryBuilder);

        $remRepo = $this->createMock(RDBRepository::class);
        $remSb = $this->createMock(RDBSelectBuilder::class);
        $remSb->method('select')->willReturnSelf();
        $remSb->method('where')->willReturnSelf();
        $remSb->method('order')->willReturnSelf();
        $remSb->method('find')->willReturn(new EntityCollection([]));
        $remRepo->method('select')->willReturn($remSb);
        $remRepo->method('where')->willReturn($remSb);

        $prefRepo = $this->createMock(RDBRepository::class);
        $prefRepo->method('getById')->willReturnCallback(
            static function (string $id) use ($preferencesMap): ?Entity {
                $pref = new CoreEntity(Preferences::ENTITY_TYPE, [
                    'attributes' => [
                        'id' => ['type' => Entity::ID],
                        'defaultReminders' => ['type' => Entity::JSON_ARRAY],
                        'defaultRemindersTask' => ['type' => Entity::JSON_ARRAY],
                    ],
                ]);
                $pref->set('id', $id);
                $pref->set('defaultReminders', $preferencesMap[$id] ?? []);
                $pref->set('defaultRemindersTask', $preferencesMap[$id] ?? []);

                return $pref;
            }
        );

        $relUsers = [];
        foreach ($persistedUserIds as $uid) {
            $u = new CoreEntity('User', ['attributes' => ['id' => ['type' => Entity::ID]]]);
            $u->set('id', $uid);
            $relUsers[] = $u;
        }
        $relSb = $this->createMock(RDBRelationSelectBuilder::class);
        $relSb->method('select')->willReturnSelf();
        $relSb->method('find')->willReturn(new EntityCollection($relUsers));
        $rel = $this->createMock(RDBRelation::class);
        $rel->method('select')->willReturn($relSb);
        $rel->method('find')->willReturn(new EntityCollection($relUsers));

        $genericRepo = $this->createMock(RDBRepository::class);
        $genericRepo->method('getRelation')->willReturn($rel);

        $em->method('getRDBRepository')->willReturnCallback(
            static fn (string $e): RDBRepository => $e === Reminder::ENTITY_TYPE ? $remRepo : $genericRepo
        );
        $em->method('getRDBRepositoryByClass')->willReturn($remRepo);
        $em->method('getRepositoryByClass')->willReturnCallback(
            static fn (string $cls): RDBRepository => $cls === Preferences::class ? $prefRepo : $remRepo
        );

        $em->method('getEntityById')->willReturnCallback(
            static function (string $e, string $id) use ($preferencesMap): ?Entity {
                if ($e === Preferences::ENTITY_TYPE) {
                    $pref = new CoreEntity(Preferences::ENTITY_TYPE, [
                        'attributes' => [
                            'id' => ['type' => Entity::ID],
                            'defaultReminders' => ['type' => Entity::JSON_ARRAY],
                        ],
                    ]);
                    $pref->set('id', $id);
                    $pref->set('defaultReminders', $preferencesMap[$id] ?? []);

                    return $pref;
                }

                return null;
            }
        );

        $executor = $this->createMock(QueryExecutor::class);
        $executor->method('execute')->willReturnCallback(
            function (mixed $q) use (&$inserts): PDOStatement {
                if ($q instanceof Insert) {
                    $raw = $q->getRaw();
                    $cols = $raw['columns'] ?? [];
                    $vals = $raw['values'] ?? [];
                    $inserts[] = array_combine($cols, $vals);
                }

                return $this->createMock(PDOStatement::class);
            }
        );
        $em->method('getQueryExecutor')->willReturn($executor);

        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn($currentUserId);
        $user->method('hasId')->willReturn(true);

        $clock = $this->createMock(Clock::class);
        $clock->method('now')->willReturn(new DateTimeImmutable('2026-12-20 00:00:00'));

        $idGen = $this->createMock(RecordIdGenerator::class);
        $seq = 0;
        $idGen->method('generate')->willReturnCallback(static function () use (&$seq): string {
            return 'rem-' . (++$seq);
        });

        return new ReminderSaver($em, $idGen, $user, $metadata, $clock);
    }
}
