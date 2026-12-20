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
use Espo\Classes\Record\Pipeline\DeletedRestorer as PipelineDeletedRestorer;
use Espo\Classes\Record\PipelineStage\DeletedRestorer as PipelineStageDeletedRestorer;
use Espo\Core\Acl;
use Espo\Core\Acl\Table;
use Espo\Core\AclManager;
use Espo\Core\FieldProcessing\Relation\LinkMultipleSaver;
use Espo\Core\Job\JobSchedulerFactory;
use Espo\Core\Mail\Importer\AutoReplyDetector;
use Espo\Core\Mail\Importer\Data as ImporterData;
use Espo\Core\Mail\Importer\DefaultImporter;
use Espo\Core\Mail\Importer\DefaultParentFinder;
use Espo\Core\Mail\Importer\DuplicateFinder;
use Espo\Core\Mail\Importer\EmailSaver;
use Espo\Core\Mail\Importer\ParentFinder;
use Espo\Core\Mail\Message;
use Espo\Core\Mail\Parser;
use Espo\Core\Mail\ParserFactory;
use Espo\Core\Name\Field;
use Espo\Core\Notification\AssignmentNotificator;
use Espo\Core\Notification\AssignmentNotificatorFactory;
use Espo\Core\ORM\Entity as CoreEntity;
use Espo\Core\ORM\EntityManager;
use Espo\Core\ORM\Repository\Option\SaveOption;
use Espo\Core\Record\Deleted\DefaultRestorer;
use Espo\Core\Record\Deleted\RestorerFactory;
use Espo\Core\Utils\Config;
use Espo\Core\Utils\Metadata;
use Espo\Entities\Attachment;
use Espo\Entities\Email;
use Espo\Entities\EmailAddress;
use Espo\Entities\Pipeline;
use Espo\Entities\PipelineStage;
use Espo\Entities\User;
use Espo\Modules\Crm\Entities\Account;
use Espo\Modules\Crm\Entities\Contact;
use Espo\ORM\BaseEntity;
use Espo\ORM\Defs;
use Espo\ORM\Defs\EntityDefs;
use Espo\ORM\Entity;
use Espo\ORM\EntityCollection;
use Espo\ORM\Locker\Locker;
use Espo\ORM\Name\Attribute;
use Espo\ORM\Query\Select;
use Espo\ORM\Repository\RDBRelation;
use Espo\ORM\Repository\RDBRelationSelectBuilder;
use Espo\ORM\Repository\RDBRepository;
use Espo\ORM\Repository\RDBSelectBuilder;
use Espo\ORM\TransactionManager;
use Espo\ORM\Value\ValueAccessorFactory;
use Espo\Repositories\Email as EmailRepository;
use Espo\Repositories\EmailAddress as EmailAddressRepository;
use Espo\Tools\Email\GroupFolderApplier;
use Espo\Tools\Pipeline\CacheClearer as PipelineCacheClearer;
use Espo\Tools\Pipeline\MoveService as PipelineMoveService;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionProperty;
use RuntimeException;

/**
 * Wave #216 TDD regressions:
 * 1. BUG-19 (QA [10:36] root cause):
 *    - DefaultRestorer::restoreRelatedLink() must honor relation metadata orderBy/order + id ASC.
 *    - Pipeline\DeletedRestorer + PipelineStage\DeletedRestorer cascade restore must defer
 *      intermediate per-stage reOrder() so 0-based [0..5] stages keep exact original orders
 *      even if returned out of order, while still invoking reOrder() once when a real anomaly exists.
 * 2. QA [11:02] remaining Wave #214 red-team items:
 *    - Repositories\Email::fillAccount(): enforce Email.account READ field ACL.
 *    - DefaultImporter: enforce Email.replied EDIT ACL in processInReplyTo(), enforce Attachment CREATE &
 *      Email.attachments EDIT ACL, stamp importing user as createdById on parsed attachments, and clean up
 *      remaining unsaved inline attachments if processAttachmentSave() fails mid-loop.
 *    - DefaultParentFinder::getByAddressForAcl(): stream Contact/Account/Lead via sth() and sort custom
 *      Person/Company candidates deterministically by ID.
 */
class Wave216Bug19AndImportEmlAuditTest extends TestCase
{
    public function testDefaultRestorerOrdersRelatedLinkByMetadataAndId(): void
    {
        $pipelineDefs = EntityDefs::fromRaw([
            'attributes' => [
                Attribute::ID => ['type' => Entity::ID],
                Attribute::DELETED => ['type' => Entity::BOOL],
                Field::MODIFIED_AT => ['type' => Entity::DATETIME],
            ],
            'relations' => [
                'stages' => [
                    'type' => Entity::HAS_MANY,
                    'entity' => PipelineStage::ENTITY_TYPE,
                    'foreign' => 'pipeline',
                    'cascadeRemoval' => true,
                    'orderBy' => PipelineStage::FIELD_ORDER,
                    'order' => 'asc',
                ],
            ],
        ], Pipeline::ENTITY_TYPE);

        $stageDefs = EntityDefs::fromRaw([
            'attributes' => [
                Attribute::ID => ['type' => Entity::ID],
                Attribute::DELETED => ['type' => Entity::BOOL],
                PipelineStage::FIELD_ORDER => ['type' => Entity::INT],
            ],
            'relations' => [
                'pipeline' => [
                    'type' => Entity::BELONGS_TO,
                    'entity' => Pipeline::ENTITY_TYPE,
                    'foreign' => 'stages',
                ],
            ],
        ], PipelineStage::ENTITY_TYPE);

        $defs = $this->createMock(Defs::class);
        $defs->method('getEntity')->with(Pipeline::ENTITY_TYPE)->willReturn($pipelineDefs);
        $defs->method('tryGetEntity')->willReturnCallback(
            static fn (string $t): ?EntityDefs => match ($t) {
                PipelineStage::ENTITY_TYPE => $stageDefs,
                Pipeline::ENTITY_TYPE => $pipelineDefs,
                default => null,
            }
        );

        $capturedSelect = null;
        $relSb = $this->createMock(RDBRelationSelectBuilder::class);
        $relSb->method('sth')->willReturnSelf();
        $relSb->method('where')->willReturnSelf();
        $relSb->method('find')->willReturn(new EntityCollection([], PipelineStage::ENTITY_TYPE));

        $rel = $this->createMock(RDBRelation::class);
        $rel->method('clone')->willReturnCallback(
            static function (Select $q) use (&$capturedSelect, $relSb): RDBRelationSelectBuilder {
                $capturedSelect = $q;

                return $relSb;
            }
        );

        $pipeRepo = $this->createMock(RDBRepository::class);
        $pipeRepo->expects($this->once())->method('restoreDeleted')->with('pipe-1');

        $tx = $this->createMock(TransactionManager::class);
        $tx->method('run')->willReturnCallback(static fn (Closure $fn) => $fn());

        $em = $this->createMock(EntityManager::class);
        $em->method('getTransactionManager')->willReturn($tx);
        $em->method('getRDBRepository')->with(Pipeline::ENTITY_TYPE)->willReturn($pipeRepo);
        $em->method('getDefs')->willReturn($defs);
        $em->method('getRelation')->willReturn($rel);

        $pipeline = new Pipeline(Pipeline::ENTITY_TYPE, [
            'attributes' => [
                Attribute::ID => ['type' => Entity::ID],
                Attribute::DELETED => ['type' => Entity::BOOL],
                Field::MODIFIED_AT => ['type' => Entity::DATETIME],
            ],
        ]);
        $pipeline->set([
            Attribute::ID => 'pipe-1',
            Attribute::DELETED => true,
            Field::MODIFIED_AT => '2026-12-14 10:00:00',
        ]);

        $restorer = new DefaultRestorer(
            $em,
            $this->createMock(Metadata::class),
            $this->createMock(RestorerFactory::class)
        );
        $restorer->restore($pipeline);

        $this->assertInstanceOf(Select::class, $capturedSelect);
        $orders = $capturedSelect->getOrder();
        $this->assertGreaterThanOrEqual(
            2,
            count($orders),
            'BUG-19: DefaultRestorer::restoreRelatedLink() must apply relation orderBy + deterministic id tie-breaker.'
        );
        $this->assertSame(PipelineStage::FIELD_ORDER, $orders[0]->getExpression()->getValue());
        $this->assertSame('ASC', $orders[0]->getDirection());
        $this->assertSame(Attribute::ID, $orders[1]->getExpression()->getValue());
    }

    public function testPipelineCascadeRestoreDefersStageReorderAndPreservesZeroBasedOrders(): void
    {
        $pipeDefs = [
            'attributes' => [
                Attribute::ID => ['type' => Entity::ID],
                Pipeline::FIELD_ORDER => ['type' => Entity::INT],
                Attribute::DELETED => ['type' => Entity::BOOL],
            ],
        ];
        $stageDefs = [
            'attributes' => [
                Attribute::ID => ['type' => Entity::ID],
                PipelineStage::ATTR_PIPELINE_ID => ['type' => Entity::FOREIGN_ID],
                PipelineStage::FIELD_ORDER => ['type' => Entity::INT],
                Attribute::DELETED => ['type' => Entity::BOOL],
            ],
        ];

        $pipelineRow = new Pipeline(Pipeline::ENTITY_TYPE, $pipeDefs);
        $pipelineRow->set([Attribute::ID => 'p-cascade', Pipeline::FIELD_ORDER => 0, Attribute::DELETED => true]);

        // Simulate 6 soft-deleted stages with 0-based orders [0..5] whose IDs are NOT ordered by `order`
        // (stage with order=3 comes FIRST in ID order, reproducing QA [10:36] BUG-19!).
        $stageRowsById = [];
        $idOrderPairs = [
            ['s-001', 3],
            ['s-002', 5],
            ['s-003', 1],
            ['s-004', 0],
            ['s-005', 4],
            ['s-006', 2],
        ];
        foreach ($idOrderPairs as [$id, $ord]) {
            $s = new PipelineStage(PipelineStage::ENTITY_TYPE, $stageDefs);
            $s->set([
                Attribute::ID => $id,
                PipelineStage::ATTR_PIPELINE_ID => 'p-cascade',
                PipelineStage::FIELD_ORDER => $ord,
                Attribute::DELETED => true,
            ]);
            $s->setAsFetched();
            $stageRowsById[$id] = $s;
        }

        $tx = $this->createMock(TransactionManager::class);
        $tx->method('getLevel')->willReturn(1);
        $tx->method('run')->willReturnCallback(static fn (Closure $fn) => $fn());
        $tx->method('addAfterCommitCallback');
        $tx->method('addAfterRollbackCallback');

        $pipeRepo = $this->createMock(RDBRepository::class);
        $pipeRepo->method('clone')->willReturnCallback(function () use ($pipelineRow): RDBSelectBuilder {
            $sb = $this->createMock(RDBSelectBuilder::class);
            $sb->method('find')->willReturn(new EntityCollection([clone $pipelineRow]));

            return $sb;
        });
        $pipeRepo->method('select')->willReturnCallback(function () use ($pipelineRow): RDBSelectBuilder {
            $sb = $this->createMock(RDBSelectBuilder::class);
            $sb->method('where')->willReturnSelf();
            $sb->method('forUpdate')->willReturnSelf();
            $sb->method('findOne')->willReturn($pipelineRow->get(Attribute::DELETED) ? null : clone $pipelineRow);

            return $sb;
        });

        $stageRepo = $this->createMock(RDBRepository::class);
        $stageRepo->method('clone')->willReturnCallback(
            function (Select $q) use (&$stageRowsById): RDBSelectBuilder {
                $withDeleted = (bool) ($q->getRaw()['withDeleted'] ?? false);
                $items = [];
                foreach ($stageRowsById as $row) {
                    if ($withDeleted || !$row->get(Attribute::DELETED)) {
                        $items[] = clone $row;
                    }
                }
                $sb = $this->createMock(RDBSelectBuilder::class);
                $sb->method('find')->willReturn(new EntityCollection($items));

                return $sb;
            }
        );

        $em = $this->createMock(EntityManager::class);
        $em->method('getTransactionManager')->willReturn($tx);
        $em->method('getRDBRepositoryByClass')->willReturnCallback(
            static fn (string $cls): RDBRepository => $cls === Pipeline::class ? $pipeRepo : $stageRepo
        );

        $reOrderCalls = 0;
        $moveService = $this->createMock(PipelineMoveService::class);
        $moveService->method('reOrder')->willReturnCallback(
            static function () use (&$reOrderCalls): void {
                $reOrderCalls++;
            }
        );

        $stageDefaultRestorer = $this->createMock(DefaultRestorer::class);
        $stageDefaultRestorer->method('restore')->willReturnCallback(
            static function (Entity $e) use (&$stageRowsById): void {
                $stageRowsById[$e->getId()]->set(Attribute::DELETED, false);
            }
        );

        $stageRestorer = new PipelineStageDeletedRestorer(
            $stageDefaultRestorer,
            $this->createMock(PipelineCacheClearer::class),
            $moveService
        );
        $stageRestorer->setEntityManager($em);

        // Pipeline's DefaultRestorer marks pipeline active and cascades to stages in scrambled ID order.
        $pipeDefaultRestorer = $this->createMock(DefaultRestorer::class);
        $pipeDefaultRestorer->method('restore')->willReturnCallback(
            static function (Entity $e) use ($pipelineRow, &$stageRowsById, $stageRestorer): void {
                $pipelineRow->set(Attribute::DELETED, false);
                foreach ($stageRowsById as $stage) {
                    $stageRestorer->restore(clone $stage);
                }
            }
        );

        $pipelineRestorer = new PipelineDeletedRestorer(
            $pipeDefaultRestorer,
            $this->createMock(PipelineCacheClearer::class),
            $moveService
        );
        $pipelineRestorer->setEntityManager($em);

        $pipelineRestorer->restore(clone $pipelineRow);

        $this->assertSame(
            0,
            $reOrderCalls,
            'BUG-19: Restoring a Pipeline whose 6 stages form valid [0..5] must NOT trigger intermediate or final reOrder()!'
        );
        foreach ($idOrderPairs as [$id, $expectedOrder]) {
            $this->assertSame($expectedOrder, $stageRowsById[$id]->get(PipelineStage::FIELD_ORDER));
            $this->assertFalse((bool) $stageRowsById[$id]->get(Attribute::DELETED));
        }
    }

    public function testQa214RemainingFieldAclAttachmentCleanupAndParentFinderStreaming(): void
    {
        $etProp = new ReflectionProperty(BaseEntity::class, 'entityType');

        // 1. QA [11:02] HIGH-1: Repositories\Email::fillAccount() must check Email.account READ field ACL!
        $account = $this->createMock(Account::class);
        $account->method('getId')->willReturn('acc-1');
        $etProp->setValue($account, Account::ENTITY_TYPE);

        $accRepo = $this->createMock(RDBRepository::class);
        $accRepo->method('getById')->with('acc-1')->willReturn($account);

        $emAcc = $this->createMock(EntityManager::class);
        $emAcc->method('getRDBRepositoryByClass')->with(Account::class)->willReturn($accRepo);

        $emailForAcc = $this->createMock(Email::class);
        $emailForAcc->method('isNew')->willReturn(true);
        $emailForAcc->method('getParent')->willReturn($account);
        $emailForAcc->expects($this->never())->method('setAccount');

        $aclHideEmailAccount = $this->createMock(Acl::class);
        $aclHideEmailAccount->method('checkEntityRead')->willReturn(true);
        $aclHideEmailAccount->method('checkScope')->willReturn(true);
        $aclHideEmailAccount->method('checkField')->willReturnCallback(
            static fn (string $scope, string $field, string $action): bool =>
                !($scope === Email::ENTITY_TYPE && $field === 'account' && $action === Table::ACTION_READ)
        );

        $refEmailRepo = new ReflectionClass(EmailRepository::class);
        /** @var EmailRepository $emailRepoInst */
        $emailRepoInst = $refEmailRepo->newInstanceWithoutConstructor();
        $refEmailRepo->getProperty('entityManager')->setValue($emailRepoInst, $emAcc);
        $emailRepoInst->fillAccount($emailForAcc, true, $aclHideEmailAccount);

        // 2. QA [11:02] MEDIUM-2: DefaultImporter::processInReplyTo() must enforce Email.replied EDIT ACL!
        $repliedEmail = $this->createMock(Email::class);
        $repliedEmail->method('getId')->willReturn('replied-1');

        $repliedSb = $this->createMock(RDBSelectBuilder::class);
        $repliedSb->method('findOne')->willReturn($repliedEmail);
        $emailRepoReply = $this->createMock(RDBRepository::class);
        $emailRepoReply->method('where')->willReturn($repliedSb);

        $emReply = $this->createMock(EntityManager::class);
        $emReply->method('getRDBRepositoryByClass')->with(Email::class)->willReturn($emailRepoReply);

        $parserReply = $this->createMock(Parser::class);
        $parserReply->method('hasHeader')->with($this->anything(), 'in-Reply-To')->willReturn(true);
        $parserReply->method('getHeader')->with($this->anything(), 'in-Reply-To')->willReturn('<orig@example.com>');

        $notificatorFactory = $this->createMock(AssignmentNotificatorFactory::class);
        $notificatorFactory->method('createByClass')->willReturn($this->createMock(AssignmentNotificator::class));

        $importerReply = new DefaultImporter(
            $emReply,
            $this->createMock(Config::class),
            $notificatorFactory,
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

        $aclNoRepliedEdit = $this->createMock(Acl::class);
        $aclNoRepliedEdit->method('checkEntityRead')->willReturn(true);
        $aclNoRepliedEdit->method('checkField')->willReturnCallback(
            static fn (string $scope, string $field, string $action): bool =>
                !($scope === Email::ENTITY_TYPE && $field === 'replied' && $action === Table::ACTION_EDIT)
        );

        $userMock = $this->createMock(User::class);
        $userMock->method('getId')->willReturn('u-1');

        $mInReplyTo = (new ReflectionClass(DefaultImporter::class))->getMethod('processInReplyTo');
        $mInReplyTo->invoke($importerReply, $parserReply, $this->createMock(Message::class), $targetEmail, $userMock, $aclNoRepliedEdit);

        // 3. QA [11:02] MEDIUM-3:
        //    a) processAttachmentSave() failing on attachment #1 must clean up remaining unlinked inline attachments (#1, #2)
        //       AND pass SaveOption::CREATED_BY_ID when $importingUser is provided!
        $att1 = $this->createMock(Attachment::class);
        $att1->method('hasId')->willReturn(true);
        $att1->method('getId')->willReturn('inl-1');
        $att2 = $this->createMock(Attachment::class);
        $att2->method('hasId')->willReturn(true);
        $att2->method('getId')->willReturn('inl-2');

        $savedOptions = [];
        $removedInlineIds = [];
        $emAttSave = $this->createMock(EntityManager::class);
        $emAttSave->method('saveEntity')->willReturnCallback(
            static function (Entity $e, array $opts = []) use (&$savedOptions): void {
                $savedOptions[$e->getId()] = $opts;
                if ($e->getId() === 'inl-1') {
                    throw new RuntimeException('Simulated attachment save failure');
                }
            }
        );
        $emAttSave->method('removeEntity')->willReturnCallback(
            static function (Entity $e) use (&$removedInlineIds): void {
                $removedInlineIds[] = $e->getId();
            }
        );

        $importerAttSave = new DefaultImporter(
            $emAttSave,
            $this->createMock(Config::class),
            $notificatorFactory,
            $this->createMock(ParserFactory::class),
            $this->createMock(LinkMultipleSaver::class),
            $this->createMock(DuplicateFinder::class),
            $this->createMock(JobSchedulerFactory::class),
            $this->createMock(ParentFinder::class),
            $this->createMock(AutoReplyDetector::class),
            $this->createMock(EmailSaver::class),
            $this->createMock(GroupFolderApplier::class),
        );

        $emEmail = new Email(Email::ENTITY_TYPE, ['attributes' => [Attribute::ID => ['type' => Entity::ID], Field::NAME => ['type' => Entity::VARCHAR]]]);
        $emEmail->set([Attribute::ID => 'email-final-1', Field::NAME => 'Subject']);

        $mAttSave = (new ReflectionClass(DefaultImporter::class))->getMethod('processAttachmentSave');
        $attSaveThrew = false;
        try {
            $mAttSave->invoke($importerAttSave, [$att1, $att2], $emEmail, $userMock);
        } catch (RuntimeException) {
            $attSaveThrew = true;
        }

        $this->assertTrue($attSaveThrew);
        $this->assertSame(
            'u-1',
            $savedOptions['inl-1'][SaveOption::CREATED_BY_ID] ?? null,
            'QA [11:02] MEDIUM-3: Inline attachments saved during user EML import must carry SaveOption::CREATED_BY_ID.'
        );
        $this->assertSame(
            ['inl-1', 'inl-2'],
            $removedInlineIds,
            'QA [11:02] MEDIUM-3: Remaining unsaved inline attachments must be cleaned up when processAttachmentSave() fails.'
        );

        // 4. QA [11:02] MEDIUM-4 / Wave #220 MEDIUM-4: DefaultParentFinder::getByAddressForAcl() must use
        //    bounded chunked limit()->find() (avoiding open sth() cursor overlapping nested queries) AND
        //    sort custom Person/Company candidates deterministically by ID!
        $emailDefs = EntityDefs::fromRaw([
            'fields' => [
                Field::PARENT => [
                    'type' => 'linkParent',
                    'entityList' => [Contact::ENTITY_TYPE, 'Partner'],
                ],
            ],
        ], Email::ENTITY_TYPE);
        $defsMock = $this->createMock(Defs::class);
        $defsMock->method('getEntity')->with(Email::ENTITY_TYPE)->willReturn($emailDefs);

        $limitCalled = false;
        $contactSb = $this->createMock(RDBSelectBuilder::class);
        $contactSb->method('order')->willReturnSelf();
        $contactSb->method('limit')->willReturnCallback(static function () use (&$limitCalled, $contactSb): RDBSelectBuilder {
            $limitCalled = true;

            return $contactSb;
        });
        $contactSb->expects($this->never())->method('sth');
        $contactSb->method('find')->willReturn(new EntityCollection([]));

        $contactRepo = $this->createMock(RDBRepository::class);
        $contactRepo->method('where')->willReturn($contactSb);

        $partnerB = new CoreEntity('Partner', ['attributes' => [Attribute::ID => ['type' => Entity::ID]]]);
        $partnerB->set(Attribute::ID, 'partner-b');
        $partnerA = new CoreEntity('Partner', ['attributes' => [Attribute::ID => ['type' => Entity::ID]]]);
        $partnerA->set(Attribute::ID, 'partner-a');

        $eaEntity = $this->createMock(EmailAddress::class);
        $eaEntity->method('getId')->willReturn('ea-1');

        $eaRepo = $this->createMock(EmailAddressRepository::class);
        $eaRepo->method('getByAddress')->with('p@example.com')->willReturn($eaEntity);
        // Deliberately return unsorted [partner-b, partner-a]:
        $eaRepo->method('getEntityListByAddressId')->willReturn([$partnerB, $partnerA]);

        $emFinder = $this->createMock(EntityManager::class);
        $emFinder->method('getDefs')->willReturn($defsMock);
        $emFinder->method('getRDBRepositoryByClass')->willReturn($contactRepo);
        $emFinder->method('getRepository')->with(EmailAddress::ENTITY_TYPE)->willReturn($eaRepo);

        $metaFinder = $this->createMock(Metadata::class);
        $metaFinder->method('get')->willReturnCallback(
            static fn (array $path): mixed => $path === ['scopes', 'Partner', 'type'] ? 'Company' : null
        );

        $aclAll = $this->createMock(Acl::class);
        $aclAll->method('checkScope')->willReturn(true);
        $aclAll->method('checkField')->willReturn(true);
        $aclAll->method('checkEntityRead')->willReturn(true);

        $aclMgr = $this->createMock(AclManager::class);
        $aclMgr->method('createUserAcl')->with($userMock)->willReturn($aclAll);

        $finder = new DefaultParentFinder($emFinder, $this->createMock(Config::class), $metaFinder);
        $finder->setAclManager($aclMgr);

        $msgEmpty = $this->createMock(Message::class);
        $msgEmpty->method('getHeader')->willReturn(null);

        $emailIncoming = $this->createMock(Email::class);
        $emailIncoming->method('getReplied')->willReturn(null);
        $emailIncoming->method('getFromAddress')->willReturn('p@example.com');
        $emailIncoming->method('getReplyToAddressList')->willReturn([]);
        $emailIncoming->method('getToAddressList')->willReturn([]);

        $found = $finder->findForUser($emailIncoming, $msgEmpty, $userMock);

        $this->assertTrue($limitCalled, 'getByAddressForAcl() must use bounded chunked limit()->find() instead of unbounded find().');
        $this->assertNotNull($found);
        $this->assertSame(
            'partner-a',
            $found->getId(),
            'QA [11:02] MEDIUM-4: Custom Person/Company candidate list must be sorted deterministically by ID.'
        );
    }

    public function testDefaultImporterCleansUpAttachmentsOnPreLockFailureAndBeingImportedDuplicate(): void
    {
        $inlineAtt = $this->createMock(Attachment::class);
        $inlineAtt->method('hasId')->willReturn(true);
        $inlineAtt->method('getId')->willReturn('inl-prelock-1');

        $regularAtt = $this->createMock(Attachment::class);
        $regularAtt->method('hasId')->willReturn(true);
        $regularAtt->method('getId')->willReturn('reg-prelock-1');

        $emailDefs = [
            'attributes' => [
                Attribute::ID => ['type' => Entity::ID],
                Field::NAME => ['type' => Entity::VARCHAR],
                'status' => ['type' => Entity::VARCHAR],
                'isHtml' => ['type' => Entity::BOOL],
                'isBeingImported' => ['type' => Entity::BOOL],
                'isImported' => ['type' => Entity::BOOL],
                'isAutoReply' => ['type' => Entity::BOOL],
                'messageId' => ['type' => Entity::VARCHAR],
                'dateSent' => ['type' => Entity::DATETIME],
                'body' => ['type' => Entity::TEXT],
                'teamsIds' => ['type' => Entity::JSON_ARRAY],
                'usersIds' => ['type' => Entity::JSON_ARRAY],
                'attachmentsIds' => ['type' => Entity::JSON_ARRAY],
                'addressNameMap' => ['type' => Entity::JSON_OBJECT],
            ],
            'relations' => [
                Field::TEAMS => ['type' => Entity::MANY_MANY],
                'users' => ['type' => Entity::MANY_MANY],
            ],
        ];

        $userMock = $this->createMock(User::class);
        $userMock->method('getId')->willReturn('u-1');
        $aclMock = $this->createMock(Acl::class);
        $aclMock->method('checkScope')->willReturn(true);
        $aclMock->method('checkField')->willReturn(true);
        $aclMgr = $this->createMock(AclManager::class);
        $aclMgr->method('createUserAcl')->with($userMock)->willReturn($aclMock);

        // 1. R1 Blocker #1: Exception during stampRegularAttachmentsCreatedBy() must clean up BOTH inline and regular attachments!
        $removedIds = [];
        $email1 = new Email(Email::ENTITY_TYPE, $emailDefs, null, $this->createMock(ValueAccessorFactory::class));
        $email1->set(['teamsIds' => [], 'usersIds' => [], 'attachmentsIds' => ['reg-prelock-1']]);

        $emailRepo1 = $this->createMock(RDBRepository::class);
        $emailRepo1->method('getNew')->willReturn($email1);

        $em1 = $this->createMock(EntityManager::class);
        $em1->method('getRDBRepositoryByClass')->with(Email::class)->willReturn($emailRepo1);
        $em1->method('getEntityById')->with(Attachment::ENTITY_TYPE, 'reg-prelock-1')->willReturn($regularAtt);
        $em1->method('saveEntity')->willThrowException(new RuntimeException('Simulated stamp DB error'));
        $em1->method('removeEntity')->willReturnCallback(
            static function (Entity $e) use (&$removedIds): void {
                $removedIds[] = $e->getId();
            }
        );

        $parser1 = $this->createMock(Parser::class);
        $parser1->method('hasHeader')->willReturn(false);
        $parser1->method('getAddressData')->willReturn(null);
        $parser1->method('getAddressList')->willReturn([]);
        $parser1->method('getAddressNameMap')->willReturn((object) []);
        $parser1->method('getInlineAttachmentList')->willReturn([$inlineAtt]);
        $parserFactory1 = $this->createMock(ParserFactory::class);
        $parserFactory1->method('create')->willReturn($parser1);

        $notificatorFactory = $this->createMock(AssignmentNotificatorFactory::class);
        $notificatorFactory->method('createByClass')->willReturn($this->createMock(AssignmentNotificator::class));

        $importer1 = new DefaultImporter(
            $em1,
            $this->createMock(Config::class),
            $notificatorFactory,
            $parserFactory1,
            $this->createMock(LinkMultipleSaver::class),
            $this->createMock(DuplicateFinder::class),
            $this->createMock(JobSchedulerFactory::class),
            $this->createMock(ParentFinder::class),
            $this->createMock(AutoReplyDetector::class),
            $this->createMock(EmailSaver::class),
            $this->createMock(GroupFolderApplier::class),
        );
        $importer1->setAclManager($aclMgr);

        $threw = false;
        try {
            $importer1->import($this->createMock(Message::class), ImporterData::create()->withUser($userMock));
        } catch (RuntimeException) {
            $threw = true;
        }
        $this->assertTrue($threw);
        $this->assertEqualsCanonicalizing(
            ['inl-prelock-1', 'reg-prelock-1'],
            $removedIds,
            'R1 Blocker #1: Pre-lock failure inside stampRegularAttachmentsCreatedBy() must clean up all parsed attachments.'
        );

        // 2. R1 Blocker #2: STATUS_BEING_IMPORTED duplicate path must pass ACL to fillAccount() AND clean up parsed attachments!
        $removedIds2 = [];
        $fillAccountArgs = null;

        $email2 = new Email(Email::ENTITY_TYPE, $emailDefs, null, $this->createMock(ValueAccessorFactory::class));
        $email2->set(['teamsIds' => [], 'usersIds' => []]);

        $dupBeingImported = $this->createMock(Email::class);
        $dupBeingImported->method('getStatus')->willReturn(Email::STATUS_BEING_IMPORTED);
        $dupBeingImported->method('getTeams')->willReturn(\Espo\Core\Field\LinkMultiple::create());
        $dupBeingImported->method('getUsers')->willReturn(\Espo\Core\Field\LinkMultiple::create());
        $dupBeingImported->method('getAssignedUsers')->willReturn(\Espo\Core\Field\LinkMultiple::create());
        $dupBeingImported->method('getGroupFolder')->willReturn(null);
        $dupBeingImported->method('getParentType')->willReturn(null);

        $emailRepo2 = $this->createMock(EmailRepository::class);
        $emailRepo2->method('getNew')->willReturn($email2);
        $emailRepo2->method('fillAccount')->willReturnCallback(
            static function (Email $e, bool $enforce = false, ?Acl $acl = null) use (&$fillAccountArgs): void {
                $fillAccountArgs = [$enforce, $acl];
            }
        );

        $em2 = $this->createMock(EntityManager::class);
        $em2->method('getRDBRepositoryByClass')->with(Email::class)->willReturn($emailRepo2);
        $em2->method('removeEntity')->willReturnCallback(
            static function (Entity $e) use (&$removedIds2): void {
                $removedIds2[] = $e->getId();
            }
        );

        $dupFinder2 = $this->createMock(DuplicateFinder::class);
        $dupFinder2->method('find')->willReturn($dupBeingImported);

        $importer2 = new DefaultImporter(
            $em2,
            $this->createMock(Config::class),
            $notificatorFactory,
            $parserFactory1,
            $this->createMock(LinkMultipleSaver::class),
            $dupFinder2,
            $this->createMock(JobSchedulerFactory::class),
            $this->createMock(ParentFinder::class),
            $this->createMock(AutoReplyDetector::class),
            $this->createMock(EmailSaver::class),
            $this->createMock(GroupFolderApplier::class),
        );
        $importer2->setAclManager($aclMgr);

        $res = $importer2->import($this->createMock(Message::class), ImporterData::create()->withUser($userMock));
        $this->assertSame($dupBeingImported, $res);
        $this->assertSame(
            [true, $aclMock],
            $fillAccountArgs,
            'R1 Blocker #2: STATUS_BEING_IMPORTED duplicate branch must enforce importing user ACL in fillAccount().'
        );
        $this->assertSame(
            ['inl-prelock-1'],
            $removedIds2,
            'R1 Blocker #2: STATUS_BEING_IMPORTED duplicate branch must clean up unused parsed attachments.'
        );
    }
}
