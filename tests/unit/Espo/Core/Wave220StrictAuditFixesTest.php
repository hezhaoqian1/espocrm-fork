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

use Closure;
use Espo\Classes\Acl\Attachment\AccessChecker as InternalAttachmentAccessChecker;
use Espo\Classes\AclPortal\Attachment\AccessChecker as PortalAttachmentAccessChecker;
use Espo\Core\Acl;
use Espo\Core\Acl\DefaultAccessChecker as InternalDefaultAccessChecker;
use Espo\Core\Acl\ScopeData;
use Espo\Core\Acl\Table;
use Espo\Core\AclManager;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Field\LinkMultiple;
use Espo\Core\FieldProcessing\Relation\LinkMultipleSaver;
use Espo\Core\FileStorage\Manager as FileStorageManager;
use Espo\Core\InjectableFactory;
use Espo\Core\Job\JobSchedulerFactory;
use Espo\Core\Mail\Importer;
use Espo\Core\Mail\Importer\AutoReplyDetector;
use Espo\Core\Mail\Importer\Data;
use Espo\Core\Mail\Importer\DefaultImporter;
use Espo\Core\Mail\Importer\DefaultParentFinder;
use Espo\Core\Mail\Importer\DuplicateFinder;
use Espo\Core\Mail\Importer\EmailSaver;
use Espo\Core\Mail\Importer\ParentFinder;
use Espo\Core\Mail\Message as MailMessage;
use Espo\Core\Mail\Parser;
use Espo\Core\Mail\ParserFactory;
use Espo\Core\Mail\Parsers\MailMimeParser;
use Espo\Core\Name\Field;
use Espo\Core\Notification\AssignmentNotificator;
use Espo\Core\Notification\AssignmentNotificatorFactory;
use Espo\Core\ORM\Entity as CoreEntity;
use Espo\Core\ORM\EntityManager;
use Espo\Core\Portal\Acl\DefaultAccessChecker as PortalDefaultAccessChecker;
use Espo\Core\Portal\AclManager as PortalAclManager;
use Espo\Core\Record\Deleted\DefaultRestorer;
use Espo\Core\Record\Deleted\RestorerFactory;
use Espo\Core\Select\SelectBuilder as CoreSelectBuilder;
use Espo\Core\Select\SelectBuilderFactory;
use Espo\Core\Utils\Acl\UserAclManagerProvider;
use Espo\Core\Utils\Config;
use Espo\Core\Utils\File\MimeType;
use Espo\Core\Utils\Metadata;
use Espo\Entities\Attachment;
use Espo\Entities\Email;
use Espo\Entities\Note;
use Espo\Entities\User;
use Espo\Modules\Crm\Entities\CaseObj;
use Espo\Modules\Crm\Entities\Contact;
use Espo\Modules\Crm\Entities\Document;
use Espo\ORM\BaseEntity;
use Espo\ORM\Defs;
use Espo\ORM\Defs\EntityDefs;
use Espo\ORM\Entity;
use Espo\ORM\EntityCollection;
use Espo\ORM\Exceptions\DeadlockException;
use Espo\ORM\Locker\Locker;
use Espo\ORM\Name\Attribute;
use Espo\ORM\Query\Part\Condition;
use Espo\ORM\Query\SelectBuilder;
use Espo\ORM\Repository\RDBRelation;
use Espo\ORM\Repository\RDBRelationSelectBuilder;
use Espo\ORM\Repository\RDBRepository;
use Espo\ORM\Repository\RDBSelectBuilder;
use Espo\ORM\TransactionManager;
use Espo\Repositories\Email as EmailRepository;
use Espo\Tools\Email\GroupFolderApplier;
use Espo\Tools\Email\ImportEmlService;
use Espo\Tools\Notification\RecordService as NotificationRecordService;
use Espo\Tools\Stream\Service as StreamService;
use PDOException;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;
use ReflectionProperty;
use RuntimeException;

/**
 * Wave #220 TDD regression suite for all 7 verified strict 6-class audit findings (1H / 5M / 1L)
 * across Waves #216-#218 (incl. remaining QA [13:30] Wave #217 red-team items).
 */
class Wave220StrictAuditFixesTest extends TestCase
{
    private function makeDefaultImporter(
        EntityManager $em,
        ?ParserFactory $parserFactory = null,
        ?DuplicateFinder $duplicateFinder = null,
    ): DefaultImporter {
        $notificatorFactory = $this->createMock(AssignmentNotificatorFactory::class);
        $notificatorFactory->method('createByClass')->willReturn($this->createMock(AssignmentNotificator::class));

        return new DefaultImporter(
            $em,
            $this->createMock(Config::class),
            $notificatorFactory,
            $parserFactory ?? $this->createMock(ParserFactory::class),
            $this->createMock(LinkMultipleSaver::class),
            $duplicateFinder ?? $this->createMock(DuplicateFinder::class),
            $this->createMock(JobSchedulerFactory::class),
            $this->createMock(ParentFinder::class),
            $this->createMock(AutoReplyDetector::class),
            $this->createMock(EmailSaver::class),
            $this->createMock(GroupFolderApplier::class),
        );
    }

    public function testHigh1DefaultImporterAndMailMimeParserRethrowDeadlockAndUseSavepoints(): void
    {
        // 1a. DefaultImporter: DeadlockException during cleanupAttachments() in STATUS_BEING_IMPORTED finally
        //     MUST propagate (NOT be swallowed, which would silently lose processDuplicate writes!).
        $att1 = $this->createMock(Attachment::class);
        $att1->method('hasId')->willReturn(true);
        $att1->method('getId')->willReturn('att-dl-1');

        $newEmail = $this->createMock(Email::class);
        $newEmail->method('get')->willReturnCallback(static fn (string $k): mixed => match ($k) {
            'attachmentsIds' => ['att-dl-1'],
            default => null,
        });
        $newEmail->method('getDateSent')->willReturn(null);
        $newEmail->method('getGroupFolder')->willReturn(null);
        $newEmail->method('getSubject')->willReturn('Dup');

        $dupEmail = $this->createMock(Email::class);
        $dupEmail->method('getId')->willReturn('email-dup-1');
        $dupEmail->method('getStatus')->willReturn(Email::STATUS_BEING_IMPORTED);
        $dupEmail->method('getTeams')->willReturn(LinkMultiple::create());
        $dupEmail->method('getUsers')->willReturn(LinkMultiple::create());
        $dupEmail->method('getAssignedUsers')->willReturn(LinkMultiple::create());
        $dupEmail->method('get')->willReturn(null);

        $emailRepo = $this->createMock(EmailRepository::class);
        $emailRepo->method('getNew')->willReturn($newEmail);

        $locker = $this->createMock(Locker::class);

        $txManager = $this->createMock(TransactionManager::class);
        $txManager->method('getLevel')->willReturn(1);
        $savepointCalls = 0;
        $txManager->method('run')->willReturnCallback(
            static function (Closure $fn) use (&$savepointCalls) {
                $savepointCalls++;

                return $fn();
            }
        );

        $em = $this->createMock(EntityManager::class);
        $em->method('getRepository')->with(Email::ENTITY_TYPE)->willReturn($emailRepo);
        $em->method('getRDBRepository')->with(Email::ENTITY_TYPE)->willReturn($emailRepo);
        $em->method('getRDBRepositoryByClass')->with(Email::class)->willReturn($emailRepo);
        $em->method('getLocker')->willReturn($locker);
        $em->method('getTransactionManager')->willReturn($txManager);
        $em->method('getEntityById')->with(Attachment::ENTITY_TYPE, 'att-dl-1')->willReturn($att1);
        $em->method('removeEntity')->with($att1)->willThrowException(new DeadlockException('Deadlock found'));

        $parser = $this->createMock(Parser::class);
        $parser->method('getInlineAttachmentList')->willReturn([]);
        $parserFactory = $this->createMock(ParserFactory::class);
        $parserFactory->method('create')->willReturn($parser);

        $dupFinder = $this->createMock(DuplicateFinder::class);
        $dupFinder->method('find')->willReturn($dupEmail);

        $importer = $this->makeDefaultImporter($em, $parserFactory, $dupFinder);

        $deadlockCaught = false;
        try {
            $importer->import($this->createMock(MailMessage::class), Data::create());
        } catch (DeadlockException) {
            $deadlockCaught = true;
        }
        $this->assertTrue(
            $deadlockCaught,
            'HIGH-1: DefaultImporter::cleanupAttachments() must rethrow DeadlockException instead of swallowing it.'
        );

        // 1b. DefaultImporter::cleanupAttachments() inside txLevel=1 MUST isolate each step in a nested savepoint
        //     so a PG PDOException on attachment #1 does NOT abort attachment #2 removal!
        $attA = $this->createMock(Attachment::class);
        $attA->method('hasId')->willReturn(true);
        $attA->method('getId')->willReturn('att-pg-1');
        $attB = $this->createMock(Attachment::class);
        $attB->method('hasId')->willReturn(true);
        $attB->method('getId')->willReturn('att-pg-2');

        $emailPg = $this->createMock(Email::class);
        $emailPg->method('get')->with('attachmentsIds')->willReturn(['att-pg-1', 'att-pg-2']);

        $pgSavepoints = 0;
        $txPg = $this->createMock(TransactionManager::class);
        $txPg->method('getLevel')->willReturn(1);
        $txPg->method('run')->willReturnCallback(
            static function (Closure $fn) use (&$pgSavepoints) {
                $pgSavepoints++;

                return $fn();
            }
        );

        $removedPg = [];
        $emPg = $this->createMock(EntityManager::class);
        $emPg->method('getTransactionManager')->willReturn($txPg);
        $emPg->method('getEntityById')->willReturnCallback(
            static fn (string $type, string $id): ?Entity => match ($id) {
                'att-pg-1' => $attA,
                'att-pg-2' => $attB,
                default => null,
            }
        );
        $emPg->method('removeEntity')->willReturnCallback(
            static function (Entity $e) use (&$removedPg): void {
                if ($e->getId() === 'att-pg-1') {
                    throw new PDOException('Simulated PG error');
                }
                $removedPg[] = $e->getId();
            }
        );

        $importerPg = $this->makeDefaultImporter($emPg, $parserFactory, $dupFinder);

        $cleanupMethod = new ReflectionMethod(DefaultImporter::class, 'cleanupAttachments');
        $cleanupMethod->invoke($importerPg, [], $emailPg);

        $this->assertGreaterThanOrEqual(
            2,
            $pgSavepoints,
            'HIGH-1: DefaultImporter::cleanupAttachments() must wrap cleanup steps in nested savepoints when txLevel > 0.'
        );
        $this->assertSame(['att-pg-2'], $removedPg);

        // 1c. MailMimeParser::parseBodyAndAttachments() mid-loop cleanup inside txLevel=1 MUST wrap in savepoints
        //     and keep failed-to-remove regular attachment ID in $email->attachmentsIds!
        $rawEml =
            "From: sender@example.com\r\n" .
            "To: rcpt@example.com\r\n" .
            "Subject: Multi Attach\r\n" .
            "MIME-Version: 1.0\r\n" .
            "Content-Type: multipart/mixed; boundary=\"bnd220\"\r\n\r\n" .
            "--bnd220\r\n" .
            "Content-Type: text/plain; charset=utf-8\r\n\r\n" .
            "Hello\r\n" .
            "--bnd220\r\n" .
            "Content-Type: text/plain; name=\"a.txt\"\r\n" .
            "Content-Disposition: attachment; filename=\"a.txt\"\r\n\r\n" .
            "AAA\r\n" .
            "--bnd220\r\n" .
            "Content-Type: text/plain; name=\"b.txt\"\r\n" .
            "Content-Disposition: attachment; filename=\"b.txt\"\r\n\r\n" .
            "BBB\r\n" .
            "--bnd220--\r\n";

        $attRepo = $this->createMock(RDBRepository::class);
        $attCounter = 0;
        $attRepo->method('getNew')->willReturnCallback(function () use (&$attCounter): Attachment {
            $attCounter++;
            $a = new Attachment(Attachment::ENTITY_TYPE, [
                'attributes' => [
                    'id' => ['type' => Entity::ID],
                    'name' => ['type' => Entity::VARCHAR],
                    'type' => ['type' => Entity::VARCHAR],
                    'role' => ['type' => Entity::VARCHAR],
                    'field' => ['type' => Entity::VARCHAR],
                    'contents' => ['type' => Entity::TEXT],
                    'createdById' => ['type' => Entity::FOREIGN_ID],
                ],
                'relations' => [],
            ]);
            $a->set('id', 'parser-att-' . $attCounter);

            return $a;
        });

        $parserSavepoints = 0;
        $txParser = $this->createMock(TransactionManager::class);
        $txParser->method('getLevel')->willReturn(1);
        $txParser->method('run')->willReturnCallback(
            static function (Closure $fn) use (&$parserSavepoints) {
                $parserSavepoints++;

                return $fn();
            }
        );

        $emParser = $this->createMock(EntityManager::class);
        $emParser->method('getRDBRepositoryByClass')->with(Attachment::class)->willReturn($attRepo);
        $emParser->method('getTransactionManager')->willReturn($txParser);
        $saveCall = 0;
        $emParser->method('saveEntity')->willReturnCallback(static function () use (&$saveCall): void {
            $saveCall++;
            if ($saveCall === 2) {
                throw new RuntimeException('Disk full on 2nd attachment');
            }
        });
        $emParser->method('removeEntity')->willThrowException(new PDOException('Cleanup failed for att-1'));

        $emailForParser = new Email(Email::ENTITY_TYPE, [
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'isHtml' => ['type' => Entity::BOOL],
                'body' => ['type' => Entity::TEXT],
                'bodyPlain' => ['type' => Entity::TEXT],
                'attachmentsIds' => ['type' => Entity::JSON_ARRAY],
                'icsContents' => ['type' => Entity::TEXT],
            ],
            'relations' => [],
        ]);

        $msgMock = $this->createMock(MailMessage::class);
        $msgMock->method('getFullRawContent')->willReturn($rawEml);

        $mimeParser = new MailMimeParser($emParser, $this->createMock(MimeType::class));
        $parserFailed = false;
        try {
            $mimeParser->parseBodyAndAttachments($msgMock, $emailForParser, false, 'u-1');
        } catch (RuntimeException) {
            $parserFailed = true;
        }
        $this->assertTrue($parserFailed);
        $this->assertGreaterThanOrEqual(
            1,
            $parserSavepoints,
            'HIGH-1: MailMimeParser cleanup must wrap removeEntity() in nested savepoint when txLevel > 0.'
        );
        $this->assertSame(
            ['parser-att-1'],
            $emailForParser->get('attachmentsIds'),
            'HIGH-1: MailMimeParser must NOT strip regular attachment ID from email->attachmentsIds when removeEntity() failed.'
        );

        // 1d. QA [14:05] MEDIUM-3: MailMimeParser must clear Attachment::FIELD_CONTENTS after saveEntity() (prevent heap OOM)
        //     and clean up in-flight attachment if saveEntity() throws after assigning an ID.
        $inFlightRemoved = [];
        $savedEntitiesSeen = [];
        $attRepo2 = $this->createMock(RDBRepository::class);
        $attIdx = 0;
        $attRepo2->method('getNew')->willReturnCallback(function () use (&$attIdx): Attachment {
            $attIdx++;
            $a = new Attachment(Attachment::ENTITY_TYPE, [
                'attributes' => [
                    'id' => ['type' => Entity::ID],
                    'name' => ['type' => Entity::VARCHAR],
                    'type' => ['type' => Entity::VARCHAR],
                    'role' => ['type' => Entity::VARCHAR],
                    'field' => ['type' => Entity::VARCHAR],
                    'contents' => ['type' => Entity::TEXT],
                    'createdById' => ['type' => Entity::FOREIGN_ID],
                ],
                'relations' => [],
            ]);
            $a->set('id', 'oom-att-' . $attIdx);

            return $a;
        });

        $emOom = $this->createMock(EntityManager::class);
        $emOom->method('getRDBRepositoryByClass')->with(Attachment::class)->willReturn($attRepo2);
        $emOom->method('getTransactionManager')->willReturn($this->createMock(TransactionManager::class));
        $saveStep = 0;
        $emOom->method('saveEntity')->willReturnCallback(static function (Entity $e) use (&$saveStep, &$savedEntitiesSeen): void {
            $saveStep++;
            $savedEntitiesSeen[] = $e;
            if ($saveStep === 2) {
                throw new RuntimeException('Insert failed after beforeSave file write');
            }
        });
        $emOom->method('removeEntity')->willReturnCallback(static function (Entity $e) use (&$inFlightRemoved): void {
            $inFlightRemoved[] = $e->getId();
        });

        $emailOom = new Email(Email::ENTITY_TYPE, [
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'isHtml' => ['type' => Entity::BOOL],
                'body' => ['type' => Entity::TEXT],
                'bodyPlain' => ['type' => Entity::TEXT],
                'attachmentsIds' => ['type' => Entity::JSON_ARRAY],
                'icsContents' => ['type' => Entity::TEXT],
            ],
            'relations' => [],
        ]);
        $mimeParserOom = new MailMimeParser($emOom, $this->createMock(MimeType::class));
        try {
            $mimeParserOom->parseBodyAndAttachments($msgMock, $emailOom, false, 'u-1');
        } catch (RuntimeException) {
        }
        $this->assertFalse(
            $savedEntitiesSeen[0]->has(Attachment::FIELD_CONTENTS),
            'QA [14:05] MEDIUM-3: MailMimeParser must clear Attachment::FIELD_CONTENTS immediately after saveEntity().'
        );
        $this->assertSame(
            ['oom-att-1', 'oom-att-2'],
            $inFlightRemoved,
            'QA [14:05] MEDIUM-3: In-flight attachment that already received an ID before saveEntity() threw must also be cleaned up.'
        );
    }

    public function testMedium1AttachmentAccessCheckerEnforcesLinksNullFieldAndCustomFieldSymmetry(): void
    {
        $etProp = new ReflectionProperty(BaseEntity::class, 'entityType');
        $scopeData = ScopeData::fromRaw((object) [
            'read' => Table::LEVEL_OWN,
            'edit' => Table::LEVEL_OWN,
            'delete' => Table::LEVEL_OWN,
        ]);

        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('u-1');
        $user->method('isSuperAdmin')->willReturn(false);
        $user->method('isEffectiveAdmin')->willReturn(false);
        $user->method('isPortal')->willReturn(false);

        $portalUser = $this->createMock(User::class);
        $portalUser->method('getId')->willReturn('u-portal');
        $portalUser->method('isSuperAdmin')->willReturn(false);
        $portalUser->method('isEffectiveAdmin')->willReturn(false);
        $portalUser->method('isPortal')->willReturn(true);

        $case = $this->createMock(CaseObj::class);
        $case->method('getId')->willReturn('case-1');
        $etProp->setValue($case, CaseObj::ENTITY_TYPE);

        $doc = $this->createMock(Document::class);
        $doc->method('getId')->willReturn('doc-1');
        $doc->method('get')->willReturnCallback(static fn (string $k): mixed => $k === 'fileId' ? 'att-doc-null' : null);
        $etProp->setValue($doc, Document::ENTITY_TYPE);

        $note = $this->createMock(Note::class);
        $note->method('getId')->willReturn('note-1');
        $note->method('getType')->willReturn(Note::TYPE_POST);
        $note->method('getParentType')->willReturn(CaseObj::ENTITY_TYPE);
        $note->method('getParentId')->willReturn('case-1');
        $note->method('getRelatedType')->willReturn(null);
        $note->method('getRelatedId')->willReturn(null);
        $note->method('getData')->willReturn((object) []);
        $note->method('isInternal')->willReturn(false);
        $etProp->setValue($note, Note::ENTITY_TYPE);

        $makeAtt = function (array $attrs): Attachment {
            $a = $this->createMock(Attachment::class);
            $a->method('hasId')->willReturn(true);
            $a->method('getId')->willReturn($attrs['id']);
            $a->method('has')->willReturn(true);
            $a->method('getParentType')->willReturn($attrs['parentType'] ?? null);
            $a->method('getParentId')->willReturn($attrs['parentId'] ?? null);
            $a->method('getRelatedType')->willReturn($attrs['relatedType'] ?? null);
            $a->method('getRelatedId')->willReturn($attrs['relatedId'] ?? null);
            $a->method('getTargetField')->willReturn($attrs['field'] ?? null);
            $a->method('getRole')->willReturn($attrs['role'] ?? Attachment::ROLE_ATTACHMENT);
            $a->method('get')->willReturnCallback(static fn (string $k): mixed => $attrs[$k] ?? null);

            return $a;
        };

        $attLinkRestricted = $makeAtt([
            'id' => 'att-link-ro',
            'parentType' => CaseObj::ENTITY_TYPE,
            'parentId' => 'case-1',
            'field' => 'attachments',
            'createdById' => 'u-1',
        ]);

        $attDocNullField = $makeAtt([
            'id' => 'att-doc-null',
            'relatedType' => Document::ENTITY_TYPE,
            'relatedId' => 'doc-1',
            'field' => null,
            'createdById' => 'u-1',
        ]);

        $attNoteCustomField = $makeAtt([
            'id' => 'att-note-custom',
            'parentType' => Note::ENTITY_TYPE,
            'parentId' => 'note-1',
            'field' => 'customFile',
            'createdById' => 'u-1',
        ]);

        $rdbRepo = $this->createMock(RDBRepository::class);
        $defs = $this->createMock(Defs::class);
        $defs->method('hasEntity')->willReturn(true);
        $defs->method('getEntity')->willReturnCallback(
            static fn (string $t): EntityDefs => match ($t) {
                Document::ENTITY_TYPE => EntityDefs::fromRaw([
                    'fields' => ['file' => ['type' => 'file']],
                ], Document::ENTITY_TYPE),
                default => EntityDefs::fromRaw([], $t),
            }
        );

        $em = $this->createMock(EntityManager::class);
        $em->method('hasRepository')->willReturn(true);
        $em->method('getRepository')->willReturn($rdbRepo);
        $em->method('getDefs')->willReturn($defs);
        $em->method('getEntityById')->willReturnCallback(
            static fn (string $type, string $id): ?Entity => match ([$type, $id]) {
                [CaseObj::ENTITY_TYPE, 'case-1'] => $case,
                [Document::ENTITY_TYPE, 'doc-1'] => $doc,
                [Note::ENTITY_TYPE, 'note-1'] => $note,
                default => null,
            }
        );

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')->willReturnCallback(
            static fn (mixed $path): mixed => match ($path) {
                ['entityDefs', Document::ENTITY_TYPE, 'fields'] => ['file' => ['type' => 'file']],
                ['entityDefs', Note::ENTITY_TYPE, 'fields'] => [
                    'attachments' => ['type' => 'attachmentMultiple'],
                    'customFile' => ['type' => 'file'],
                ],
                default => null,
            }
        );

        $configureAclMgr = static function ($mgr): void {
            $mgr->method('tryCheck')->willReturn(true);
            $mgr->method('getScopeForbiddenFieldList')->willReturn([]);
            $mgr->method('getScopeForbiddenAttributeList')->willReturn([]);
            $mgr->method('getScopeForbiddenLinkList')->willReturnCallback(
                static fn (User $u, string $scope, string $action): array =>
                    ($scope === CaseObj::ENTITY_TYPE && $action === Table::ACTION_EDIT) ? ['attachments'] : []
            );
            $mgr->method('checkField')->willReturnCallback(
                static function (User $u, string $scope, string $field, string $action): bool {
                    if ($scope === Document::ENTITY_TYPE && $field === 'file' && $action === Table::ACTION_EDIT) {
                        return false;
                    }
                    if ($scope === Note::ENTITY_TYPE && $field === Note::FIELD_ATTACHMENTS) {
                        return false;
                    }

                    return true;
                }
            );
        };

        $intDefault = $this->createMock(InternalDefaultAccessChecker::class);
        $intDefault->method('checkEntityRead')->willReturn(true);
        $intDefault->method('checkEntityEdit')->willReturn(true);
        $intDefault->method('checkEntityDelete')->willReturn(true);
        $intAclMgr = $this->createMock(AclManager::class);
        $configureAclMgr($intAclMgr);

        $intChecker = new InternalAttachmentAccessChecker($intDefault, $intAclMgr, $em, $this->createMock(StreamService::class));
        $intChecker->setMetadata($metadata);

        $portalDefault = $this->createMock(PortalDefaultAccessChecker::class);
        $portalDefault->method('checkEntityRead')->willReturn(true);
        $portalDefault->method('checkEntityEdit')->willReturn(true);
        $portalDefault->method('checkEntityDelete')->willReturn(true);
        $portalAclMgr = $this->createMock(PortalAclManager::class);
        $configureAclMgr($portalAclMgr);

        $portalChecker = new PortalAttachmentAccessChecker($portalDefault, $portalAclMgr, $em, $this->createMock(StreamService::class));
        $portalChecker->setMetadata($metadata);

        foreach ([[$intChecker, $user, 'internal'], [$portalChecker, $portalUser, 'portal']] as [$checker, $actor, $label]) {
            // 2a. entityAcl.links.attachments forbidden for EDIT -> must reject edit & delete!
            $this->assertFalse(
                $checker->checkEntityEdit($actor, $attLinkRestricted, $scopeData),
                "MEDIUM-1 ($label): entityAcl.Case.links.attachments forbidden for EDIT must deny Attachment edit."
            );
            $this->assertFalse(
                $checker->checkEntityDelete($actor, $attLinkRestricted, $scopeData),
                "MEDIUM-1 ($label): entityAcl.Case.links.attachments forbidden for EDIT must deny Attachment delete."
            );

            // 2b. Document attachment with field=null when Document.file edit=no -> must reject edit & delete!
            $this->assertFalse(
                $checker->checkEntityEdit($actor, $attDocNullField, $scopeData),
                "MEDIUM-1 ($label): field=null Attachment on Document with Document.file edit=no must deny edit."
            );
            $this->assertFalse(
                $checker->checkEntityDelete($actor, $attDocNullField, $scopeData),
                "MEDIUM-1 ($label): field=null Attachment on Document with Document.file edit=no must deny delete."
            );

            // 2c. Note custom file field when Note.attachments is read=no/edit=no but Note.customFile is read=yes/edit=yes:
            $this->assertTrue(
                $checker->checkEntityRead($actor, $attNoteCustomField, $scopeData),
                "MEDIUM-1 ($label): Note customFile attachment must be readable when customFile is readable even if Note.attachments is read=no."
            );
            $this->assertTrue(
                $checker->checkEntityEdit($actor, $attNoteCustomField, $scopeData),
                "MEDIUM-1 ($label): Note customFile attachment must be editable when customFile is read+edit even if Note.attachments is read=no."
            );
        }
    }

    public function testMedium2AttachmentCheckEntityReadExemptsNoteStreamParentFromTargetFieldCheck(): void
    {
        $etProp = new ReflectionProperty(BaseEntity::class, 'entityType');
        $scopeData = ScopeData::fromRaw((object) [
            'read' => Table::LEVEL_OWN,
            'edit' => Table::LEVEL_OWN,
            'delete' => Table::LEVEL_OWN,
        ]);

        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('u-1');
        $user->method('isSuperAdmin')->willReturn(false);
        $user->method('isEffectiveAdmin')->willReturn(false);
        $user->method('isPortal')->willReturn(false);

        $portalUser = $this->createMock(User::class);
        $portalUser->method('getId')->willReturn('u-portal');
        $portalUser->method('isSuperAdmin')->willReturn(false);
        $portalUser->method('isEffectiveAdmin')->willReturn(false);
        $portalUser->method('isPortal')->willReturn(true);

        $streamCase = $this->createMock(CaseObj::class);
        $streamCase->method('getId')->willReturn('case-stream');
        $etProp->setValue($streamCase, CaseObj::ENTITY_TYPE);

        $otherCase = $this->createMock(CaseObj::class);
        $otherCase->method('getId')->willReturn('case-other');
        $etProp->setValue($otherCase, CaseObj::ENTITY_TYPE);

        $note = $this->createMock(Note::class);
        $note->method('getId')->willReturn('note-stream');
        $note->method('getType')->willReturn(Note::TYPE_POST);
        $note->method('getParentType')->willReturn(CaseObj::ENTITY_TYPE);
        $note->method('getParentId')->willReturn('case-stream');
        $note->method('getRelatedType')->willReturn(null);
        $note->method('getRelatedId')->willReturn(null);
        $note->method('getData')->willReturn((object) []);
        $note->method('isInternal')->willReturn(false);
        $etProp->setValue($note, Note::ENTITY_TYPE);

        $makeAtt = function (string $id, string $relatedId): Attachment {
            $a = $this->createMock(Attachment::class);
            $a->method('hasId')->willReturn(true);
            $a->method('getId')->willReturn($id);
            $a->method('has')->willReturn(true);
            $a->method('getParentType')->willReturn(Note::ENTITY_TYPE);
            $a->method('getParentId')->willReturn('note-stream');
            $a->method('getRelatedType')->willReturn(CaseObj::ENTITY_TYPE);
            $a->method('getRelatedId')->willReturn($relatedId);
            $a->method('getTargetField')->willReturn(Note::FIELD_ATTACHMENTS);
            $a->method('getRole')->willReturn(Attachment::ROLE_ATTACHMENT);
            $a->method('get')->willReturnCallback(static fn (string $k): mixed => match ($k) {
                'createdById' => 'u-1',
                default => null,
            });

            return $a;
        };

        $attOnStreamParent = $makeAtt('att-stream-ok', 'case-stream');
        $attOnUnrelatedCase = $makeAtt('att-unrelated-deny', 'case-other');

        $rdbRepo = $this->createMock(RDBRepository::class);
        $defs = $this->createMock(Defs::class);
        $defs->method('hasEntity')->willReturn(true);
        $defs->method('getEntity')->willReturn(EntityDefs::fromRaw([], 'Entity'));

        $em = $this->createMock(EntityManager::class);
        $em->method('hasRepository')->willReturn(true);
        $em->method('getRepository')->willReturn($rdbRepo);
        $em->method('getDefs')->willReturn($defs);
        $em->method('getEntityById')->willReturnCallback(
            static fn (string $type, string $id): ?Entity => match ([$type, $id]) {
                [Note::ENTITY_TYPE, 'note-stream'] => $note,
                [CaseObj::ENTITY_TYPE, 'case-stream'] => $streamCase,
                [CaseObj::ENTITY_TYPE, 'case-other'] => $otherCase,
                default => null,
            }
        );

        $configureAcl = static function ($mgr): void {
            $mgr->method('getScopeForbiddenFieldList')->willReturn([]);
            $mgr->method('getScopeForbiddenAttributeList')->willReturn([]);
            $mgr->method('getScopeForbiddenLinkList')->willReturn([]);
            $mgr->method('tryCheck')->willReturnCallback(
                static function (User $u, Entity $e, string $action): bool {
                    if ($e->getId() === 'case-stream') {
                        return in_array($action, [Table::ACTION_READ, Table::ACTION_STREAM], true);
                    }

                    return true;
                }
            );
            // Case.attachments is read=no, while Note.attachments is read+edit!
            $mgr->method('checkField')->willReturnCallback(
                static fn (User $u, string $scope, string $field, string $action): bool =>
                    !($scope === CaseObj::ENTITY_TYPE && $field === 'attachments')
            );
        };

        $intDefault = $this->createMock(InternalDefaultAccessChecker::class);
        $intDefault->method('checkEntityRead')->willReturn(true);
        $intDefault->method('checkEntityEdit')->willReturn(true);
        $intDefault->method('checkEntityDelete')->willReturn(true);
        $intAclMgr = $this->createMock(AclManager::class);
        $configureAcl($intAclMgr);
        $intChecker = new InternalAttachmentAccessChecker($intDefault, $intAclMgr, $em, $this->createMock(StreamService::class));

        $portalDefault = $this->createMock(PortalDefaultAccessChecker::class);
        $portalDefault->method('checkEntityRead')->willReturn(true);
        $portalDefault->method('checkEntityEdit')->willReturn(true);
        $portalDefault->method('checkEntityDelete')->willReturn(true);
        $portalAclMgr = $this->createMock(PortalAclManager::class);
        $configureAcl($portalAclMgr);
        $portalChecker = new PortalAttachmentAccessChecker($portalDefault, $portalAclMgr, $em, $this->createMock(StreamService::class));

        foreach ([[$intChecker, $user, 'internal'], [$portalChecker, $portalUser, 'portal']] as [$checker, $actor, $label]) {
            $this->assertTrue(
                $checker->checkEntityRead($actor, $attOnStreamParent, $scopeData),
                "MEDIUM-2 ($label): Note attachment on stream parent Case must remain readable when Case.attachments is read=no."
            );
            $this->assertTrue(
                $checker->checkEntityEdit($actor, $attOnStreamParent, $scopeData),
                "MEDIUM-2 ($label): Own Note attachment on stream parent Case must remain editable when Case.attachments is read=no."
            );
            $this->assertTrue(
                $checker->checkEntityDelete($actor, $attOnStreamParent, $scopeData),
                "MEDIUM-2 ($label): Own Note attachment on stream parent Case must remain deletable when Case.attachments is read=no."
            );
            $this->assertFalse(
                $checker->checkEntityRead($actor, $attOnUnrelatedCase, $scopeData),
                "MEDIUM-2 ($label): Attachment with unrelated Case relatedId must still enforce Case.attachments read ACL."
            );
        }
    }

    public function testMedium3NotificationRecordServicePortalBooleanMandatoryScopeWithoutAclPortal(): void
    {
        $portalUser = $this->createMock(User::class);
        $portalUser->method('getId')->willReturn('u-portal');
        $portalUser->method('isPortal')->willReturn(true);
        $portalUser->method('isEffectiveAdmin')->willReturn(false);
        $portalUser->method('isSuperAdmin')->willReturn(false);

        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')->willReturnCallback(
            static fn (string $scope, ?string $action = null): bool => $scope === 'CustomPortalDoc'
        );
        $acl->method('getLevel')->willReturn(Table::LEVEL_NO);

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')->willReturnCallback(
            static fn (mixed $path): mixed => match ($path) {
                'scopes', ['scopes'] => [
                    'CustomPortalDoc' => [
                        'entity' => true,
                        'stream' => true,
                        'acl' => true,
                        // aclPortal intentionally omitted -> Portal treats as boolean mandatory scope!
                    ],
                ],
                default => null,
            }
        );

        $coreSb = $this->createMock(CoreSelectBuilder::class);
        $coreSb->method('from')->willReturnSelf();
        $coreSb->method('forUser')->willReturnSelf();
        $coreSb->method('withAccessControlFilter')->willReturnSelf();
        $coreSb->method('buildQueryBuilder')->willReturn(
            SelectBuilder::create()->from('CustomPortalDoc')->select(['id'])
        );

        $sbf = $this->createMock(SelectBuilderFactory::class);
        $sbf->method('create')->willReturn($coreSb);

        $em = $this->createMock(EntityManager::class);
        $em->method('hasRepository')->willReturn(true);
        $em->method('getRepository')->willReturn($this->createMock(RDBRepository::class));

        $ref = new ReflectionClass(NotificationRecordService::class);
        /** @var NotificationRecordService $svc */
        $svc = $ref->newInstanceWithoutConstructor();

        $setProp = static function (string $name, mixed $val) use ($ref, $svc): void {
            $p = $ref->getProperty($name);
            $p->setValue($svc, $val);
        };
        $setProp('currentUser', $portalUser);
        $setProp('acl', $acl);
        $setProp('metadata', $metadata);
        $setProp('entityManager', $em);
        $setProp('selectBuilderFactory', $sbf);
        $setProp('config', $this->createMock(Config::class));
        $setProp('injectableFactory', $this->createMock(InjectableFactory::class));

        $method = new ReflectionMethod(NotificationRecordService::class, 'buildNoteParentAclGuard');
        $guard = $method->invoke($svc, $portalUser);

        $unwrap = static function (mixed $node) use (&$unwrap): mixed {
            if ($node instanceof \Espo\ORM\Query\Part\WhereItem) {
                return $unwrap($node->getRaw());
            }
            if ($node instanceof \Espo\ORM\Query\Select) {
                return ['selectFrom' => $node->getFrom()];
            }
            if (is_array($node)) {
                return array_map($unwrap, $node);
            }

            return $node;
        };

        $serialized = (string) json_encode($unwrap($guard));
        $this->assertStringContainsString(
            'CustomPortalDoc',
            $serialized,
            'MEDIUM-3: Portal boolean mandatory scope omitting aclPortal must be included in buildNoteParentAclGuard().'
        );
    }

    public function testMedium4DefaultImporterAndDefaultParentFinderAvoidSthAndCheckEmailRead(): void
    {
        // 4a. DefaultImporter::processInReplyTo() must check Email scope READ before querying Email repo,
        //     and must NOT use sth() when scanning messageId candidates!
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('u-1');

        $noEmailReadAcl = $this->createMock(Acl::class);
        $noEmailReadAcl->method('checkScope')->with(Email::ENTITY_TYPE, Table::ACTION_READ)->willReturn(false);
        $noEmailReadAcl->method('checkField')->willReturn(true);

        $emNeverEmail = $this->createMock(EntityManager::class);
        $emNeverEmail->expects($this->never())->method('getRDBRepositoryByClass');

        $importerDeny = $this->makeDefaultImporter($emNeverEmail);

        $parser = $this->createMock(Parser::class);
        $parser->method('hasHeader')->willReturnCallback(
            static fn (MailMessage $m, string $h): bool => $h === 'in-Reply-To'
        );
        $parser->method('getHeader')->willReturnCallback(
            static fn (MailMessage $m, string $h): ?string => $h === 'in-Reply-To' ? '<msg-1@example.com>' : null
        );
        $email = $this->createMock(Email::class);
        $msg = $this->createMock(MailMessage::class);

        $inReplyMethod = new ReflectionMethod(DefaultImporter::class, 'processInReplyTo');
        $inReplyMethod->invoke($importerDeny, $parser, $msg, $email, $user, $noEmailReadAcl);

        // Positive check: when Email READ is allowed, must call buffered find() and NEVER sth().
        $allowEmailAcl = $this->createMock(Acl::class);
        $allowEmailAcl->method('checkScope')->with(Email::ENTITY_TYPE, Table::ACTION_READ)->willReturn(true);
        $allowEmailAcl->method('checkField')->willReturn(true);
        $allowEmailAcl->method('checkEntityRead')->willReturn(false);

        $replySb = $this->createMock(RDBSelectBuilder::class);
        $replySb->method('order')->willReturnSelf();
        $replySb->expects($this->never())->method('sth');
        $replySb->expects($this->once())->method('find')->willReturn(new EntityCollection([]));

        $replyRepo = $this->createMock(RDBRepository::class);
        $replyRepo->method('where')->willReturn($replySb);

        $emAllow = $this->createMock(EntityManager::class);
        $emAllow->method('getRDBRepositoryByClass')->with(Email::class)->willReturn($replyRepo);

        $importerAllow = $this->makeDefaultImporter($emAllow);

        $inReplyMethod->invoke($importerAllow, $parser, $msg, $email, $user, $allowEmailAcl);

        // 4b. DefaultParentFinder::getByAddressForAcl() must use buffered chunked limit()->find(), NEVER sth()!
        $emailDefs = EntityDefs::fromRaw([
            'fields' => [
                Field::PARENT => [
                    'type' => 'linkParent',
                    'entityList' => [Contact::ENTITY_TYPE],
                ],
            ],
        ], Email::ENTITY_TYPE);
        $defsMock = $this->createMock(Defs::class);
        $defsMock->method('getEntity')->with(Email::ENTITY_TYPE)->willReturn($emailDefs);

        $contact = $this->createMock(Contact::class);
        $contact->method('getId')->willReturn('c-1');

        $contactSb = $this->createMock(RDBSelectBuilder::class);
        $contactSb->method('order')->willReturnSelf();
        $contactSb->method('limit')->willReturnSelf();
        $contactSb->expects($this->never())->method('sth');
        $contactSb->method('find')->willReturn(new EntityCollection([$contact]));

        $contactRepo = $this->createMock(RDBRepository::class);
        $contactRepo->method('where')->willReturn($contactSb);

        $emFinder = $this->createMock(EntityManager::class);
        $emFinder->method('getDefs')->willReturn($defsMock);
        $emFinder->method('getRDBRepositoryByClass')->willReturn($contactRepo);

        $aclFinder = $this->createMock(Acl::class);
        $aclFinder->method('checkScope')->willReturn(true);
        $aclFinder->method('checkField')->willReturn(true);
        $aclFinder->method('checkEntityRead')->willReturn(true);

        $aclMgr = $this->createMock(AclManager::class);
        $aclMgr->method('createUserAcl')->with($user)->willReturn($aclFinder);

        $config = $this->createMock(Config::class);
        $config->method('get')->willReturnCallback(static fn (string $k): mixed => $k === 'b2cMode' ? true : null);

        $finder = new DefaultParentFinder($emFinder, $config, $this->createMock(Metadata::class));
        $finder->setAclManager($aclMgr);

        $emailIn = $this->createMock(Email::class);
        $emailIn->method('getReplied')->willReturn(null);
        $emailIn->method('getFromAddress')->willReturn('contact@example.com');
        $emailIn->method('getReplyToAddressList')->willReturn([]);
        $emailIn->method('getToAddressList')->willReturn([]);

        $found = $finder->findForUser($emailIn, $this->createMock(MailMessage::class), $user);
        $this->assertSame($contact, $found);
    }

    public function testMedium5ImportEmlServiceFailsClosedWithoutAclManagerAndChecksAttachmentAcl(): void
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('u-imp');
        $user->method('isPortal')->willReturn(false);
        $user->method('has')->with('isActive')->willReturn(true);
        $user->method('isActive')->willReturn(true);

        $fsNever = $this->createMock(FileStorageManager::class);
        $fsNever->expects($this->never())->method('getContents');

        $att = $this->createMock(Attachment::class);
        $att->method('isBeingUploaded')->willReturn(false);

        // 5a. Without setAclManager(), ImportEmlService::import() MUST fail closed with Forbidden!
        $svcNoAcl = new ImportEmlService(
            $this->createMock(Importer::class),
            $this->createMock(DuplicateFinder::class),
            $this->createMock(EntityManager::class),
            $fsNever,
            $this->createMock(MailMimeParser::class),
        );

        $caughtNoAcl = false;
        try {
            $svcNoAcl->import($att, 'u-imp', $user);
        } catch (Forbidden) {
            $caughtNoAcl = true;
        }
        $this->assertTrue($caughtNoAcl, 'MEDIUM-5: ImportEmlService must fail closed when AclManager is not injected.');

        // 5b. With AclManager + scope permissions, MUST check isBeingUploaded, checkEntityRead($att), checkEntityDelete($att)!
        $attUploading = $this->createMock(Attachment::class);
        $attUploading->method('isBeingUploaded')->willReturn(true);

        $aclAll = $this->createMock(Acl::class);
        $aclAll->method('checkScope')->willReturn(true);
        $aclAll->method('checkEntityRead')->willReturn(true);
        $aclAll->method('checkEntityDelete')->willReturn(true);

        $aclMgrAll = $this->createMock(AclManager::class);
        $aclMgrAll->method('createUserAcl')->with($user)->willReturn($aclAll);

        $svcAll = new ImportEmlService(
            $this->createMock(Importer::class),
            $this->createMock(DuplicateFinder::class),
            $this->createMock(EntityManager::class),
            $fsNever,
            $this->createMock(MailMimeParser::class),
        );
        $svcAll->setAclManager($aclMgrAll);

        $caughtUploading = false;
        try {
            $svcAll->import($attUploading, 'u-imp', $user);
        } catch (Forbidden) {
            $caughtUploading = true;
        }
        $this->assertTrue($caughtUploading, 'MEDIUM-5: ImportEmlService must reject isBeingUploaded=true Attachment.');

        foreach ([['read', false, true], ['delete', true, false]] as [$caseName, $canRead, $canDelete]) {
            $aclRestricted = $this->createMock(Acl::class);
            $aclRestricted->method('checkScope')->willReturn(true);
            $aclRestricted->method('checkEntityRead')->with($att)->willReturn($canRead);
            $aclRestricted->method('checkEntityDelete')->with($att)->willReturn($canDelete);

            $aclMgrRestricted = $this->createMock(AclManager::class);
            $aclMgrRestricted->method('createUserAcl')->with($user)->willReturn($aclRestricted);

            $svcRestricted = new ImportEmlService(
                $this->createMock(Importer::class),
                $this->createMock(DuplicateFinder::class),
                $this->createMock(EntityManager::class),
                $fsNever,
                $this->createMock(MailMimeParser::class),
            );
            $svcRestricted->setAclManager($aclMgrRestricted);

            $caught = false;
            try {
                $svcRestricted->import($att, 'u-imp', $user);
            } catch (Forbidden) {
                $caught = true;
            }
            $this->assertTrue(
                $caught,
                "MEDIUM-5: ImportEmlService must throw Forbidden when Attachment $caseName ACL is denied."
            );
        }
    }

    public function testLow1DefaultImporterChecksAttachmentsLinkEditAndBodyEditForInline(): void
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('u-1');

        $capturedArgs = [];

        $runCase = function (array $forbiddenLinks, bool $bodyEditAllowed) use ($user, &$capturedArgs): void {
            $capturedArgs = [];

            $mimeParser = $this->createMock(MailMimeParser::class);
            $mimeParser->method('parseBodyAndAttachments')->willReturnCallback(
                static function (...$args) use (&$capturedArgs): array {
                    $capturedArgs = $args;

                    throw new RuntimeException('stop-after-parse');
                }
            );
            $parserFactory = $this->createMock(ParserFactory::class);
            $parserFactory->method('create')->willReturn($mimeParser);

            $email = $this->createMock(Email::class);
            $email->method('getDateSent')->willReturn(null);
            $email->method('get')->willReturn(null);
            $emailRepo = $this->createMock(EmailRepository::class);
            $emailRepo->method('getNew')->willReturn($email);

            $em = $this->createMock(EntityManager::class);
            $em->method('getRepository')->with(Email::ENTITY_TYPE)->willReturn($emailRepo);
            $em->method('getRDBRepository')->with(Email::ENTITY_TYPE)->willReturn($emailRepo);
            $em->method('getRDBRepositoryByClass')->with(Email::class)->willReturn($emailRepo);
            $em->method('getTransactionManager')->willReturn($this->createMock(TransactionManager::class));

            $acl = $this->createMock(Acl::class);
            $acl->method('checkScope')->willReturn(true);
            $acl->method('getScopeForbiddenLinkList')->with(Email::ENTITY_TYPE, Table::ACTION_EDIT)->willReturn($forbiddenLinks);
            $acl->method('checkField')->willReturnCallback(
                static fn (string $scope, string $field, string $action): bool =>
                    !($scope === Email::ENTITY_TYPE && $field === 'body' && $action === Table::ACTION_EDIT && !$bodyEditAllowed)
            );

            $aclMgr = $this->createMock(AclManager::class);
            $aclMgr->method('createUserAcl')->with($user)->willReturn($acl);

            $importer = $this->makeDefaultImporter($em, $parserFactory);
            $importer->setAclManager($aclMgr);

            try {
                $importer->import($this->createMock(MailMessage::class), Data::create()->withUser($user));
            } catch (RuntimeException) {
            }
        };

        // 7a. entityAcl.Email.links.attachments forbidden for EDIT -> regular attachments must be skipped ($args[2] === true)!
        $runCase(['attachments'], true);
        $this->assertTrue(
            ($capturedArgs[2] ?? false) === true,
            'LOW-1: DefaultImporter must pass skipAttachments=true when Email.attachments link is forbidden for EDIT.'
        );

        // 7b. Email.attachments editable, Email.body edit=no -> regular allowed ($args[2] === false), inline skipped ($args[4] === true)!
        $runCase([], false);
        $this->assertFalse($capturedArgs[2] ?? true, 'Regular attachments should still be allowed when Email.attachments is editable.');
        $this->assertTrue(
            ($capturedArgs[4] ?? false) === true,
            'LOW-1: DefaultImporter must pass skipInlineAttachments=true when Email.body EDIT is denied.'
        );

        // 7c. QA [14:05] LOW-2: DefaultRestorer must reject malformed custom order even on storable attributes,
        //     and reject whitespace-only custom order strings!
        $defsStorableBad = EntityDefs::fromRaw([
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'badStorableOrder' => ['type' => Entity::VARCHAR, 'order' => ['bad' => true]],
                'whitespaceSqlOrder' => ['type' => Entity::VARCHAR, 'notStorable' => true, 'order' => ['sql' => '   ']],
            ],
            'relations' => [
                'parent' => ['type' => Entity::BELONGS_TO, 'entity' => 'ParentEntity'],
            ],
        ], 'ChildEntity');
        $defsParent = EntityDefs::fromRaw([
            'attributes' => ['id' => ['type' => Entity::ID]],
            'relations' => [
                'badChildren' => ['type' => Entity::HAS_MANY, 'entity' => 'ChildEntity', 'foreign' => 'parent', 'orderBy' => 'badStorableOrder'],
                'wsChildren' => ['type' => Entity::HAS_MANY, 'entity' => 'ChildEntity', 'foreign' => 'parent', 'orderBy' => 'whitespaceSqlOrder'],
            ],
        ], 'ParentEntity');

        $defs = $this->createMock(Defs::class);
        $defs->method('tryGetEntity')->willReturnCallback(
            static fn (string $t): ?EntityDefs => match ($t) {
                'ParentEntity' => $defsParent,
                'ChildEntity' => $defsStorableBad,
                default => null,
            }
        );

        $capturedOrders = [];
        $relSb = $this->createMock(RDBRelationSelectBuilder::class);
        $relSb->method('sth')->willReturnSelf();
        $relSb->method('where')->willReturnSelf();
        $relSb->method('find')->willReturn(new EntityCollection([]));

        $rel = $this->createMock(RDBRelation::class);
        $rel->method('clone')->willReturnCallback(
            static function (\Espo\ORM\Query\Select $q) use (&$capturedOrders, $relSb): RDBRelationSelectBuilder {
                $capturedOrders[] = array_map(
                    static fn ($o): string => $o->getExpression()->getValue(),
                    $q->getOrder()
                );

                return $relSb;
            }
        );

        $emRestorer = $this->createMock(EntityManager::class);
        $emRestorer->method('getDefs')->willReturn($defs);
        $emRestorer->method('getRelation')->willReturn($rel);

        $restorer = new DefaultRestorer(
            $emRestorer,
            $this->createMock(Metadata::class),
            $this->createMock(RestorerFactory::class),
        );
        $parentEnt = new CoreEntity('ParentEntity', ['attributes' => ['id' => ['type' => Entity::ID]]]);
        $parentEnt->set('id', 'p-1');

        $mRestoreRel = new ReflectionMethod(DefaultRestorer::class, 'restoreRelatedLink');
        $modAt = \Espo\Core\Field\DateTime::fromString('2026-12-20 00:00:00');
        $mRestoreRel->invoke($restorer, $parentEnt, $defsParent->getRelation('badChildren'), $modAt);
        $mRestoreRel->invoke($restorer, $parentEnt, $defsParent->getRelation('wsChildren'), $modAt);

        $this->assertSame([['id'], ['id']], $capturedOrders, 'QA [14:05] LOW-2: Malformed storable custom order & whitespace SQL order must fall back to id ASC only.');
    }
}
