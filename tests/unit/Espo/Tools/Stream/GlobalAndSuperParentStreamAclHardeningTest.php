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

use Espo\Core\Acl;
use Espo\Core\Acl\Table;
use Espo\Core\AclManager;
use Espo\Core\Record\Collection as RecordCollection;
use Espo\Core\Select\SearchParams;
use Espo\Core\Select\SelectBuilderFactory;
use Espo\Core\Select\Where\Scanner;
use Espo\Core\Utils\Acl\UserAclManagerProvider;
use Espo\Core\Utils\Metadata;
use Espo\Entities\Email;
use Espo\Entities\Note;
use Espo\Entities\User;
use Espo\ORM\CollectionFactory;
use Espo\ORM\Entity;
use Espo\ORM\EntityCollection;
use Espo\ORM\EntityManager;
use Espo\ORM\Query\Select;
use Espo\ORM\Query\SelectBuilder;
use Espo\ORM\QueryBuilder;
use Espo\ORM\QueryComposer\QueryComposerWrapper;
use Espo\ORM\Repository\RDBRepository;
use Espo\ORM\Repository\RDBSelectBuilder;
use Espo\ORM\SthCollection;
use Espo\Tools\Stream\GlobalRecordService;
use Espo\Tools\Stream\MassNotePreparator;
use Espo\Tools\Stream\NoteAccessControl;
use Espo\Tools\Stream\RecordService as StreamRecordService;
use Espo\Tools\Stream\RecordService\Helper as StreamHelper;
use Espo\Tools\Stream\RecordService\NoteHelper;
use Espo\Tools\Stream\RecordService\QueryHelper;
use PHPUnit\Framework\TestCase;

class GlobalAndSuperParentStreamAclHardeningTest extends TestCase
{
    /**
     * @param array<string, mixed> $extra
     */
    private function makeNote(string $id, string $type = Note::TYPE_POST, array $extra = []): Note
    {
        $note = $this->getMockBuilder(Note::class)
            ->setConstructorArgs([
                Note::ENTITY_TYPE,
                [
                    'attributes' => [
                        'id' => ['type' => Entity::ID],
                        'number' => ['type' => Entity::INT],
                        'type' => ['type' => Entity::VARCHAR],
                        'parentType' => ['type' => Entity::VARCHAR],
                        'parentId' => ['type' => Entity::FOREIGN_ID],
                        'relatedType' => ['type' => Entity::VARCHAR],
                        'relatedId' => ['type' => Entity::FOREIGN_ID],
                        'post' => ['type' => Entity::TEXT],
                        'data' => ['type' => Entity::JSON_OBJECT],
                        'isInternal' => ['type' => Entity::BOOL],
                    ],
                ],
            ])
            ->onlyMethods(['loadAdditionalFields'])
            ->getMock();

        $note->set(array_merge([
            'id' => $id,
            'type' => $type,
            'isInternal' => false,
            'data' => (object) [],
        ], $extra));
        $note->setAsFetched();

        return $note;
    }

    public function testGlobalRecordServiceEnforcesRelatedScopeAndRecordAclWithoutPoisoningParentCache(): void
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('u-1');
        $user->method('isPortal')->willReturn(false);
        $user->method('isApi')->willReturn(false);
        $user->method('getTeamIdList')->willReturn([]);

        $account = $this->createMock(Entity::class);
        $account->method('getId')->willReturn('acc-1');
        $account->method('getEntityType')->willReturn('Account');

        $forbiddenTask = $this->createMock(Entity::class);
        $forbiddenTask->method('getId')->willReturn('task-secret');
        $forbiddenTask->method('getEntityType')->willReturn('Task');

        // Sequence on the SAME allowed parent Account:
        // 1. Forbidden-related note arrives FIRST (must NOT poison parent Account into ignoreList!)
        // 2. Valid Account post arrives SECOND (must be kept and add Account to allowList)
        // 3. Forbidden Opportunity (READ=no) note on Account arrives THIRD (must NOT bypass via parent allowList!)
        // 4. EmailReceived note with Email READ=no arrives FOURTH (must be dropped!)
        $noteForbiddenTaskFirst = $this->makeNote('n-task-secret', Note::TYPE_CREATE_RELATED, [
            'number' => 104,
            'parentType' => 'Account',
            'parentId' => 'acc-1',
            'relatedType' => 'Task',
            'relatedId' => 'task-secret',
        ]);
        $noteValidPost = $this->makeNote('n-ok-post', Note::TYPE_POST, [
            'number' => 103,
            'parentType' => 'Account',
            'parentId' => 'acc-1',
            'post' => 'Hello account',
        ]);
        $noteForbiddenOppAfter = $this->makeNote('n-opp-secret', Note::TYPE_CREATE_RELATED, [
            'number' => 102,
            'parentType' => 'Account',
            'parentId' => 'acc-1',
            'relatedType' => 'Opportunity',
            'relatedId' => 'opp-1',
        ]);
        $noteForbiddenEmail = $this->makeNote('n-email-secret', Note::TYPE_EMAIL_RECEIVED, [
            'number' => 101,
            'parentType' => 'Account',
            'parentId' => 'acc-1',
            'relatedType' => Email::ENTITY_TYPE,
            'relatedId' => 'em-1',
        ]);

        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')->willReturnCallback(
            static function (string $scope, ?string $action = null): bool {
                if ($scope === GlobalRecordService::SCOPE_NAME) {
                    return true;
                }
                if ($scope === 'Account') {
                    return true;
                }
                if ($scope === 'Task') {
                    return $action === Table::ACTION_READ;
                }

                return false; // Opportunity & Email have READ=no
            }
        );
        $acl->method('tryCheck')->willReturnCallback(
            static fn (Entity $e, string $action): bool => $e->getId() === 'acc-1' &&
                in_array($action, [Table::ACTION_READ, Table::ACTION_STREAM], true)
        );

        $meta = $this->createMock(Metadata::class);
        $meta->method('get')->willReturnCallback(static function (mixed $key): mixed {
            if ($key === 'scopes') {
                return [
                    'Account' => ['entity' => true, 'object' => true, 'stream' => true],
                    'Opportunity' => ['entity' => true, 'object' => true, 'stream' => true],
                    'Task' => ['entity' => true, 'object' => true, 'stream' => true],
                    Email::ENTITY_TYPE => ['entity' => true, 'object' => true, 'stream' => false],
                ];
            }

            return null;
        });

        $capturedParentBuilders = [];
        $queryHelper = $this->createMock(QueryHelper::class);
        $queryHelper->method('buildBaseQueryBuilder')->willReturnCallback(
            static fn (): SelectBuilder => SelectBuilder::create()->from(Note::ENTITY_TYPE)
        );
        $queryHelper->method('getUserQuerySelect')->willReturn(['id', 'number', 'type', 'parentType', 'parentId', 'relatedType', 'relatedId']);
        $queryHelper->method('buildAccessQueries')->willReturnCallback(
            static function (User $u, SelectBuilder $baseBuilder, array &$queryList) use (&$capturedParentBuilders): void {
                $capturedParentBuilders[] = $baseBuilder->build();
                $queryList[] = $baseBuilder->build();
            }
        );
        $queryHelper->method('buildPostedToUserQuery')->willReturnCallback(static fn (User $u, SelectBuilder $b): Select => $b->build());
        $queryHelper->method('buildPostedByUserQuery')->willReturnCallback(static fn (User $u, SelectBuilder $b): Select => $b->build());

        $batchCalls = 0;
        $sthMock = $this->createMock(SthCollection::class);
        $sthMock->method('getIterator')->willReturnCallback(
            static function () use (&$batchCalls, $noteForbiddenTaskFirst, $noteValidPost, $noteForbiddenOppAfter, $noteForbiddenEmail): \ArrayIterator {
                $batchCalls++;

                return $batchCalls === 1
                    ? new \ArrayIterator([$noteForbiddenTaskFirst, $noteValidPost, $noteForbiddenOppAfter, $noteForbiddenEmail])
                    : new \ArrayIterator([]);
            }
        );

        $noteRepo = $this->createMock(RDBRepository::class);
        $noteRepo->method('findBySql')->willReturn($sthMock);

        $collFactory = $this->createMock(CollectionFactory::class);
        $collFactory->method('create')->willReturnCallback(
            static fn (?string $entityType, array $items): EntityCollection => new EntityCollection($items, Note::ENTITY_TYPE)
        );

        $composer = $this->createMock(QueryComposerWrapper::class);
        $composer->method('compose')->willReturn('SELECT 1');

        $em = $this->createMock(EntityManager::class);
        $em->method('hasRepository')->willReturn(true);
        $em->method('getRepository')->willReturn($noteRepo);
        $em->method('getEntityById')->willReturnCallback(static fn (string $t, string $id): ?Entity => match ("$t:$id") {
            'Account:acc-1' => $account,
            'Task:task-secret' => $forbiddenTask,
            default => null,
        });
        $em->method('getQueryBuilder')->willReturnCallback(static fn (): QueryBuilder => new QueryBuilder());
        $em->method('getQueryComposer')->willReturn($composer);
        $em->method('getRDBRepositoryByClass')->with(Note::class)->willReturn($noteRepo);
        $em->method('getCollectionFactory')->willReturn($collFactory);

        $svc = new GlobalRecordService(
            $acl,
            $user,
            $meta,
            $em,
            $queryHelper,
            $this->createMock(NoteAccessControl::class),
            $this->createMock(NoteHelper::class),
            $this->createMock(MassNotePreparator::class),
        );

        $res = $svc->find(SearchParams::create()->withMaxSize(10));
        $keptIds = array_map(static fn (Note $n): string => $n->getId(), [...$res->getCollection()]);

        $this->assertSame(
            ['n-ok-post'],
            $keptIds,
            'GlobalRecordService must drop forbidden relatedTask/Opportunity/Email notes without poisoning parent Account allow/ignore caches.'
        );

        $this->assertNotEmpty($capturedParentBuilders);
        $sqlWhereJson = (string) json_encode($capturedParentBuilders[0]->getRaw()['whereClause'] ?? []);
        $this->assertStringContainsString('"relatedType!=":["Opportunity","Email"]', $sqlWhereJson, 'GlobalRecordService SQL must exclude READ=no relatedType scopes.');
        $this->assertStringContainsString('"type!=":["EmailReceived","EmailSent"]', $sqlWhereJson, 'GlobalRecordService SQL must exclude EmailReceived/EmailSent when Email READ=no.');
    }

    public function testGlobalRecordServiceDropsUnreadableOrMissingEmailNotesWithoutRelatedLinkWhenEmailReadIsOwn(): void
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('u-1');
        $user->method('isPortal')->willReturn(false);
        $user->method('isApi')->willReturn(false);
        $user->method('getTeamIdList')->willReturn([]);

        $account = $this->createMock(Entity::class);
        $account->method('getId')->willReturn('acc-1');
        $account->method('getEntityType')->willReturn('Account');

        $readableEmail = $this->createMock(Entity::class);
        $readableEmail->method('getId')->willReturn('em-ok');
        $readableEmail->method('getEntityType')->willReturn(Email::ENTITY_TYPE);

        $secretEmail = $this->createMock(Entity::class);
        $secretEmail->method('getId')->willReturn('em-secret');
        $secretEmail->method('getEntityType')->willReturn(Email::ENTITY_TYPE);

        // Legacy/malformed EmailReceived/EmailSent notes with relatedType=null, relatedId=null (emailId only in data)
        $noteOkEmail = $this->makeNote('n-email-ok', Note::TYPE_EMAIL_RECEIVED, [
            'number' => 204,
            'parentType' => 'Account',
            'parentId' => 'acc-1',
            'data' => (object) ['emailId' => 'em-ok'],
        ]);
        $noteSecretEmail = $this->makeNote('n-email-secret', Note::TYPE_EMAIL_RECEIVED, [
            'number' => 203,
            'parentType' => 'Account',
            'parentId' => 'acc-1',
            'data' => (object) ['emailId' => 'em-secret'],
        ]);
        $noteMissingEmail = $this->makeNote('n-email-missing', Note::TYPE_EMAIL_SENT, [
            'number' => 202,
            'parentType' => 'Account',
            'parentId' => 'acc-1',
            'data' => (object) ['emailId' => 'em-deleted'],
        ]);
        $noteNoEmailId = $this->makeNote('n-email-noid', Note::TYPE_EMAIL_RECEIVED, [
            'number' => 201,
            'parentType' => 'Account',
            'parentId' => 'acc-1',
            'data' => (object) [],
        ]);

        // Email READ=own (< LEVEL_ALL): em-ok allowed, em-secret denied, missing/absent fail-closed!
        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')->willReturn(true);
        $acl->method('getLevel')->willReturnCallback(
            static fn (string $scope, string $action): string => $scope === Email::ENTITY_TYPE ? Table::LEVEL_OWN : Table::LEVEL_ALL
        );
        $acl->method('tryCheck')->willReturnCallback(
            static fn (Entity $e, string $action): bool => in_array($e->getId(), ['acc-1', 'em-ok'], true) &&
                in_array($action, [Table::ACTION_READ, Table::ACTION_STREAM], true)
        );

        $meta = $this->createMock(Metadata::class);
        $meta->method('get')->willReturnCallback(static fn (mixed $k): mixed => $k === 'scopes' ? [
            'Account' => ['entity' => true, 'object' => true, 'stream' => true],
            Email::ENTITY_TYPE => ['entity' => true, 'object' => true, 'stream' => false],
        ] : null);

        $queryHelper = $this->createMock(QueryHelper::class);
        $queryHelper->method('buildBaseQueryBuilder')->willReturnCallback(static fn (): SelectBuilder => SelectBuilder::create()->from(Note::ENTITY_TYPE));
        $queryHelper->method('getUserQuerySelect')->willReturn(['id', 'number', 'type', 'parentType', 'parentId', 'relatedType', 'relatedId', 'data']);
        $queryHelper->method('buildAccessQueries')->willReturnCallback(static function (User $u, SelectBuilder $b, array &$q): void {
            $q[] = $b->build();
        });
        $queryHelper->method('buildPostedToUserQuery')->willReturnCallback(static fn (User $u, SelectBuilder $b): Select => $b->build());
        $queryHelper->method('buildPostedByUserQuery')->willReturnCallback(static fn (User $u, SelectBuilder $b): Select => $b->build());

        $batchCalls = 0;
        $sthMock = $this->createMock(SthCollection::class);
        $sthMock->method('getIterator')->willReturnCallback(
            static function () use (&$batchCalls, $noteOkEmail, $noteSecretEmail, $noteMissingEmail, $noteNoEmailId): \ArrayIterator {
                $batchCalls++;

                return $batchCalls === 1
                    ? new \ArrayIterator([$noteOkEmail, $noteSecretEmail, $noteMissingEmail, $noteNoEmailId])
                    : new \ArrayIterator([]);
            }
        );

        $noteRepo = $this->createMock(RDBRepository::class);
        $noteRepo->method('findBySql')->willReturn($sthMock);

        $collFactory = $this->createMock(CollectionFactory::class);
        $collFactory->method('create')->willReturnCallback(
            static fn (?string $t, array $items): EntityCollection => new EntityCollection($items, Note::ENTITY_TYPE)
        );

        $composer = $this->createMock(QueryComposerWrapper::class);
        $composer->method('compose')->willReturn('SELECT 1');

        $em = $this->createMock(EntityManager::class);
        $em->method('hasRepository')->willReturn(true);
        $em->method('getRepository')->willReturn($noteRepo);
        $em->method('getEntityById')->willReturnCallback(static fn (string $t, string $id): ?Entity => match ("$t:$id") {
            'Account:acc-1' => $account,
            'Email:em-ok' => $readableEmail,
            'Email:em-secret' => $secretEmail,
            default => null,
        });
        $em->method('getQueryBuilder')->willReturnCallback(static fn (): QueryBuilder => new QueryBuilder());
        $em->method('getQueryComposer')->willReturn($composer);
        $em->method('getRDBRepositoryByClass')->with(Note::class)->willReturn($noteRepo);
        $em->method('getCollectionFactory')->willReturn($collFactory);

        $svc = new GlobalRecordService(
            $acl,
            $user,
            $meta,
            $em,
            $queryHelper,
            $this->createMock(NoteAccessControl::class),
            $this->createMock(NoteHelper::class),
            $this->createMock(MassNotePreparator::class),
        );

        $res = $svc->find(SearchParams::create()->withMaxSize(10));
        $keptIds = array_map(static fn (Note $n): string => $n->getId(), [...$res->getCollection()]);

        $this->assertSame(
            ['n-email-ok'],
            $keptIds,
            '#156 R1 B1: EmailReceived/EmailSent notes lacking relatedType/relatedId must enforce Email record ACL via data->emailId and fail closed when Email READ < LEVEL_ALL.'
        );
    }

    public function testGlobalRecordServiceReturnsHasMoreWhenIterationLimitReachedWithPartialPage(): void
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('u-1');
        $user->method('isPortal')->willReturn(false);
        $user->method('isApi')->willReturn(false);
        $user->method('getTeamIdList')->willReturn([]);

        $allowedAcc = $this->createMock(Entity::class);
        $allowedAcc->method('getId')->willReturn('acc-ok');
        $deniedAcc = $this->createMock(Entity::class);
        $deniedAcc->method('getId')->willReturn('acc-denied');

        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')->willReturn(true);
        $acl->method('tryCheck')->willReturnCallback(
            static fn (Entity $e, string $action): bool => $e->getId() === 'acc-ok' &&
                in_array($action, [Table::ACTION_READ, Table::ACTION_STREAM], true)
        );

        $meta = $this->createMock(Metadata::class);
        $meta->method('get')->willReturnCallback(static fn (mixed $k): mixed => $k === 'scopes'
            ? ['Account' => ['entity' => true, 'object' => true, 'stream' => true]]
            : null);

        $queryHelper = $this->createMock(QueryHelper::class);
        $queryHelper->method('buildBaseQueryBuilder')->willReturnCallback(static fn (): SelectBuilder => SelectBuilder::create()->from(Note::ENTITY_TYPE));
        $queryHelper->method('getUserQuerySelect')->willReturn(['id', 'number', 'type', 'parentType', 'parentId']);
        $queryHelper->method('buildAccessQueries')->willReturnCallback(static function (User $u, SelectBuilder $b, array &$q): void {
            $q[] = $b->build();
        });
        $queryHelper->method('buildPostedToUserQuery')->willReturnCallback(static fn (User $u, SelectBuilder $b): Select => $b->build());
        $queryHelper->method('buildPostedByUserQuery')->willReturnCallback(static fn (User $u, SelectBuilder $b): Select => $b->build());

        // 50 full batches of MIN_BATCH_SIZE (50): batch 1 has 1 allowed + 49 denied; batches 2..50 have 50 denied each.
        // Hitting ITERATION_LIMIT=50 with 1 kept item (< maxSize=5) MUST return TOTAL_HAS_MORE (-1)!
        $batchNum = 0;
        $noteRepo = $this->createMock(RDBRepository::class);
        $noteRepo->method('findBySql')->willReturnCallback(function () use (&$batchNum): SthCollection {
            $batchNum++;
            $base = 100000 - ($batchNum * 100);
            $items = [];
            for ($k = 0; $k < 50; $k++) {
                $isOk = ($batchNum === 1 && $k === 0);
                $items[] = $this->makeNote("n-$batchNum-$k", Note::TYPE_POST, [
                    'number' => $base - $k,
                    'parentType' => 'Account',
                    'parentId' => $isOk ? 'acc-ok' : "acc-denied-$batchNum-$k",
                ]);
            }
            $sth = $this->createMock(SthCollection::class);
            $sth->method('getIterator')->willReturn(new \ArrayIterator($items));

            return $sth;
        });

        $collFactory = $this->createMock(CollectionFactory::class);
        $collFactory->method('create')->willReturnCallback(
            static fn (?string $t, array $items): EntityCollection => new EntityCollection($items, Note::ENTITY_TYPE)
        );

        $composer = $this->createMock(QueryComposerWrapper::class);
        $composer->method('compose')->willReturn('SELECT 1');

        $em = $this->createMock(EntityManager::class);
        $em->method('hasRepository')->willReturn(true);
        $em->method('getRepository')->willReturn($noteRepo);
        $em->method('getEntityById')->willReturnCallback(
            static fn (string $t, string $id): Entity => $id === 'acc-ok' ? $allowedAcc : $deniedAcc
        );
        $em->method('getQueryBuilder')->willReturnCallback(static fn (): QueryBuilder => new QueryBuilder());
        $em->method('getQueryComposer')->willReturn($composer);
        $em->method('getRDBRepositoryByClass')->with(Note::class)->willReturn($noteRepo);
        $em->method('getCollectionFactory')->willReturn($collFactory);

        $svc = new GlobalRecordService(
            $acl,
            $user,
            $meta,
            $em,
            $queryHelper,
            $this->createMock(NoteAccessControl::class),
            $this->createMock(NoteHelper::class),
            $this->createMock(MassNotePreparator::class),
        );

        $res = $svc->find(SearchParams::create()->withMaxSize(5));
        $this->assertCount(1, [...$res->getCollection()]);
        $this->assertSame(
            RecordCollection::TOTAL_HAS_MORE,
            $res->getTotal(),
            'GlobalRecordService must return TOTAL_HAS_MORE when ITERATION_LIMIT is hit with a non-empty partial page.'
        );
    }

    public function testSuperParentStreamEnforcesActionStreamTeamOwnAndGuardsRelatedIdNotesAgainstRestrictedParent(): void
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('u-1');
        $user->method('isPortal')->willReturn(false);
        $user->method('getTeamIdList')->willReturn(['team-1']);

        $meta = $this->createMock(Metadata::class);
        $meta->method('get')->willReturn([
            'Account' => ['entity' => true, 'object' => true],
            'Case' => ['entity' => true, 'object' => true],
            'Opportunity' => ['entity' => true, 'object' => true],
            'Meeting' => ['entity' => true, 'object' => true],
        ]);

        // Case: READ=all, STREAM=own (strictest=own!); Opportunity: READ=own, STREAM=team (strictest=own, NOT in team!)
        // Meeting: READ=all, STREAM=all; Account: READ=all, STREAM=all.
        $aclMgr = $this->createMock(AclManager::class);
        $aclMgr->method('checkReadOnlyTeam')->willReturn(false);
        $aclMgr->method('checkReadOnlyOwn')->willReturnCallback(static fn (User $u, string $s): bool => $s === 'Opportunity');
        $aclMgr->method('getLevel')->willReturnCallback(static function (User $u, string $s, string $a): string {
            return match ("$s:$a") {
                'Case:read' => Table::LEVEL_ALL,
                'Case:stream' => Table::LEVEL_OWN,
                'Opportunity:read' => Table::LEVEL_OWN,
                'Opportunity:stream' => Table::LEVEL_TEAM,
                default => Table::LEVEL_ALL,
            };
        });

        $helper = new StreamHelper($meta, $aclMgr, $this->createMock(UserAclManagerProvider::class));

        // 1. Helper::getOnlyOwnEntityTypeList($user, forParent: true) must include Case (READ=all, STREAM=own) & Opportunity (READ=own, STREAM=team)
        //    and getOnlyTeamEntityTypeList($user, forParent: true) MUST NOT include Opportunity (no own->team downgrade!).
        $this->assertSame(['Case', 'Opportunity'], $helper->getOnlyOwnEntityTypeList($user, true));
        $this->assertSame([], $helper->getOnlyTeamEntityTypeList($user, true));

        // 2. Stream\RecordService::applyAccess() must guard relatedId!=null against restricted parentTypes (Case, Opportunity)
        //    AND restrict super-parent relatedId=null notes for Case even though Case READ=all!
        $account = $this->createMock(Entity::class);
        $account->method('getId')->willReturn('acc-1');
        $account->method('getEntityType')->willReturn('Account');

        $capturedSelects = [];
        $noteSb = $this->createMock(RDBSelectBuilder::class);
        $noteSb->method('find')->willReturn(new EntityCollection([], Note::ENTITY_TYPE));
        $noteSb->method('count')->willReturn(0);
        $noteRepo = $this->createMock(RDBRepository::class);
        $noteRepo->method('clone')->willReturnCallback(static function (Select $q) use (&$capturedSelects, $noteSb): RDBSelectBuilder {
            $capturedSelects[] = $q;

            return $noteSb;
        });

        $em = $this->createMock(EntityManager::class);
        $em->method('getEntityById')->with('Account', 'acc-1')->willReturn($account);
        $em->method('getRDBRepositoryByClass')->with(Note::class)->willReturn($noteRepo);

        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')->willReturn(true);
        $acl->method('checkEntity')->willReturn(true);

        $qh = new QueryHelper(
            $em,
            $this->createMock(SelectBuilderFactory::class),
            $aclMgr,
            $helper,
            new Scanner($em),
        );
        $qhMock = $this->createMock(QueryHelper::class);
        $qhMock->method('isValidRdbEntityType')->willReturn(true);
        $qhMock->method('buildBaseQueryBuilder')->willReturnCallback(static fn (): SelectBuilder => SelectBuilder::create()->from(Note::ENTITY_TYPE));

        $recSvc = new StreamRecordService(
            $em,
            $user,
            $acl,
            $this->createMock(NoteAccessControl::class),
            $helper,
            $qhMock,
            $this->createMock(NoteHelper::class),
            $this->createMock(MassNotePreparator::class),
            $this->createMock(SelectBuilderFactory::class),
        );

        $recSvc->find('Account', 'acc-1', SearchParams::create());
        $this->assertNotEmpty($capturedSelects);
        $recWhereJson = (string) json_encode($capturedSelects[0]->getRaw()['whereClause'] ?? []);
        $this->assertStringContainsString(
            '"parentType!=":["Case","Opportunity"]',
            $recWhereJson,
            'Stream RecordService::applyAccess() must exclude Case (READ=all, STREAM=own) from unrestricted super-parent branches.'
        );

        // 3. QueryHelper::buildAccessQueries(..., super: true) must ALSO guard relatedId!=null & relatedId=null against restricted parentTypes!
        $queryList = [];
        $qh->buildAccessQueries($user, SelectBuilder::create()->from(Note::ENTITY_TYPE), $queryList, super: true);
        $this->assertNotEmpty($queryList);
        $allBranchJson = (string) json_encode($queryList[0]->getRaw()['whereClause'] ?? []);
        // Branch 0 (allBuilder) has OR [relatedId!=null..., relatedId=null...]: BOTH must constrain parentType != ['Case','Opportunity']!
        $this->assertSame(
            2,
            substr_count($allBranchJson, '"parentType!=":["Case","Opportunity"]'),
            'QueryHelper::buildAccessQueries(super: true) must guard BOTH relatedId!=null and relatedId=null branches with parentType != restrictedParent.'
        );
    }
}
