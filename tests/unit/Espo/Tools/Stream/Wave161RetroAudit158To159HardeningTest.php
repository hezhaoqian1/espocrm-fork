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
use Espo\Core\Field\LinkParent;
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
use Espo\ORM\Type\AttributeType;
use Espo\Tools\Notification\RecordService as NotificationRecordService;
use Espo\Tools\Stream\GlobalRecordService;
use Espo\Tools\Stream\MassNotePreparator;
use Espo\Tools\Stream\NoteAccessControl;
use Espo\Tools\Stream\RecordService as StreamRecordService;
use Espo\Tools\Stream\RecordService\Helper as StreamHelper;
use Espo\Tools\Stream\RecordService\NoteHelper;
use Espo\Tools\Stream\RecordService\QueryHelper;
use Espo\Tools\User\PreferencesProvider;
use PHPUnit\Framework\TestCase;
use stdClass;

class Wave161RetroAudit158To159HardeningTest extends TestCase
{
    /**
     * @param array<string, mixed> $attrs
     */
    private function makeNotification(string $id, string $type, array $attrs = [], ?LinkParent $related = null): Notification
    {
        $n = $this->getMockBuilder(Notification::class)
            ->setConstructorArgs([
                Notification::ENTITY_TYPE,
                [
                    'attributes' => [
                        'id' => ['type' => AttributeType::ID],
                        'type' => ['type' => AttributeType::VARCHAR],
                        'number' => ['type' => AttributeType::INT],
                        'read' => ['type' => AttributeType::BOOL],
                        'relatedId' => ['type' => AttributeType::FOREIGN_ID],
                        'relatedType' => ['type' => AttributeType::VARCHAR],
                        'relatedName' => ['type' => AttributeType::VARCHAR, 'notStorable' => true],
                        'createdById' => ['type' => AttributeType::FOREIGN_ID],
                        'createdByName' => ['type' => AttributeType::VARCHAR, 'notStorable' => true],
                        'data' => ['type' => AttributeType::JSON_OBJECT],
                        'noteData' => ['type' => AttributeType::JSON_OBJECT, 'notStorable' => true],
                    ],
                ],
            ])
            ->onlyMethods(['getRelated', 'getCreatedBy', 'loadParentNameField'])
            ->getMock();
        $n->method('getRelated')->willReturn($related);
        $n->method('getCreatedBy')->willReturn(null);
        $n->set(array_merge(['id' => $id, 'type' => $type, 'read' => false], $attrs));
        $n->setAsFetched();

        return $n;
    }

    /**
     * @param array<string, mixed> $attrs
     */
    private function makeNote(string $id, string $type = Note::TYPE_POST, array $attrs = []): Note
    {
        $note = $this->getMockBuilder(Note::class)
            ->setConstructorArgs([
                Note::ENTITY_TYPE,
                [
                    'attributes' => [
                        'id' => ['type' => AttributeType::ID],
                        'number' => ['type' => AttributeType::INT],
                        'type' => ['type' => AttributeType::VARCHAR],
                        'isGlobal' => ['type' => AttributeType::BOOL],
                        'isInternal' => ['type' => AttributeType::BOOL],
                        'parentId' => ['type' => AttributeType::FOREIGN_ID],
                        'parentType' => ['type' => AttributeType::VARCHAR],
                        'parentName' => ['type' => AttributeType::VARCHAR],
                        'relatedId' => ['type' => AttributeType::FOREIGN_ID],
                        'relatedType' => ['type' => AttributeType::VARCHAR],
                        'relatedName' => ['type' => AttributeType::VARCHAR],
                        'createdById' => ['type' => AttributeType::FOREIGN_ID],
                        'createdByName' => ['type' => AttributeType::VARCHAR],
                        'createdByGender' => ['type' => AttributeType::VARCHAR],
                        'modifiedById' => ['type' => AttributeType::FOREIGN_ID],
                        'modifiedByName' => ['type' => AttributeType::VARCHAR],
                        'usersIds' => ['type' => AttributeType::JSON_ARRAY],
                        'usersNames' => ['type' => AttributeType::JSON_OBJECT],
                        'data' => ['type' => AttributeType::JSON_OBJECT],
                    ],
                ],
            ])
            ->onlyMethods(['loadParentNameField', 'loadLinkMultipleField', 'loadAdditionalFields'])
            ->getMock();
        $note->set(array_merge([
            'id' => $id,
            'type' => $type,
            'isGlobal' => false,
            'isInternal' => false,
            'data' => (object) [],
        ], $attrs));
        $note->setAsFetched();

        return $note;
    }

    /**
     * @param array<string, mixed> $extra
     */
    private function makeAttachment(string $id, array $extra = []): Attachment
    {
        $att = new Attachment(Attachment::ENTITY_TYPE, [
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'name' => ['type' => Entity::VARCHAR],
                'type' => ['type' => Entity::VARCHAR],
                'size' => ['type' => Entity::INT],
                'parentType' => ['type' => Entity::VARCHAR],
                'parentId' => ['type' => Entity::FOREIGN_ID],
                'createdAt' => ['type' => Entity::DATETIME],
                'createdById' => ['type' => Entity::FOREIGN_ID],
                'createdByName' => ['type' => Entity::VARCHAR],
            ],
        ]);
        $att->set(array_merge(['id' => $id, 'name' => 'doc.pdf', 'parentType' => Note::ENTITY_TYPE], $extra));
        $att->setAsFetched();

        return $att;
    }

    public function testScrubAttachmentsCollectionHardensScopedOAuthSuperAdminAndLoadsSoftDeletedAuthors(): void
    {
        $account = $this->createMock(Entity::class);
        $account->method('getId')->willReturn('acc-1');
        $account->method('getEntityType')->willReturn('Account');

        $helper = $this->createMock(StreamHelper::class);
        $helper->method('getOnlyTeamEntityTypeList')->willReturn([]);
        $helper->method('getOnlyOwnEntityTypeList')->willReturn([]);
        $helper->method('getIgnoreScopeList')->willReturn([]);

        // 1. Finding #1 [HIGH]: Scoped OAuth SuperAdmin (isSuperAdmin=true, isEffectiveAdmin=false, User READ=no)
        //    MUST NOT bypass scrubAttachmentsCollection()!
        $scopedSuper = $this->createMock(User::class);
        $scopedSuper->method('getId')->willReturn('u-super');
        $scopedSuper->method('isPortal')->willReturn(false);
        $scopedSuper->method('isSuperAdmin')->willReturn(true);
        $scopedSuper->method('isEffectiveAdmin')->willReturn(false);

        $aclScoped = $this->createMock(Acl::class);
        $aclScoped->method('checkEntity')->willReturn(true);
        $aclScoped->method('checkAdmin')->willReturn(false);
        $aclScoped->method('checkScope')->willReturnCallback(static fn (string $s): bool => $s !== User::ENTITY_TYPE);
        $aclScoped->method('getLevel')->willReturnCallback(static fn (string $s): string => $s === User::ENTITY_TYPE ? Table::LEVEL_NO : Table::LEVEL_ALL);
        $aclScoped->method('getScopeForbiddenFieldList')->willReturn([]);
        $aclScoped->method('getScopeForbiddenAttributeList')->willReturn([]);
        $aclScoped->method('getScopeForbiddenLinkList')->willReturn([]);
        $aclScoped->method('checkField')->willReturn(true);
        $aclScoped->method('tryCheck')->willReturn(false);

        $attScoped = $this->makeAttachment('att-scoped', [
            'parentId' => 'note-1',
            'createdById' => 'u-victim',
            'createdByName' => 'Hidden Victim',
        ]);

        $attSb = $this->createMock(RDBSelectBuilder::class);
        $attSb->method('find')->willReturn(new EntityCollection([$attScoped], Attachment::ENTITY_TYPE));
        $attSb->method('count')->willReturn(1);
        $attRepo = $this->createMock(RDBRepository::class);
        $attRepo->method('clone')->willReturn($attSb);

        $userSbEmpty = $this->createMock(RDBSelectBuilder::class);
        $userSbEmpty->method('where')->willReturnSelf();
        $userSbEmpty->method('find')->willReturn(new EntityCollection([], User::ENTITY_TYPE));
        $userRepoEmpty = $this->createMock(RDBRepository::class);
        $userRepoEmpty->method('where')->willReturn($userSbEmpty);
        $userRepoEmpty->method('clone')->willReturn($userSbEmpty);

        $noteRepo = $this->createMock(RDBRepository::class);
        $noteSb = $this->createMock(RDBSelectBuilder::class);
        $noteSb->method('where')->willReturnSelf();
        $noteSb->method('select')->willReturnSelf();
        $noteSb->method('find')->willReturn(new EntityCollection([$this->makeNote('note-1')], Note::ENTITY_TYPE));
        $noteRepo->method('select')->willReturn($noteSb);

        $emScoped = $this->createMock(EntityManager::class);
        $emScoped->method('hasRepository')->willReturn(true);
        $emScoped->method('getRepository')->willReturn($attRepo);
        $emScoped->method('getQueryBuilder')->willReturnCallback(static fn (): QueryBuilder => new QueryBuilder());
        $emScoped->method('getEntityById')->with('Account', 'acc-1')->willReturn($account);
        $emScoped->method('getRDBRepositoryByClass')->willReturnCallback(static fn (string $c): RDBRepository => match ($c) {
            Attachment::class => $attRepo,
            User::class => $userRepoEmpty,
            Note::class => $noteRepo,
            default => $attRepo,
        });

        $coreSb = $this->createMock(CoreSelectBuilder::class);
        $coreSb->method('from')->willReturn($coreSb);
        $coreSb->method('withSearchParams')->willReturn($coreSb);
        $coreSb->method('withComplexExpressionsForbidden')->willReturn($coreSb);
        $coreSb->method('withWherePermissionCheck')->willReturn($coreSb);
        $coreSb->method('buildQueryBuilder')->willReturnCallback(static fn (): SelectBuilder => SelectBuilder::create()->from(Attachment::ENTITY_TYPE));
        $sbf = $this->createMock(SelectBuilderFactory::class);
        $sbf->method('create')->willReturn($coreSb);

        $qhScoped = new QueryHelper($emScoped, $sbf, $this->createMock(AclManager::class), $helper, new Scanner($emScoped));
        $qhScoped->setAcl($aclScoped);
        $qhScoped->setUser($scopedSuper);

        $svcScoped = new StreamRecordService(
            $emScoped,
            $scopedSuper,
            $aclScoped,
            $this->createMock(NoteAccessControl::class),
            $helper,
            $qhScoped,
            $this->createMock(NoteHelper::class),
            $this->createMock(MassNotePreparator::class),
            $sbf,
        );
        $resScoped = $svcScoped->findAttachments($account, SearchParams::create());
        $scopedItems = [...$resScoped->getCollection()];
        $this->assertFalse($scopedItems[0]->has('createdById'), 'Finding #1: Scoped OAuth SuperAdmin must NOT bypass scrubAttachmentsCollection() createdById.');
        $this->assertFalse($scopedItems[0]->has('createdByName'), 'Finding #1: Scoped OAuth SuperAdmin must NOT bypass scrubAttachmentsCollection() createdByName.');

        // 2. Finding #6 [MEDIUM]: Soft-deleted regular employee author MUST be fetched via withDeleted() and preserved
        //    for a non-SuperAdmin with User READ=all!
        $regularViewer = $this->createMock(User::class);
        $regularViewer->method('getId')->willReturn('u-reg');
        $regularViewer->method('isPortal')->willReturn(false);
        $regularViewer->method('isSuperAdmin')->willReturn(false);
        $regularViewer->method('isEffectiveAdmin')->willReturn(false);

        $formerEmployee = $this->createMock(User::class);
        $formerEmployee->method('getId')->willReturn('u-former');
        $formerEmployee->method('isSystem')->willReturn(false);

        $attByFormer = $this->makeAttachment('att-former', [
            'parentId' => 'note-1',
            'createdById' => 'u-former',
            'createdByName' => 'Former Employee',
        ]);

        $attSb2 = $this->createMock(RDBSelectBuilder::class);
        $attSb2->method('find')->willReturn(new EntityCollection([$attByFormer], Attachment::ENTITY_TYPE));
        $attSb2->method('count')->willReturn(1);
        $attRepo2 = $this->createMock(RDBRepository::class);
        $attRepo2->method('clone')->willReturn($attSb2);

        $capturedUserQuery = null;
        $userSbWithDeleted = $this->createMock(RDBSelectBuilder::class);
        $userSbWithDeleted->method('find')->willReturn(new EntityCollection([$formerEmployee], User::ENTITY_TYPE));
        $userSbNoDeleted = $this->createMock(RDBSelectBuilder::class);
        $userSbNoDeleted->method('find')->willReturn(new EntityCollection([], User::ENTITY_TYPE));

        $userRepoDeletedAware = $this->createMock(RDBRepository::class);
        $userRepoDeletedAware->method('where')->willReturn($userSbNoDeleted);
        $userRepoDeletedAware->method('clone')->willReturnCallback(static function (Select $q) use (&$capturedUserQuery, $userSbWithDeleted, $userSbNoDeleted): RDBSelectBuilder {
            $capturedUserQuery = $q;

            return ($q->getRaw()['withDeleted'] ?? false) === true ? $userSbWithDeleted : $userSbNoDeleted;
        });

        $emFormer = $this->createMock(EntityManager::class);
        $emFormer->method('hasRepository')->willReturn(true);
        $emFormer->method('getRepository')->willReturn($attRepo2);
        $emFormer->method('getQueryBuilder')->willReturnCallback(static fn (): QueryBuilder => new QueryBuilder());
        $emFormer->method('getEntityById')->with('Account', 'acc-1')->willReturn($account);
        $emFormer->method('getRDBRepositoryByClass')->willReturnCallback(static fn (string $c): RDBRepository => match ($c) {
            Attachment::class => $attRepo2,
            User::class => $userRepoDeletedAware,
            Note::class => $noteRepo,
            default => $attRepo2,
        });

        $aclAllUsers = $this->createMock(Acl::class);
        $aclAllUsers->method('checkEntity')->willReturn(true);
        $aclAllUsers->method('checkAdmin')->willReturn(false);
        $aclAllUsers->method('checkScope')->willReturn(true);
        $aclAllUsers->method('getLevel')->willReturn(Table::LEVEL_ALL);
        $aclAllUsers->method('getScopeForbiddenFieldList')->willReturn([]);
        $aclAllUsers->method('getScopeForbiddenAttributeList')->willReturn([]);
        $aclAllUsers->method('getScopeForbiddenLinkList')->willReturn([]);
        $aclAllUsers->method('checkField')->willReturn(true);
        $aclAllUsers->method('tryCheck')->willReturn(true);

        $qhFormer = new QueryHelper($emFormer, $sbf, $this->createMock(AclManager::class), $helper, new Scanner($emFormer));
        $qhFormer->setAcl($aclAllUsers);
        $qhFormer->setUser($regularViewer);

        $svcFormer = new StreamRecordService(
            $emFormer,
            $regularViewer,
            $aclAllUsers,
            $this->createMock(NoteAccessControl::class),
            $helper,
            $qhFormer,
            $this->createMock(NoteHelper::class),
            $this->createMock(MassNotePreparator::class),
            $sbf,
        );
        $resFormer = $svcFormer->findAttachments($account, SearchParams::create());
        $formerItems = [...$resFormer->getCollection()];
        $this->assertInstanceOf(Select::class, $capturedUserQuery, 'Finding #6: scrubAttachmentsCollection() must query User authors with SelectBuilder::withDeleted().');
        $this->assertSame('u-former', $formerItems[0]->get('createdById'), 'Finding #6: Soft-deleted readable former employee author must be preserved.');
        $this->assertSame('Former Employee', $formerItems[0]->get('createdByName'), 'Finding #6: Soft-deleted readable former employee name must be preserved.');
    }

    public function testQueryHelperClosesOrSubqueryNotInAndAttachmentsCreatedByExistenceOracles(): void
    {
        $readableUserStub = $this->createMock(User::class);
        $readableUserStub->method('getId')->willReturn('u-readable');
        $userRepoSb = $this->createMock(RDBSelectBuilder::class);
        $userRepoSb->method('find')->willReturn(new EntityCollection([$readableUserStub], User::ENTITY_TYPE));
        $userRepo = $this->createMock(RDBRepository::class);
        $userRepo->method('clone')->willReturn($userRepoSb);

        $em = $this->createMock(EntityManager::class);
        $em->method('hasRepository')->willReturn(true);
        $em->method('getRepository')->willReturn($userRepo);
        $em->method('getRDBRepository')->willReturn($userRepo);
        $em->method('getQueryBuilder')->willReturnCallback(static fn (): QueryBuilder => new QueryBuilder());

        $coreSb = $this->createMock(CoreSelectBuilder::class);
        $coreSb->method('from')->willReturn($coreSb);
        $coreSb->method('withComplexExpressionsForbidden')->willReturn($coreSb);
        $coreSb->method('withWherePermissionCheck')->willReturn($coreSb);
        $coreSb->method('withSearchParams')->willReturn($coreSb);
        $coreSb->method('withAccessControlFilter')->willReturn($coreSb);
        $coreSb->method('buildQueryBuilder')->willReturnCallback(static fn (): SelectBuilder => SelectBuilder::create()->from(Note::ENTITY_TYPE));
        $sbf = $this->createMock(SelectBuilderFactory::class);
        $sbf->method('create')->willReturn($coreSb);

        $regularUser = $this->createMock(User::class);
        $regularUser->method('isSuperAdmin')->willReturn(false);
        $regularUser->method('isEffectiveAdmin')->willReturn(false);

        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')->willReturn(true);
        $acl->method('checkAdmin')->willReturn(false);
        $acl->method('getLevel')->willReturnCallback(static fn (string $s): string => $s === Team::ENTITY_TYPE ? Table::LEVEL_TEAM : Table::LEVEL_ALL);
        $acl->method('getScopeForbiddenFieldList')->willReturn([]);
        $acl->method('getScopeForbiddenAttributeList')->willReturn([]);
        $acl->method('getScopeForbiddenLinkList')->willReturn([]);
        $acl->method('checkField')->willReturn(true);

        $qh = new QueryHelper($em, $sbf, $this->createMock(AclManager::class), $this->createMock(StreamHelper::class), new Scanner($em));
        $qh->setAcl($acl);
        $qh->setUser($regularUser);

        $oracleCases = [
            'OR(id, isLinked(users))' => Item::fromRaw([
                'type' => WhereItemType::OR,
                'value' => [
                    ['type' => WhereItemType::EQUALS, 'attribute' => 'id', 'value' => 'n-target'],
                    ['type' => WhereItemType::IS_LINKED_WITH_ANY, 'attribute' => 'users'],
                ],
            ]),
            'OR(id, isLinked(teams))' => Item::fromRaw([
                'type' => WhereItemType::OR,
                'value' => [
                    ['type' => WhereItemType::EQUALS, 'attribute' => 'id', 'value' => 'n-target'],
                    ['type' => WhereItemType::IS_LINKED_WITH_ANY, 'attribute' => 'teams'],
                ],
            ]),
            'SUBQUERY_NOT_IN(linkedWith(users, dummy))' => Item::fromRaw([
                'type' => WhereItemType::SUBQUERY_NOT_IN,
                'value' => [
                    ['type' => WhereItemType::IS_LINKED_WITH, 'attribute' => 'users', 'value' => ['__dummy__']],
                ],
            ]),
            'NOT(equals(users.id, dummy))' => Item::fromRaw([
                'type' => WhereItemType::NOT,
                'value' => [
                    ['type' => WhereItemType::EQUALS, 'attribute' => 'users.id', 'value' => '__dummy__'],
                ],
            ]),
            'isNull(attachments.createdById)' => Item::fromRaw([
                'type' => WhereItemType::IS_NULL,
                'attribute' => 'attachments.createdById',
            ]),
            'OR(id, equals(attachments.createdById, dummy))' => Item::fromRaw([
                'type' => WhereItemType::OR,
                'value' => [
                    ['type' => WhereItemType::EQUALS, 'attribute' => 'id', 'value' => 'n-target'],
                    ['type' => WhereItemType::EQUALS, 'attribute' => 'attachments.createdById', 'value' => '__dummy__'],
                ],
            ]),
            '#161 R1 B1: notEquals(users.id, dummy)' => Item::fromRaw([
                'type' => WhereItemType::NOT_EQUALS,
                'attribute' => 'users.id',
                'value' => '__dummy__',
            ]),
            '#161 R1 B1: notLike(teams.name, dummy)' => Item::fromRaw([
                'type' => WhereItemType::NOT_LIKE,
                'attribute' => 'teams.name',
                'value' => '__dummy__',
            ]),
            '#161 R1 B1: equals(users.id, null)' => Item::fromRaw([
                'type' => WhereItemType::EQUALS,
                'attribute' => 'users.id',
                'value' => null,
            ]),
            '#161 R1 B1: notLike(attachments.createdByName, dummy)' => Item::fromRaw([
                'type' => WhereItemType::NOT_LIKE,
                'attribute' => 'attachments.createdByName',
                'value' => '__dummy__',
            ]),
            '#161 R1 B1: in(attachments.createdById, [null])' => Item::fromRaw([
                'type' => WhereItemType::IN,
                'attribute' => 'attachments.createdById',
                'value' => [null],
            ]),
        ];

        foreach ($oracleCases as $label => $where) {
            $threw = false;
            try {
                $qh->buildBaseQueryBuilder(SearchParams::create()->withWhere($where));
            } catch (Forbidden) {
                $threw = true;
            }
            $this->assertTrue($threw, "Finding #2: $label must throw Forbidden to close NOT EXISTS existence oracle.");
        }

        // Positive control: top-level OR with explicit-ID linkedWith(users, ['u-readable']) does NOT attach NOT EXISTS -> still allowed!
        $validOrExplicit = Item::fromRaw([
            'type' => WhereItemType::OR,
            'value' => [
                ['type' => WhereItemType::EQUALS, 'attribute' => 'id', 'value' => 'n-1'],
                ['type' => WhereItemType::IS_LINKED_WITH, 'attribute' => 'users', 'value' => ['u-readable']],
            ],
        ]);
        $this->assertNotNull($qh->buildBaseQueryBuilder(SearchParams::create()->withWhere($validOrExplicit))->build());
    }

    public function testNotificationTypeNoteWrappingEmailSentScrubsOuterEmailFromFields(): void
    {
        $viewer = $this->createMock(User::class);
        $viewer->method('getId')->willReturn('u-viewer');
        $viewer->method('isSuperAdmin')->willReturn(false);
        $viewer->method('isEffectiveAdmin')->willReturn(false);
        $viewer->method('isPortal')->willReturn(false);

        $senderUser = $this->createMock(User::class);
        $senderUser->method('getId')->willReturn('u-sender');
        $senderUser->method('isSystem')->willReturn(false);

        $emailSentNote = $this->makeNote('note-em-sent', Note::TYPE_EMAIL_SENT, [
            'parentType' => 'Account',
            'parentId' => 'acc-1',
            'relatedType' => Email::ENTITY_TYPE,
            'relatedId' => 'em-1',
            'createdById' => 'u-sender',
            'createdByName' => 'CEO Sender',
        ]);

        $noteRepo = $this->createMock(RDBRepository::class);
        $noteRepo->method('getById')->with('note-em-sent')->willReturn($emailSentNote);

        $dummyRdb = $this->createMock(RDBRepository::class);
        $em = $this->createMock(EntityManager::class);
        $em->method('hasRepository')->willReturn(true);
        $em->method('getRepository')->willReturn($dummyRdb);
        $em->method('getRDBRepositoryByClass')->willReturnCallback(static fn (string $c): RDBRepository => $c === Note::class ? $noteRepo : $dummyRdb);
        $em->method('getEntityById')->willReturnCallback(static fn (string $t, string $id): ?Entity => match ("$t:$id") {
            'User:u-sender' => $senderUser,
            default => null,
        });

        // Email READ=all, User READ=all, BUT Email.from is READ-forbidden!
        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')->willReturn(true);
        $acl->method('tryCheck')->willReturn(true);
        $acl->method('getLevel')->willReturn(Table::LEVEL_ALL);
        $acl->method('getScopeForbiddenFieldList')->willReturnCallback(static fn (string $s): array => $s === Email::ENTITY_TYPE ? ['from'] : []);
        $acl->method('getScopeForbiddenAttributeList')->willReturn([]);
        $acl->method('getScopeForbiddenLinkList')->willReturn([]);
        $acl->method('checkField')->willReturnCallback(static fn (string $s, string $f): bool => !($s === Email::ENTITY_TYPE && $f === 'from'));

        $cfg = $this->createMock(Config::class);
        $cfg->method('get')->willReturnCallback(static fn (string $k): mixed => $k === 'systemUserId' ? 'system' : false);
        $meta = $this->createMock(Metadata::class);
        $meta->method('get')->willReturn([]);

        $svc = new NotificationRecordService(
            $em,
            $acl,
            $meta,
            $this->createMock(NoteAccessControl::class),
            $this->createMock(SelectBuilderFactory::class),
            $cfg,
            $this->createMock(PreferencesProvider::class),
        );

        $outerNotif = $this->makeNotification('n-em-sent-wrap', Notification::TYPE_NOTE, [
            'relatedType' => Note::ENTITY_TYPE,
            'relatedId' => 'note-em-sent',
            'createdById' => 'u-sender',
            'createdByName' => 'CEO Sender',
            'data' => (object) [
                'noteId' => 'note-em-sent',
                'userId' => 'u-sender',
                'userName' => 'CEO Sender',
                'createdByName' => 'CEO Sender',
            ],
        ], LinkParent::create(Note::ENTITY_TYPE, 'note-em-sent'));

        $svc->prepareCollection(new EntityCollection([$outerNotif], Notification::ENTITY_TYPE), $viewer);

        $this->assertFalse($outerNotif->has('createdById'), 'Finding #3: Outer TYPE_NOTE notification wrapping EmailSent must scrub createdById when Email.from is forbidden.');
        $this->assertFalse($outerNotif->has('createdByName'), 'Finding #3: Outer TYPE_NOTE notification wrapping EmailSent must scrub createdByName when Email.from is forbidden.');
        $this->assertObjectNotHasProperty('userId', $outerNotif->getData(), 'Finding #3: Outer TYPE_NOTE notification wrapping EmailSent must scrub data->userId when Email.from is forbidden.');
        $this->assertObjectNotHasProperty('userName', $outerNotif->getData(), 'Finding #3: Outer TYPE_NOTE notification wrapping EmailSent must scrub data->userName when Email.from is forbidden.');
        $this->assertObjectNotHasProperty('createdByName', $outerNotif->getData(), 'Finding #3: Outer TYPE_NOTE notification wrapping EmailSent must scrub data->createdByName when Email.from is forbidden.');

        // #161 R1 B2a: Email.from IS allowed, User READ=all, BUT Email READ=own and the specific Email is UNREADABLE!
        // Outer TYPE_NOTE notification wrapping EmailSent MUST STILL scrub outer sender fields!
        $secretEmail = $this->createMock(Entity::class);
        $secretEmail->method('getId')->willReturn('em-secret');
        $secretEmail->method('getEntityType')->willReturn(Email::ENTITY_TYPE);

        $emailSentUnreadable = $this->makeNote('note-em-unreadable', Note::TYPE_EMAIL_SENT, [
            'parentType' => 'Account',
            'parentId' => 'acc-1',
            'relatedType' => Email::ENTITY_TYPE,
            'relatedId' => 'em-secret',
            'createdById' => 'u-sender',
            'createdByName' => 'CEO Sender',
            'data' => (object) ['emailId' => 'em-secret'],
        ]);

        $noteRepo2 = $this->createMock(RDBRepository::class);
        $noteRepo2->method('getById')->with('note-em-unreadable')->willReturn($emailSentUnreadable);
        $em2 = $this->createMock(EntityManager::class);
        $em2->method('hasRepository')->willReturn(true);
        $em2->method('getRepository')->willReturn($dummyRdb);
        $em2->method('getRDBRepositoryByClass')->willReturnCallback(static fn (string $c): RDBRepository => $c === Note::class ? $noteRepo2 : $dummyRdb);
        $em2->method('getEntityById')->willReturnCallback(static fn (string $t, string $id): ?Entity => match ("$t:$id") {
            'User:u-sender' => $senderUser,
            'Email:em-secret' => $secretEmail,
            default => null,
        });

        $aclEmailOwn = $this->createMock(Acl::class);
        $aclEmailOwn->method('checkScope')->willReturn(true);
        $aclEmailOwn->method('tryCheck')->willReturnCallback(static fn (Entity $e): bool => $e->getId() !== 'em-secret');
        $aclEmailOwn->method('getLevel')->willReturnCallback(static fn (string $s): string => $s === Email::ENTITY_TYPE ? Table::LEVEL_OWN : Table::LEVEL_ALL);
        $aclEmailOwn->method('getScopeForbiddenFieldList')->willReturn([]);
        $aclEmailOwn->method('getScopeForbiddenAttributeList')->willReturn([]);
        $aclEmailOwn->method('getScopeForbiddenLinkList')->willReturn([]);
        $aclEmailOwn->method('checkField')->willReturn(true);

        $svcEmailOwn = new NotificationRecordService(
            $em2,
            $aclEmailOwn,
            $meta,
            $this->createMock(NoteAccessControl::class),
            $this->createMock(SelectBuilderFactory::class),
            $cfg,
            $this->createMock(PreferencesProvider::class),
        );
        $outerUnreadable = $this->makeNotification('n-em-unreadable-wrap', Notification::TYPE_NOTE, [
            'relatedType' => Note::ENTITY_TYPE,
            'relatedId' => 'note-em-unreadable',
            'createdById' => 'u-sender',
            'createdByName' => 'CEO Sender',
            'data' => (object) ['noteId' => 'note-em-unreadable', 'userId' => 'u-sender', 'userName' => 'CEO Sender'],
        ], LinkParent::create(Note::ENTITY_TYPE, 'note-em-unreadable'));
        $svcEmailOwn->prepareCollection(new EntityCollection([$outerUnreadable], Notification::ENTITY_TYPE), $viewer);
        $this->assertFalse($outerUnreadable->has('createdById'), '#161 R1 B2a: Outer TYPE_NOTE wrapping unreadable EmailSent must scrub createdById even when Email.from field is allowed.');
        $this->assertObjectNotHasProperty('userId', $outerUnreadable->getData(), '#161 R1 B2a: Outer TYPE_NOTE wrapping unreadable EmailSent must scrub data->userId.');

        // #161 R1 B2b: canReadPersonEntity() in scrubEmailReceivedNotification() must thread $viewer (not fall back to DI SuperAdmin currentUser)!
        $superAdminDi = $this->createMock(User::class);
        $superAdminDi->method('isSuperAdmin')->willReturn(true);
        $superAdminDi->method('isEffectiveAdmin')->willReturn(true);

        $absentSb = $this->createMock(RDBSelectBuilder::class);
        $absentSb->method('findOne')->willReturn(null);
        $absentRepo = $this->createMock(RDBRepository::class);
        $absentRepo->method('clone')->willReturn($absentSb);
        $readableEmail = $this->createMock(Entity::class);
        $readableEmail->method('getId')->willReturn('em-ok');
        $readableEmail->method('getEntityType')->willReturn(Email::ENTITY_TYPE);

        $emPerson = $this->createMock(EntityManager::class);
        $emPerson->method('hasRepository')->willReturn(true);
        $emPerson->method('getRepository')->willReturn($absentRepo);
        $emPerson->method('getEntityById')->willReturnCallback(static fn (string $t, string $id): ?Entity => $t === Email::ENTITY_TYPE ? $readableEmail : null);

        $aclSuperDi = $this->createMock(Acl::class);
        $aclSuperDi->method('checkScope')->willReturn(true);
        $aclSuperDi->method('checkAdmin')->willReturn(true);
        $aclSuperDi->method('getLevel')->willReturn(Table::LEVEL_ALL);
        $aclSuperDi->method('tryCheck')->willReturn(true);
        $aclSuperDi->method('getScopeForbiddenFieldList')->willReturn([]);
        $aclSuperDi->method('getScopeForbiddenAttributeList')->willReturn([]);
        $aclSuperDi->method('getScopeForbiddenLinkList')->willReturn([]);
        $aclSuperDi->method('checkField')->willReturn(true);

        $svcPerson = new NotificationRecordService(
            $emPerson,
            $aclSuperDi,
            $meta,
            $this->createMock(NoteAccessControl::class),
            $this->createMock(SelectBuilderFactory::class),
            $cfg,
            $this->createMock(PreferencesProvider::class),
        );
        $aclMgrPerson = $this->createMock(AclManager::class);
        $aclMgrPerson->method('createUserAcl')->willReturn($aclSuperDi);
        $svcPerson->setUser($superAdminDi);
        $svcPerson->setAclManager($aclMgrPerson);
        $notifPerson = $this->makeNotification('n-em-person', Notification::TYPE_EMAIL_RECEIVED, [
            'relatedType' => Email::ENTITY_TYPE,
            'relatedId' => 'em-ok',
            'data' => (object) [
                'emailId' => 'em-ok',
                Note::DATA_ATTR_PERSON_TYPE => User::ENTITY_TYPE,
                Note::DATA_ATTR_PERSON_ID => 'u-purged-super',
                Note::DATA_ATTR_PERSON_NAME => 'Purged SuperAdmin',
            ],
        ], LinkParent::create(Email::ENTITY_TYPE, 'em-ok'));
        $svcPerson->prepareCollection(new EntityCollection([$notifPerson], Notification::ENTITY_TYPE), $viewer);
        $this->assertObjectNotHasProperty(
            Note::DATA_ATTR_PERSON_ID,
            $notifPerson->getData(),
            '#161 R1 B2b: canReadPersonEntity() must thread $viewer so DI SuperAdmin context does not fail open on absent User for a regular viewer.'
        );
    }

    public function testSoftDeletedRestrictedUserDoesNotFailOpenInNotificationCanReadRecordAndGlobalRecordService(): void
    {
        $regularUser = $this->createMock(User::class);
        $regularUser->method('getId')->willReturn('u-reg');
        $regularUser->method('isPortal')->willReturn(false);
        $regularUser->method('isApi')->willReturn(false);
        $regularUser->method('isSuperAdmin')->willReturn(false);
        $regularUser->method('isEffectiveAdmin')->willReturn(false);
        $regularUser->method('getTeamIdList')->willReturn([]);

        $deletedPortalUser = $this->createMock(User::class);
        $deletedPortalUser->method('getId')->willReturn('u-del-portal');
        $deletedPortalUser->method('isSystem')->willReturn(false);

        $account = $this->createMock(Entity::class);
        $account->method('getId')->willReturn('acc-1');
        $account->method('getEntityType')->willReturn('Account');

        $userSb = $this->createMock(RDBSelectBuilder::class);
        $userSb->method('findOne')->willReturn($deletedPortalUser);
        $userRepo = $this->createMock(RDBRepository::class);
        $userRepo->method('clone')->willReturn($userSb);

        // User READ = ALL, BUT tryCheck($deletedPortalUser) === false (non-admin cannot read portal/api/super-admin)!
        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')->willReturn(true);
        $acl->method('checkAdmin')->willReturn(false);
        $acl->method('getLevel')->willReturn(Table::LEVEL_ALL);
        $acl->method('tryCheck')->willReturnCallback(static fn (Entity $e): bool => $e->getId() !== 'u-del-portal');
        $acl->method('getScopeForbiddenFieldList')->willReturn([]);
        $acl->method('getScopeForbiddenAttributeList')->willReturn([]);
        $acl->method('getScopeForbiddenLinkList')->willReturn([]);
        $acl->method('checkField')->willReturn(true);

        $cfg = $this->createMock(Config::class);
        $cfg->method('get')->willReturnCallback(static fn (string $k): mixed => $k === 'systemUserId' ? 'system' : false);
        $meta = $this->createMock(Metadata::class);
        $meta->method('get')->willReturnCallback(static fn (mixed $k): mixed => $k === 'scopes' ? [
            'Account' => ['entity' => true, 'object' => true, 'stream' => true],
            User::ENTITY_TYPE => ['entity' => true, 'object' => true, 'stream' => false],
        ] : null);

        // 1. Notification\RecordService::canReadRecord(User, 'u-del-portal') must drop notification referencing soft-deleted portal user!
        $emNotif = $this->createMock(EntityManager::class);
        $emNotif->method('hasRepository')->willReturn(true);
        $emNotif->method('getRepository')->willReturn($userRepo);
        $emNotif->method('getEntityById')->willReturn(null); // soft-deleted!

        $notifSvc = new NotificationRecordService(
            $emNotif,
            $acl,
            $meta,
            $this->createMock(NoteAccessControl::class),
            $this->createMock(SelectBuilderFactory::class),
            $cfg,
            $this->createMock(PreferencesProvider::class),
        );
        $notifToDeletedPortal = $this->makeNotification('n-del-portal', Notification::TYPE_ASSIGN, [
            'relatedType' => User::ENTITY_TYPE,
            'relatedId' => 'u-del-portal',
        ], LinkParent::create(User::ENTITY_TYPE, 'u-del-portal'));

        $prepared = $notifSvc->prepareCollection(new EntityCollection([$notifToDeletedPortal], Notification::ENTITY_TYPE), $regularUser);
        $this->assertCount(0, [...$prepared], 'Finding #4: Notification\RecordService::canReadRecord() must not fail open on soft-deleted portal/api User under User READ=all.');

        // 2. GlobalRecordService::checkRelatedAccess() must drop Note with relatedType=User pointing to soft-deleted portal user!
        $noteRelDeletedPortal = $this->makeNote('n-global-del-portal', Note::TYPE_CREATE_RELATED, [
            'number' => 500,
            'parentType' => 'Account',
            'parentId' => 'acc-1',
            'relatedType' => User::ENTITY_TYPE,
            'relatedId' => 'u-del-portal',
        ]);
        $batch = 0;
        $sth = $this->createMock(SthCollection::class);
        $sth->method('getIterator')->willReturnCallback(static function () use (&$batch, $noteRelDeletedPortal): \ArrayIterator {
            $batch++;

            return $batch === 1 ? new \ArrayIterator([$noteRelDeletedPortal]) : new \ArrayIterator([]);
        });
        $noteRepo = $this->createMock(RDBRepository::class);
        $noteRepo->method('findBySql')->willReturn($sth);

        $collFactory = $this->createMock(CollectionFactory::class);
        $collFactory->method('create')->willReturnCallback(static fn (?string $t, array $items): EntityCollection => new EntityCollection($items, Note::ENTITY_TYPE));
        $composer = $this->createMock(QueryComposerWrapper::class);
        $composer->method('compose')->willReturn('SELECT 1');

        $emGlobal = $this->createMock(EntityManager::class);
        $emGlobal->method('hasRepository')->willReturn(true);
        $emGlobal->method('getRepository')->willReturnCallback(static fn (string $t): RDBRepository => $t === User::ENTITY_TYPE ? $userRepo : $noteRepo);
        $emGlobal->method('getEntityById')->willReturnCallback(static fn (string $t, string $id): ?Entity => $t === 'Account' ? $account : null);
        $emGlobal->method('getQueryBuilder')->willReturnCallback(static fn (): QueryBuilder => new QueryBuilder());
        $emGlobal->method('getQueryComposer')->willReturn($composer);
        $emGlobal->method('getRDBRepositoryByClass')->with(Note::class)->willReturn($noteRepo);
        $emGlobal->method('getCollectionFactory')->willReturn($collFactory);

        $qh = $this->createMock(QueryHelper::class);
        $qh->method('buildBaseQueryBuilder')->willReturnCallback(static fn (): SelectBuilder => SelectBuilder::create()->from(Note::ENTITY_TYPE));
        $qh->method('getUserQuerySelect')->willReturn(['id', 'number', 'type', 'parentType', 'parentId', 'relatedType', 'relatedId']);
        $qh->method('buildAccessQueries')->willReturnCallback(static function (User $u, SelectBuilder $b, array &$q): void {
            $q[] = $b->build();
        });
        $qh->method('buildPostedToUserQuery')->willReturnCallback(static fn (User $u, SelectBuilder $b): Select => $b->build());
        $qh->method('buildPostedByUserQuery')->willReturnCallback(static fn (User $u, SelectBuilder $b): Select => $b->build());

        $globalSvc = new GlobalRecordService(
            $acl,
            $regularUser,
            $meta,
            $emGlobal,
            $qh,
            $this->createMock(NoteAccessControl::class),
            $this->createMock(NoteHelper::class),
            $this->createMock(MassNotePreparator::class),
        );
        $resGlobal = $globalSvc->find(SearchParams::create()->withMaxSize(10));
        $this->assertCount(0, [...$resGlobal->getCollection()], 'Finding #4: GlobalRecordService::checkRelatedAccess() must not fail open on soft-deleted portal/api User under User READ=all.');
    }

    public function testNoteAccessControlClearsRelatedIdOnUnreadableEmailNote(): void
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('u-1');
        $user->method('isSuperAdmin')->willReturn(false);
        $user->method('isEffectiveAdmin')->willReturn(false);

        $secretEmail = $this->createMock(Entity::class);
        $secretEmail->method('getId')->willReturn('em-secret');
        $secretEmail->method('getEntityType')->willReturn(Email::ENTITY_TYPE);

        $dummyRdb = $this->createMock(RDBRepository::class);
        $em = $this->createMock(EntityManager::class);
        $em->method('hasRepository')->willReturn(true);
        $em->method('getRepository')->willReturn($dummyRdb);
        $em->method('getEntityById')->with(Email::ENTITY_TYPE, 'em-secret')->willReturn($secretEmail);

        $aclMgr = $this->createMock(AclManager::class);
        $aclMgr->method('checkScope')->willReturn(true);
        $aclMgr->method('tryCheck')->willReturn(false);
        $aclMgr->method('getLevel')->willReturn(Table::LEVEL_OWN);
        $aclMgr->method('getScopeForbiddenFieldList')->willReturn([]);
        $aclMgr->method('getScopeForbiddenAttributeList')->willReturn([]);
        $aclMgr->method('getScopeForbiddenLinkList')->willReturn([]);
        $aclMgr->method('checkField')->willReturn(true);

        $provider = $this->createMock(UserAclManagerProvider::class);
        $provider->method('get')->willReturn($aclMgr);

        $nac = new NoteAccessControl($provider, $this->createMock(Metadata::class));
        $nac->setEntityManager($em);

        $note = $this->makeNote('n-em-1', Note::TYPE_EMAIL_RECEIVED, [
            'relatedType' => Email::ENTITY_TYPE,
            'relatedId' => 'em-secret',
            'relatedName' => 'Secret Subject',
            'data' => (object) ['emailId' => 'em-secret', 'emailName' => 'Secret Subject'],
        ]);

        $nac->apply($note, $user);

        $this->assertObjectNotHasProperty('emailId', $note->getData());
        $this->assertFalse($note->has('relatedId'), 'Finding #5: NoteAccessControl::applyEmailNote() must also clear relatedId when Email is unreadable.');
        $this->assertFalse($note->has('relatedName'));
    }

    public function testNoteAccessControlScrubNoteModifiedByRequiresCheckAdminOnSuperAdminFastPath(): void
    {
        // Finding #7a: Scoped OAuth SuperAdmin token that grants User READ=all + User.name,
        // but NOT admin permission (acl->checkAdmin() === false), must NOT bypass tryCheck on modifiedById!
        $scopedSuper = $this->createMock(User::class);
        $scopedSuper->method('getId')->willReturn('u-scoped-super');
        $scopedSuper->method('isSuperAdmin')->willReturn(true);
        $scopedSuper->method('isEffectiveAdmin')->willReturn(true);

        $apiUser = $this->createMock(User::class);
        $apiUser->method('getId')->willReturn('u-api');
        $apiUser->method('isSystem')->willReturn(false);

        $userAcl = $this->createMock(Acl::class);
        $userAcl->method('checkAdmin')->willReturn(false);

        $aclMgr = $this->createMock(AclManager::class);
        $aclMgr->method('checkScope')->willReturn(true);
        $aclMgr->method('getLevel')->willReturn(Table::LEVEL_ALL);
        $aclMgr->method('getScopeForbiddenFieldList')->willReturn([]);
        $aclMgr->method('getScopeForbiddenAttributeList')->willReturn([]);
        $aclMgr->method('getScopeForbiddenLinkList')->willReturn([]);
        $aclMgr->method('checkField')->willReturn(true);
        $aclMgr->method('createUserAcl')->with($scopedSuper)->willReturn($userAcl);
        $aclMgr->method('tryCheck')->willReturn(false);

        $provider = $this->createMock(UserAclManagerProvider::class);
        $provider->method('get')->willReturn($aclMgr);

        $dummyRdb = $this->createMock(RDBRepository::class);
        $em = $this->createMock(EntityManager::class);
        $em->method('hasRepository')->willReturn(true);
        $em->method('getRepository')->willReturn($dummyRdb);
        $em->method('getEntityById')->with(User::ENTITY_TYPE, 'u-api')->willReturn($apiUser);

        $nac = new NoteAccessControl($provider, $this->createMock(Metadata::class));
        $nac->setEntityManager($em);

        $note = $this->makeNote('n-mod-7a', Note::TYPE_POST, [
            'modifiedById' => 'u-api',
            'modifiedByName' => 'Secret API Bot',
        ]);
        $nac->apply($note, $scopedSuper);

        $this->assertFalse($note->has('modifiedById'), 'Finding #7a: SuperAdmin fast-path in scrubNoteModifiedBy() must require createUserAcl()->checkAdmin().');
        $this->assertFalse($note->has('modifiedByName'));
    }

    public function testQueryHelperRestrictedEmailGuardPreservesNullTypeAndLinkGuardStripsOrderLimit(): void
    {
        $readableUserStub = $this->createMock(User::class);
        $readableUserStub->method('getId')->willReturn('u-readable');
        $userRepoSb = $this->createMock(RDBSelectBuilder::class);
        $userRepoSb->method('find')->willReturn(new EntityCollection([$readableUserStub], User::ENTITY_TYPE));
        $userRepo = $this->createMock(RDBRepository::class);
        $userRepo->method('clone')->willReturn($userRepoSb);

        $em = $this->createMock(EntityManager::class);
        $em->method('hasRepository')->willReturn(true);
        $em->method('getRepository')->willReturn($userRepo);
        $em->method('getRDBRepository')->willReturn($userRepo);
        $em->method('getQueryBuilder')->willReturnCallback(static fn (): QueryBuilder => new QueryBuilder());

        $coreSb = $this->createMock(CoreSelectBuilder::class);
        $coreSb->method('from')->willReturn($coreSb);
        $coreSb->method('withComplexExpressionsForbidden')->willReturn($coreSb);
        $coreSb->method('withWherePermissionCheck')->willReturn($coreSb);
        $coreSb->method('withSearchParams')->willReturn($coreSb);
        $coreSb->method('withAccessControlFilter')->willReturn($coreSb);
        $coreSb->method('buildQueryBuilder')->willReturnCallback(
            static fn (): SelectBuilder => SelectBuilder::create()
                ->from(User::ENTITY_TYPE)
                ->order('createdAt', 'DESC')
                ->limit(0, 20)
        );
        $sbf = $this->createMock(SelectBuilderFactory::class);
        $sbf->method('create')->willReturn($coreSb);

        $regularUser = $this->createMock(User::class);
        $regularUser->method('isSuperAdmin')->willReturn(false);
        $regularUser->method('isEffectiveAdmin')->willReturn(false);

        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')->willReturn(true);
        $acl->method('checkAdmin')->willReturn(false);
        $acl->method('getLevel')->willReturn(Table::LEVEL_TEAM);
        $acl->method('getScopeForbiddenFieldList')->willReturn([]);
        $acl->method('getScopeForbiddenAttributeList')->willReturn([]);
        $acl->method('getScopeForbiddenLinkList')->willReturn([]);
        $acl->method('checkField')->willReturn(true);

        $qh = new QueryHelper($em, $sbf, $this->createMock(AclManager::class), $this->createMock(StreamHelper::class), new Scanner($em));
        $qh->setAcl($acl);
        $qh->setUser($regularUser);

        // Finding #7b: buildRestrictedEmailNoteGuard() must include IS_NULL:(type): for SQL 3VL safety!
        $emailGuardJson = (string) json_encode($qh->buildRestrictedEmailNoteGuard()->getRaw());
        $this->assertStringContainsString(
            'IS_NULL:(type):',
            $emailGuardJson,
            'Finding #7b: buildRestrictedEmailNoteGuard() must preserve type IS NULL notes against SQL NOT IN 3VL.'
        );

        // Finding #7c: applyLinkTableAclGuard() readableTargetQuery must strip orderBy & limit for PG/MariaDB parity!
        $where = Item::createBuilder()->setType(WhereItemType::EQUALS)->setAttribute('users.userName')->setValue('alice')->build();
        $qRaw = $qh->buildBaseQueryBuilder(SearchParams::create()->withWhere($where))->build()->getRaw();
        $notExistsSub = $qRaw['whereClause']['NOT']['EXISTS'] ?? null;
        $this->assertInstanceOf(Select::class, $notExistsSub);
        $readableSub = $notExistsSub->getRaw()['whereClause']['nuAcl.userId!=s'] ?? null;
        $this->assertInstanceOf(Select::class, $readableSub);
        $this->assertSame([], $readableSub->getRaw()['orderBy'] ?? null, 'Finding #7c: applyLinkTableAclGuard() readableTargetQuery must clear orderBy.');
        $this->assertNull($readableSub->getRaw()['limit'] ?? null, 'Finding #7c: applyLinkTableAclGuard() readableTargetQuery must clear limit.');
    }
}
