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
use DateTimeImmutable;
use Espo\Classes\Acl\Note\AccessChecker as InternalNoteAccessChecker;
use Espo\Classes\AclPortal\Note\AccessChecker as PortalNoteAccessChecker;
use Espo\Classes\RecordHooks\Note\AssignmentCheck;
use Espo\Classes\RecordHooks\Note\BeforeCreate;
use Espo\Core\Acl;
use Espo\Core\Acl\DefaultAccessChecker as InternalDefaultAccessChecker;
use Espo\Core\Acl\ScopeData;
use Espo\Core\Acl\Table;
use Espo\Core\AclManager;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\FieldProcessing\ListLoadProcessor;
use Espo\Core\InjectableFactory;
use Espo\Core\Name\Field;
use Espo\Core\ORM\EntityManager;
use Espo\Core\Portal\Acl\DefaultAccessChecker as PortalDefaultAccessChecker;
use Espo\Core\Portal\AclManager as PortalAclManager;
use Espo\Core\Record\Output\FilterProvider;
use Espo\Core\Record\Select\ApplierClassNameListProvider;
use Espo\Core\Select\SearchParams;
use Espo\Core\Select\SelectBuilder as CoreSelectBuilder;
use Espo\Core\Select\SelectBuilderFactory;
use Espo\Core\Select\Where\Item as WhereItem;
use Espo\Core\Select\Where\Scanner;
use Espo\Core\Utils\Config;
use Espo\Core\Utils\Metadata;
use Espo\Entities\Email;
use Espo\Entities\Note;
use Espo\Entities\User;
use Espo\ORM\BaseEntity;
use Espo\ORM\DataLoader\Loader;
use Espo\ORM\Defs;
use Espo\ORM\Defs\EntityDefs;
use Espo\ORM\Entity;
use Espo\ORM\EntityCollection;
use Espo\ORM\Name\Attribute;
use Espo\ORM\Query\Select;
use Espo\ORM\Query\SelectBuilder;
use Espo\ORM\Repository\RDBRepository;
use Espo\ORM\Repository\RDBSelectBuilder;
use Espo\ORM\TransactionManager;
use Espo\Services\Note as NoteService;
use Espo\Tools\Stream\NoteUtil;
use Espo\Tools\Stream\RecordService\Helper as StreamHelper;
use Espo\Tools\Stream\RecordService\QueryHelper;
use PDO;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionProperty;

/**
 * Wave #221 TDD regression suite closing QA [13:45] Wave #219 red-team findings (2H / 2M / 1L):
 *
 * 1. HIGH-1: Services\Note & QueryHelper must reject where/orderBy on data & superParent*,
 *    and exclude Email-backed notes when Email.body is unreadable during post where/textFilter/orderBy.
 * 2. HIGH-2: AssignmentCheck must reject targetType=null/empty when users/teams/portals links
 *    (Ids or Columns) are supplied; BeforeCreate must clear target links on default:/parented notes.
 * 3. MEDIUM-3: Services\Note::find() must memoize checkEntityRead() for parented notes sharing the same
 *    parent/related/type/isInternal/emailId/creator tuple, and use keyset cursor pagination on number DESC.
 * 4. MEDIUM-4: Acl{,Portal}\Note\AccessChecker::checkEntityEdit() & checkEntityDelete() must hydrate
 *    partially-loaded Notes missing createdAt so edit/delete threshold periods cannot be bypassed.
 */
class Wave221NoteRedTeamClosureTest extends TestCase
{
    public function testHigh1NoteServiceEnforcesQueryHelperBlindOracleGuardsForDataSuperParentAndEmailBody(): void
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('u-1');
        $user->method('isSuperAdmin')->willReturn(false);
        $user->method('isEffectiveAdmin')->willReturn(false);
        $user->method('isPortal')->willReturn(false);

        $acl = $this->createMock(Acl::class);
        $acl->method('check')->with(Note::ENTITY_TYPE, Table::ACTION_READ)->willReturn(true);
        $acl->method('checkScope')->willReturnCallback(
            static fn (string $scope, ?string $action = null): bool => $scope === Email::ENTITY_TYPE
        );
        $acl->method('getLevel')->willReturn(Table::LEVEL_ALL);
        $acl->method('getScopeForbiddenFieldList')->willReturn([]);
        $acl->method('getScopeForbiddenAttributeList')->willReturn([]);
        $acl->method('getScopeForbiddenLinkList')->willReturn([]);
        // Email.body is read=no!
        $acl->method('checkField')->willReturnCallback(
            static fn (string $scope, string $field, string $action = Table::ACTION_READ): bool =>
                !($scope === Email::ENTITY_TYPE && $field === 'body')
        );
        $acl->method('checkEntityRead')->willReturn(true);

        $em = $this->createMock(EntityManager::class);
        $txManager = $this->createMock(TransactionManager::class);
        $txManager->method('getLevel')->willReturn(1);
        $em->method('getTransactionManager')->willReturn($txManager);

        $capturedQueries = [];
        $rdbSb = $this->createMock(RDBSelectBuilder::class);
        $rdbSb->method('find')->willReturn(new EntityCollection([], Note::ENTITY_TYPE));
        $noteRepo = $this->createMock(RDBRepository::class);
        $noteRepo->method('clone')->willReturnCallback(
            static function (Select $q) use (&$capturedQueries, $rdbSb): RDBSelectBuilder {
                $capturedQueries[] = $q;

                return $rdbSb;
            }
        );
        $em->method('getRDBRepository')->with(Note::ENTITY_TYPE)->willReturn($noteRepo);

        $queryHelper = new QueryHelper(
            $em,
            $this->createMock(SelectBuilderFactory::class),
            $this->createMock(AclManager::class),
            $this->createMock(StreamHelper::class),
            new Scanner($em),
        );
        $queryHelper->setAcl($acl);
        $queryHelper->setUser($user);

        $coreSelectBuilder = $this->createMock(CoreSelectBuilder::class);
        $coreSelectBuilder->method('from')->willReturnSelf();
        $coreSelectBuilder->method('withStrictAccessControl')->willReturnSelf();
        $coreSelectBuilder->method('withSearchParams')->willReturnSelf();
        $coreSelectBuilder->method('withAdditionalApplierClassNameList')->willReturnSelf();
        $coreSelectBuilder->method('buildQueryBuilder')->willReturnCallback(
            static fn (): SelectBuilder => SelectBuilder::create()->from(Note::ENTITY_TYPE)
        );
        $sbf = $this->createMock(SelectBuilderFactory::class);
        $sbf->method('create')->willReturn($coreSelectBuilder);

        $applierProvider = $this->createMock(ApplierClassNameListProvider::class);
        $applierProvider->method('get')->willReturn([]);

        $injectableFactory = $this->createMock(InjectableFactory::class);
        $injectableFactory->method('createWithBinding')->willReturnCallback(
            fn (string $class): object => match ($class) {
                SelectBuilderFactory::class => $sbf,
                ListLoadProcessor::class => $this->createMock(ListLoadProcessor::class),
                FilterProvider::class => $this->createMock(FilterProvider::class),
                QueryHelper::class => $queryHelper,
                default => throw new \LogicException("Unexpected class: $class"),
            }
        );
        $injectableFactory->method('create')->willReturn($applierProvider);

        $ref = new ReflectionClass(NoteService::class);
        /** @var NoteService $service */
        $service = $ref->newInstanceWithoutConstructor();
        $ref->getProperty('entityType')->setValue($service, Note::ENTITY_TYPE);
        $service->setEntityManager($em);
        $service->setUser($user);
        $service->setAcl($acl);
        $service->setMetadata($this->createMock(Metadata::class));
        $service->setInjectableFactory($injectableFactory);
        $service->setConfig($this->createMock(Config::class));

        // 1a. where on Note.data MUST throw Forbidden (blocks blind oracle on scrubbed audit fields).
        $caughtDataWhere = false;
        try {
            $service->find(SearchParams::create()->withWhere(WhereItem::fromRaw([
                'type' => 'contains',
                'attribute' => 'data',
                'value' => '"amount":73',
            ])));
        } catch (Forbidden) {
            $caughtDataWhere = true;
        }
        $this->assertTrue($caughtDataWhere, 'HIGH-1: Services\\Note::find() must reject where on Note.data with Forbidden.');

        // 1b. where on Note.superParentId MUST throw Forbidden (blocks Account ID enumeration when Account read=no).
        $caughtSuperParentWhere = false;
        try {
            $service->find(SearchParams::create()->withWhere(WhereItem::fromRaw([
                'type' => 'equals',
                'attribute' => 'superParentId',
                'value' => 'acc-secret-1',
            ])));
        } catch (Forbidden) {
            $caughtSuperParentWhere = true;
        }
        $this->assertTrue($caughtSuperParentWhere, 'HIGH-1: Services\\Note::find() must reject where on superParentId with Forbidden.');

        // 1c. orderBy=data, superParent*, createdBy*, and modifiedBy* MUST throw Forbidden for non-super-admins.
        foreach ([
            'data',
            'superParentId',
            'superParent',
            'createdBy',
            'createdById',
            'createdByName',
            'createdByGender',
            'modifiedBy',
            'modifiedById',
            'modifiedByName',
        ] as $forbiddenOrderBy) {
            $caughtOrder = false;
            try {
                $service->find(SearchParams::create()->withOrderBy($forbiddenOrderBy));
            } catch (Forbidden) {
                $caughtOrder = true;
            }
            $this->assertTrue($caughtOrder, "HIGH-1: Services\\Note::find() must reject orderBy='$forbiddenOrderBy' with Forbidden.");
        }

        // 1d. textFilter AND orderBy=post when Email.body is read=no MUST add email-note-type exclusion WHERE clause!
        foreach ([
            'textFilter' => SearchParams::create()->withTextFilter('confidential'),
            'orderBy=post' => SearchParams::create()->withOrderBy(Note::FIELD_POST),
        ] as $caseLabel => $sp) {
            $capturedQueries = [];
            $service->find($sp);
            $this->assertNotEmpty($capturedQueries);
            $whereJson = (string) json_encode($capturedQueries[0]->getWhere()?->getRaw());
            $this->assertStringContainsString(
                Note::TYPE_EMAIL_RECEIVED,
                $whereJson,
                "HIGH-1: Services\\Note::find() must exclude Email-backed note types when Email.body is unreadable during $caseLabel."
            );
        }
    }

    public function testHigh2NoteAssignmentCheckAndBeforeCreateBlockTargetLinksWithoutTargetType(): void
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('u-1');
        $user->method('isPortal')->willReturn(false);
        $user->method('isEffectiveAdmin')->willReturn(false);
        $user->method('getTeamIdList')->willReturn([]);

        $acl = $this->createMock(Acl::class);
        $acl->method('getPermissionLevel')->willReturn(Table::LEVEL_NO);

        $assignmentCheck = new AssignmentCheck($user, $acl, $this->createMock(EntityManager::class));

        $noteDefs = [
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'type' => ['type' => Entity::VARCHAR],
                'targetType' => ['type' => Entity::VARCHAR],
                'parentType' => ['type' => Entity::VARCHAR],
                'parentId' => ['type' => Entity::FOREIGN_ID],
                'post' => ['type' => Entity::TEXT],
                'isInternal' => ['type' => Entity::BOOL],
                'isPinned' => ['type' => Entity::BOOL],
                'isGlobal' => ['type' => Entity::BOOL],
                'usersIds' => ['type' => Entity::JSON_ARRAY],
                'usersNames' => ['type' => Entity::JSON_OBJECT],
                'usersColumns' => ['type' => Entity::JSON_OBJECT],
                'teamsIds' => ['type' => Entity::JSON_ARRAY],
                'teamsNames' => ['type' => Entity::JSON_OBJECT],
                'teamsColumns' => ['type' => Entity::JSON_OBJECT],
                'portalsIds' => ['type' => Entity::JSON_ARRAY],
                'portalsNames' => ['type' => Entity::JSON_OBJECT],
                'portalsColumns' => ['type' => Entity::JSON_OBJECT],
            ],
            'relations' => [],
        ];

        // 2a. targetType=null + portalsIds (or teamsIds/usersIds/portalsColumns) -> AssignmentCheck MUST throw Forbidden!
        foreach ([
            ['portalsIds' => ['portal-1']],
            ['teamsIds' => ['team-1']],
            ['usersIds' => ['user-2']],
            ['portalsColumns' => (object) ['portal-1' => (object) []]],
        ] as $injectedPayload) {
            $note = new Note(Note::ENTITY_TYPE, $noteDefs);
            $note->setMultiple(array_merge([
                'type' => Note::TYPE_POST,
                'parentType' => 'Case',
                'parentId' => 'case-1',
                'targetType' => null,
            ], $injectedPayload));

            $caught = false;
            try {
                $assignmentCheck->process($note);
            } catch (Forbidden) {
                $caught = true;
            }
            $this->assertTrue(
                $caught,
                'HIGH-2: AssignmentCheck must reject Note creation without targetType when target links are injected: ' . json_encode($injectedPayload)
            );
        }

        // 2b. BeforeCreate::process() must ALSO strip users/teams/portals Ids/Names/Columns on parented/targetless notes!
        $caseEntity = $this->createMock(Entity::class);
        $rdbRepo = $this->createMock(RDBRepository::class);
        $defs = $this->createMock(Defs::class);
        $defs->method('hasEntity')->with('Case')->willReturn(true);
        $defs->method('getEntity')->with('Case')->willReturn(EntityDefs::fromRaw([], 'Case'));
        $em = $this->createMock(EntityManager::class);
        $em->method('hasRepository')->with('Case')->willReturn(true);
        $em->method('getRepository')->with('Case')->willReturn($rdbRepo);
        $em->method('getDefs')->willReturn($defs);
        $em->method('getEntityById')->with('Case', 'case-1')->willReturn($caseEntity);

        $aclParentOk = $this->createMock(Acl::class);
        $aclParentOk->method('check')->with($caseEntity, Table::ACTION_READ)->willReturn(true);

        $beforeCreate = new BeforeCreate(
            $em,
            $aclParentOk,
            $user,
            $this->createMock(NoteUtil::class),
            $this->createMock(Metadata::class),
        );

        $parentedNote = new Note(Note::ENTITY_TYPE, $noteDefs);
        $parentedNote->setMultiple([
            'type' => Note::TYPE_POST,
            'parentType' => 'Case',
            'parentId' => 'case-1',
            'targetType' => null,
            'usersIds' => ['u-victim'],
            'teamsIds' => ['t-victim'],
            'portalsIds' => ['p-victim'],
            'portalsColumns' => (object) ['p-victim' => (object) []],
        ]);
        $beforeCreate->process($parentedNote);

        $this->assertNull($parentedNote->get('usersIds'), 'HIGH-2: BeforeCreate must clear usersIds when targetType is null/parented.');
        $this->assertNull($parentedNote->get('teamsIds'), 'HIGH-2: BeforeCreate must clear teamsIds when targetType is null/parented.');
        $this->assertNull($parentedNote->get('portalsIds'), 'HIGH-2: BeforeCreate must clear portalsIds when targetType is null/parented.');
        $this->assertNull($parentedNote->get('portalsColumns'), 'HIGH-2: BeforeCreate must clear portalsColumns when targetType is null/parented.');
    }

    public function testMedium3NoteServiceMemoizesParentedReadAclAndUsesKeysetPaginationOnNumberOrder(): void
    {
        $etProp = new ReflectionProperty(BaseEntity::class, 'entityType');
        $makeParentedNote = function (string $id, int $number, string $parentId) use ($etProp): Note {
            $n = $this->createMock(Note::class);
            $n->method('hasId')->willReturn(true);
            $n->method('getId')->willReturn($id);
            $n->method('getType')->willReturn(Note::TYPE_POST);
            $n->method('getParentType')->willReturn('Case');
            $n->method('getParentId')->willReturn($parentId);
            $n->method('getRelatedType')->willReturn(null);
            $n->method('getRelatedId')->willReturn(null);
            $n->method('isInternal')->willReturn(false);
            $n->method('getData')->willReturn((object) []);
            $n->method('getCreatedById')->willReturn('u-1');
            $n->method('get')->willReturnCallback(static fn (string $k): mixed => $k === 'number' ? $number : null);
            $etProp->setValue($n, Note::ENTITY_TYPE);

            return $n;
        };

        // 3 notes sharing identical parent 'case-same' -> checkEntityRead() should be called ONCE (not 3x)!
        $n1 = $makeParentedNote('n-1', 100, 'case-same');
        $n2 = $makeParentedNote('n-2', 99, 'case-same');
        $n3 = $makeParentedNote('n-3', 98, 'case-same');

        // Build 200 items in batch 1 (numbers 100..4, last item n-200 has number=4) + 1 item in batch 2
        // to verify keyset cursor (offset=0 on batch 2, WHERE number < 4 OR (number = 4 AND id > 'n-200'))!
        $batch1 = [$n1, $n2, $n3];
        for ($i = 4; $i <= 200; $i++) {
            $batch1[] = $makeParentedNote('n-' . $i, 204 - $i, 'case-same');
        }
        $batch2 = [$makeParentedNote('n-201', 3, 'case-other')];

        $capturedBatchQueries = [];
        $batchIndex = 0;
        $noteRepo = $this->createMock(RDBRepository::class);
        $noteRepo->method('clone')->willReturnCallback(
            function (Select $q) use (&$capturedBatchQueries, &$batchIndex, $batch1, $batch2): RDBSelectBuilder {
                $capturedBatchQueries[] = $q;
                $sb = $this->createMock(RDBSelectBuilder::class);
                $sb->method('find')->willReturn(
                    new EntityCollection($batchIndex === 0 ? $batch1 : $batch2, Note::ENTITY_TYPE)
                );
                $batchIndex++;

                return $sb;
            }
        );

        $txManager = $this->createMock(TransactionManager::class);
        $txManager->method('getLevel')->willReturn(1);

        $em = $this->createMock(EntityManager::class);
        $em->method('getRDBRepository')->with(Note::ENTITY_TYPE)->willReturn($noteRepo);
        $em->method('getTransactionManager')->willReturn($txManager);

        $coreSelectBuilder = $this->createMock(CoreSelectBuilder::class);
        $coreSelectBuilder->method('from')->willReturnSelf();
        $coreSelectBuilder->method('withStrictAccessControl')->willReturnSelf();
        $coreSelectBuilder->method('withSearchParams')->willReturnSelf();
        $coreSelectBuilder->method('withAdditionalApplierClassNameList')->willReturnSelf();
        $coreSelectBuilder->method('buildQueryBuilder')->willReturn(
            SelectBuilder::create()->from(Note::ENTITY_TYPE)->order('number', 'DESC')->order('id', 'ASC')
        );
        $sbf = $this->createMock(SelectBuilderFactory::class);
        $sbf->method('create')->willReturn($coreSelectBuilder);

        $queryHelper = $this->createMock(QueryHelper::class);
        $applierProvider = $this->createMock(ApplierClassNameListProvider::class);
        $applierProvider->method('get')->willReturn([]);

        $injectableFactory = $this->createMock(InjectableFactory::class);
        $injectableFactory->method('createWithBinding')->willReturnCallback(
            fn (string $class): object => match ($class) {
                SelectBuilderFactory::class => $sbf,
                ListLoadProcessor::class => $this->createMock(ListLoadProcessor::class),
                FilterProvider::class => $this->createMock(FilterProvider::class),
                QueryHelper::class => $queryHelper,
                default => throw new \LogicException("Unexpected class: $class"),
            }
        );
        $injectableFactory->method('create')->willReturn($applierProvider);

        $checkCalls = 0;
        $acl = $this->createMock(Acl::class);
        $acl->method('check')->with(Note::ENTITY_TYPE, Table::ACTION_READ)->willReturn(true);
        $acl->method('getScopeForbiddenAttributeList')->willReturn([]);
        $acl->method('checkEntityRead')->willReturnCallback(
            static function (Entity $e) use (&$checkCalls): bool {
                $checkCalls++;

                return $e instanceof Note && $e->getParentId() === 'case-same';
            }
        );

        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('u-1');
        $user->method('isSuperAdmin')->willReturn(false);
        $user->method('isEffectiveAdmin')->willReturn(false);
        $user->method('isPortal')->willReturn(false);

        $ref = new ReflectionClass(NoteService::class);
        /** @var NoteService $service */
        $service = $ref->newInstanceWithoutConstructor();
        $ref->getProperty('entityType')->setValue($service, Note::ENTITY_TYPE);
        $service->setEntityManager($em);
        $service->setUser($user);
        $service->setAcl($acl);
        $service->setMetadata($this->createMock(Metadata::class));
        $service->setInjectableFactory($injectableFactory);
        $service->setConfig($this->createMock(Config::class));

        $result = $service->find(SearchParams::create()->withMaxSize(5));

        $this->assertSame(200, $result->getTotal());
        $this->assertSame(
            2,
            $checkCalls,
            'MEDIUM-3: checkEntityRead() must be memoized across parented notes sharing the same parent tuple (2 distinct parents => 2 checks, not 201).'
        );
        $this->assertCount(2, $capturedBatchQueries);
        $this->assertSame(
            0,
            $capturedBatchQueries[1]->getOffset(),
            'MEDIUM-3: Batch 2 on default number DESC order must use keyset cursor (offset=0) instead of O(N^2) OFFSET.'
        );
        $batch2Where = $capturedBatchQueries[1]->getWhere()?->getRaw();
        $batch2WhereJson = (string) json_encode($batch2Where);
        $this->assertStringContainsString('"number<":4', $batch2WhereJson, 'MEDIUM-3: Batch 2 keyset cursor must filter number < 4.');
        $this->assertStringContainsString('"id>":"n-200"', $batch2WhereJson, 'MEDIUM-3: Batch 2 keyset cursor must tie-break on id > n-200.');
    }

    public function testMedium4NoteAccessCheckersHydratePartialNoteCreatedAtBeforeEditAndDeleteThresholds(): void
    {
        $noteDefs = [
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'type' => ['type' => Entity::VARCHAR],
                'parentId' => ['type' => Entity::FOREIGN_ID],
                'parentType' => ['type' => Entity::VARCHAR],
                'relatedId' => ['type' => Entity::FOREIGN_ID],
                'relatedType' => ['type' => Entity::VARCHAR],
                'createdById' => ['type' => Entity::FOREIGN_ID],
                'createdAt' => ['type' => Entity::DATETIME],
                'isInternal' => ['type' => Entity::BOOL],
                'targetType' => ['type' => Entity::VARCHAR],
                'isGlobal' => ['type' => Entity::BOOL],
                'data' => ['type' => Entity::JSON_OBJECT],
            ],
            'relations' => [],
        ];
        $noopLoader = new class () implements Loader {
            public function load(Entity $entity, array $clearedMap): void {}
        };

        $expiredCreatedAt = (new DateTimeImmutable('-60 days'))->format('Y-m-d H:i:s');
        $freshCreatedAt = (new DateTimeImmutable('-10 minutes'))->format('Y-m-d H:i:s');

        $makeFullNote = static function (string $id, string $ownerId, string $createdAt) use ($noteDefs, $noopLoader): Note {
            $n = new Note(Note::ENTITY_TYPE, $noteDefs, null, null, null, $noopLoader);
            $n->setMultiple([
                'id' => $id,
                'type' => Note::TYPE_POST,
                'parentType' => 'Case',
                'parentId' => 'case-1',
                'relatedType' => null,
                'relatedId' => null,
                'createdById' => $ownerId,
                'createdAt' => $createdAt,
                'isInternal' => false,
                'targetType' => null,
                'isGlobal' => false,
                'data' => (object) [],
            ]);
            $n->setAsFetched();

            return $n;
        };

        $makePartialWithoutCreatedAt = static function (string $id, string $ownerId) use ($noteDefs, $noopLoader): Note {
            $n = new Note(Note::ENTITY_TYPE, $noteDefs, null, null, null, $noopLoader);
            $n->setMultiple([
                'id' => $id,
                'type' => Note::TYPE_POST,
                'parentType' => 'Case',
                'parentId' => 'case-1',
                'relatedType' => null,
                'relatedId' => null,
                'createdById' => $ownerId,
                'isInternal' => false,
                'targetType' => null,
                'isGlobal' => false,
                'data' => (object) [],
            ]);
            $n->setAsFetched();
            $n->setAsPartiallyLoaded();

            return $n;
        };

        $fullExpiredInternal = $makeFullNote('note-exp-int', 'u-reg', $expiredCreatedAt);
        $partialExpiredInternal = $makePartialWithoutCreatedAt('note-exp-int', 'u-reg');

        $fullFreshInternal = $makeFullNote('note-fresh-int', 'u-reg', $freshCreatedAt);
        $partialFreshInternal = $makePartialWithoutCreatedAt('note-fresh-int', 'u-reg');

        $fullExpiredPortal = $makeFullNote('note-exp-portal', 'u-portal', $expiredCreatedAt);
        $partialExpiredPortal = $makePartialWithoutCreatedAt('note-exp-portal', 'u-portal');

        $fullFreshPortal = $makeFullNote('note-fresh-portal', 'u-portal', $freshCreatedAt);
        $partialFreshPortal = $makePartialWithoutCreatedAt('note-fresh-portal', 'u-portal');

        $caseEntity = $this->createMock(Entity::class);
        $rdbRepo = $this->createMock(RDBRepository::class);
        $defs = $this->createMock(Defs::class);
        $defs->method('hasEntity')->willReturnCallback(static fn (string $t): bool => $t === 'Case');
        $defs->method('getEntity')->willReturn(EntityDefs::fromRaw([], 'Case'));

        $em = $this->createMock(EntityManager::class);
        $em->method('hasRepository')->willReturnCallback(static fn (string $t): bool => $t === 'Case');
        $em->method('getRepository')->willReturn($rdbRepo);
        $em->method('getDefs')->willReturn($defs);
        $em->method('getEntityById')->willReturnCallback(
            static fn (string $type, string $id): ?Entity => match ([$type, $id]) {
                ['Case', 'case-1'] => $caseEntity,
                [Note::ENTITY_TYPE, 'note-exp-int'] => $fullExpiredInternal,
                [Note::ENTITY_TYPE, 'note-fresh-int'] => $fullFreshInternal,
                [Note::ENTITY_TYPE, 'note-exp-portal'] => $fullExpiredPortal,
                [Note::ENTITY_TYPE, 'note-fresh-portal'] => $fullFreshPortal,
                default => null,
            }
        );

        $config = $this->createMock(Config::class);
        $config->method('get')->willReturnCallback(
            static fn (string $key, mixed $default = null): mixed => $default
        );

        $scopeData = ScopeData::fromRaw((object) [
            'read' => Table::LEVEL_OWN,
            'edit' => Table::LEVEL_OWN,
            'delete' => Table::LEVEL_OWN,
        ]);

        // Internal checker
        $regUser = $this->createMock(User::class);
        $regUser->method('getId')->willReturn('u-reg');
        $regUser->method('isEffectiveAdmin')->willReturn(false);
        $regUser->method('isSuperAdmin')->willReturn(false);
        $regUser->method('isPortal')->willReturn(false);

        $intDefault = $this->createMock(InternalDefaultAccessChecker::class);
        $intDefault->method('checkEntityEdit')->willReturn(true);
        $intDefault->method('checkEntityDelete')->willReturn(true);
        $intAclMgr = $this->createMock(AclManager::class);
        $intAclMgr->method('checkOwnershipOwn')->willReturn(true);
        $intAclMgr->method('tryCheck')->willReturn(true);

        $intChecker = new InternalNoteAccessChecker($intDefault, $intAclMgr, $em, $config);

        $this->assertFalse(
            $intChecker->checkEntityEdit($regUser, $partialExpiredInternal, $scopeData),
            'MEDIUM-4 (internal): Partial Note missing createdAt must hydrate and reject expired edit (>7 days).'
        );
        $this->assertFalse(
            $intChecker->checkEntityDelete($regUser, $partialExpiredInternal, $scopeData),
            'MEDIUM-4 (internal): Partial Note missing createdAt must hydrate and reject expired delete (>1 month).'
        );
        $this->assertTrue(
            $intChecker->checkEntityEdit($regUser, $partialFreshInternal, $scopeData),
            'MEDIUM-4 (internal positive): Fresh partial Note must remain editable.'
        );
        $this->assertTrue(
            $intChecker->checkEntityDelete($regUser, $partialFreshInternal, $scopeData),
            'MEDIUM-4 (internal positive): Fresh partial Note must remain deletable.'
        );

        // Portal checker
        $portalUser = $this->createMock(User::class);
        $portalUser->method('getId')->willReturn('u-portal');
        $portalUser->method('isEffectiveAdmin')->willReturn(false);
        $portalUser->method('isSuperAdmin')->willReturn(false);
        $portalUser->method('isPortal')->willReturn(true);

        $portalDefault = $this->createMock(PortalDefaultAccessChecker::class);
        $portalDefault->method('checkEntityEdit')->willReturn(true);
        $portalDefault->method('checkEntityDelete')->willReturn(true);
        $portalAclMgr = $this->createMock(PortalAclManager::class);
        $portalAclMgr->method('checkOwnershipOwn')->willReturn(true);
        $portalAclMgr->method('tryCheck')->willReturn(true);

        $portalChecker = new PortalNoteAccessChecker($portalDefault, $portalAclMgr, $em, $config);

        $this->assertFalse(
            $portalChecker->checkEntityEdit($portalUser, $partialExpiredPortal, $scopeData),
            'MEDIUM-4 (portal): Partial Note missing createdAt must hydrate and reject expired edit (>7 days).'
        );
        $this->assertFalse(
            $portalChecker->checkEntityDelete($portalUser, $partialExpiredPortal, $scopeData),
            'MEDIUM-4 (portal): Partial Note missing createdAt must hydrate and reject expired delete (>1 month).'
        );
        $this->assertTrue(
            $portalChecker->checkEntityEdit($portalUser, $partialFreshPortal, $scopeData),
            'MEDIUM-4 (portal positive): Fresh partial Note must remain editable.'
        );
        $this->assertTrue(
            $portalChecker->checkEntityDelete($portalUser, $partialFreshPortal, $scopeData),
            'MEDIUM-4 (portal positive): Fresh partial Note must remain deletable.'
        );
    }
}
