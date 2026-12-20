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
use Espo\Classes\Record\PipelineStage\DeletedRestorer as PipelineStageDeletedRestorer;
use Espo\Core\Acl;
use Espo\Core\Acl\Cache\Clearer as AclCacheClearer;
use Espo\Core\Acl\Table;
use Espo\Core\AclManager;
use Espo\Core\DataManager;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\FieldProcessing\Relation\LinkMultipleSaver;
use Espo\Core\FileStorage\Manager as FileStorageManager;
use Espo\Core\Job\JobSchedulerFactory;
use Espo\Core\Mail\Importer;
use Espo\Core\Mail\Importer\AutoReplyDetector;
use Espo\Core\Mail\Importer\DefaultImporter;
use Espo\Core\Mail\Importer\DuplicateFinder;
use Espo\Core\Mail\Importer\EmailSaver;
use Espo\Core\Mail\Importer\ParentFinder;
use Espo\Core\Mail\Message;
use Espo\Core\Mail\MessageWrapper;
use Espo\Core\Mail\Parser;
use Espo\Core\Mail\ParserFactory;
use Espo\Core\Mail\Parsers\MailMimeParser;
use Espo\Core\Name\Field;
use Espo\Core\Notification\AssignmentNotificatorFactory;
use Espo\Core\Record\Deleted\DefaultRestorer;
use Espo\Core\Record\Deleted\RestorerFactory;
use Espo\Core\Utils\Config;
use Espo\Core\Utils\File\MimeType;
use Espo\Core\Utils\Metadata;
use Espo\Entities\Attachment;
use Espo\Entities\Email;
use Espo\Entities\Pipeline;
use Espo\Entities\PipelineStage;
use Espo\Entities\Team;
use Espo\Entities\User;
use Espo\Hooks\Team\ClearAclCache as TeamClearAclCache;
use Espo\Hooks\User\ClearAclCache as UserClearAclCache;
use Espo\ORM\BaseEntity;
use Espo\ORM\DataLoader\Loader;
use Espo\ORM\Defs;
use Espo\ORM\Defs\EntityDefs;
use Espo\ORM\Defs\RelationDefs;
use Espo\ORM\Entity;
use Espo\ORM\EntityCollection;
use Espo\ORM\EntityManager;
use Espo\ORM\Exceptions\DeadlockException;
use Espo\ORM\Executor\QueryExecutor;
use Espo\ORM\Name\Attribute;
use Espo\ORM\Query\Select;
use Espo\ORM\Query\SelectBuilder;
use Espo\ORM\Query\Update;
use Espo\ORM\Query\UpdateBuilder;
use Espo\ORM\QueryBuilder;
use Espo\ORM\Repository\HookMediator;
use Espo\ORM\Repository\Option\UnrelateOptions;
use Espo\ORM\Repository\RDBRelation;
use Espo\ORM\Repository\RDBRelationSelectBuilder;
use Espo\ORM\Repository\RDBRepository;
use Espo\ORM\Repository\RDBSelectBuilder;
use Espo\ORM\TransactionManager;
use Espo\ORM\Type\AttributeType;
use Espo\Repositories\Email as EmailRepository;
use Espo\Tools\Email\GroupFolderApplier;
use Espo\Tools\Email\ImportEmlService;
use Espo\Tools\Pipeline\CacheClearer as PipelineCacheClearer;
use Espo\Tools\Pipeline\MoveService;
use PDOException;
use PDOStatement;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use RuntimeException;

/**
 * Wave #218 TDD regression suite closing QA [11:45] (#215) & [12:28] (#216) Red-Team findings:
 *
 * 1. QA [12:28] HIGH-1: DefaultImporter::processInReplyTo() must enforce Email.messageId READ ACL;
 *    Repositories\Email::afterSave() must gate $replied->setIsReplied() + saveEntity($replied) on
 *    checkEntityEdit($replied) when importing as a user.
 * 2. QA [12:28] MEDIUM-1: DefaultRestorer::restoreRelatedLink() must validate relation orderBy via
 *    AttributeDefs (rejecting notStorable without custom order, FOREIGN, non-db source, orderDisabled).
 * 3. QA [12:28] MEDIUM-2: MailMimeParser must clean up already-saved attachments if a mid-loop save
 *    throws, and DefaultImporter must skip attachment persistence before saving when user lacks ACL.
 * 4. QA [12:28] MEDIUM-3: PipelineStage\DeletedRestorer must NOT register redundant per-stage
 *    CacheClearer::clear() callbacks during parent Pipeline cascade restore.
 * 5. QA [11:45] MEDIUM-1/2/7: Hooks/{Team,User}/ClearAclCache must gate $needsUnfetchedDefaultTeamName
 *    on ($matchesFetched || !$hasFetchedDefaultTeam), preserve outer LIFO name restoration after inner
 *    null clear on non-partial User, and rethrow PDOException / DeadlockException from fetchTeamName().
 * 6. QA [11:45] MEDIUM-6: ImportEmlService must reject mismatched userId, Portal/inactive user, and
 *    missing ImportEml/Import/Email:create scope BEFORE reading attachment contents from storage.
 */
class Wave218QaRedTeamClosureTest extends TestCase
{
    public function testEmailAfterSaveAndProcessInReplyToEnforceEditAndMessageIdReadAcl(): void
    {
        // 1a. DefaultImporter::processInReplyTo() MUST enforce Email.messageId READ field ACL!
        $repliedEmail = $this->createMock(Email::class);
        $repliedEmail->method('getId')->willReturn('email-replied-1');

        $emailRepo = $this->createMock(RDBRepository::class);
        $emailRepo->expects($this->never())->method('where');

        $em = $this->createMock(EntityManager::class);
        $em->method('getRDBRepositoryByClass')->with(Email::class)->willReturn($emailRepo);

        $parser = $this->createMock(Parser::class);
        $parser->method('hasHeader')->with($this->anything(), 'in-Reply-To')->willReturn(true);
        $parser->method('getHeader')->with($this->anything(), 'in-Reply-To')->willReturn('<target@example.com>');

        $importer = new DefaultImporter(
            $em,
            $this->createMock(Config::class),
            $this->createMock(AssignmentNotificatorFactory::class),
            $this->createMock(ParserFactory::class),
            $this->createMock(LinkMultipleSaver::class),
            $this->createMock(DuplicateFinder::class),
            $this->createMock(JobSchedulerFactory::class),
            $this->createMock(ParentFinder::class),
            $this->createMock(AutoReplyDetector::class),
            $this->createMock(EmailSaver::class),
            $this->createMock(GroupFolderApplier::class),
        );

        $targetEmail = $this->createMock(Email::class);
        $targetEmail->expects($this->never())->method('setReplied');

        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('u-importer');

        $aclHideMsgId = $this->createMock(Acl::class);
        $aclHideMsgId->method('checkScope')->willReturn(true);
        $aclHideMsgId->method('checkField')->willReturnCallback(
            static fn (string $scope, string $field, string $action): bool =>
                !($scope === Email::ENTITY_TYPE && $field === 'messageId' && $action === Table::ACTION_READ)
        );
        $aclHideMsgId->method('checkEntityRead')->willReturn(true);

        $mInReplyTo = (new ReflectionClass(DefaultImporter::class))->getMethod('processInReplyTo');
        $mInReplyTo->invoke($importer, $parser, $this->createMock(Message::class), $targetEmail, $user, $aclHideMsgId);

        // Positive control for 1a: when Email.messageId READ is allowed, setReplied IS called!
        $repliedEmailPos = $this->createMock(Email::class);
        $repliedEmailPos->method('getId')->willReturn('email-replied-pos');
        $repliedEmailPos->method('getTeams')->willReturn(\Espo\Core\Field\LinkMultiple::create());
        $posSb = $this->createMock(RDBSelectBuilder::class);
        $posSb->method('order')->willReturnSelf();
        $posSb->method('find')->willReturn(new EntityCollection([$repliedEmailPos]));
        $posRepo = $this->createMock(RDBRepository::class);
        $posRepo->method('where')->willReturn($posSb);
        $emPos = $this->createMock(EntityManager::class);
        $emPos->method('getRDBRepositoryByClass')->with(Email::class)->willReturn($posRepo);
        $importerPos = new DefaultImporter(
            $emPos,
            $this->createMock(Config::class),
            $this->createMock(AssignmentNotificatorFactory::class),
            $this->createMock(ParserFactory::class),
            $this->createMock(LinkMultipleSaver::class),
            $this->createMock(DuplicateFinder::class),
            $this->createMock(JobSchedulerFactory::class),
            $this->createMock(ParentFinder::class),
            $this->createMock(AutoReplyDetector::class),
            $this->createMock(EmailSaver::class),
            $this->createMock(GroupFolderApplier::class),
        );
        $targetEmailPos = $this->createMock(Email::class);
        $targetEmailPos->expects($this->once())->method('setReplied')->with($repliedEmailPos);
        $aclAllowMsgId = $this->createMock(Acl::class);
        $aclAllowMsgId->method('checkScope')->willReturn(true);
        $aclAllowMsgId->method('checkField')->willReturn(true);
        $aclAllowMsgId->method('checkEntityRead')->willReturn(true);
        $mInReplyTo->invoke($importerPos, $parser, $this->createMock(Message::class), $targetEmailPos, $user, $aclAllowMsgId);

        // 1b. Repositories\Email::afterSave() MUST NOT setIsReplied()/saveEntity($replied) when importing user cannot EDIT $replied!
        $readOnlyReplied = $this->createMock(Email::class);
        $readOnlyReplied->method('getId')->willReturn('email-other-ro');
        $readOnlyReplied->method('isReplied')->willReturn(false);
        $readOnlyReplied->expects($this->never())->method('setIsReplied');

        $importedEmailRo = $this->createMock(Email::class);
        $importedEmailRo->method('getId')->willReturn('email-new-1');
        $importedEmailRo->method('getStatus')->willReturn(Email::STATUS_ARCHIVED);
        $importedEmailRo->method('isNew')->willReturn(true);
        $importedEmailRo->method('getReplied')->willReturn($readOnlyReplied);

        $emSaveRo = $this->createMock(EntityManager::class);
        $emSaveRo->expects($this->never())->method('saveEntity');

        $aclRo = $this->createMock(Acl::class);
        $aclRo->method('checkEntityEdit')->with($readOnlyReplied)->willReturn(false);

        $refEmailRepo = new ReflectionClass(EmailRepository::class);
        /** @var EmailRepository $repoRo */
        $repoRo = $refEmailRepo->newInstanceWithoutConstructor();
        $refEmailRepo->getProperty('entityManager')->setValue($repoRo, $emSaveRo);
        $refEmailRepo->getProperty('hookMediator')->setValue($repoRo, $this->createMock(HookMediator::class));
        $refEmailRepo->getProperty('hooksDisabled')->setValue($repoRo, true);
        $mAfterSave = $refEmailRepo->getMethod('afterSave');
        $mAfterSave->invoke($repoRo, $importedEmailRo, [
            'enforceImportingAccountAcl' => true,
            'importingUserAcl' => $aclRo,
        ]);

        // 1c. Positive control: When importing user CAN edit $replied, afterSave() MUST still mark isReplied!
        $editableReplied = $this->createMock(Email::class);
        $editableReplied->method('getId')->willReturn('email-own-edit');
        $editableReplied->method('isReplied')->willReturn(false);
        $editableReplied->expects($this->once())->method('setIsReplied');

        $importedEmailEdit = $this->createMock(Email::class);
        $importedEmailEdit->method('getId')->willReturn('email-new-2');
        $importedEmailEdit->method('getStatus')->willReturn(Email::STATUS_ARCHIVED);
        $importedEmailEdit->method('isNew')->willReturn(true);
        $importedEmailEdit->method('getReplied')->willReturn($editableReplied);

        $emSaveEdit = $this->createMock(EntityManager::class);
        $emSaveEdit->expects($this->once())->method('saveEntity')->with($editableReplied, $this->anything());

        $aclEdit = $this->createMock(Acl::class);
        $aclEdit->method('checkEntityEdit')->with($editableReplied)->willReturn(true);

        /** @var EmailRepository $repoEdit */
        $repoEdit = $refEmailRepo->newInstanceWithoutConstructor();
        $refEmailRepo->getProperty('entityManager')->setValue($repoEdit, $emSaveEdit);
        $refEmailRepo->getProperty('hookMediator')->setValue($repoEdit, $this->createMock(HookMediator::class));
        $refEmailRepo->getProperty('hooksDisabled')->setValue($repoEdit, true);
        $mAfterSave->invoke($repoEdit, $importedEmailEdit, [
            'enforceImportingAccountAcl' => true,
            'importingUserAcl' => $aclEdit,
        ]);
    }

    public function testDefaultRestorerRejectsNotStorableForeignNonDbAndOrderDisabledOrderBy(): void
    {
        $foreignEntityDefs = EntityDefs::fromRaw([
            'attributes' => [
                'id' => ['type' => AttributeType::ID],
                'order' => ['type' => AttributeType::INT],
                'virtualNoOrder' => ['type' => AttributeType::VARCHAR, 'notStorable' => true],
                'virtualFalseOrder' => ['type' => AttributeType::VARCHAR, 'notStorable' => true, 'order' => false],
                'virtualEmptyOrder' => ['type' => AttributeType::VARCHAR, 'notStorable' => true, 'order' => []],
                'virtualJoinOnlyOrder' => ['type' => AttributeType::VARCHAR, 'notStorable' => true, 'order' => ['leftJoins' => ['x']]],
                'virtualNestedFalseOrder' => ['type' => AttributeType::VARCHAR, 'notStorable' => true, 'order' => ['order' => false]],
                'virtualNestedStringOrder' => ['type' => AttributeType::VARCHAR, 'notStorable' => true, 'order' => ['order' => 'bad']],
                'virtualNestedBadItemOrder' => ['type' => AttributeType::VARCHAR, 'notStorable' => true, 'order' => ['order' => ['not-an-array']]],
                'virtualZeroSqlOrder' => ['type' => AttributeType::VARCHAR, 'notStorable' => true, 'order' => ['sql' => '0']],
                'virtualWithOrder' => ['type' => AttributeType::VARCHAR, 'notStorable' => true, 'order' => ['order' => [['order', '{direction}']]]],
                'foreignName' => ['type' => AttributeType::FOREIGN, 'relation' => 'parent', 'foreign' => 'name'],
                'customSourceAttr' => ['type' => AttributeType::VARCHAR, 'source' => 'custom'],
                'disabledOrderAttr' => ['type' => AttributeType::VARCHAR, 'orderDisabled' => true],
                'metaDisabledOrderAttr' => ['type' => AttributeType::VARCHAR],
            ],
            'relations' => [
                'parent' => ['type' => Entity::BELONGS_TO, 'entity' => 'ParentEntity', 'foreign' => 'items'],
            ],
        ], 'ChildEntity');

        $defs = $this->createMock(Defs::class);
        $defs->method('tryGetEntity')->willReturnCallback(
            static fn (string $name): ?EntityDefs => $name === 'ChildEntity' ? $foreignEntityDefs : null
        );

        $runOrderCheck = function (string $orderBy) use ($defs): array {
            $capturedOrder = [];

            $relSb = $this->createMock(RDBRelationSelectBuilder::class);
            $relSb->method('sth')->willReturnSelf();
            $relSb->method('where')->willReturnSelf();
            $relSb->method('find')->willReturn(new EntityCollection([]));

            $rdbRel = $this->createMock(RDBRelation::class);
            $rdbRel->method('clone')->willReturnCallback(
                static function (Select $query) use (&$capturedOrder, $relSb): RDBRelationSelectBuilder {
                    foreach ($query->getOrder() as $orderPart) {
                        $capturedOrder[] = $orderPart->getExpression()->getValue();
                    }

                    return $relSb;
                }
            );

            $em = $this->createMock(EntityManager::class);
            $em->method('getDefs')->willReturn($defs);
            $em->method('getRelation')->willReturn($rdbRel);

            $metadata = $this->createMock(Metadata::class);
            $metadata->method('get')->willReturnCallback(
                static fn (mixed $key): mixed =>
                    $key === ['entityDefs', 'ChildEntity', 'fields', 'metaDisabledOrderAttr', 'orderDisabled'] ? true : null
            );

            $restorer = new DefaultRestorer(
                $em,
                $metadata,
                $this->createMock(RestorerFactory::class)
            );
            $parent = $this->createMock(Entity::class);
            $parent->method('getId')->willReturn('p-1');

            $relation = RelationDefs::fromRaw([
                'type' => Entity::HAS_MANY,
                'entity' => 'ChildEntity',
                'foreign' => 'parent',
                'orderBy' => $orderBy,
                'order' => 'ASC',
            ], 'items');

            $m = (new ReflectionClass(DefaultRestorer::class))->getMethod('restoreRelatedLink');
            $m->invoke($restorer, $parent, $relation, \Espo\Core\Field\DateTime::fromString('2026-12-14 00:00:00'));

            return $capturedOrder;
        };

        $this->assertSame(['order', 'id'], $runOrderCheck('order'), 'Valid storable DB attribute must be honored.');
        $this->assertSame(['virtualWithOrder', 'id'], $runOrderCheck('virtualWithOrder'), 'notStorable with valid custom order spec must be honored.');
        $this->assertSame(['id'], $runOrderCheck('virtualNoOrder'), 'QA [12:28] MEDIUM-1: notStorable without order param must NOT be added to ORDER BY.');
        $this->assertSame(['id'], $runOrderCheck('virtualFalseOrder'), 'R1 Blocker #2: notStorable with order=false must NOT be added to ORDER BY.');
        $this->assertSame(['id'], $runOrderCheck('virtualEmptyOrder'), 'R1 Blocker #2: notStorable with order=[] must NOT be added to ORDER BY.');
        $this->assertSame(['id'], $runOrderCheck('virtualJoinOnlyOrder'), 'R1 Blocker #2: notStorable with order lacking order/sql key must NOT be added to ORDER BY.');
        $this->assertSame(['id'], $runOrderCheck('virtualNestedFalseOrder'), 'R2 Blocker #1: order=>[order=>false] must NOT be added to ORDER BY.');
        $this->assertSame(['id'], $runOrderCheck('virtualNestedStringOrder'), 'R2 Blocker #1: order=>[order=>string] must NOT be added to ORDER BY.');
        $this->assertSame(['id'], $runOrderCheck('virtualNestedBadItemOrder'), 'R2 Blocker #1: order=>[order=>[non-array]] must NOT be added to ORDER BY.');
        $this->assertSame(['id'], $runOrderCheck('virtualZeroSqlOrder'), 'R2 Blocker #1: order=>[sql=>"0"] must NOT be added to ORDER BY.');
        $this->assertSame(['id'], $runOrderCheck('foreignName'), 'QA [12:28] MEDIUM-1: FOREIGN attribute must NOT be added to ORDER BY.');
        $this->assertSame(['id'], $runOrderCheck('customSourceAttr'), 'QA [12:28] MEDIUM-1: non-db source attribute must NOT be added to ORDER BY.');
        $this->assertSame(['id'], $runOrderCheck('disabledOrderAttr'), 'QA [12:28] MEDIUM-1: orderDisabled attribute must NOT be added to ORDER BY.');
        $this->assertSame(['id'], $runOrderCheck('metaDisabledOrderAttr'), 'R1 Blocker #2: field with entityDefs.<Entity>.fields.<field>.orderDisabled=true must NOT be added to ORDER BY.');
    }

    public function testMailMimeParserCleansUpPriorSavedAttachmentsOnMidLoopErrorAndSkipsWhenDisallowed(): void
    {
        $rawEml = implode("\r\n", [
            'From: sender@example.com',
            'To: recv@example.com',
            'Subject: Inline Fail Cleanup',
            'MIME-Version: 1.0',
            'Content-Type: multipart/mixed; boundary="b1"',
            '',
            '--b1',
            'Content-Type: text/html; charset="UTF-8"',
            '',
            '<p>Hi <img src="cid:img1"></p>',
            '--b1',
            'Content-Type: image/png; name="a.png"',
            'Content-ID: <img1>',
            'Content-Disposition: inline; filename="a.png"',
            'Content-Transfer-Encoding: base64',
            '',
            base64_encode('PNGDATA1'),
            '--b1',
            'Content-Type: application/pdf; name="b.pdf"',
            'Content-Disposition: attachment; filename="b.pdf"',
            'Content-Transfer-Encoding: base64',
            '',
            base64_encode('PDFDATA2'),
            '--b1--',
            '',
        ]);

        $attDefs = [
            'attributes' => [
                Attribute::ID => ['type' => Entity::ID],
                Field::NAME => ['type' => Entity::VARCHAR],
                'type' => ['type' => Entity::VARCHAR],
                'role' => ['type' => Entity::VARCHAR],
                'field' => ['type' => Entity::VARCHAR],
                'contents' => ['type' => Entity::TEXT],
                'createdById' => ['type' => Entity::FOREIGN_ID],
            ],
            'relations' => [],
        ];

        $createdAttachments = [];
        $removedAttachments = [];
        $saveCall = 0;

        $attRepo = $this->createMock(RDBRepository::class);
        $attRepo->method('getNew')->willReturnCallback(
            static function () use ($attDefs, &$createdAttachments): Attachment {
                $att = new Attachment(Attachment::ENTITY_TYPE, $attDefs);
                $createdAttachments[] = $att;

                return $att;
            }
        );

        $em = $this->createMock(EntityManager::class);
        $em->method('getRDBRepositoryByClass')->with(Attachment::class)->willReturn($attRepo);
        $em->method('saveEntity')->willReturnCallback(
            static function (Entity $e) use (&$saveCall): void {
                $saveCall++;

                if ($saveCall === 1) {
                    $e->set(Attribute::ID, 'att-saved-1');

                    return;
                }

                throw new RuntimeException('Simulated storage write failure on attachment #2');
            }
        );
        $em->method('removeEntity')->willReturnCallback(
            static function (Entity $e) use (&$removedAttachments): void {
                $removedAttachments[] = $e->getId();
            }
        );

        $mimeType = $this->createMock(MimeType::class);
        $mimeType->method('isImage')->willReturn(true);
        $parser = new MailMimeParser($em, $mimeType);
        $message = new MessageWrapper(1, null, $parser, $rawEml);

        $emailDefs = [
            'attributes' => [
                Attribute::ID => ['type' => Entity::ID],
                'body' => ['type' => Entity::TEXT],
                'bodyPlain' => ['type' => Entity::TEXT],
                'isHtml' => ['type' => Entity::BOOL],
                'attachmentsIds' => ['type' => Entity::JSON_ARRAY],
            ],
            'relations' => [],
        ];
        $email = new Email(Email::ENTITY_TYPE, $emailDefs);

        $caught = null;
        try {
            $parser->getInlineAttachmentList($message, $email);
        } catch (RuntimeException $e) {
            $caught = $e;
        }

        $this->assertNotNull($caught, 'Mid-loop attachment save failure must propagate.');
        $this->assertSame(
            ['att-saved-1'],
            $removedAttachments,
            'QA [12:28] MEDIUM-2: Previously saved inline attachment #1 must be cleaned up when attachment #2 throws.'
        );
        $this->assertSame([], $email->get('attachmentsIds') ?? []);

        // 3b. When skipAttachments=true (user lacks Attachment CREATE / Email.attachments EDIT), zero attachments are persisted!
        $emSkip = $this->createMock(EntityManager::class);
        $emSkip->expects($this->never())->method('saveEntity');

        $parserSkip = new MailMimeParser($emSkip, $this->createMock(MimeType::class));
        $msgSkip = new MessageWrapper(1, null, $parserSkip, $rawEml);
        $emailSkip = new Email(Email::ENTITY_TYPE, $emailDefs);

        $this->assertTrue(
            method_exists($parserSkip, 'parseBodyAndAttachments'),
            'QA [12:28] MEDIUM-2: MailMimeParser must expose parseBodyAndAttachments() supporting skipAttachments.'
        );
        $inlineSkipped = $parserSkip->parseBodyAndAttachments($msgSkip, $emailSkip, true, 'u-no-att');
        $this->assertSame([], $inlineSkipped);
        $this->assertStringContainsString('<p>Hi', (string) $emailSkip->getBody());
    }

    public function testPipelineStageDeletedRestorerSkipsPerStageCacheClearDuringCascadeRestore(): void
    {
        $runRestore = function (bool $inCascade): int {
            $afterCommitCallbacks = [];

            $txManager = $this->createMock(TransactionManager::class);
            $txManager->method('run')->willReturnCallback(static fn (Closure $fn) => $fn());
            $txManager->method('addAfterCommitCallback')->willReturnCallback(
                static function (Closure $cb) use (&$afterCommitCallbacks): void {
                    $afterCommitCallbacks[] = $cb;
                }
            );

            $parentPipeline = $this->createMock(Pipeline::class);
            $parentPipeline->method('getId')->willReturn('pipe-1');
            $parentPipeline->method('get')->willReturnCallback(
                static fn (string $k): mixed => $k === Attribute::DELETED ? false : null
            );

            $pipeSb = $this->createMock(RDBSelectBuilder::class);
            $pipeSb->method('where')->willReturnSelf();
            $pipeSb->method('forUpdate')->willReturnSelf();
            $pipeSb->method('findOne')->willReturn($parentPipeline);

            $pipeRepo = $this->createMock(RDBRepository::class);
            $pipeRepo->method('select')->willReturn($pipeSb);

            $stageRow = $this->createMock(PipelineStage::class);
            $stageRow->method('getId')->willReturn('stage-1');
            $stageRow->method('get')->willReturnCallback(
                static fn (string $k): mixed => match ($k) {
                    Attribute::DELETED => true,
                    PipelineStage::FIELD_ORDER => 0,
                    default => null,
                }
            );

            $stageSb = $this->createMock(RDBSelectBuilder::class);
            $stageSb->method('find')->willReturn(new EntityCollection([$stageRow]));

            $stageRepo = $this->createMock(RDBRepository::class);
            $stageRepo->method('clone')->willReturn($stageSb);

            $em = $this->createMock(EntityManager::class);
            $em->method('getTransactionManager')->willReturn($txManager);
            $em->method('getRDBRepositoryByClass')->willReturnCallback(
                static fn (string $cls): RDBRepository => $cls === Pipeline::class ? $pipeRepo : $stageRepo
            );

            $cacheClearCalls = 0;
            $cacheClearer = $this->createMock(PipelineCacheClearer::class);
            $cacheClearer->method('clear')->willReturnCallback(
                static function () use (&$cacheClearCalls): void {
                    $cacheClearCalls++;
                }
            );

            $restorer = new PipelineStageDeletedRestorer(
                $this->createMock(DefaultRestorer::class),
                $cacheClearer,
                $this->createMock(MoveService::class)
            );
            $restorer->setEntityManager($em);

            $stageEntity = $this->createMock(PipelineStage::class);
            $stageEntity->method('getId')->willReturn('stage-1');
            $stageEntity->method('get')->willReturnCallback(
                static fn (string $k): mixed => $k === PipelineStage::ATTR_PIPELINE_ID ? 'pipe-1' : null
            );

            if ($inCascade) {
                PipelineStageDeletedRestorer::beginCascadeRestore('pipe-1');
            }

            try {
                $restorer->restore($stageEntity);
            } finally {
                if ($inCascade) {
                    PipelineStageDeletedRestorer::endCascadeRestore('pipe-1');
                }
            }

            foreach ($afterCommitCallbacks as $cb) {
                $cb();
            }

            return $cacheClearCalls;
        };

        $this->assertSame(
            0,
            $runRestore(true),
            'QA [12:28] MEDIUM-3: PipelineStage\\DeletedRestorer must NOT register per-stage CacheClearer::clear() during cascade restore.'
        );
        $this->assertSame(
            1,
            $runRestore(false),
            'Positive control: Standalone PipelineStage restore must still clear cache once after commit.'
        );
    }

    public function testClearAclCacheTeamAndUserFixUnfetchedNameGuardLifoNullAndDbExceptionRethrow(): void
    {
        $userDefs = [
            'attributes' => [
                Attribute::ID => ['type' => Entity::ID],
                'defaultTeamId' => ['type' => Entity::FOREIGN_ID],
                'defaultTeamName' => ['type' => Entity::FOREIGN, 'notStorable' => true],
            ],
            'relations' => [],
        ];

        $makeRealUser = static function (array $initialValues, array $fetchedValues, bool $partial) use ($userDefs): User {
            $loader = new class () implements Loader {
                public function load(Entity $entity, array $clearedMap): void {}
            };

            $u = new class (User::ENTITY_TYPE, $userDefs, $loader) extends User {
                public function __construct(string $entityType, array $defs, Loader $loader)
                {
                    BaseEntity::__construct($entityType, $defs, null, null, null, $loader);
                }
            };

            if ($partial) {
                $u->setAsPartiallyLoaded();
            }

            foreach ($initialValues as $k => $v) {
                $u->set($k, $v);
            }

            $u->setAsNotNew();

            foreach ($fetchedValues as $k => $v) {
                $u->setFetched($k, $v);
            }

            return $u;
        };

        // 5a. QA [11:45] MEDIUM-1: User with fetched['defaultTeamId'] = 'team-1' (NOT 'team-2') and unfetched defaultTeamName.
        //     Unrelating 'team-2' and rolling back MUST NOT overwrite defaultTeamName with 'Team Two'!
        $rollbackCbs = [];
        $txManager = $this->createMock(TransactionManager::class);
        $txManager->method('getLevel')->willReturn(1);
        $txManager->method('addAfterRollbackCallback')->willReturnCallback(
            static function (Closure $cb) use (&$rollbackCbs): void {
                $rollbackCbs[] = $cb;
            }
        );

        $sthOne = $this->createMock(PDOStatement::class);
        $sthOne->method('rowCount')->willReturn(1);

        $updBuilder = $this->createMock(UpdateBuilder::class);
        $updBuilder->method('in')->willReturnSelf();
        $updBuilder->method('set')->willReturnSelf();
        $updBuilder->method('where')->willReturnSelf();
        $updBuilder->method('build')->willReturn($this->createMock(Update::class));

        $qb = $this->createMock(QueryBuilder::class);
        $qb->method('update')->willReturn($updBuilder);

        $qe = $this->createMock(QueryExecutor::class);
        $qe->method('execute')->willReturn($sthOne);

        $em = $this->createMock(EntityManager::class);
        $em->method('getTransactionManager')->willReturn($txManager);
        $em->method('getQueryBuilder')->willReturn($qb);
        $em->method('getQueryExecutor')->willReturn($qe);

        $uFetchedOther = $makeRealUser(
            [Attribute::ID => 'u-1', 'defaultTeamId' => 'team-1'],
            [Attribute::ID => 'u-1', 'defaultTeamId' => 'team-1'],
            false
        );
        // Simulate later load of defaultTeamName = 'Team One' before rollback:
        $team2 = $this->createMock(Team::class);
        $team2->method('getId')->willReturn('team-2');
        $team2->method('has')->with(Field::NAME)->willReturn(true);
        $team2->method('get')->with(Field::NAME)->willReturn('Team Two');

        $teamHook = new TeamClearAclCache(
            $this->createMock(AclCacheClearer::class),
            $this->createMock(DataManager::class)
        );
        $teamHook->setEntityManager($em);
        $teamHook->afterUnrelate($team2, 'users', $uFetchedOther, UnrelateOptions::fromAssoc([]));

        // Later in tx, defaultTeamName gets loaded as 'Team One' (fetched):
        $uFetchedOther->restoreLoadedAttributeNotWritten('defaultTeamName', 'Team One');
        $uFetchedOther->setFetched('defaultTeamName', 'Team One');

        foreach (array_reverse($rollbackCbs) as $cb) {
            $cb();
        }

        $this->assertSame(
            'Team One',
            $uFetchedOther->get('defaultTeamName'),
            'QA [11:45] MEDIUM-1: Team\\ClearAclCache rollback for team-2 must NOT clobber defaultTeamName when fetched defaultTeamId was team-1.'
        );
        $this->assertSame(
            'Team One',
            $uFetchedOther->getFetched('defaultTeamName'),
            'QA [11:45] MEDIUM-1: fetched defaultTeamName must remain Team One.'
        );

        // 5b. QA [11:45] MEDIUM-2: Multi-team LIFO rollback on non-partial User where inner cb2 had teamName=null
        //     and cleared defaultTeamName -> outer cb1 (teamName='Team Alpha') MUST still restore defaultTeamName!
        $lifoCbs = [];
        $txLifo = $this->createMock(TransactionManager::class);
        $txLifo->method('getLevel')->willReturn(1);
        $txLifo->method('addAfterRollbackCallback')->willReturnCallback(
            static function (Closure $cb) use (&$lifoCbs): void {
                $lifoCbs[] = $cb;
            }
        );

        $emLifo = $this->createMock(EntityManager::class);
        $emLifo->method('getTransactionManager')->willReturn($txLifo);
        $emLifo->method('getQueryBuilder')->willReturn($qb);
        $emLifo->method('getQueryExecutor')->willReturn($qe);

        $uLifo = $makeRealUser([Attribute::ID => 'u-lifo'], [Attribute::ID => 'u-lifo'], false);

        $teamAlpha = $this->createMock(Team::class);
        $teamAlpha->method('getId')->willReturn('team-alpha');
        $teamAlpha->method('has')->with(Field::NAME)->willReturn(true);
        $teamAlpha->method('get')->with(Field::NAME)->willReturn('Team Alpha');

        $teamNoName = $this->createMock(Team::class);
        $teamNoName->method('getId')->willReturn('team-beta');
        $teamNoName->method('has')->with(Field::NAME)->willReturn(false);

        $userHook = new UserClearAclCache(
            $this->createMock(AclCacheClearer::class),
            $this->createMock(DataManager::class)
        );
        $userHook->setEntityManager($emLifo);

        // Outer unrelate (teamAlpha, known name), then inner unrelate (teamNoName, null name):
        $userHook->afterUnrelate($uLifo, 'teams', $teamAlpha, UnrelateOptions::fromAssoc([]));
        $userHook->afterUnrelate($uLifo, 'teams', $teamNoName, UnrelateOptions::fromAssoc([]));

        // Mid-tx reload populates defaultTeamName = null before rollback:
        $uLifo->restoreLoadedAttributeNotWritten('defaultTeamName', null);
        $uLifo->setFetched('defaultTeamName', null);

        // Run LIFO: inner cb2 runs first (clears defaultTeamName), then outer cb1 MUST restore 'Team Alpha'!
        foreach (array_reverse($lifoCbs) as $cb) {
            $cb();
        }

        $this->assertSame(
            'Team Alpha',
            $uLifo->get('defaultTeamName'),
            'QA [11:45] MEDIUM-2: Outer LIFO rollback cb1 must restore defaultTeamName even after inner cb2 cleared it.'
        );
        $this->assertSame(
            'Team Alpha',
            $uLifo->getFetched('defaultTeamName'),
            'QA [11:45] MEDIUM-2: Outer LIFO rollback cb1 must restore fetched defaultTeamName.'
        );

        // 5b-2. R1 Blocker #1 Defect A & B: Stub non-partial User never reloaded mid-tx must NOT be spuriously
        //       hydrated with defaultTeamName, AND explicit $u->clear('defaultTeamName') must NOT be resurrected!
        $stubCbs = [];
        $txStub = $this->createMock(TransactionManager::class);
        $txStub->method('getLevel')->willReturn(1);
        $txStub->method('addAfterRollbackCallback')->willReturnCallback(
            static function (Closure $cb) use (&$stubCbs): void {
                $stubCbs[] = $cb;
            }
        );

        $emStub = $this->createMock(EntityManager::class);
        $emStub->method('getTransactionManager')->willReturn($txStub);
        $emStub->method('getQueryBuilder')->willReturn($qb);
        $emStub->method('getQueryExecutor')->willReturn($qe);

        $teamHookStub = new TeamClearAclCache(
            $this->createMock(AclCacheClearer::class),
            $this->createMock(DataManager::class)
        );
        $teamHookStub->setEntityManager($emStub);

        $uStubNeverReloaded = $makeRealUser([Attribute::ID => 'u-stub'], [Attribute::ID => 'u-stub'], false);
        $teamHookStub->afterUnrelate($teamAlpha, 'users', $uStubNeverReloaded, UnrelateOptions::fromAssoc([]));

        $uExplicitClear = $makeRealUser([Attribute::ID => 'u-cleared'], [Attribute::ID => 'u-cleared'], false);
        $teamHookStub->afterUnrelate($teamAlpha, 'users', $uExplicitClear, UnrelateOptions::fromAssoc([]));
        $uExplicitClear->restoreLoadedAttributeNotWritten('defaultTeamName', 'Old Name');
        $uExplicitClear->clear('defaultTeamName');

        foreach (array_reverse($stubCbs) as $cb) {
            $cb();
        }

        $this->assertFalse(
            $uStubNeverReloaded->hasLoadedAttribute('defaultTeamName'),
            'R1 Blocker #1 Defect A: Unreloaded non-partial stub User must NOT be spuriously hydrated with defaultTeamName on rollback.'
        );
        $this->assertFalse(
            $uStubNeverReloaded->hasLoadedFetchedAttribute('defaultTeamName'),
            'R1 Blocker #1 Defect A: Unreloaded non-partial stub User must NOT receive fetched defaultTeamName on rollback.'
        );
        $this->assertFalse(
            $uExplicitClear->hasLoadedAttribute('defaultTeamName'),
            'R1 Blocker #1 Defect B: Explicitly cleared defaultTeamName must NOT be resurrected on rollback.'
        );

        // 5b-3. R2 Blocker #2 (a): Savepoint rollback (level >= 1) clearing defaultTeamName MUST NOT leak
        //       to a LATER afterUnrelate() callback registered AFTER the savepoint rollback!
        $spCbs = [];
        $txSp = $this->createMock(TransactionManager::class);
        $txSp->method('getLevel')->willReturn(2);
        $txSp->method('addAfterRollbackCallback')->willReturnCallback(
            static function (Closure $cb) use (&$spCbs): void {
                $spCbs[] = $cb;
            }
        );

        $emSp = $this->createMock(EntityManager::class);
        $emSp->method('getTransactionManager')->willReturn($txSp);
        $emSp->method('getQueryBuilder')->willReturn($qb);
        $emSp->method('getQueryExecutor')->willReturn($qe);

        $teamHookSp = new TeamClearAclCache(
            $this->createMock(AclCacheClearer::class),
            $this->createMock(DataManager::class)
        );
        $teamHookSp->setEntityManager($emSp);

        $uSavepoint = $makeRealUser([Attribute::ID => 'u-sp'], [Attribute::ID => 'u-sp'], false);
        // Savepoint A unrelates teamNoName (null name), reloads defaultTeamName=null, then Savepoint A rolls back:
        $teamHookSp->afterUnrelate($teamNoName, 'users', $uSavepoint, UnrelateOptions::fromAssoc([]));
        $uSavepoint->restoreLoadedAttributeNotWritten('defaultTeamName', null);
        $uSavepoint->setFetched('defaultTeamName', null);
        $cbSavepointA = array_pop($spCbs);
        $this->assertNotNull($cbSavepointA);
        $cbSavepointA(); // clears defaultTeamName and increments seq

        // Later (same tx OR subsequent tx), afterUnrelate(teamAlpha) registers AFTER Savepoint A rolled back,
        // never reloads defaultTeamName, and rolls back -> MUST NOT inherit Savepoint A's clear marker!
        $teamHookSp->afterUnrelate($teamAlpha, 'users', $uSavepoint, UnrelateOptions::fromAssoc([]));
        $cbLater = array_pop($spCbs);
        $this->assertNotNull($cbLater);
        $cbLater();

        $this->assertFalse(
            $uSavepoint->hasLoadedAttribute('defaultTeamName'),
            'R2 Blocker #2: Savepoint rollback clear marker must NOT leak to a later-registered rollback callback.'
        );
        $this->assertFalse(
            $uSavepoint->hasLoadedFetchedAttribute('defaultTeamName'),
            'R2 Blocker #2: Savepoint rollback clear marker must NOT fabricate fetched defaultTeamName on later callback.'
        );

        // 5b-4. R2 Blocker #2 (b): Inner clear with hasLoadedName=true and hasLoadedFetchedName=false
        //       MUST restore defaultTeamName WITHOUT fabricating fetched['defaultTeamName']!
        $noFetchedCbs = [];
        $txNoFetched = $this->createMock(TransactionManager::class);
        $txNoFetched->method('getLevel')->willReturn(1);
        $txNoFetched->method('addAfterRollbackCallback')->willReturnCallback(
            static function (Closure $cb) use (&$noFetchedCbs): void {
                $noFetchedCbs[] = $cb;
            }
        );

        $emNoFetched = $this->createMock(EntityManager::class);
        $emNoFetched->method('getTransactionManager')->willReturn($txNoFetched);
        $emNoFetched->method('getQueryBuilder')->willReturn($qb);
        $emNoFetched->method('getQueryExecutor')->willReturn($qe);

        $userHookNoFetched = new UserClearAclCache(
            $this->createMock(AclCacheClearer::class),
            $this->createMock(DataManager::class)
        );
        $userHookNoFetched->setEntityManager($emNoFetched);

        $uNoFetched = $makeRealUser([Attribute::ID => 'u-nofetched'], [Attribute::ID => 'u-nofetched'], false);
        $userHookNoFetched->afterUnrelate($uNoFetched, 'teams', $teamAlpha, UnrelateOptions::fromAssoc([]));
        $userHookNoFetched->afterUnrelate($uNoFetched, 'teams', $teamNoName, UnrelateOptions::fromAssoc([]));

        // Only current attribute is loaded (NOT fetched!):
        $uNoFetched->restoreLoadedAttributeNotWritten('defaultTeamName', null);
        $this->assertFalse($uNoFetched->hasLoadedFetchedAttribute('defaultTeamName'));

        foreach (array_reverse($noFetchedCbs) as $cb) {
            $cb();
        }

        $this->assertSame(
            'Team Alpha',
            $uNoFetched->get('defaultTeamName'),
            'R2 Blocker #2 (b): Outer callback must still restore non-written defaultTeamName.'
        );
        $this->assertFalse(
            $uNoFetched->hasLoadedFetchedAttribute('defaultTeamName'),
            'R2 Blocker #2 (b): Inner clear with hasLoadedFetchedName=false must NOT fabricate fetched defaultTeamName.'
        );

        // 5b-5. R3 Blocker: Composing prior rollback (clearing BOTH value & fetched) followed by a later
        //       outer+inner rollback on the SAME User instance clearing value-only MUST NOT bleed stale
        //       fetched flag from the prior rollback into the later outer callback!
        $bleedCbs = [];
        $txBleed = $this->createMock(TransactionManager::class);
        $txBleed->method('getLevel')->willReturn(1);
        $txBleed->method('addAfterRollbackCallback')->willReturnCallback(
            static function (Closure $cb) use (&$bleedCbs): void {
                $bleedCbs[] = $cb;
            }
        );

        $emBleed = $this->createMock(EntityManager::class);
        $emBleed->method('getTransactionManager')->willReturn($txBleed);
        $emBleed->method('getQueryBuilder')->willReturn($qb);
        $emBleed->method('getQueryExecutor')->willReturn($qe);

        $teamHookBleed = new TeamClearAclCache(
            $this->createMock(AclCacheClearer::class),
            $this->createMock(DataManager::class)
        );
        $teamHookBleed->setEntityManager($emBleed);

        $uBleed = $makeRealUser([Attribute::ID => 'u-bleed'], [Attribute::ID => 'u-bleed'], false);
        // Step 1: Prior savepoint/tx rolls back clearing BOTH value & fetched:
        $teamHookBleed->afterUnrelate($teamNoName, 'users', $uBleed, UnrelateOptions::fromAssoc([]));
        $uBleed->restoreLoadedAttributeNotWritten('defaultTeamName', null);
        $uBleed->setFetched('defaultTeamName', null);
        $cbPrior = array_pop($bleedCbs);
        $this->assertNotNull($cbPrior);
        $cbPrior();

        // Step 2: Later tx on SAME $uBleed registers outer(teamAlpha) + inner(teamNoName),
        // loads ONLY value (NOT fetched), and rolls back -> must restore value WITHOUT fabricating fetched!
        $teamHookBleed->afterUnrelate($teamAlpha, 'users', $uBleed, UnrelateOptions::fromAssoc([]));
        $teamHookBleed->afterUnrelate($teamNoName, 'users', $uBleed, UnrelateOptions::fromAssoc([]));
        $uBleed->restoreLoadedAttributeNotWritten('defaultTeamName', null);
        $this->assertFalse($uBleed->hasLoadedFetchedAttribute('defaultTeamName'));

        foreach (array_reverse($bleedCbs) as $cb) {
            $cb();
        }

        $this->assertSame(
            'Team Alpha',
            $uBleed->get('defaultTeamName'),
            'R3 Blocker: Later outer callback must restore defaultTeamName value.'
        );
        $this->assertFalse(
            $uBleed->hasLoadedFetchedAttribute('defaultTeamName'),
            'R3 Blocker: Stale fetchedSeq from prior rollback must NOT bleed into later value-only clear to fabricate fetched defaultTeamName.'
        );

        // 5c. QA [11:45] MEDIUM-7: fetchTeamName() MUST rethrow PDOException and DeadlockException (never swallow)!
        $selBuilder = $this->createMock(SelectBuilder::class);
        $selBuilder->method('from')->willReturnSelf();
        $selBuilder->method('select')->willReturnSelf();
        $selBuilder->method('where')->willReturnSelf();
        $selBuilder->method('limit')->willReturnSelf();
        $selBuilder->method('build')->willReturn($this->createMock(Select::class));

        $qbDeadlock = $this->createMock(QueryBuilder::class);
        $qbDeadlock->method('select')->willReturn($selBuilder);

        $qeDeadlock = $this->createMock(QueryExecutor::class);
        $qeDeadlock->method('execute')->willThrowException(new DeadlockException('Deadlock found'));

        $emDeadlock = $this->createMock(EntityManager::class);
        $emDeadlock->method('getQueryBuilder')->willReturn($qbDeadlock);
        $emDeadlock->method('getQueryExecutor')->willReturn($qeDeadlock);

        $teamHookDeadlock = new TeamClearAclCache(
            $this->createMock(AclCacheClearer::class),
            $this->createMock(DataManager::class)
        );
        $teamHookDeadlock->setEntityManager($emDeadlock);

        $mFetchTeam = (new ReflectionClass(TeamClearAclCache::class))->getMethod('fetchTeamName');

        $caughtDeadlock = false;
        try {
            $mFetchTeam->invoke($teamHookDeadlock, 'team-x');
        } catch (DeadlockException) {
            $caughtDeadlock = true;
        }
        $this->assertTrue($caughtDeadlock, 'QA [11:45] MEDIUM-7: Team\\ClearAclCache::fetchTeamName() must rethrow DeadlockException.');

        $qePdo = $this->createMock(QueryExecutor::class);
        $qePdo->method('execute')->willThrowException(new PDOException('SQLSTATE[25P02]: In failed sql transaction'));

        $emPdo = $this->createMock(EntityManager::class);
        $emPdo->method('getQueryBuilder')->willReturn($qbDeadlock);
        $emPdo->method('getQueryExecutor')->willReturn($qePdo);

        $userHookPdo = new UserClearAclCache(
            $this->createMock(AclCacheClearer::class),
            $this->createMock(DataManager::class)
        );
        $userHookPdo->setEntityManager($emPdo);

        $mFetchUser = (new ReflectionClass(UserClearAclCache::class))->getMethod('fetchTeamName');

        $caughtPdo = false;
        try {
            $mFetchUser->invoke($userHookPdo, 'team-x');
        } catch (PDOException) {
            $caughtPdo = true;
        }
        $this->assertTrue($caughtPdo, 'QA [11:45] MEDIUM-7: User\\ClearAclCache::fetchTeamName() must rethrow PDOException.');
    }

    public function testImportEmlServiceEnforcesUserMismatchPreReadGuardsAndScopeAcl(): void
    {
        $fsNever = $this->createMock(FileStorageManager::class);
        $fsNever->expects($this->never())->method('getContents');

        $att = $this->createMock(Attachment::class);

        $service = new ImportEmlService(
            $this->createMock(Importer::class),
            $this->createMock(DuplicateFinder::class),
            $this->createMock(EntityManager::class),
            $fsNever,
            $this->createMock(MailMimeParser::class)
        );

        // 6a. Portal user MUST be rejected BEFORE getContents()!
        $portalUser = $this->createMock(User::class);
        $portalUser->method('getId')->willReturn('u-portal');
        $portalUser->method('isPortal')->willReturn(true);

        $caughtPortal = false;
        try {
            $service->import($att, 'u-portal', $portalUser);
        } catch (Forbidden) {
            $caughtPortal = true;
        }
        $this->assertTrue($caughtPortal, 'QA [11:45] MEDIUM-6: Portal user must throw Forbidden before reading attachment.');

        // 6b. Mismatched $userId vs $user->getId() MUST throw Forbidden BEFORE getContents()!
        $regularUser = $this->createMock(User::class);
        $regularUser->method('getId')->willReturn('u-regular');
        $regularUser->method('isPortal')->willReturn(false);
        $regularUser->method('has')->with('isActive')->willReturn(true);
        $regularUser->method('isActive')->willReturn(true);

        $caughtMismatch = false;
        try {
            $service->import($att, 'u-victim', $regularUser);
        } catch (Forbidden) {
            $caughtMismatch = true;
        }
        $this->assertTrue($caughtMismatch, 'QA [11:45] MEDIUM-6: Mismatched userId vs user must throw Forbidden before reading attachment.');

        // 6c. Missing ImportEml / Import / Email:create scope ACL MUST throw Forbidden BEFORE getContents()!
        $deniedAcl = $this->createMock(Acl::class);
        $deniedAcl->method('checkScope')->willReturnCallback(
            static fn (string $scope, ?string $action = null): bool => $scope !== 'ImportEml'
        );

        $aclMgr = $this->createMock(AclManager::class);
        $aclMgr->method('createUserAcl')->with($regularUser)->willReturn($deniedAcl);
        $service->setAclManager($aclMgr);

        $caughtScope = false;
        try {
            $service->import($att, 'u-regular', $regularUser);
        } catch (Forbidden) {
            $caughtScope = true;
        }
        $this->assertTrue($caughtScope, 'QA [11:45] MEDIUM-6: Missing ImportEml scope ACL must throw Forbidden before reading attachment.');
    }
}
