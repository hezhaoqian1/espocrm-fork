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
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Field\Link;
use Espo\Core\Field\LinkParent;
use Espo\Core\ORM\Helper as OrmHelper;
use Espo\Tools\User\PreferencesProvider;
use Espo\Core\Select\SearchParams;
use Espo\Core\Select\SelectBuilder as CoreSelectBuilder;
use Espo\Core\Select\SelectBuilderFactory;
use Espo\Core\Select\Where\Item;
use Espo\Core\Select\Where\Item\Type as WhereItemType;
use Espo\Core\Select\Where\Scanner;
use Espo\Core\Utils\Acl\UserAclManagerProvider;
use Espo\Core\Utils\Config;
use Espo\Core\Utils\Metadata;
use Espo\Entities\Attachment;
use Espo\Entities\Email;
use Espo\Entities\Note;
use Espo\Entities\Notification;
use Espo\Entities\Team;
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
use Espo\Tools\Notification\RecordService as NotificationRecordService;
use Espo\Tools\Stream\GlobalRecordService;
use Espo\Tools\Stream\MassNotePreparator;
use Espo\Tools\Stream\NoteAccessControl;
use Espo\Tools\Stream\RecordService\Helper as StreamHelper;
use Espo\Tools\Stream\RecordService\NoteHelper;
use Espo\Tools\Stream\RecordService\QueryHelper;
use PHPUnit\Framework\TestCase;

class Wave163StrictAudit161HardeningTest extends TestCase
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
                        'type' => ['type' => Entity::VARCHAR],
                        'parentType' => ['type' => Entity::VARCHAR],
                        'parentId' => ['type' => Entity::FOREIGN_ID],
                        'relatedType' => ['type' => Entity::VARCHAR],
                        'relatedId' => ['type' => Entity::FOREIGN_ID],
                        'relatedName' => ['type' => Entity::VARCHAR],
                        'data' => ['type' => Entity::JSON_OBJECT],
                        'isInternal' => ['type' => Entity::BOOL],
                        'createdById' => ['type' => Entity::FOREIGN_ID],
                        'createdByName' => ['type' => Entity::VARCHAR],
                        'createdByGender' => ['type' => Entity::VARCHAR],
                        'modifiedById' => ['type' => Entity::FOREIGN_ID],
                        'modifiedByName' => ['type' => Entity::VARCHAR],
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

    /**
     * @param array<string, mixed> $extra
     */
    private function makeNotification(string $id, string $type, array $extra = []): Notification
    {
        $n = $this->getMockBuilder(Notification::class)
            ->setConstructorArgs([
                Notification::ENTITY_TYPE,
                [
                    'attributes' => [
                        'id' => ['type' => Entity::ID],
                        'number' => ['type' => Entity::INT],
                        'type' => ['type' => Entity::VARCHAR],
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
            'number' => 1,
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
     * @param string[] $readableIds
     */
    private function createQueryHelperWithAcl(
        Acl $acl,
        User $user,
        array $readableIds = ['u-alice', 'team-a'],
        ?Config $config = null,
    ): QueryHelper {
        $readableEntities = [];
        foreach ($readableIds as $rid) {
            $e = $this->createMock(Entity::class);
            $e->method('getId')->willReturn($rid);
            $readableEntities[$rid] = $e;
        }

        $repo = $this->createMock(RDBRepository::class);
        $repo->method('clone')->willReturnCallback(function (Select $q) use ($readableEntities): RDBSelectBuilder {
            $sb = $this->createMock(RDBSelectBuilder::class);
            $where = $q->getRaw()['whereClause'] ?? [];
            $isSystemQuery = isset($where['type']) && $where['type'] === User::TYPE_SYSTEM;

            $requested = $where['id'] ?? null;
            $matched = [];

            if (!$isSystemQuery) {
                if (is_array($requested)) {
                    foreach ($requested as $id) {
                        if (is_string($id) && isset($readableEntities[$id])) {
                            $matched[] = $readableEntities[$id];
                        }
                    }
                } elseif (is_string($requested) && isset($readableEntities[$requested])) {
                    $matched[] = $readableEntities[$requested];
                }
            }

            $sb->method('find')->willReturn(new EntityCollection($matched));

            return $sb;
        });

        $em = $this->createMock(EntityManager::class);
        $em->method('hasRepository')->willReturn(true);
        $em->method('getRepository')->willReturn($repo);
        $em->method('getRDBRepository')->willReturn($repo);

        $lastFrom = Note::ENTITY_TYPE;
        $coreSb = $this->createMock(CoreSelectBuilder::class);
        $coreSb->method('from')->willReturnCallback(static function (string $t) use ($coreSb, &$lastFrom): CoreSelectBuilder {
            $lastFrom = $t;

            return $coreSb;
        });
        $coreSb->method('withSearchParams')->willReturn($coreSb);
        $coreSb->method('withComplexExpressionsForbidden')->willReturn($coreSb);
        $coreSb->method('withWherePermissionCheck')->willReturn($coreSb);
        $coreSb->method('withAccessControlFilter')->willReturn($coreSb);
        $coreSb->method('buildQueryBuilder')->willReturnCallback(static fn (): SelectBuilder => SelectBuilder::create()->from($lastFrom));

        $sbf = $this->createMock(SelectBuilderFactory::class);
        $sbf->method('create')->willReturn($coreSb);

        $qh = new QueryHelper(
            $em,
            $sbf,
            $this->createMock(AclManager::class),
            $this->createMock(StreamHelper::class),
            new Scanner($em),
        );
        $qh->setAcl($acl);
        $qh->setUser($user);
        if ($config !== null) {
            $qh->setConfig($config);
        }

        return $qh;
    }

    public function testFinding1ExplicitIdLinkedWithNotLinkedWithLinkedWithAllRejectsUnreadableIds(): void
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('u-alice');
        $user->method('isSuperAdmin')->willReturn(false);
        $user->method('isEffectiveAdmin')->willReturn(false);

        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')->willReturn(true);
        $acl->method('checkAdmin')->willReturn(false);
        $acl->method('getLevel')->willReturn(Table::LEVEL_TEAM);
        $acl->method('getScopeForbiddenFieldList')->willReturn([]);
        $acl->method('getScopeForbiddenAttributeList')->willReturn([]);
        $acl->method('getScopeForbiddenLinkList')->willReturn([]);
        $acl->method('checkField')->willReturn(true);

        $qh = $this->createQueryHelperWithAcl($acl, $user, ['u-alice', 'team-a']);

        $forbiddenProbes = [
            'linkedWith users=[u-secret]' => Item::fromRaw(['type' => WhereItemType::IS_LINKED_WITH, 'attribute' => 'users', 'value' => ['u-secret']]),
            'notLinkedWith users=[u-secret]' => Item::fromRaw(['type' => WhereItemType::IS_NOT_LINKED_WITH, 'attribute' => 'users', 'value' => ['u-secret']]),
            'linkedWithAll users=[u-alice, u-secret]' => Item::fromRaw(['type' => WhereItemType::IS_LINKED_WITH_ALL, 'attribute' => 'users', 'value' => ['u-alice', 'u-secret']]),
            'OR(id, linkedWith users=[u-secret])' => Item::fromRaw([
                'type' => WhereItemType::OR,
                'value' => [
                    ['type' => WhereItemType::EQUALS, 'attribute' => 'id', 'value' => 'n-1'],
                    ['type' => WhereItemType::IS_LINKED_WITH, 'attribute' => 'users', 'value' => ['u-secret']],
                ],
            ]),
            'linkedWith teams=[team-secret]' => Item::fromRaw(['type' => WhereItemType::IS_LINKED_WITH, 'attribute' => 'teams', 'value' => ['team-secret']]),
            'notLinkedWith teams=[team-secret]' => Item::fromRaw(['type' => WhereItemType::IS_NOT_LINKED_WITH, 'attribute' => 'teams', 'value' => ['team-secret']]),
        ];

        foreach ($forbiddenProbes as $label => $where) {
            $threw = false;
            try {
                $qh->buildBaseQueryBuilder(SearchParams::create()->withWhere($where));
            } catch (Forbidden) {
                $threw = true;
            }
            $this->assertTrue($threw, "Finding #1 / QA #161 HIGH-2: $label MUST throw Forbidden.");
        }

        // Positive controls: explicit readable IDs (u-alice, team-a) remain allowed!
        $okUsers = Item::fromRaw(['type' => WhereItemType::IS_LINKED_WITH, 'attribute' => 'users', 'value' => ['u-alice']]);
        $okTeams = Item::fromRaw(['type' => WhereItemType::IS_NOT_LINKED_WITH, 'attribute' => 'teams', 'value' => ['team-a']]);
        $this->assertNotNull($qh->buildBaseQueryBuilder(SearchParams::create()->withWhere($okUsers))->build());
        $this->assertNotNull($qh->buildBaseQueryBuilder(SearchParams::create()->withWhere($okTeams))->build());
    }

    public function testFinding2UserColumnExistenceOraclesBlockedOnCreatedByModifiedByAndFindAttachments(): void
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('u-alice');
        $user->method('isSuperAdmin')->willReturn(false);
        $user->method('isEffectiveAdmin')->willReturn(false);

        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')->willReturn(true);
        $acl->method('checkAdmin')->willReturn(false);
        $acl->method('getLevel')->willReturn(Table::LEVEL_TEAM);
        $acl->method('getScopeForbiddenFieldList')->willReturn([]);
        $acl->method('getScopeForbiddenAttributeList')->willReturn([]);
        $acl->method('getScopeForbiddenLinkList')->willReturn([]);
        $acl->method('checkField')->willReturn(true);

        $qh = $this->createQueryHelperWithAcl($acl, $user);

        $noteOracleProbes = [
            'isNull(modifiedById)' => Item::fromRaw(['type' => WhereItemType::IS_NULL, 'attribute' => 'modifiedById']),
            'notEquals(modifiedById, u-alice)' => Item::fromRaw(['type' => WhereItemType::NOT_EQUALS, 'attribute' => 'modifiedById', 'value' => 'u-alice']),
            'OR(id, modifiedById=u-alice)' => Item::fromRaw([
                'type' => WhereItemType::OR,
                'value' => [
                    ['type' => WhereItemType::EQUALS, 'attribute' => 'id', 'value' => 'n-1'],
                    ['type' => WhereItemType::EQUALS, 'attribute' => 'modifiedById', 'value' => 'u-alice'],
                ],
            ]),
            'OR(id, createdById=u-alice)' => Item::fromRaw([
                'type' => WhereItemType::OR,
                'value' => [
                    ['type' => WhereItemType::EQUALS, 'attribute' => 'id', 'value' => 'n-1'],
                    ['type' => WhereItemType::EQUALS, 'attribute' => 'createdById', 'value' => 'u-alice'],
                ],
            ]),
            'NOT(createdById=u-alice)' => Item::fromRaw([
                'type' => WhereItemType::NOT,
                'value' => [['type' => WhereItemType::EQUALS, 'attribute' => 'createdById', 'value' => 'u-alice']],
            ]),
            'ANY(createdById)' => Item::fromRaw(['type' => WhereItemType::ANY, 'attribute' => 'createdById']),
            'EVER(createdById)' => Item::fromRaw(['type' => WhereItemType::EVER, 'attribute' => 'createdById']),
            'isNotNull(createdById)' => Item::fromRaw(['type' => WhereItemType::IS_NOT_NULL, 'attribute' => 'createdById']),
        ];

        foreach ($noteOracleProbes as $label => $where) {
            $threw = false;
            try {
                $qh->buildBaseQueryBuilder(SearchParams::create()->withWhere($where));
            } catch (Forbidden) {
                $threw = true;
            }
            $this->assertTrue($threw, "Finding #2 / QA #161 HIGH-3: Note stream $label MUST throw Forbidden.");
        }

        // Attachment findAttachments() createdBy* oracles!
        $attOracleProbes = [
            'att isNull(createdById)' => Item::fromRaw(['type' => WhereItemType::IS_NULL, 'attribute' => 'createdById']),
            'att isNotNull(createdById)' => Item::fromRaw(['type' => WhereItemType::IS_NOT_NULL, 'attribute' => 'createdById']),
            'att notEquals(attachment.createdById, u-alice)' => Item::fromRaw(['type' => WhereItemType::NOT_EQUALS, 'attribute' => 'attachment.createdById', 'value' => 'u-alice']),
            'att OR(id, createdById=u-alice)' => Item::fromRaw([
                'type' => WhereItemType::OR,
                'value' => [
                    ['type' => WhereItemType::EQUALS, 'attribute' => 'id', 'value' => 'att-1'],
                    ['type' => WhereItemType::EQUALS, 'attribute' => 'createdById', 'value' => 'u-alice'],
                ],
            ]),
            'att ANY(createdById)' => Item::fromRaw(['type' => WhereItemType::ANY, 'attribute' => 'createdById']),
        ];

        foreach ($attOracleProbes as $label => $where) {
            $threw = false;
            try {
                $qh->applyAttachmentSearchAcl(
                    SelectBuilder::create()->from(Attachment::ENTITY_TYPE),
                    SelectBuilder::create()->from(Note::ENTITY_TYPE),
                    SearchParams::create()->withWhere($where),
                );
            } catch (Forbidden) {
                $threw = true;
            }
            $this->assertTrue($threw, "Finding #2 / QA #161 HIGH-3: findAttachments $label MUST throw Forbidden.");
        }

        // Positive controls: top-level createdById = u-alice, createdById IS NULL, notEquals(createdById, u-alice) (#155 R1 B1) remain allowed;
        // findAttachments top-level createdById = u-alice remains allowed!
        $this->assertNotNull($qh->buildBaseQueryBuilder(SearchParams::create()->withWhere(Item::fromRaw(['type' => WhereItemType::EQUALS, 'attribute' => 'createdById', 'value' => 'u-alice'])))->build());
        $this->assertNotNull($qh->buildBaseQueryBuilder(SearchParams::create()->withWhere(Item::fromRaw(['type' => WhereItemType::IS_NULL, 'attribute' => 'createdById'])))->build());
        $this->assertNotNull($qh->buildBaseQueryBuilder(SearchParams::create()->withWhere(Item::fromRaw(['type' => WhereItemType::NOT_EQUALS, 'attribute' => 'createdById', 'value' => 'u-alice'])))->build());
        $qh->applyAttachmentSearchAcl(
            SelectBuilder::create()->from(Attachment::ENTITY_TYPE),
            SelectBuilder::create()->from(Note::ENTITY_TYPE),
            SearchParams::create()->withWhere(Item::fromRaw(['type' => WhereItemType::EQUALS, 'attribute' => 'createdById', 'value' => 'u-alice'])),
        );
    }

    public function testFinding3WildcardsAnyEverBlockedAndPureIsLinkedUsesPositiveExistsGuard(): void
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('u-alice');
        $user->method('isSuperAdmin')->willReturn(false);
        $user->method('isEffectiveAdmin')->willReturn(false);

        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')->willReturn(true);
        $acl->method('checkAdmin')->willReturn(false);
        $acl->method('getLevel')->willReturn(Table::LEVEL_TEAM);
        $acl->method('getScopeForbiddenFieldList')->willReturn([]);
        $acl->method('getScopeForbiddenAttributeList')->willReturn([]);
        $acl->method('getScopeForbiddenLinkList')->willReturn([]);
        $acl->method('checkField')->willReturn(true);

        $qh = $this->createQueryHelperWithAcl($acl, $user);

        // Part 1: ANY, EVER, LIKE '%', CONTAINS '', STARTS_WITH '', GREATER_THAN '' on attachments.createdById & users MUST throw Forbidden!
        $wildcardProbes = [
            'attachments.createdById LIKE %' => Item::fromRaw(['type' => WhereItemType::LIKE, 'attribute' => 'attachments.createdById', 'value' => '%']),
            'attachments.createdById CONTAINS ""' => Item::fromRaw(['type' => WhereItemType::CONTAINS, 'attribute' => 'attachments.createdById', 'value' => '']),
            'attachments.createdById GREATER_THAN ""' => Item::fromRaw(['type' => WhereItemType::GREATER_THAN, 'attribute' => 'attachments.createdById', 'value' => '']),
            'attachments.createdById ANY' => Item::fromRaw(['type' => WhereItemType::ANY, 'attribute' => 'attachments.createdById']),
            'attachments.createdById EVER' => Item::fromRaw(['type' => WhereItemType::EVER, 'attribute' => 'attachments.createdById']),
            'users.id ANY' => Item::fromRaw(['type' => WhereItemType::ANY, 'attribute' => 'users.id']),
            'users.id EVER' => Item::fromRaw(['type' => WhereItemType::EVER, 'attribute' => 'users.id']),
            'users.id LIKE %' => Item::fromRaw(['type' => WhereItemType::LIKE, 'attribute' => 'users.id', 'value' => '%']),
            'teams.id EVER' => Item::fromRaw(['type' => WhereItemType::EVER, 'attribute' => 'teams.id']),
        ];

        foreach ($wildcardProbes as $label => $where) {
            $threw = false;
            try {
                $qh->buildBaseQueryBuilder(SearchParams::create()->withWhere($where));
            } catch (Forbidden) {
                $threw = true;
            }
            $this->assertTrue($threw, "Finding #3 / QA #161 HIGH-1: $label MUST throw Forbidden.");
        }

        // Part 2: Pure top-level isLinked('users') MUST use positive EXISTS (readable OR system) instead of NOT EXISTS (unreadable),
        // preserving shared notes co-linked with [readableAlice, unreadableBob] and eliminating the 1-bit co-link oracle!
        $isLinkedWhere = Item::createBuilder()->setType(WhereItemType::IS_LINKED_WITH_ANY)->setAttribute('users')->build();
        $qRaw = $qh->buildBaseQueryBuilder(SearchParams::create()->withWhere($isLinkedWhere))->build()->getRaw();
        $this->assertArrayHasKey(
            'EXISTS',
            $qRaw['whereClause'] ?? [],
            'Finding #3 Part 2: Pure isLinked(users) must use positive EXISTS (readable/system) guard so shared notes are not dropped.'
        );
        $this->assertArrayNotHasKey(
            'NOT',
            $qRaw['whereClause'] ?? [],
            'Finding #3 Part 2: Pure isLinked(users) must NOT emit note-wide NOT EXISTS (unreadable sibling).'
        );
    }

    public function testFinding4ScopedOAuthSuperAdminWithoutUserReadAllDoesNotBypassQueryHelperGuards(): void
    {
        $scopedSuperAdmin = $this->createMock(User::class);
        $scopedSuperAdmin->method('getId')->willReturn('1');
        $scopedSuperAdmin->method('isSuperAdmin')->willReturn(true);
        $scopedSuperAdmin->method('isEffectiveAdmin')->willReturn(true);

        // Scoped token grants checkAdmin()=true, but strips User scope (checkScope('User')=false, level=no)!
        $aclNoUser = $this->createMock(Acl::class);
        $aclNoUser->method('checkAdmin')->willReturn(true);
        $aclNoUser->method('checkScope')->willReturnCallback(static fn (string $s): bool => $s !== User::ENTITY_TYPE);
        $aclNoUser->method('getLevel')->willReturnCallback(static fn (string $s): string => $s === User::ENTITY_TYPE ? Table::LEVEL_NO : Table::LEVEL_ALL);
        $aclNoUser->method('getScopeForbiddenFieldList')->willReturn([]);
        $aclNoUser->method('getScopeForbiddenAttributeList')->willReturn([]);
        $aclNoUser->method('getScopeForbiddenLinkList')->willReturn([]);
        $aclNoUser->method('checkField')->willReturn(true);

        $qhNoUser = $this->createQueryHelperWithAcl($aclNoUser, $scopedSuperAdmin);
        $whereUsers = Item::fromRaw(['type' => WhereItemType::IS_LINKED_WITH_ANY, 'attribute' => 'users']);
        $qRaw = $qhNoUser->buildBaseQueryBuilder(SearchParams::create()->withWhere($whereUsers))->build()->getRaw();
        $this->assertSame(
            '0',
            $qRaw['whereClause']['1=:'] ?? null,
            'Finding #4 / QA #161 M1: Scoped SuperAdmin without User scope READ must fail closed (1=0) on users link.'
        );

        // Also check User READ=team with checkAdmin()=true -> must NOT skip createdById ACL constraint!
        $aclTeamUser = $this->createMock(Acl::class);
        $aclTeamUser->method('checkAdmin')->willReturn(true);
        $aclTeamUser->method('checkScope')->willReturn(true);
        $aclTeamUser->method('getLevel')->willReturnCallback(static fn (string $s): string => $s === User::ENTITY_TYPE ? Table::LEVEL_TEAM : Table::LEVEL_ALL);
        $aclTeamUser->method('getScopeForbiddenFieldList')->willReturn([]);
        $aclTeamUser->method('getScopeForbiddenAttributeList')->willReturn([]);
        $aclTeamUser->method('getScopeForbiddenLinkList')->willReturn([]);
        $aclTeamUser->method('checkField')->willReturn(true);

        $qhTeamUser = $this->createQueryHelperWithAcl($aclTeamUser, $scopedSuperAdmin);
        $qCreatedBy = $qhTeamUser->buildBaseQueryBuilder(
            SearchParams::create()->withWhere(Item::fromRaw(['type' => WhereItemType::EQUALS, 'attribute' => 'createdById', 'value' => 'u-alice']))
        )->build()->getRaw();
        $this->assertStringContainsString(
            'createdById=s',
            (string) json_encode($qCreatedBy['whereClause'] ?? []),
            'Finding #4 / QA #161 M1: Scoped SuperAdmin with User READ=team must still enforce applyUserColumnAclConstraint.'
        );
    }

    public function testFinding5NotificationScrubsOuterSenderWhenNoteAccessControlOrPersonCheckScrubsEmail(): void
    {
        $viewer = $this->createMock(User::class);
        $viewer->method('getId')->willReturn('u-viewer');
        $viewer->method('isSuperAdmin')->willReturn(false);
        $viewer->method('isEffectiveAdmin')->willReturn(false);
        $viewer->method('isPortal')->willReturn(false);

        $senderUser = new User(
            User::ENTITY_TYPE,
            [
                'attributes' => [
                    'id' => ['type' => Entity::ID],
                    'type' => ['type' => Entity::VARCHAR],
                    'firstName' => ['type' => Entity::VARCHAR],
                    'lastName' => ['type' => Entity::VARCHAR],
                    'emailAddress' => ['type' => Entity::VARCHAR],
                ],
            ],
            $this->createMock(EntityManager::class),
            $this->createMock(OrmHelper::class),
        );
        $senderUser->set([
            'id' => 'u-bob',
            'type' => User::TYPE_REGULAR,
            'firstName' => 'Bob',
            'lastName' => 'SecretEmail',
            'emailAddress' => 'bob@corp.test',
        ]);
        $senderUser->setAsFetched();

        $email = $this->createMock(Entity::class);
        $email->method('getId')->willReturn('em-1');
        $email->method('getEntityType')->willReturn(Email::ENTITY_TYPE);

        $emailSentNote = $this->makeNote('note-em-sent', Note::TYPE_EMAIL_SENT, [
            'parentType' => 'Account',
            'parentId' => 'acc-1',
            'relatedType' => Email::ENTITY_TYPE,
            'relatedId' => 'em-1',
            'createdById' => 'u-bob',
            'createdByName' => 'Bob SecretEmail',
            'data' => (object) [
                'emailId' => 'em-1',
                'fromString' => 'bob@corp.test',
                Note::DATA_ATTR_PERSON_TYPE => User::ENTITY_TYPE,
                Note::DATA_ATTR_PERSON_ID => 'u-bob',
                Note::DATA_ATTR_PERSON_NAME => 'Bob SecretEmail',
            ],
        ]);

        // Email READ=all (including Email.from), User READ=all (including User.name), BUT User.emailAddress is READ-forbidden!
        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')->willReturn(true);
        $acl->method('checkAdmin')->willReturn(false);
        $acl->method('getLevel')->willReturn(Table::LEVEL_ALL);
        $acl->method('tryCheck')->willReturn(true);
        $acl->method('getScopeForbiddenFieldList')->willReturnCallback(
            static fn (string $s): array => $s === User::ENTITY_TYPE ? ['emailAddress'] : []
        );
        $acl->method('getScopeForbiddenAttributeList')->willReturnCallback(
            static fn (string $s): array => $s === User::ENTITY_TYPE ? ['emailAddress'] : []
        );
        $acl->method('getScopeForbiddenLinkList')->willReturn([]);
        $acl->method('checkField')->willReturnCallback(
            static fn (string $s, string $f): bool => !($s === User::ENTITY_TYPE && $f === 'emailAddress')
        );

        $aclMgr = $this->createMock(AclManager::class);
        $aclMgr->method('checkScope')->willReturn(true);
        $aclMgr->method('getLevel')->willReturn(Table::LEVEL_ALL);
        $aclMgr->method('tryCheck')->willReturn(true);
        $aclMgr->method('createUserAcl')->willReturn($acl);
        $aclMgr->method('getScopeForbiddenFieldList')->willReturnCallback(
            static fn (User $u, string $s): array => $s === User::ENTITY_TYPE ? ['emailAddress'] : []
        );
        $aclMgr->method('getScopeForbiddenAttributeList')->willReturnCallback(
            static fn (User $u, string $s): array => $s === User::ENTITY_TYPE ? ['emailAddress'] : []
        );
        $aclMgr->method('getScopeForbiddenLinkList')->willReturn([]);
        $aclMgr->method('checkField')->willReturnCallback(
            static fn (User $u, string $s, string $f): bool => !($s === User::ENTITY_TYPE && $f === 'emailAddress')
        );

        $provider = $this->createMock(UserAclManagerProvider::class);
        $provider->method('get')->willReturn($aclMgr);

        $noteRepo = $this->createMock(RDBRepository::class);
        $noteRepo->method('getById')->with('note-em-sent')->willReturn($emailSentNote);

        $rdbRepo = $this->createMock(RDBRepository::class);
        $em = $this->createMock(EntityManager::class);
        $em->method('hasRepository')->willReturn(true);
        $em->method('getRepository')->willReturn($rdbRepo);
        $em->method('getRDBRepositoryByClass')->willReturnCallback(static fn (string $c): RDBRepository => $c === Note::class ? $noteRepo : $rdbRepo);
        $em->method('getEntityById')->willReturnCallback(static fn (string $t, string $id): ?Entity => match ("$t:$id") {
            'User:u-bob' => $senderUser,
            'Email:em-1' => $email,
            default => null,
        });

        // Real NoteAccessControl (scrubs person* & createdBy* because User.emailAddress is forbidden!).
        $nac = new NoteAccessControl($provider, $this->createMock(Metadata::class));
        $nac->setEntityManager($em);

        $notifSvc = new NotificationRecordService(
            $em,
            $acl,
            $this->createMock(Metadata::class),
            $nac,
            $this->createMock(SelectBuilderFactory::class),
            $this->createMock(Config::class),
            $this->createMock(PreferencesProvider::class),
        );
        $notifSvc->setUser($viewer);

        $outerTypeNote = $this->makeNotification('notif-1', Notification::TYPE_NOTE, [
            'relatedType' => Note::ENTITY_TYPE,
            'relatedId' => 'note-em-sent',
            'createdById' => 'u-bob',
            'createdByName' => 'Bob SecretEmail',
            'data' => (object) [
                'noteId' => 'note-em-sent',
                'userId' => 'u-bob',
                'userName' => 'Bob SecretEmail',
                Note::DATA_ATTR_PERSON_TYPE => User::ENTITY_TYPE,
                Note::DATA_ATTR_PERSON_ID => 'u-bob',
                Note::DATA_ATTR_PERSON_NAME => 'Bob SecretEmail',
            ],
        ]);

        // Also test TYPE_EMAIL_RECEIVED notification where Email.from is readable but person* fails canReadPersonEntity (QA #159 M2).
        $outerEmailRec = $this->makeNotification('notif-2', Notification::TYPE_EMAIL_RECEIVED, [
            'relatedType' => Email::ENTITY_TYPE,
            'relatedId' => 'em-1',
            'createdById' => 'u-bob',
            'createdByName' => 'Bob SecretEmail',
            'data' => (object) [
                'emailId' => 'em-1',
                'userId' => 'u-bob',
                'userName' => 'Bob SecretEmail',
                'createdByName' => 'Bob SecretEmail',
                Note::DATA_ATTR_PERSON_TYPE => User::ENTITY_TYPE,
                Note::DATA_ATTR_PERSON_ID => 'u-bob',
                Note::DATA_ATTR_PERSON_NAME => 'Bob SecretEmail',
            ],
        ]);

        $ref = new \ReflectionMethod($notifSvc, 'prepareListItem');
        $col1 = new EntityCollection([$outerTypeNote], Notification::ENTITY_TYPE);
        $cnt1 = 1;
        $ref->invokeArgs($notifSvc, [$outerTypeNote, 0, $col1, &$cnt1, $viewer]);

        $this->assertFalse($outerTypeNote->has('createdById'), 'Finding #5: Outer TYPE_NOTE notification must clear createdById when NoteAccessControl scrubbed EmailSent sender.');
        $this->assertObjectNotHasProperty('userId', $outerTypeNote->getData(), 'Finding #5: Outer TYPE_NOTE notification must unset data->userId when sender scrubbed.');
        $this->assertObjectNotHasProperty('userName', $outerTypeNote->getData(), 'Finding #5: Outer TYPE_NOTE notification must unset data->userName when sender scrubbed.');
        $this->assertObjectNotHasProperty(Note::DATA_ATTR_PERSON_NAME, $outerTypeNote->getData(), 'Finding #5: Outer TYPE_NOTE notification must unset data->personEntityName when sender scrubbed.');

        $col2 = new EntityCollection([$outerEmailRec], Notification::ENTITY_TYPE);
        $cnt2 = 1;
        $ref->invokeArgs($notifSvc, [$outerEmailRec, 0, $col2, &$cnt2, $viewer]);

        $this->assertObjectNotHasProperty('userName', $outerEmailRec->getData(), 'QA #159 M2: EmailReceived notification with unreadable person* must also unset data->userName.');
        $this->assertObjectNotHasProperty('createdByName', $outerEmailRec->getData(), 'QA #159 M2: EmailReceived notification with unreadable person* must also unset data->createdByName.');
        $this->assertFalse($outerEmailRec->has('createdById'), 'QA #159 M2: EmailReceived notification with unreadable person* must clear non-system createdById.');
    }

    public function testQa159High4NoteAccessControlScrubsCreatedByOnAllNotesAndEmailReceived(): void
    {
        $viewer = $this->createMock(User::class);
        $viewer->method('getId')->willReturn('u-alice');
        $viewer->method('isSuperAdmin')->willReturn(false);
        $viewer->method('isEffectiveAdmin')->willReturn(false);

        $secretUser = $this->createMock(User::class);
        $secretUser->method('getId')->willReturn('u-bob');
        $secretUser->method('isSystem')->willReturn(false);

        $readableUser = $this->createMock(User::class);
        $readableUser->method('getId')->willReturn('u-alice');
        $readableUser->method('isSystem')->willReturn(false);

        $email = $this->createMock(Entity::class);
        $email->method('getId')->willReturn('em-1');
        $email->method('getEntityType')->willReturn(Email::ENTITY_TYPE);

        $rdbRepo = $this->createMock(RDBRepository::class);
        $em = $this->createMock(EntityManager::class);
        $em->method('hasRepository')->willReturn(true);
        $em->method('getRepository')->willReturn($rdbRepo);
        $em->method('getEntityById')->willReturnCallback(static fn (string $t, string $id): ?Entity => match ("$t:$id") {
            'User:u-bob' => $secretUser,
            'User:u-alice' => $readableUser,
            'Email:em-1' => $email,
            default => null,
        });

        // Viewer has User READ=own (can read u-alice, CANNOT read u-bob), Email READ=all, Email.from FORBIDDEN!
        $acl = $this->createMock(Acl::class);
        $acl->method('checkAdmin')->willReturn(false);
        $aclMgr = $this->createMock(AclManager::class);
        $aclMgr->method('createUserAcl')->willReturn($acl);
        $aclMgr->method('checkScope')->willReturn(true);
        $aclMgr->method('getLevel')->willReturnCallback(
            static fn (User $u, string $s): string => $s === User::ENTITY_TYPE ? Table::LEVEL_OWN : Table::LEVEL_ALL
        );
        $aclMgr->method('tryCheck')->willReturnCallback(
            static fn (User $u, Entity $e): bool => $e->getId() !== 'u-bob'
        );
        $aclMgr->method('getScopeForbiddenFieldList')->willReturnCallback(
            static fn (User $u, string $s): array => $s === Email::ENTITY_TYPE ? ['from'] : []
        );
        $aclMgr->method('getScopeForbiddenAttributeList')->willReturn([]);
        $aclMgr->method('getScopeForbiddenLinkList')->willReturn([]);
        $aclMgr->method('checkField')->willReturnCallback(
            static fn (User $u, string $s, string $f): bool => !($s === Email::ENTITY_TYPE && $f === 'from')
        );

        $provider = $this->createMock(UserAclManagerProvider::class);
        $provider->method('get')->willReturn($aclMgr);

        $nac = new NoteAccessControl($provider, $this->createMock(Metadata::class));
        $nac->setEntityManager($em);

        // 1. Regular TYPE_POST note authored by unreadable u-bob MUST scrub createdBy*!
        $postNote = $this->makeNote('n-post', Note::TYPE_POST, [
            'parentType' => 'Account',
            'parentId' => 'acc-1',
            'createdById' => 'u-bob',
            'createdByName' => 'Bob Hidden',
            'createdByGender' => 'Male',
        ]);
        $nac->apply($postNote, $viewer);
        $this->assertFalse($postNote->has('createdById'), 'QA #159/#161 HIGH-4: NoteAccessControl::apply() must scrub unreadable createdById on regular Post notes.');
        $this->assertFalse($postNote->has('createdByName'), 'QA #159/#161 HIGH-4: NoteAccessControl::apply() must scrub unreadable createdByName on regular Post notes.');
        $this->assertFalse($postNote->has('createdByGender'), 'QA #159/#161 HIGH-4: NoteAccessControl::apply() must scrub unreadable createdByGender on regular Post notes.');

        // 2. TYPE_EMAIL_RECEIVED note with readable non-system createdById='u-alice' when Email.from is FORBIDDEN -> MUST clear createdBy*!
        $emRecNote = $this->makeNote('n-em-rec', Note::TYPE_EMAIL_RECEIVED, [
            'parentType' => 'Account',
            'parentId' => 'acc-1',
            'relatedType' => Email::ENTITY_TYPE,
            'relatedId' => 'em-1',
            'createdById' => 'u-alice',
            'createdByName' => 'Alice Self',
            'createdByGender' => 'Female',
            'data' => (object) ['emailId' => 'em-1'],
        ]);
        $nac->apply($emRecNote, $viewer);
        $this->assertFalse($emRecNote->has('createdById'), 'QA #159/#161 HIGH-4: applyEmailNote() must clear non-system createdById on TYPE_EMAIL_RECEIVED when Email.from is forbidden.');
        $this->assertFalse($emRecNote->has('createdByName'), 'QA #159/#161 HIGH-4: applyEmailNote() must clear non-system createdByName on TYPE_EMAIL_RECEIVED when Email.from is forbidden.');
    }

    public function testFinding6Sql3vlNullNoteTypeAndWithDeletedSystemUsers(): void
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('u-alice');
        $user->method('isSuperAdmin')->willReturn(false);
        $user->method('isEffectiveAdmin')->willReturn(false);

        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')->willReturnCallback(static fn (string $s): bool => $s !== Email::ENTITY_TYPE);
        $acl->method('checkAdmin')->willReturn(false);
        $acl->method('getLevel')->willReturnCallback(static fn (string $s): string => $s === Email::ENTITY_TYPE ? Table::LEVEL_NO : Table::LEVEL_TEAM);
        $acl->method('getScopeForbiddenFieldList')->willReturn([]);
        $acl->method('getScopeForbiddenAttributeList')->willReturn([]);
        $acl->method('getScopeForbiddenLinkList')->willReturn([]);
        $acl->method('checkField')->willReturn(true);

        $qh = $this->createQueryHelperWithAcl($acl, $user);

        // 1. textFilter with Email READ=no must use 3VL-safe IS_NULL:(type) OR type NOT IN (...)!
        $qText = $qh->buildBaseQueryBuilder(SearchParams::create()->withTextFilter('hello'))->build()->getRaw();
        $this->assertStringContainsString(
            'IS_NULL:(type):',
            (string) json_encode($qText['whereClause'] ?? []),
            'Finding #6: Email body exclusion on textFilter must include IS_NULL:(type) for SQL 3VL safety.'
        );

        // 2. createdById filter must include withDeleted=true on systemUsersQuery AND IS_NULL:(type) on Email exclusion!
        $qCreated = $qh->buildBaseQueryBuilder(
            SearchParams::create()->withWhere(Item::fromRaw(['type' => WhereItemType::EQUALS, 'attribute' => 'createdById', 'value' => 'u-alice']))
        )->build()->getRaw();
        $qCreatedJson = (string) json_encode($qCreated['whereClause'] ?? []);
        $this->assertStringContainsString('IS_NULL:(type):', $qCreatedJson, 'Finding #6: createdBy* Email exclusion must include IS_NULL:(type).');

        // Inspect systemUsersQuery inside createdById OR group for withDeleted=true!
        $hasWithDeletedSystemSub = false;
        $walk = static function (mixed $node) use (&$walk, &$hasWithDeletedSystemSub): void {
            if ($node instanceof Select) {
                $raw = $node->getRaw();
                if (($raw['from'] ?? null) === User::ENTITY_TYPE && ($raw['whereClause']['type'] ?? null) === User::TYPE_SYSTEM) {
                    if (!empty($raw['withDeleted'])) {
                        $hasWithDeletedSystemSub = true;
                    }
                }
                $walk($raw);

                return;
            }
            if (is_array($node)) {
                foreach ($node as $v) {
                    $walk($v);
                }
            }
        };
        $walk($qCreated['whereClause'] ?? []);
        $this->assertTrue($hasWithDeletedSystemSub, 'Finding #6: QueryHelper $systemUsersQuery must enable withDeleted() to preserve soft-deleted system authors.');
    }

    public function testCommit162AuditBoolFilterAndPrimaryFilterRejectedInCheckAttachmentSearchParams(): void
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('u-alice');
        $user->method('isSuperAdmin')->willReturn(false);
        $user->method('isEffectiveAdmin')->willReturn(false);

        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')->willReturn(true);
        $acl->method('getLevel')->willReturn(Table::LEVEL_ALL);

        $qh = $this->createQueryHelperWithAcl($acl, $user);

        // boolFilterList=['onlyMy'] must throw Forbidden (prevents bypassing Attachment.createdBy & Email.from ACL via OnlyMy!).
        $threwBool = false;
        try {
            $qh->checkAttachmentSearchParams(
                SearchParams::fromRaw(['boolFilterList' => ['onlyMy']]),
                [],
                ['createdBy'],
                [],
            );
        } catch (Forbidden) {
            $threwBool = true;
        }
        $this->assertTrue($threwBool, '#162 Audit: boolFilterList=[onlyMy] must be rejected by checkAttachmentSearchParams().');

        // Arbitrary primaryFilter must throw Forbidden (while null / '' / 'all' remain allowed).
        $threwPrimary = false;
        try {
            $qh->checkAttachmentSearchParams(
                SearchParams::fromRaw(['primaryFilter' => 'secretCustomFilter']),
                [],
                [],
                [],
            );
        } catch (Forbidden) {
            $threwPrimary = true;
        }
        $this->assertTrue($threwPrimary, '#162 Audit: Non-all primaryFilter must be rejected by checkAttachmentSearchParams().');

        // Positive control: primaryFilter='all' with empty boolFilterList remains allowed.
        $qh->checkAttachmentSearchParams(
            SearchParams::fromRaw(['primaryFilter' => 'all']),
            [],
            [],
            [],
        );
    }

    public function testR1Blocker1RangeBetweenAndWildcardContainsBlockedUnconditionally(): void
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('u-alice');
        $user->method('isSuperAdmin')->willReturn(false);
        $user->method('isEffectiveAdmin')->willReturn(false);

        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')->willReturn(true);
        $acl->method('checkAdmin')->willReturn(false);
        $acl->method('getLevel')->willReturnCallback(static fn (string $s): string => $s === User::ENTITY_TYPE ? Table::LEVEL_OWN : Table::LEVEL_ALL);
        $acl->method('getScopeForbiddenFieldList')->willReturn([]);
        $acl->method('getScopeForbiddenAttributeList')->willReturn([]);
        $acl->method('getScopeForbiddenLinkList')->willReturn([]);
        $acl->method('checkField')->willReturn(true);

        $qh = $this->createQueryHelperWithAcl($acl, $user);

        $oracleCases = [
            'between(users.id)' => ['type' => WhereItemType::BETWEEN, 'attribute' => 'users.id', 'value' => ['0', 'zzz']],
            'between(users.userName)' => ['type' => WhereItemType::BETWEEN, 'attribute' => 'users.userName', 'value' => ['a', 'z']],
            'gte(users.userName, empty)' => ['type' => WhereItemType::GREATER_THAN_OR_EQUALS, 'attribute' => 'users.userName', 'value' => ''],
            'gte(attachments.createdBy.userName, empty)' => ['type' => WhereItemType::GREATER_THAN_OR_EQUALS, 'attribute' => 'attachments.createdBy.userName', 'value' => ''],
            'contains(users.userName, %)' => ['type' => WhereItemType::CONTAINS, 'attribute' => 'users.userName', 'value' => '%'],
            'startsWith(users.userName, _)' => ['type' => WhereItemType::STARTS_WITH, 'attribute' => 'users.userName', 'value' => '_'],
            'endsWith(createdBy.userName, %_)' => ['type' => WhereItemType::ENDS_WITH, 'attribute' => 'createdBy.userName', 'value' => '%_'],
            'isNull(createdBy.firstName)' => ['type' => WhereItemType::IS_NULL, 'attribute' => 'createdBy.firstName'],
            'notEquals(createdBy.userName)' => ['type' => WhereItemType::NOT_EQUALS, 'attribute' => 'createdBy.userName', 'value' => 'alice'],
        ];

        foreach ($oracleCases as $label => $rawWhere) {
            $threw = false;

            try {
                $qh->buildBaseQueryBuilder(SearchParams::create()->withWhere(Item::fromRaw($rawWhere)));
            } catch (Forbidden) {
                $threw = true;
            }

            $this->assertTrue($threw, "R1 Blocker #1 / NB #1: '$label' must throw Forbidden under User READ=own.");
        }

        // Positive control (#155 R1 B1): bare createdById IS NULL & notEquals(createdById, 'u-alice') stay allowed.
        $qh->buildBaseQueryBuilder(
            SearchParams::create()->withWhere(Item::fromRaw(['type' => WhereItemType::IS_NULL, 'attribute' => 'createdById']))
        );
        $qh->buildBaseQueryBuilder(
            SearchParams::create()->withWhere(Item::fromRaw(['type' => WhereItemType::NOT_EQUALS, 'attribute' => 'createdById', 'value' => 'u-alice']))
        );
    }

    public function testR1Blocker2NonStringExplicitLinkIdsRejectedToPreventNumericCoercion(): void
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('u-alice');
        $user->method('isSuperAdmin')->willReturn(false);
        $user->method('isEffectiveAdmin')->willReturn(false);

        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')->willReturn(true);
        $acl->method('checkAdmin')->willReturn(false);
        $acl->method('getLevel')->willReturnCallback(
            static fn (string $s): string => in_array($s, [User::ENTITY_TYPE, Team::ENTITY_TYPE], true)
                ? Table::LEVEL_OWN
                : Table::LEVEL_ALL
        );
        $acl->method('getScopeForbiddenFieldList')->willReturn([]);
        $acl->method('getScopeForbiddenAttributeList')->willReturn([]);
        $acl->method('getScopeForbiddenLinkList')->willReturn([]);
        $acl->method('checkField')->willReturn(true);

        $qh = $this->createQueryHelperWithAcl($acl, $user, readableIds: ['u-alice', 'team-a']);

        $numericCases = [
            'linkedWith(users, [0])' => ['type' => WhereItemType::IS_LINKED_WITH, 'attribute' => 'users', 'value' => [0]],
            'linkedWith(users, [1])' => ['type' => WhereItemType::IS_LINKED_WITH, 'attribute' => 'users', 'value' => [1]],
            'linkedWith(users, 1)' => ['type' => WhereItemType::IS_LINKED_WITH, 'attribute' => 'users', 'value' => 1],
            'linkedWith(teams, [0])' => ['type' => WhereItemType::IS_LINKED_WITH, 'attribute' => 'teams', 'value' => [0]],
            'notLinkedWith(users, [1])' => ['type' => WhereItemType::IS_NOT_LINKED_WITH, 'attribute' => 'users', 'value' => [1]],
            'linkedWithAll(users, [u-alice, 0])' => ['type' => WhereItemType::IS_LINKED_WITH_ALL, 'attribute' => 'users', 'value' => ['u-alice', 0]],
        ];

        foreach ($numericCases as $label => $rawWhere) {
            $threw = false;

            try {
                $qh->buildBaseQueryBuilder(SearchParams::create()->withWhere(Item::fromRaw($rawWhere)));
            } catch (Forbidden) {
                $threw = true;
            }

            $this->assertTrue($threw, "R1 Blocker #2: '$label' must throw Forbidden to prevent MariaDB VARCHAR-to-numeric coercion.");
        }
    }

    public function testR1Blocker3NotificationScrubsOuterSenderForEmailReceivedSystemNoteAndNoOuterPerson(): void
    {
        $viewer = $this->createMock(User::class);
        $viewer->method('getId')->willReturn('u-viewer');
        $viewer->method('isSuperAdmin')->willReturn(false);
        $viewer->method('isEffectiveAdmin')->willReturn(false);
        $viewer->method('isPortal')->willReturn(false);

        $senderUser = new User(
            User::ENTITY_TYPE,
            [
                'attributes' => [
                    'id' => ['type' => Entity::ID],
                    'type' => ['type' => Entity::VARCHAR],
                    'firstName' => ['type' => Entity::VARCHAR],
                    'lastName' => ['type' => Entity::VARCHAR],
                    'emailAddress' => ['type' => Entity::VARCHAR],
                ],
            ],
            $this->createMock(EntityManager::class),
            $this->createMock(OrmHelper::class),
        );
        $senderUser->set([
            'id' => 'u-bob',
            'type' => User::TYPE_REGULAR,
            'firstName' => 'Bob',
            'lastName' => 'SecretEmail',
            'emailAddress' => 'bob@corp.test',
        ]);
        $senderUser->setAsFetched();

        $systemUser = new User(
            User::ENTITY_TYPE,
            [
                'attributes' => [
                    'id' => ['type' => Entity::ID],
                    'type' => ['type' => Entity::VARCHAR],
                ],
            ],
            $this->createMock(EntityManager::class),
            $this->createMock(OrmHelper::class),
        );
        $systemUser->set(['id' => 'system', 'type' => User::TYPE_SYSTEM]);
        $systemUser->setAsFetched();

        $email = $this->createMock(Entity::class);
        $email->method('getId')->willReturn('em-2');
        $email->method('getEntityType')->willReturn(Email::ENTITY_TYPE);

        // Case A: Note::TYPE_EMAIL_RECEIVED with note.createdById = 'system' (preserved by NoteAccessControl)
        // and note.data.person* scrubbed by NoteAccessControl (because User.emailAddress is forbidden).
        // Outer Notification has NO person*, only createdById='u-bob' + data.userId='u-bob'.
        $emailRecNote = $this->makeNote('note-em-rec-sys', Note::TYPE_EMAIL_RECEIVED, [
            'parentType' => 'Account',
            'parentId' => 'acc-1',
            'relatedType' => Email::ENTITY_TYPE,
            'relatedId' => 'em-2',
            'createdById' => 'system',
            'createdByName' => 'System',
            'data' => (object) [
                'emailId' => 'em-2',
                'fromString' => 'bob@corp.test',
                Note::DATA_ATTR_PERSON_TYPE => User::ENTITY_TYPE,
                Note::DATA_ATTR_PERSON_ID => 'u-bob',
                Note::DATA_ATTR_PERSON_NAME => 'Bob SecretEmail',
            ],
        ]);

        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')->willReturn(true);
        $acl->method('checkAdmin')->willReturn(false);
        $acl->method('getLevel')->willReturn(Table::LEVEL_ALL);
        $acl->method('tryCheck')->willReturn(true);
        $acl->method('getScopeForbiddenFieldList')->willReturnCallback(
            static fn (string $s): array => $s === User::ENTITY_TYPE ? ['emailAddress'] : []
        );
        $acl->method('getScopeForbiddenAttributeList')->willReturnCallback(
            static fn (string $s): array => $s === User::ENTITY_TYPE ? ['emailAddress'] : []
        );
        $acl->method('getScopeForbiddenLinkList')->willReturn([]);
        $acl->method('checkField')->willReturnCallback(
            static fn (string $s, string $f): bool => !($s === User::ENTITY_TYPE && $f === 'emailAddress')
        );

        $aclMgr = $this->createMock(AclManager::class);
        $aclMgr->method('checkScope')->willReturn(true);
        $aclMgr->method('getLevel')->willReturn(Table::LEVEL_ALL);
        $aclMgr->method('tryCheck')->willReturn(true);
        $aclMgr->method('createUserAcl')->willReturn($acl);
        $aclMgr->method('getScopeForbiddenFieldList')->willReturnCallback(
            static fn (User $u, string $s): array => $s === User::ENTITY_TYPE ? ['emailAddress'] : []
        );
        $aclMgr->method('getScopeForbiddenAttributeList')->willReturnCallback(
            static fn (User $u, string $s): array => $s === User::ENTITY_TYPE ? ['emailAddress'] : []
        );
        $aclMgr->method('getScopeForbiddenLinkList')->willReturn([]);
        $aclMgr->method('checkField')->willReturnCallback(
            static fn (User $u, string $s, string $f): bool => !($s === User::ENTITY_TYPE && $f === 'emailAddress')
        );

        $provider = $this->createMock(UserAclManagerProvider::class);
        $provider->method('get')->willReturn($aclMgr);

        $noteRepo = $this->createMock(RDBRepository::class);
        $noteRepo->method('getById')->with('note-em-rec-sys')->willReturn($emailRecNote);

        $rdbRepo = $this->createMock(RDBRepository::class);
        $em = $this->createMock(EntityManager::class);
        $em->method('hasRepository')->willReturn(true);
        $em->method('getRepository')->willReturn($rdbRepo);
        $em->method('getRDBRepositoryByClass')->willReturnCallback(static fn (string $c): RDBRepository => $c === Note::class ? $noteRepo : $rdbRepo);
        $em->method('getEntityById')->willReturnCallback(static fn (string $t, string $id): ?Entity => match ("$t:$id") {
            'User:u-bob' => $senderUser,
            'User:system' => $systemUser,
            'Email:em-2' => $email,
            default => null,
        });

        $nac = new NoteAccessControl($provider, $this->createMock(Metadata::class));
        $nac->setEntityManager($em);

        $notifSvc = new NotificationRecordService(
            $em,
            $acl,
            $this->createMock(Metadata::class),
            $nac,
            $this->createMock(SelectBuilderFactory::class),
            $this->createMock(Config::class),
            $this->createMock(PreferencesProvider::class),
        );
        $notifSvc->setUser($viewer);

        $outerNoteNotif = $this->makeNotification('notif-r1b3-a', Notification::TYPE_NOTE, [
            'relatedType' => Note::ENTITY_TYPE,
            'relatedId' => 'note-em-rec-sys',
            'createdById' => 'u-bob',
            'createdByName' => 'Bob SecretEmail',
            'data' => (object) [
                'noteId' => 'note-em-rec-sys',
                'userId' => 'u-bob',
                'userName' => 'Bob SecretEmail',
            ],
        ]);

        // Case B: Direct TYPE_EMAIL_RECEIVED notification with fromString + non-system userId/createdById and NO person*.
        $directEmailRec = $this->makeNotification('notif-r1b3-b', Notification::TYPE_EMAIL_RECEIVED, [
            'relatedType' => Email::ENTITY_TYPE,
            'relatedId' => 'em-2',
            'createdById' => 'u-bob',
            'createdByName' => 'Bob SecretEmail',
            'data' => (object) [
                'emailId' => 'em-2',
                'fromString' => 'bob@corp.test',
                'userId' => 'u-bob',
                'userName' => 'Bob SecretEmail',
                'createdByName' => 'Bob SecretEmail',
            ],
        ]);

        $ref = new \ReflectionMethod($notifSvc, 'prepareListItem');

        $colA = new EntityCollection([$outerNoteNotif], Notification::ENTITY_TYPE);
        $cntA = 1;
        $ref->invokeArgs($notifSvc, [$outerNoteNotif, 0, $colA, &$cntA, $viewer]);

        $this->assertFalse($outerNoteNotif->has('createdById'), 'R1 Blocker #3 Case A: Outer TYPE_NOTE wrapping EmailReceived must clear createdById when note person* was scrubbed.');
        $this->assertObjectNotHasProperty('userId', $outerNoteNotif->getData(), 'R1 Blocker #3 Case A: Outer TYPE_NOTE wrapping EmailReceived must unset data->userId when note person* was scrubbed.');
        $this->assertObjectNotHasProperty('userName', $outerNoteNotif->getData(), 'R1 Blocker #3 Case A: Outer TYPE_NOTE wrapping EmailReceived must unset data->userName when note person* was scrubbed.');

        $colB = new EntityCollection([$directEmailRec], Notification::ENTITY_TYPE);
        $cntB = 1;
        $ref->invokeArgs($notifSvc, [$directEmailRec, 0, $colB, &$cntB, $viewer]);

        $this->assertFalse($directEmailRec->has('createdById'), 'R1 Blocker #3 Case B: Direct TYPE_EMAIL_RECEIVED with fromString and no person* must clear createdById when User.emailAddress is forbidden.');
        $this->assertObjectNotHasProperty('userId', $directEmailRec->getData(), 'R1 Blocker #3 Case B: Direct TYPE_EMAIL_RECEIVED with fromString and no person* must unset data->userId when User.emailAddress is forbidden.');
        $this->assertObjectNotHasProperty('userName', $directEmailRec->getData(), 'R1 Blocker #3 Case B: Direct TYPE_EMAIL_RECEIVED with fromString and no person* must unset data->userName when User.emailAddress is forbidden.');
    }

    public function testR2Blockers1To3DateRangeSubqueryInAndNumericCoercionBlocked(): void
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('u-alice');
        $user->method('isSuperAdmin')->willReturn(false);
        $user->method('isEffectiveAdmin')->willReturn(false);

        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')->willReturn(true);
        $acl->method('checkAdmin')->willReturn(false);
        $acl->method('getLevel')->willReturnCallback(
            static fn (string $s): string => in_array($s, [User::ENTITY_TYPE, Team::ENTITY_TYPE], true)
                ? Table::LEVEL_OWN
                : Table::LEVEL_ALL
        );
        $acl->method('getScopeForbiddenFieldList')->willReturn([]);
        $acl->method('getScopeForbiddenAttributeList')->willReturn([]);
        $acl->method('getScopeForbiddenLinkList')->willReturn([]);
        $acl->method('checkField')->willReturn(true);

        $qh = $this->createQueryHelperWithAcl($acl, $user, readableIds: ['u-alice', 'team-a']);

        $cases = [
            // R2 Blocker #1: date-range & array-existence & isTrue operators
            'past(users.createdAt)' => ['type' => WhereItemType::PAST, 'attribute' => 'users.createdAt'],
            'olderThanXDays(users.createdAt, 0)' => ['type' => WhereItemType::OLDER_THAN_X_DAYS, 'attribute' => 'users.createdAt', 'value' => 0],
            'lastXDays(attachments.createdBy.createdAt, 99999)' => ['type' => WhereItemType::LAST_X_DAYS, 'attribute' => 'attachments.createdBy.createdAt', 'value' => 99999],
            'afterXDays(teams.createdAt, -99999)' => ['type' => WhereItemType::AFTER_X_DAYS, 'attribute' => 'teams.createdAt', 'value' => -99999],
            'arrayIsNotEmpty(users.type)' => ['type' => WhereItemType::ARRAY_IS_NOT_EMPTY, 'attribute' => 'users.type'],
            'isTrue(users.isActive)' => ['type' => WhereItemType::IS_TRUE, 'attribute' => 'users.isActive'],
            // R2 Blocker #2: SUBQUERY_IN wrapping isLinked('users')
            'subQueryIn(isLinked(users))' => [
                'type' => WhereItemType::SUBQUERY_IN,
                'value' => [['type' => WhereItemType::IS_LINKED_WITH_ANY, 'attribute' => 'users']],
            ],
            // R2 Blocker #3: MariaDB 11.4 VARCHAR-to-numeric coercion on EQUALS/IN
            'equals(users.id, 0)' => ['type' => WhereItemType::EQUALS, 'attribute' => 'users.id', 'value' => 0],
            'equals(users.userName, 0)' => ['type' => WhereItemType::EQUALS, 'attribute' => 'users.userName', 'value' => 0],
            'in(attachments.createdBy.userName, [0])' => ['type' => WhereItemType::IN, 'attribute' => 'attachments.createdBy.userName', 'value' => [0]],
            'equals(attachments.createdById, 0)' => ['type' => WhereItemType::EQUALS, 'attribute' => 'attachments.createdById', 'value' => 0],
            'notEquals(createdById, 0)' => ['type' => WhereItemType::NOT_EQUALS, 'attribute' => 'createdById', 'value' => 0],
            // R2 NB #1: empty/null explicit link value
            'linkedWith(users, [])' => ['type' => WhereItemType::IS_LINKED_WITH, 'attribute' => 'users', 'value' => []],
            'linkedWith(users, null)' => ['type' => WhereItemType::IS_LINKED_WITH, 'attribute' => 'users', 'value' => null],
        ];

        foreach ($cases as $label => $rawWhere) {
            $threw = false;

            try {
                $qh->buildBaseQueryBuilder(SearchParams::create()->withWhere(Item::fromRaw($rawWhere)));
            } catch (Forbidden) {
                $threw = true;
            }

            $this->assertTrue($threw, "R2 Blocker #1-#3: '$label' must throw Forbidden under restricted User/Team READ.");
        }
    }

    public function testR2Blocker4NoteAccessControlScrubsCreatedByWhenFromStringWithoutPersonAttrs(): void
    {
        $viewer = $this->createMock(User::class);
        $viewer->method('getId')->willReturn('u-viewer');
        $viewer->method('isSuperAdmin')->willReturn(false);
        $viewer->method('isEffectiveAdmin')->willReturn(false);

        $senderUser = new User(
            User::ENTITY_TYPE,
            [
                'attributes' => [
                    'id' => ['type' => Entity::ID],
                    'type' => ['type' => Entity::VARCHAR],
                    'firstName' => ['type' => Entity::VARCHAR],
                    'lastName' => ['type' => Entity::VARCHAR],
                    'emailAddress' => ['type' => Entity::VARCHAR],
                ],
            ],
            $this->createMock(EntityManager::class),
            $this->createMock(OrmHelper::class),
        );
        $senderUser->set([
            'id' => 'u-bob',
            'type' => User::TYPE_REGULAR,
            'firstName' => 'Bob',
            'lastName' => 'SecretEmail',
            'emailAddress' => 'bob@corp.test',
        ]);
        $senderUser->setAsFetched();

        $email = $this->createMock(Entity::class);
        $email->method('getId')->willReturn('em-r2b4');
        $email->method('getEntityType')->willReturn(Email::ENTITY_TYPE);

        $acl = $this->createMock(Acl::class);
        $acl->method('checkAdmin')->willReturn(false);

        $aclMgr = $this->createMock(AclManager::class);
        $aclMgr->method('checkScope')->willReturn(true);
        $aclMgr->method('getLevel')->willReturn(Table::LEVEL_ALL);
        $aclMgr->method('tryCheck')->willReturn(true);
        $aclMgr->method('createUserAcl')->willReturn($acl);
        $aclMgr->method('getScopeForbiddenFieldList')->willReturnCallback(
            static fn (User $u, string $s): array => $s === User::ENTITY_TYPE ? ['emailAddress'] : []
        );
        $aclMgr->method('getScopeForbiddenAttributeList')->willReturnCallback(
            static fn (User $u, string $s): array => $s === User::ENTITY_TYPE ? ['emailAddress'] : []
        );
        $aclMgr->method('getScopeForbiddenLinkList')->willReturn([]);
        $aclMgr->method('checkField')->willReturnCallback(
            static fn (User $u, string $s, string $f): bool => !($s === User::ENTITY_TYPE && $f === 'emailAddress')
        );

        $provider = $this->createMock(UserAclManagerProvider::class);
        $provider->method('get')->willReturn($aclMgr);

        $rdbRepo = $this->createMock(RDBRepository::class);
        $em = $this->createMock(EntityManager::class);
        $em->method('hasRepository')->willReturn(true);
        $em->method('getRepository')->willReturn($rdbRepo);
        $em->method('getEntityById')->willReturnCallback(static fn (string $t, string $id): ?Entity => match ("$t:$id") {
            'User:u-bob' => $senderUser,
            'Email:em-r2b4' => $email,
            default => null,
        });

        $nac = new NoteAccessControl($provider, $this->createMock(Metadata::class));
        $nac->setEntityManager($em);

        // EmailSent note with data->fromString and NO data->personEntity* while User.emailAddress is READ-forbidden.
        $emailSentNoPerson = $this->makeNote('note-r2b4', Note::TYPE_EMAIL_SENT, [
            'parentType' => 'Account',
            'parentId' => 'acc-1',
            'relatedType' => Email::ENTITY_TYPE,
            'relatedId' => 'em-r2b4',
            'createdById' => 'u-bob',
            'createdByName' => 'Bob SecretEmail',
            'createdByGender' => 'Male',
            'data' => (object) [
                'emailId' => 'em-r2b4',
                Note::DATA_ATTR_FROM_STRING => 'bob@corp.test',
            ],
        ]);

        $nac->apply($emailSentNoPerson, $viewer);

        $this->assertFalse($emailSentNoPerson->has('createdById'), 'R2 Blocker #4: NoteAccessControl must clear createdById when fromString is present without person* and User.emailAddress is forbidden.');
        $this->assertFalse($emailSentNoPerson->has('createdByName'), 'R2 Blocker #4: NoteAccessControl must clear createdByName when fromString is present without person* and User.emailAddress is forbidden.');
        $this->assertFalse($emailSentNoPerson->has('createdByGender'), 'R2 Blocker #4: NoteAccessControl must clear createdByGender when fromString is present without person* and User.emailAddress is forbidden.');
    }
}
