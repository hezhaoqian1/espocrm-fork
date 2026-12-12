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

namespace tests\unit\Espo\Tools\Notification;

use Espo\Core\Acl;
use Espo\Core\Acl\Table;
use Espo\Core\AclManager;
use Espo\Core\Field\Link;
use Espo\Core\Field\LinkParent;
use Espo\Core\Record\Collection as RecordCollection;
use Espo\Core\Select\SearchParams;
use Espo\Core\Select\SelectBuilder as CoreSelectBuilder;
use Espo\Core\Select\SelectBuilderFactory;
use Espo\Core\Utils\Config;
use Espo\Core\Utils\Metadata;
use Espo\Entities\Email;
use Espo\Entities\Note;
use Espo\Entities\Notification;
use Espo\Entities\Preferences;
use Espo\Entities\User;
use Espo\ORM\CollectionFactory;
use Espo\ORM\Entity;
use Espo\ORM\EntityCollection;
use Espo\ORM\EntityManager;
use Espo\ORM\Query\Select;
use Espo\ORM\Query\SelectBuilder;
use Espo\ORM\Query\Union;
use Espo\ORM\Query\UnionBuilder;
use Espo\ORM\QueryBuilder;
use Espo\ORM\QueryComposer\QueryComposerWrapper;
use Espo\ORM\Executor\QueryExecutor;
use Espo\ORM\Repository\RDBRepository;
use Espo\ORM\Repository\RDBSelectBuilder;
use Espo\ORM\SthCollection;
use Espo\Tools\Notification\RecordService;
use Espo\Tools\Stream\NoteAccessControl;
use Espo\Tools\User\PreferencesProvider;
use PDO;
use PDOStatement;
use PHPUnit\Framework\TestCase;

class Wave166NotificationAudit3To6HardeningTest extends TestCase
{
    /**
     * @param array<string, mixed> $extra
     */
    private function makeNotification(string $id, ?string $type, array $extra = []): Notification
    {
        $n = $this->getMockBuilder(Notification::class)
            ->setConstructorArgs([
                Notification::ENTITY_TYPE,
                [
                    'attributes' => [
                        'id' => ['type' => Entity::ID],
                        'number' => ['type' => Entity::INT],
                        'type' => ['type' => Entity::VARCHAR],
                        'groupType' => ['type' => Entity::VARCHAR],
                        'userId' => ['type' => Entity::FOREIGN_ID],
                        'read' => ['type' => Entity::BOOL],
                        'relatedType' => ['type' => Entity::VARCHAR],
                        'relatedId' => ['type' => Entity::FOREIGN_ID],
                        'relatedName' => ['type' => Entity::VARCHAR],
                        'relatedParentType' => ['type' => Entity::VARCHAR],
                        'relatedParentId' => ['type' => Entity::FOREIGN_ID],
                        'createdById' => ['type' => Entity::FOREIGN_ID],
                        'createdByName' => ['type' => Entity::VARCHAR],
                        'data' => ['type' => Entity::JSON_OBJECT],
                        'noteData' => ['type' => Entity::JSON_OBJECT, 'notStorable' => true],
                    ],
                ],
            ])
            ->onlyMethods(['getRelated', 'getRelatedParent', 'getCreatedBy'])
            ->getMock();

        $n->set(array_merge([
            'id' => $id,
            'number' => 10,
            'type' => $type,
            'userId' => 'u-viewer',
            'read' => false,
            'data' => (object) [],
        ], $extra));
        $n->setAsFetched();

        $relType = $extra['relatedType'] ?? null;
        $relId = $extra['relatedId'] ?? null;
        $n->method('getRelated')->willReturn(
            is_string($relType) && is_string($relId) ? LinkParent::create($relType, $relId) : null
        );
        $relPType = $extra['relatedParentType'] ?? null;
        $relPId = $extra['relatedParentId'] ?? null;
        $n->method('getRelatedParent')->willReturn(
            is_string($relPType) && is_string($relPId) ? LinkParent::create($relPType, $relPId) : null
        );
        $createdById = $extra['createdById'] ?? null;
        $n->method('getCreatedBy')->willReturn(
            is_string($createdById) ? Link::create($createdById) : null
        );

        return $n;
    }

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
                        'type' => ['type' => Entity::VARCHAR],
                        'parentType' => ['type' => Entity::VARCHAR],
                        'parentId' => ['type' => Entity::FOREIGN_ID],
                        'relatedType' => ['type' => Entity::VARCHAR],
                        'relatedId' => ['type' => Entity::FOREIGN_ID],
                        'isInternal' => ['type' => Entity::BOOL],
                        'data' => ['type' => Entity::JSON_OBJECT],
                    ],
                ],
            ])
            ->onlyMethods(['loadAdditionalFields', 'loadParentNameField', 'loadLinkMultipleField'])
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

    private function createSelectBuilderFactoryCapturingParams(array &$capturedSearchParams): SelectBuilderFactory
    {
        $sbf = $this->createMock(SelectBuilderFactory::class);
        $sbf->method('create')->willReturnCallback(function () use (&$capturedSearchParams): CoreSelectBuilder {
            $csb = $this->createMock(CoreSelectBuilder::class);
            $from = Notification::ENTITY_TYPE;
            $sp = null;

            $csb->method('from')->willReturnCallback(static function (string $e) use (&$from, $csb): CoreSelectBuilder {
                $from = $e;

                return $csb;
            });
            $csb->method('forUser')->willReturnSelf();
            $csb->method('withAccessControlFilter')->willReturnSelf();
            $csb->method('withComplexExpressionsForbidden')->willReturnSelf();
            $csb->method('withSearchParams')->willReturnCallback(
                static function (SearchParams $params) use (&$sp, &$capturedSearchParams, &$from, $csb): CoreSelectBuilder {
                    $sp = $params;
                    $capturedSearchParams[] = ['from' => $from, 'offset' => $params->getOffset(), 'maxSize' => $params->getMaxSize()];

                    return $csb;
                }
            );
            $csb->method('buildQueryBuilder')->willReturnCallback(static function () use (&$from, &$sp): SelectBuilder {
                $sb = SelectBuilder::create()->from($from);
                if ($sp instanceof SearchParams && ($sp->getOffset() !== null || $sp->getMaxSize() !== null)) {
                    $sb->limit($sp->getOffset(), $sp->getMaxSize());
                }

                return $sb;
            });

            return $csb;
        });

        return $sbf;
    }

    public function testAuditFinding3GroupingUnionStripsInnerBranchOffsetAndPreservesHasMoreOnOffsetSlice(): void
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('u-viewer');
        $user->method('isPortal')->willReturn(false);

        $prefs = $this->createMock(Preferences::class);
        $prefs->method('get')->willReturnCallback(static fn (string $k): mixed => $k === 'notificationGrouping' ? true : null);
        $prefsProvider = $this->createMock(PreferencesProvider::class);
        $prefsProvider->method('tryGet')->willReturn($prefs);

        $capturedSearchParams = [];
        $sbf = $this->createSelectBuilderFactoryCapturingParams($capturedSearchParams);

        /** @var ?Union $capturedUnion */
        $capturedUnion = null;

        // Simulate 3 raw rows on an offset page (limit = 2 -> $rawHasMore = true) that are ALL ACL-dropped (Account READ=no).
        $rawRows = [
            ['id' => 'n-1', 'number' => 30, 'type' => Notification::TYPE_ASSIGN, 'relatedType' => 'Account', 'relatedId' => 'acc-1'],
            ['id' => 'n-2', 'number' => 29, 'type' => Notification::TYPE_ASSIGN, 'relatedType' => 'Account', 'relatedId' => 'acc-2'],
            ['id' => 'n-3', 'number' => 28, 'type' => Notification::TYPE_ASSIGN, 'relatedType' => 'Account', 'relatedId' => 'acc-3'],
        ];
        $rowIdx = 0;

        $stmt = $this->createMock(PDOStatement::class);
        $stmt->method('fetch')->willReturnCallback(static function () use ($rawRows, &$rowIdx): mixed {
            if ($rowIdx >= count($rawRows)) {
                return false;
            }

            return $rawRows[$rowIdx++];
        });
        $stmt->method('fetchAll')->willReturn([]);

        $qe = $this->createMock(QueryExecutor::class);
        $qe->method('execute')->willReturnCallback(static function ($q) use (&$capturedUnion, $stmt): PDOStatement {
            if ($q instanceof Union) {
                $capturedUnion = $q;
            }

            return $stmt;
        });

        $notifRepo = $this->createMock(RDBRepository::class);
        $notifRepo->method('getNew')->willReturnCallback(fn (): Notification => $this->makeNotification('tmp', Notification::TYPE_ASSIGN));

        $colFactory = $this->createMock(CollectionFactory::class);
        $colFactory->method('create')->willReturnCallback(static fn (): EntityCollection => new EntityCollection([], Notification::ENTITY_TYPE));

        $qb = $this->createMock(QueryBuilder::class);
        $qb->method('union')->willReturnCallback(static fn (): UnionBuilder => UnionBuilder::create());
        $qb->method('select')->willReturnCallback(static fn (): SelectBuilder => SelectBuilder::create());

        $em = $this->createMock(EntityManager::class);
        $em->method('getQueryBuilder')->willReturn($qb);
        $em->method('getRDBRepositoryByClass')->willReturn($notifRepo);
        $em->method('getCollectionFactory')->willReturn($colFactory);
        $em->method('getQueryExecutor')->willReturn($qe);

        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')->willReturnCallback(static fn (string $s): bool => $s !== 'Account');
        $acl->method('getLevel')->willReturn(Table::LEVEL_ALL);

        $meta = $this->createMock(Metadata::class);
        $meta->method('get')->willReturn([]);

        $config = $this->createMock(Config::class);
        $config->method('get')->willReturn(false);

        $svc = new RecordService(
            $em,
            $acl,
            $meta,
            $this->createMock(NoteAccessControl::class),
            $sbf,
            $config,
            $prefsProvider,
        );

        $result = $svc->get($user, SearchParams::fromRaw(['offset' => 20, 'maxSize' => 2]));

        $this->assertNotNull($capturedUnion);
        $this->assertCount(3, $capturedSearchParams, 'Grouping union must configure all 3 branches.');

        foreach ($capturedSearchParams as $branchIdx => $cfg) {
            $this->assertNull(
                $cfg['offset'],
                "Audit #3: Union branch #$branchIdx MUST strip inner offset (only outer UnionBuilder applies offset)."
            );
            $this->assertSame(
                23,
                $cfg['maxSize'],
                "Audit #3: Union branch #$branchIdx MUST expand maxSize to offset + limit + 1 (20 + 2 + 1 = 23)."
            );
        }

        $unionRaw = $capturedUnion->getRaw();
        $this->assertSame(20, $unionRaw['offset'] ?? null, 'Outer Union must apply offset=20.');
        $this->assertSame(3, $unionRaw['limit'] ?? null, 'Outer Union must apply limit=maxSize+1=3.');

        $this->assertSame(
            RecordCollection::TOTAL_HAS_MORE,
            $result->getTotal(),
            'Audit #3: Offset slice where all rows were ACL-dropped but $rawHasMore=true MUST return TOTAL_HAS_MORE (not truncate page 3+).'
        );
    }

    public function testAuditFinding4UserParameterResolvesTargetUserAclInsteadOfAmbientAdminAcl(): void
    {
        $adminUser = $this->createMock(User::class);
        $adminUser->method('getId')->willReturn('1');
        $adminUser->method('isSuperAdmin')->willReturn(true);
        $adminUser->method('isEffectiveAdmin')->willReturn(true);

        $restrictedUser = $this->createMock(User::class);
        $restrictedUser->method('getId')->willReturn('u-restricted');
        $restrictedUser->method('isSuperAdmin')->willReturn(false);
        $restrictedUser->method('isEffectiveAdmin')->willReturn(false);
        $restrictedUser->method('isPortal')->willReturn(false);

        // Ambient DI $this->acl belongs to Admin (grants everything!).
        $ambientAdminAcl = $this->createMock(Acl::class);
        $ambientAdminAcl->method('checkScope')->willReturn(true);
        $ambientAdminAcl->method('checkAdmin')->willReturn(true);
        $ambientAdminAcl->method('getLevel')->willReturn(Table::LEVEL_ALL);
        $ambientAdminAcl->method('tryCheck')->willReturn(true);
        $ambientAdminAcl->method('getScopeForbiddenFieldList')->willReturn([]);
        $ambientAdminAcl->method('getScopeForbiddenAttributeList')->willReturn([]);
        $ambientAdminAcl->method('getScopeForbiddenLinkList')->willReturn([]);
        $ambientAdminAcl->method('checkField')->willReturn(true);

        // Target user's ACL denies Account READ!
        $targetUserAcl = $this->createMock(Acl::class);
        $targetUserAcl->method('checkScope')->willReturnCallback(static fn (string $s): bool => $s !== 'Account');
        $targetUserAcl->method('checkAdmin')->willReturn(false);
        $targetUserAcl->method('getLevel')->willReturnCallback(
            static fn (string $s): string => $s === 'Account' ? Table::LEVEL_NO : Table::LEVEL_ALL
        );
        $targetUserAcl->method('tryCheck')->willReturn(false);

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('createUserAcl')->with($restrictedUser)->willReturn($targetUserAcl);

        $account = $this->createMock(Entity::class);
        $account->method('getId')->willReturn('acc-1');

        $rdbRepo = $this->createMock(RDBRepository::class);
        $em = $this->createMock(EntityManager::class);
        $em->method('hasRepository')->willReturn(true);
        $em->method('getRepository')->willReturn($rdbRepo);
        $em->method('getEntityById')->willReturnCallback(static fn (string $t, string $id): ?Entity => $t === 'Account' && $id === 'acc-1' ? $account : null);

        $svc = new RecordService(
            $em,
            $ambientAdminAcl,
            $this->createMock(Metadata::class),
            $this->createMock(NoteAccessControl::class),
            $this->createMock(SelectBuilderFactory::class),
            $this->createMock(Config::class),
            $this->createMock(PreferencesProvider::class),
        );
        $svc->setUser($adminUser);

        $this->assertInstanceOf(
            \Espo\Core\Di\AclManagerAware::class,
            $svc,
            'Audit #4: Notification\RecordService must implement Di\AclManagerAware to resolve target $user ACL.'
        );
        $svc->setAclManager($aclManager);

        $notif = $this->makeNotification('n-admin-leak', Notification::TYPE_ASSIGN, [
            'userId' => 'u-restricted',
            'relatedType' => 'Account',
            'relatedId' => 'acc-1',
            'data' => (object) ['entityType' => 'Account', 'entityId' => 'acc-1', 'entityName' => 'Secret Corp'],
        ]);

        $col = new EntityCollection([$notif], Notification::ENTITY_TYPE);
        $prepared = $svc->prepareCollection($col, $restrictedUser);

        $this->assertCount(
            0,
            $prepared,
            'Audit #4: prepareCollection($col, $restrictedUser) MUST use $restrictedUser ACL (not ambient Admin $this->acl) and drop inaccessible Account notification.'
        );
    }

    public function testAuditFinding5TypeEntityRemovedEnforcesAclOnLiveRelatedParentAndSoftDeletedRelated(): void
    {
        $viewer = $this->createMock(User::class);
        $viewer->method('getId')->willReturn('u-viewer');
        $viewer->method('isPortal')->willReturn(false);

        $secretParent = $this->createMock(Entity::class);
        $secretParent->method('getId')->willReturn('acc-secret');

        $okParent = $this->createMock(Entity::class);
        $okParent->method('getId')->willReturn('acc-ok');

        $deletedSecretCase = $this->createMock(Entity::class);
        $deletedSecretCase->method('getId')->willReturn('case-deleted-secret');

        $deletedOkCase = $this->createMock(Entity::class);
        $deletedOkCase->method('getId')->willReturn('case-deleted-ok');

        $caseRepo = $this->createMock(RDBRepository::class);
        $caseRepo->method('clone')->willReturnCallback(function (Select $q) use ($deletedSecretCase, $deletedOkCase): RDBSelectBuilder {
            $sb = $this->createMock(RDBSelectBuilder::class);
            $raw = $q->getRaw();
            $id = $raw['whereClause']['id'] ?? null;
            $withDel = !empty($raw['withDeleted']);

            $found = null;
            if ($withDel && $id === 'case-deleted-secret') {
                $found = $deletedSecretCase;
            } elseif ($withDel && $id === 'case-deleted-ok') {
                $found = $deletedOkCase;
            }
            $sb->method('findOne')->willReturn($found);

            return $sb;
        });

        $rdbRepo = $this->createMock(RDBRepository::class);

        $em = $this->createMock(EntityManager::class);
        $em->method('hasRepository')->willReturn(true);
        $em->method('getRepository')->willReturnCallback(static fn (string $t): RDBRepository => $t === 'Case' ? $caseRepo : $rdbRepo);
        $em->method('getEntityById')->willReturnCallback(static fn (string $t, string $id): ?Entity => match ("$t:$id") {
            'Account:acc-secret' => $secretParent,
            'Account:acc-ok' => $okParent,
            default => null, // Soft-deleted cases return null from getEntityById!
        });

        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')->willReturn(true);
        $acl->method('checkAdmin')->willReturn(false);
        $acl->method('getLevel')->willReturn(Table::LEVEL_TEAM);
        $acl->method('tryCheck')->willReturnCallback(static fn (Entity $e): bool => in_array($e->getId(), ['acc-ok', 'case-deleted-ok'], true));
        $acl->method('getScopeForbiddenFieldList')->willReturn([]);
        $acl->method('getScopeForbiddenAttributeList')->willReturn([]);
        $acl->method('getScopeForbiddenLinkList')->willReturn([]);
        $acl->method('checkField')->willReturn(true);

        $svc = new RecordService(
            $em,
            $acl,
            $this->createMock(Metadata::class),
            $this->createMock(NoteAccessControl::class),
            $this->createMock(SelectBuilderFactory::class),
            $this->createMock(Config::class),
            $this->createMock(PreferencesProvider::class),
        );
        $svc->setUser($viewer);

        // Case A: live unreadable relatedParent on TYPE_ENTITY_REMOVED -> MUST drop!
        $nUnreadableParent = $this->makeNotification('rem-1', Notification::TYPE_ENTITY_REMOVED, [
            'relatedParentType' => 'Account',
            'relatedParentId' => 'acc-secret',
            'relatedType' => 'Case',
            'relatedId' => 'case-deleted-ok',
        ]);

        // Case B: readable parent, soft-deleted unreadable related Case -> MUST drop!
        $nUnreadableRelated = $this->makeNotification('rem-2', Notification::TYPE_ENTITY_REMOVED, [
            'relatedParentType' => 'Account',
            'relatedParentId' => 'acc-ok',
            'relatedType' => 'Case',
            'relatedId' => 'case-deleted-secret',
        ]);

        // Case C (Positive control): readable parent + soft-deleted readable Case -> MUST keep!
        $nReadableBoth = $this->makeNotification('rem-3', Notification::TYPE_ENTITY_REMOVED, [
            'relatedParentType' => 'Account',
            'relatedParentId' => 'acc-ok',
            'relatedType' => 'Case',
            'relatedId' => 'case-deleted-ok',
        ]);

        $col = new EntityCollection([$nUnreadableParent, $nUnreadableRelated, $nReadableBoth], Notification::ENTITY_TYPE);
        $prepared = $svc->prepareCollection($col, $viewer);
        $keptIds = array_map(static fn (Notification $n): string => $n->getId(), [...$prepared]);

        $this->assertSame(
            ['rem-3'],
            $keptIds,
            'Audit #5: TYPE_ENTITY_REMOVED must enforce live relatedParent ACL and withDeleted() related record ACL.'
        );
    }

    public function testAuditFinding6GroupingSubqueries3vlAndGetNotReadCountEnforcePortalNoteAndEmailAcl(): void
    {
        $portalUser = $this->createMock(User::class);
        $portalUser->method('getId')->willReturn('u-portal');
        $portalUser->method('isPortal')->willReturn(true);

        $captured = [];
        $sbf = $this->createSelectBuilderFactoryCapturingParams($captured);

        $acl = $this->createMock(\Espo\Core\Portal\Acl::class);
        $acl->method('checkScope')->willReturnCallback(static fn (string $s): bool => $s !== 'Case');
        $acl->method('checkAdmin')->willReturn(false);
        $acl->method('getLevel')->willReturnCallback(
            static fn (string $s): string => $s === Email::ENTITY_TYPE ? Table::LEVEL_OWN : Table::LEVEL_ALL
        );
        $acl->method('tryCheck')->willReturn(true);

        $meta = $this->createMock(Metadata::class);
        $meta->method('get')->willReturn([
            'Account' => ['entity' => true, 'object' => true],
            'Case' => ['entity' => true, 'object' => true],
            'Email' => ['entity' => true, 'object' => true],
        ]);

        $internalNote = $this->makeNote('note-internal', Note::TYPE_POST, [
            'parentType' => 'Account',
            'parentId' => 'acc-1',
            'isInternal' => true,
        ]);
        $publicNote = $this->makeNote('note-public', Note::TYPE_POST, [
            'parentType' => 'Account',
            'parentId' => 'acc-1',
            'isInternal' => false,
        ]);
        $account = $this->createMock(Entity::class);
        $account->method('getId')->willReturn('acc-1');

        $noteRepo = $this->createMock(RDBRepository::class);
        $noteRepo->method('getById')->willReturnCallback(static fn (string $id): ?Note => match ($id) {
            'note-internal' => $internalNote,
            'note-public' => $publicNote,
            default => null,
        });

        $nInternal = $this->makeNotification('notif-int', Notification::TYPE_NOTE, [
            'number' => 100,
            'relatedType' => Note::ENTITY_TYPE,
            'relatedId' => 'note-internal',
            'relatedParentType' => 'Account',
            'relatedParentId' => 'acc-1',
            'data' => (object) ['noteId' => 'note-internal'],
        ]);
        $nMissingNote = $this->makeNotification('notif-missing', Notification::TYPE_NOTE, [
            'number' => 99,
            'relatedType' => Note::ENTITY_TYPE,
            'relatedId' => 'note-deleted',
            'relatedParentType' => 'Account',
            'relatedParentId' => 'acc-1',
            'data' => (object) ['noteId' => 'note-deleted'],
        ]);
        $nPublic = $this->makeNotification('notif-pub', Notification::TYPE_NOTE, [
            'number' => 98,
            'relatedType' => Note::ENTITY_TYPE,
            'relatedId' => 'note-public',
            'relatedParentType' => 'Account',
            'relatedParentId' => 'acc-1',
            'data' => (object) ['noteId' => 'note-public'],
        ]);

        $notifRepo = $this->createMock(RDBRepository::class);
        $notifRepo->method('clone')->willReturnCallback(function () use ($nInternal, $nMissingNote, $nPublic): RDBSelectBuilder {
            $sb = $this->createMock(RDBSelectBuilder::class);
            $sb->method('find')->willReturn(new EntityCollection([$nInternal, $nMissingNote, $nPublic], Notification::ENTITY_TYPE));

            return $sb;
        });

        $rdbRepo = $this->createMock(RDBRepository::class);

        $em = $this->createMock(EntityManager::class);
        $em->method('hasRepository')->willReturn(true);
        $em->method('getRepository')->willReturn($rdbRepo);
        $em->method('getRDBRepositoryByClass')->willReturnCallback(
            static fn (string $c): RDBRepository => $c === Note::class ? $noteRepo : $notifRepo
        );
        $em->method('getEntityById')->willReturnCallback(
            static fn (string $t, string $id): ?Entity => $t === 'Account' && $id === 'acc-1' ? $account : null
        );
        // Read-only getNotReadCount MUST NOT mutate DB by calling removeEntity() on missing notes!
        $em->expects($this->never())->method('removeEntity');

        // Fallback PDO stub so BEFORE-FIX run produces clean FAIL (returns 3 instead of 1, 0 ERR)!
        $stmt = $this->createMock(PDOStatement::class);
        $stmt->method('fetch')->with(PDO::FETCH_ASSOC)->willReturn(['c' => 3]);
        $qe = $this->createMock(QueryExecutor::class);
        $qe->method('execute')->willReturn($stmt);
        $em->method('getQueryExecutor')->willReturn($qe);

        $qb = $this->createMock(QueryBuilder::class);
        $qb->method('select')->willReturnCallback(static fn (): SelectBuilder => SelectBuilder::create());
        $em->method('getQueryBuilder')->willReturn($qb);

        $prefs = $this->createMock(Preferences::class);
        $prefs->method('get')->willReturn(false);
        $prefsProvider = $this->createMock(PreferencesProvider::class);
        $prefsProvider->method('tryGet')->willReturn($prefs);

        $config = $this->createMock(Config::class);
        $config->method('get')->willReturn(false);

        $svc = new RecordService(
            $em,
            $acl,
            $meta,
            $this->createMock(NoteAccessControl::class),
            $sbf,
            $config,
            $prefsProvider,
        );
        $svc->setUser($portalUser);

        // 1. Check prepareNoteGroupBuilder SQL guards: relatedParentType != null + Note subquery (isInternal + deleted=0 + readable Email).
        $refNoteGrp = new \ReflectionMethod($svc, 'prepareNoteGroupBuilder');
        /** @var SelectBuilder $noteGrpBuilder */
        $noteGrpBuilder = $refNoteGrp->invoke($svc, SearchParams::create(), $portalUser, false, null);
        $noteGrpJson = (string) json_encode($noteGrpBuilder->build()->getRaw()['whereClause'] ?? []);
        $this->assertStringContainsString('relatedParentType!=', $noteGrpJson, 'Audit #6: prepareNoteGroupBuilder must require relatedParentType != null (no CONCAT NULL).');
        $this->assertStringContainsString('relatedId=s', $noteGrpJson, 'Audit #6: prepareNoteGroupBuilder must constrain Note-backed types to live readable Note subquery.');

        // 2. Check prepareEmailGroupBuilder SQL guards: relatedId IN readable Email subquery.
        $refEmailGrp = new \ReflectionMethod($svc, 'prepareEmailGroupBuilder');
        /** @var SelectBuilder $emailGrpBuilder */
        $emailGrpBuilder = $refEmailGrp->invoke($svc, SearchParams::create(), $portalUser, false, null);
        $emailGrpJson = (string) json_encode($emailGrpBuilder->build()->getRaw()['whereClause'] ?? []);
        $this->assertStringContainsString('relatedId=s', $emailGrpJson, 'Audit #6: prepareEmailGroupBuilder must constrain relatedId to readable Email subquery.');

        // 3. Check prepareRestBuilder SQL 3VL protection & relatedParentType => null mirror.
        $refRest = new \ReflectionMethod($svc, 'prepareRestBuilder');
        /** @var SelectBuilder $restBuilder */
        $restBuilder = $refRest->invoke($svc, SearchParams::create(), $portalUser, false, null);
        $restJson = (string) json_encode($restBuilder->build()->getRaw()['whereClause'] ?? []);
        $this->assertStringContainsString('"type":null', $restJson, 'Audit #6: prepareRestBuilder must guard negative type!= with SQL 3VL type IS NULL.');
        $this->assertStringContainsString('"relatedParentType":null', $restJson, 'Audit #6: prepareRestBuilder must include relatedParentType IS NULL mirroring prepareNoteGroupBuilder.');

        // 4. Check getNotReadCount($portalUser): drops internal Note + deleted Note, counts ONLY the 1 readable public Note!
        $unread = $svc->getNotReadCount($portalUser);
        $this->assertSame(
            1,
            $unread,
            'Audit #6: getNotReadCount() must exclude Portal isInternal Notes and deleted Notes (1 readable, not raw SQL 3).'
        );
    }

    public function testR1Blocker1PortalUserCrossContainerInternalAclManagerFailsClosedAndNullCurrentUserPreservesInjectedAcl(): void
    {
        $adminUser = $this->createMock(User::class);
        $adminUser->method('getId')->willReturn('1');
        $adminUser->method('isPortal')->willReturn(false);

        $portalUser = $this->createMock(User::class);
        $portalUser->method('getId')->willReturn('u-portal');
        $portalUser->method('isPortal')->willReturn(true);

        // Internal (non-Portal) AclManager MUST NOT be used to createUserAcl for a Portal user!
        $internalAclManager = $this->createMock(AclManager::class);
        $internalAclManager->expects($this->never())->method('createUserAcl');

        $svc = new RecordService(
            $this->createMock(EntityManager::class),
            $this->createMock(Acl::class),
            $this->createMock(Metadata::class),
            $this->createMock(NoteAccessControl::class),
            $this->createMock(SelectBuilderFactory::class),
            $this->createMock(Config::class),
            $this->createMock(PreferencesProvider::class),
        );
        $svc->setUser($adminUser);
        $svc->setAclManager($internalAclManager);

        $threw = false;
        try {
            $svc->prepareCollection(new EntityCollection([], Notification::ENTITY_TYPE), $portalUser);
        } catch (\Espo\Core\Exceptions\Forbidden) {
            $threw = true;
        }
        $this->assertTrue($threw, 'R1 Blocker #1: Calling RecordService for a Portal user with non-Portal AclManager MUST fail closed with Forbidden.');

        // QA #167 M1: Even when $currentUser is null (no setUser() called), if an internal (non-Portal)
        // AclManager IS injected, Portal user MUST fail closed with Forbidden (never falling back to default $this->acl).
        $svcNoCurrentUser = new RecordService(
            $this->createMock(EntityManager::class),
            $this->createMock(Acl::class),
            $this->createMock(Metadata::class),
            $this->createMock(NoteAccessControl::class),
            $this->createMock(SelectBuilderFactory::class),
            $this->createMock(Config::class),
            $this->createMock(PreferencesProvider::class),
        );
        $svcNoCurrentUser->setAclManager($internalAclManager);
        $threwNoCurrentUser = false;
        try {
            $svcNoCurrentUser->prepareCollection(new EntityCollection([], Notification::ENTITY_TYPE), $portalUser);
        } catch (\Espo\Core\Exceptions\Forbidden) {
            $threwNoCurrentUser = true;
        }
        $this->assertTrue($threwNoCurrentUser, 'QA #167 M1: Portal user with internal AclManager must throw Forbidden even when currentUser is null.');

        // Pure 7-arg BC (neither setUser() nor setAclManager() called):
        // - PortalAcl with Portal user preserves 7-arg Portal BC.
        // - CRM Acl with Portal user MUST fail closed with Forbidden (no Portal-in-CRM-ACL bypass!).
        $svcLegacyPortalBc = new RecordService(
            $this->createMock(EntityManager::class),
            $this->createMock(\Espo\Core\Portal\Acl::class),
            $this->createMock(Metadata::class),
            $this->createMock(NoteAccessControl::class),
            $this->createMock(SelectBuilderFactory::class),
            $this->createMock(Config::class),
            $this->createMock(PreferencesProvider::class),
        );
        $this->assertCount(0, $svcLegacyPortalBc->prepareCollection(new EntityCollection([], Notification::ENTITY_TYPE), $portalUser));

        $svcLegacyCrmMismatch = new RecordService(
            $this->createMock(EntityManager::class),
            $this->createMock(Acl::class),
            $this->createMock(Metadata::class),
            $this->createMock(NoteAccessControl::class),
            $this->createMock(SelectBuilderFactory::class),
            $this->createMock(Config::class),
            $this->createMock(PreferencesProvider::class),
        );
        $threwLegacyMismatch = false;
        try {
            $svcLegacyCrmMismatch->prepareCollection(new EntityCollection([], Notification::ENTITY_TYPE), $portalUser);
        } catch (\Espo\Core\Exceptions\Forbidden) {
            $threwLegacyMismatch = true;
        }
        $this->assertTrue($threwLegacyMismatch, 'QA #170 M3: 7-arg BC RecordService with CRM Acl must fail closed for Portal user.');
    }

    public function testR1Blocker2EmailReceivedEnforcesEmailScopeRegardlessOfRelatedTypeAndChecksBothRelatedIdAndDataEmailId(): void
    {
        $viewer = $this->createMock(User::class);
        $viewer->method('getId')->willReturn('u-viewer');
        $viewer->method('isPortal')->willReturn(false);

        $okEmail = $this->createMock(Entity::class);
        $okEmail->method('getId')->willReturn('em-ok');
        $secretEmail = $this->createMock(Entity::class);
        $secretEmail->method('getId')->willReturn('em-secret');

        $rdbRepo = $this->createMock(RDBRepository::class);
        $em = $this->createMock(EntityManager::class);
        $em->method('hasRepository')->willReturn(true);
        $em->method('getRepository')->willReturn($rdbRepo);
        $em->method('getEntityById')->willReturnCallback(static fn (string $t, string $id): ?Entity => match ("$t:$id") {
            'Email:em-ok' => $okEmail,
            'Email:em-secret' => $secretEmail,
            default => null,
        });

        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')->willReturn(true);
        $acl->method('getLevel')->willReturn(Table::LEVEL_OWN);
        $acl->method('tryCheck')->willReturnCallback(static fn (Entity $e): bool => $e->getId() === 'em-ok');
        $acl->method('getScopeForbiddenFieldList')->willReturn([]);
        $acl->method('getScopeForbiddenAttributeList')->willReturn([]);
        $acl->method('getScopeForbiddenLinkList')->willReturn([]);
        $acl->method('checkField')->willReturn(true);

        $svc = new RecordService(
            $em,
            $acl,
            $this->createMock(Metadata::class),
            $this->createMock(NoteAccessControl::class),
            $this->createMock(SelectBuilderFactory::class),
            $this->createMock(Config::class),
            $this->createMock(PreferencesProvider::class),
        );
        $svc->setUser($viewer);

        // Case A: TYPE_EMAIL_RECEIVED with spoofed relatedType='Note' and unreadable relatedId='em-secret' -> canViewNotification MUST return false!
        $nSpoofedType = $this->makeNotification('em-spoof-1', Notification::TYPE_EMAIL_RECEIVED, [
            'relatedType' => Note::ENTITY_TYPE,
            'relatedId' => 'em-secret',
            'data' => (object) ['emailId' => 'em-secret'],
        ]);

        // Case B: TYPE_EMAIL_RECEIVED with readable relatedId='em-ok' BUT unreadable distinct data->emailId='em-secret' -> BOTH canViewNotification & prepareCollection MUST reject!
        $nMismatchedDataEmail = $this->makeNotification('em-mismatch-2', Notification::TYPE_EMAIL_RECEIVED, [
            'relatedType' => Email::ENTITY_TYPE,
            'relatedId' => 'em-ok',
            'data' => (object) ['emailId' => 'em-secret'],
        ]);

        // Case C (Positive control): readable relatedId='em-ok' + matching data->emailId='em-ok' -> allowed!
        $nOk = $this->makeNotification('em-ok-3', Notification::TYPE_EMAIL_RECEIVED, [
            'relatedType' => Email::ENTITY_TYPE,
            'relatedId' => 'em-ok',
            'data' => (object) ['emailId' => 'em-ok'],
        ]);

        $refCanView = new \ReflectionMethod($svc, 'canViewNotification');
        $cache = [];
        $this->assertFalse(
            $refCanView->invokeArgs($svc, [$nSpoofedType, $viewer, &$cache]),
            'R1 Blocker #2: canViewNotification() MUST enforce Email ACL on TYPE_EMAIL_RECEIVED even when relatedType=Note.'
        );
        $this->assertFalse(
            $refCanView->invokeArgs($svc, [$nMismatchedDataEmail, $viewer, &$cache]),
            'R1 Blocker #2: canViewNotification() MUST verify data->emailId even when relatedId is non-null.'
        );
        $this->assertTrue($refCanView->invokeArgs($svc, [$nOk, $viewer, &$cache]));

        $prepared = $svc->prepareCollection(new EntityCollection([$nSpoofedType, $nMismatchedDataEmail, $nOk], Notification::ENTITY_TYPE), $viewer);
        $this->assertSame(
            ['em-ok-3'],
            array_map(static fn (Notification $n): string => $n->getId(), [...$prepared]),
            'R1 Blocker #2: prepareCollection() MUST reject TYPE_EMAIL_RECEIVED with unreadable distinct data->emailId.'
        );
    }

    public function testR1Blockers3And4GroupedPartitionRoutesNullRelatedIdToRestAndEnforcesNonEmailRelatedAcl(): void
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('u-viewer');
        $user->method('isPortal')->willReturn(false);

        $captured = [];
        $sbf = $this->createSelectBuilderFactoryCapturingParams($captured);

        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')->willReturn(true);
        $acl->method('getLevel')->willReturnCallback(
            static fn (string $s): string => $s === 'Task' ? Table::LEVEL_TEAM : Table::LEVEL_ALL
        );

        $meta = $this->createMock(Metadata::class);
        $meta->method('get')->willReturn([
            'Account' => ['entity' => true, 'object' => true],
            'Task' => ['entity' => true, 'object' => true],
            'Email' => ['entity' => true, 'object' => true],
        ]);

        $rdbRepo = $this->createMock(RDBRepository::class);
        $em = $this->createMock(EntityManager::class);
        $em->method('hasRepository')->willReturn(true);
        $em->method('getRepository')->willReturn($rdbRepo);

        $svc = new RecordService(
            $em,
            $acl,
            $meta,
            $this->createMock(NoteAccessControl::class),
            $sbf,
            $this->createMock(Config::class),
            $this->createMock(PreferencesProvider::class),
        );
        $svc->setUser($user);

        // R1 Blocker #3: prepareRestBuilder must route relatedId IS NULL (and non-Note relatedType for note-backed types) to Rest so legacy data->noteId / data->emailId rows are not dropped!
        $refRest = new \ReflectionMethod($svc, 'prepareRestBuilder');
        /** @var SelectBuilder $restBuilder */
        $restBuilder = $refRest->invoke($svc, SearchParams::create(), $user, false, null);
        $restJson = (string) json_encode($restBuilder->build()->getRaw()['whereClause'] ?? []);
        $this->assertStringContainsString('"relatedId":null', $restJson, 'R1 Blocker #3: prepareRestBuilder must route relatedId IS NULL rows to Rest instead of silently dropping them.');

        // R1 Blocker #3: prepareEmailGroupBuilder must require relatedId != null (exact complement of Rest)!
        $refEmailGrp = new \ReflectionMethod($svc, 'prepareEmailGroupBuilder');
        /** @var SelectBuilder $emailGrpBuilder */
        $emailGrpBuilder = $refEmailGrp->invoke($svc, SearchParams::create(), $user, false, null);
        $emailGrpJson = (string) json_encode($emailGrpBuilder->build()->getRaw()['whereClause'] ?? []);
        $this->assertStringContainsString('relatedId!=', $emailGrpJson, 'R1 Blocker #3: prepareEmailGroupBuilder must require relatedId != null so Rest & EmailGroup are disjoint.');

        // R1 Blocker #4: prepareNoteGroupBuilder must constrain restricted non-Email relatedType ('Task') with live readable Task subquery on BOTH Note subquery and Collaborating/EventAttendee outer rows!
        $refNoteGrp = new \ReflectionMethod($svc, 'prepareNoteGroupBuilder');
        /** @var SelectBuilder $noteGrpBuilder */
        $noteGrpBuilder = $refNoteGrp->invoke($svc, SearchParams::create(), $user, false, null);
        $noteGrpJson = (string) json_encode($noteGrpBuilder->build()->getRaw()['whereClause'] ?? []);
        $this->assertStringContainsString("'Task'", $noteGrpJson, 'R1 Blocker #4: prepareNoteGroupBuilder must enforce live record-level ACL for restricted non-Email relatedType (Task).');
    }
}
