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
use Espo\Entities\Email;
use Espo\Entities\Note;
use Espo\Entities\Notification;
use Espo\Entities\Team;
use Espo\Entities\User;
use Espo\ORM\Entity;
use Espo\ORM\EntityCollection;
use Espo\ORM\EntityManager;
use Espo\ORM\Query\Select;
use Espo\ORM\Query\SelectBuilder;
use Espo\ORM\QueryBuilder;
use Espo\ORM\Repository\RDBRepository;
use Espo\ORM\Repository\RDBSelectBuilder;
use Espo\ORM\Type\AttributeType;
use Espo\Tools\Notification\RecordService as NotificationRecordService;
use Espo\Tools\Stream\NoteAccessControl;
use Espo\Tools\Stream\RecordService\Helper as StreamHelper;
use Espo\Tools\Stream\RecordService\QueryHelper;
use Espo\Tools\User\PreferencesProvider;
use PHPUnit\Framework\TestCase;
use stdClass;

class Wave159RetroAudit154To157HardeningTest extends TestCase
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
    private function makeNote(string $id, array $attrs = []): Note
    {
        $note = $this->getMockBuilder(Note::class)
            ->setConstructorArgs([
                Note::ENTITY_TYPE,
                [
                    'attributes' => [
                        'id' => ['type' => AttributeType::ID],
                        'type' => ['type' => AttributeType::VARCHAR],
                        'isGlobal' => ['type' => AttributeType::BOOL],
                        'isInternal' => ['type' => AttributeType::BOOL],
                        'parentId' => ['type' => AttributeType::FOREIGN_ID],
                        'parentType' => ['type' => AttributeType::VARCHAR],
                        'parentName' => ['type' => AttributeType::VARCHAR],
                        'relatedId' => ['type' => AttributeType::FOREIGN_ID],
                        'relatedType' => ['type' => AttributeType::VARCHAR],
                        'createdById' => ['type' => AttributeType::FOREIGN_ID],
                        'createdByName' => ['type' => AttributeType::VARCHAR],
                        'createdByGender' => ['type' => AttributeType::VARCHAR],
                        'modifiedById' => ['type' => AttributeType::FOREIGN_ID],
                        'modifiedByName' => ['type' => AttributeType::VARCHAR],
                        'data' => ['type' => AttributeType::JSON_OBJECT],
                    ],
                ],
            ])
            ->onlyMethods(['loadParentNameField', 'loadLinkMultipleField'])
            ->getMock();
        $note->set(array_merge([
            'id' => $id,
            'type' => Note::TYPE_POST,
            'isGlobal' => false,
            'isInternal' => false,
            'data' => (object) [],
        ], $attrs));
        $note->setAsFetched();

        return $note;
    }

    public function testEmailReceivedNotificationScrubsDataUserIdAndUserNameWhenEmailFromForbidden(): void
    {
        $viewer = $this->createMock(User::class);
        $viewer->method('getId')->willReturn('u-viewer');
        $viewer->method('isSuperAdmin')->willReturn(false);

        $senderUser = $this->createMock(User::class);
        $senderUser->method('getId')->willReturn('u-sender');
        $senderUser->method('isSystem')->willReturn(false);

        $emailEntity = $this->createMock(Entity::class);
        $emailEntity->method('getId')->willReturn('em-1');
        $emailEntity->method('getEntityType')->willReturn(Email::ENTITY_TYPE);

        $dummyRdb = $this->createMock(RDBRepository::class);
        $em = $this->createMock(EntityManager::class);
        $em->method('hasRepository')->willReturn(true);
        $em->method('getRepository')->willReturn($dummyRdb);
        $em->method('getEntityById')->willReturnCallback(static fn (string $t, string $id): ?Entity => match ("$t:$id") {
            'Email:em-1' => $emailEntity,
            'User:u-sender' => $senderUser,
            default => null,
        });

        // Email.from is READ-forbidden, while User READ=all!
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

        // Path A: User readable, Email.from forbidden -> data->userId & data->userName MUST be stripped!
        $notifA = $this->makeNotification('n-em-a', Notification::TYPE_EMAIL_RECEIVED, [
            'relatedType' => Email::ENTITY_TYPE,
            'relatedId' => 'em-1',
            'createdById' => 'u-sender',
            'createdByName' => 'CEO Sender',
            'data' => (object) [
                'emailId' => 'em-1',
                'userId' => 'u-sender',
                'userName' => 'CEO Sender',
                'createdByName' => 'CEO Sender',
            ],
        ], LinkParent::create(Email::ENTITY_TYPE, 'em-1'));

        // Path B: Cron-fetched email (createdById='system', no data->userId, external sender in data->userName)
        //         with Email.from forbidden -> data->userName MUST be stripped!
        $notifB = $this->makeNotification('n-em-b', Notification::TYPE_EMAIL_RECEIVED, [
            'relatedType' => Email::ENTITY_TYPE,
            'relatedId' => 'em-1',
            'createdById' => 'system',
            'createdByName' => 'System',
            'data' => (object) [
                'emailId' => 'em-1',
                'userName' => 'whistleblower@external.test',
            ],
        ], LinkParent::create(Email::ENTITY_TYPE, 'em-1'));

        // Path C (#159 R1 B1a): EmailReceived with data = null and non-system createdById -> MUST STILL scrub top-level createdById/createdByName!
        $notifNullData = $this->makeNotification('n-em-null', Notification::TYPE_EMAIL_RECEIVED, [
            'relatedType' => Email::ENTITY_TYPE,
            'relatedId' => 'em-1',
            'createdById' => 'u-sender',
            'createdByName' => 'CEO Sender',
            'data' => null,
        ], LinkParent::create(Email::ENTITY_TYPE, 'em-1'));

        $svc->prepareCollection(new EntityCollection([$notifA, $notifB, $notifNullData], Notification::ENTITY_TYPE), $viewer);

        $this->assertObjectNotHasProperty('userId', $notifA->getData(), 'Retro-Audit #1: EmailReceived must scrub data->userId when Email.from is forbidden.');
        $this->assertObjectNotHasProperty('userName', $notifA->getData(), 'Retro-Audit #1: EmailReceived must scrub data->userName when Email.from is forbidden.');
        $this->assertObjectNotHasProperty('createdByName', $notifA->getData(), '#159 R1 B1b: EmailReceived must scrub data->createdByName when Email.from is forbidden.');
        $this->assertFalse($notifA->has('createdById'), 'Retro-Audit #1: EmailReceived must clear non-system createdById when Email.from is forbidden.');
        $this->assertFalse($notifA->has('createdByName'), 'Retro-Audit #1: EmailReceived must clear non-system createdByName when Email.from is forbidden.');

        $this->assertObjectNotHasProperty('userName', $notifB->getData(), 'Retro-Audit #1: Cron EmailReceived must scrub external sender in data->userName when Email.from is forbidden.');
        $this->assertSame('system', $notifB->get('createdById'), 'System createdById on cron notification should remain intact.');

        $this->assertFalse($notifNullData->has('createdById'), '#159 R1 B1a: EmailReceived with data=null must still clear non-system createdById when Email.from is forbidden.');
        $this->assertFalse($notifNullData->has('createdByName'), '#159 R1 B1a: EmailReceived with data=null must still clear non-system createdByName when Email.from is forbidden.');

        // Path D (#159 R1 NB): Email.from ALLOWED, User.name FORBIDDEN, cron EmailReceived -> prepareSetFields() MUST scrub data->userName!
        $aclNoUserName = $this->createMock(Acl::class);
        $aclNoUserName->method('checkScope')->willReturn(true);
        $aclNoUserName->method('tryCheck')->willReturn(true);
        $aclNoUserName->method('getLevel')->willReturn(Table::LEVEL_ALL);
        $aclNoUserName->method('getScopeForbiddenFieldList')->willReturnCallback(static fn (string $s): array => $s === User::ENTITY_TYPE ? ['name'] : []);
        $aclNoUserName->method('getScopeForbiddenAttributeList')->willReturnCallback(static fn (string $s): array => $s === User::ENTITY_TYPE ? ['name'] : []);
        $aclNoUserName->method('getScopeForbiddenLinkList')->willReturn([]);
        $aclNoUserName->method('checkField')->willReturnCallback(static fn (string $s, string $f): bool => !($s === User::ENTITY_TYPE && $f === 'name'));

        $svcNoUserName = new NotificationRecordService(
            $em,
            $aclNoUserName,
            $meta,
            $this->createMock(NoteAccessControl::class),
            $this->createMock(SelectBuilderFactory::class),
            $cfg,
            $this->createMock(PreferencesProvider::class),
        );
        $notifCronNoUserName = $this->makeNotification('n-em-cron-un', Notification::TYPE_EMAIL_RECEIVED, [
            'relatedType' => Email::ENTITY_TYPE,
            'relatedId' => 'em-1',
            'createdById' => 'system',
            'createdByName' => 'System',
            'data' => (object) ['emailId' => 'em-1', 'userName' => 'Hidden Sender'],
        ], LinkParent::create(Email::ENTITY_TYPE, 'em-1'));
        $svcNoUserName->prepareCollection(new EntityCollection([$notifCronNoUserName], Notification::ENTITY_TYPE), $viewer);
        $this->assertObjectNotHasProperty('userName', $notifCronNoUserName->getData(), '#159 R1 NB: prepareSetFields() must not exempt cron EmailReceived data->userName when User.name is forbidden.');
    }

    public function testModifiedByFieldsScrubbedInNotificationNoteDataAndNoteAccessControl(): void
    {
        $viewer = $this->createMock(User::class);
        $viewer->method('getId')->willReturn('u-admin');
        $viewer->method('isSuperAdmin')->willReturn(false);

        $superAdmin = $this->createMock(User::class);
        $superAdmin->method('getId')->willReturn('u-super');
        $superAdmin->method('isSystem')->willReturn(false);

        $account = $this->createMock(Entity::class);
        $account->method('getId')->willReturn('acc-1');
        $account->method('getEntityType')->willReturn('Account');

        $note = $this->makeNote('note-mod-1', [
            'parentType' => 'Account',
            'parentId' => 'acc-1',
            'createdById' => 'system',
            'createdByName' => 'System',
            'modifiedById' => 'u-super',
            'modifiedByName' => 'Super Secret Admin',
        ]);

        $noteRepo = $this->createMock(RDBRepository::class);
        $noteRepo->method('getById')->with('note-mod-1')->willReturn($note);

        $dummyRdb = $this->createMock(RDBRepository::class);
        $em = $this->createMock(EntityManager::class);
        $em->method('hasRepository')->willReturn(true);
        $em->method('getRepository')->willReturn($dummyRdb);
        $em->method('getRDBRepositoryByClass')->willReturnCallback(static fn (string $c): RDBRepository => $c === Note::class ? $noteRepo : $dummyRdb);
        $em->method('getEntityById')->willReturnCallback(static fn (string $t, string $id): ?Entity => match ("$t:$id") {
            'User:u-super' => $superAdmin,
            'Account:acc-1' => $account,
            default => null,
        });

        // Regular admin cannot read super-admin user (tryCheck($superAdmin) === false)
        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')->willReturn(true);
        $acl->method('tryCheck')->willReturnCallback(static fn (Entity $e): bool => $e->getId() !== 'u-super');
        $acl->method('getLevel')->willReturn(Table::LEVEL_ALL);
        $acl->method('getScopeForbiddenFieldList')->willReturn([]);
        $acl->method('getScopeForbiddenAttributeList')->willReturn([]);
        $acl->method('getScopeForbiddenLinkList')->willReturn([]);
        $acl->method('checkField')->willReturn(true);

        $cfg = $this->createMock(Config::class);
        $cfg->method('get')->willReturnCallback(static fn (string $k): mixed => $k === 'systemUserId' ? 'system' : false);
        $meta = $this->createMock(Metadata::class);
        $meta->method('get')->willReturn([]);

        // 1. Notification\RecordService::scrubNoteAuthorFields() must scrub noteData.modifiedById & modifiedByName!
        $notifSvc = new NotificationRecordService(
            $em,
            $acl,
            $meta,
            $this->createMock(NoteAccessControl::class),
            $this->createMock(SelectBuilderFactory::class),
            $cfg,
            $this->createMock(PreferencesProvider::class),
        );
        $notif = $this->makeNotification('n-mod', Notification::TYPE_NOTE, [
            'relatedType' => Note::ENTITY_TYPE,
            'relatedId' => 'note-mod-1',
            'data' => (object) ['noteId' => 'note-mod-1'],
        ], LinkParent::create(Note::ENTITY_TYPE, 'note-mod-1'));
        $notifSvc->prepareCollection(new EntityCollection([$notif], Notification::ENTITY_TYPE), $viewer);
        $noteData = $notif->get('noteData');
        $this->assertInstanceOf(stdClass::class, $noteData);
        $this->assertObjectNotHasProperty('modifiedById', $noteData, 'Retro-Audit #2: Notification noteData must scrub unreadable modifiedById.');
        $this->assertObjectNotHasProperty('modifiedByName', $noteData, 'Retro-Audit #2: Notification noteData must scrub unreadable modifiedByName.');

        // 2. NoteAccessControl::apply() must ALSO scrub modifiedById & modifiedByName on Stream\RecordService loads!
        $aclMgr = $this->createMock(AclManager::class);
        $aclMgr->method('checkScope')->willReturn(true);
        $aclMgr->method('tryCheck')->willReturnCallback(static fn (User $u, Entity $e): bool => $e->getId() !== 'u-super');
        $aclMgr->method('getScopeForbiddenFieldList')->willReturn([]);
        $aclMgr->method('getScopeForbiddenAttributeList')->willReturn([]);
        $aclMgr->method('getScopeForbiddenLinkList')->willReturn([]);
        $aclMgr->method('checkField')->willReturn(true);

        $provider = $this->createMock(UserAclManagerProvider::class);
        $provider->method('get')->willReturn($aclMgr);

        $nac = new NoteAccessControl($provider, $meta);
        $nac->setEntityManager($em);

        $streamNote = $this->makeNote('note-stream-mod', [
            'modifiedById' => 'u-super',
            'modifiedByName' => 'Super Secret Admin',
        ]);
        $nac->apply($streamNote, $viewer);
        $this->assertFalse($streamNote->has('modifiedById'), 'Retro-Audit #2: NoteAccessControl must scrub unreadable modifiedById.');
        $this->assertFalse($streamNote->has('modifiedByName'), 'Retro-Audit #2: NoteAccessControl must scrub unreadable modifiedByName.');

        // #159 R2 B1: Scoped OAuth SuperAdmin (isSuperAdmin=true, isEffectiveAdmin=false, User READ=no)
        // MUST NOT bypass NoteAccessControl::scrubNoteModifiedBy()!
        $scopedSuper = $this->createMock(User::class);
        $scopedSuper->method('getId')->willReturn('u-scoped-super');
        $scopedSuper->method('isSuperAdmin')->willReturn(true);
        $scopedSuper->method('isEffectiveAdmin')->willReturn(false);

        $aclMgrScoped = $this->createMock(AclManager::class);
        $aclMgrScoped->method('checkScope')->willReturn(false);
        $aclMgrScoped->method('tryCheck')->willReturn(false);
        $providerScoped = $this->createMock(UserAclManagerProvider::class);
        $providerScoped->method('get')->willReturn($aclMgrScoped);
        $nacScoped = new NoteAccessControl($providerScoped, $meta);
        $nacScoped->setEntityManager($em);

        $scopedNote = $this->makeNote('note-scoped-mod', [
            'modifiedById' => 'u-super',
            'modifiedByName' => 'Super Secret Admin',
        ]);
        $nacScoped->apply($scopedNote, $scopedSuper);
        $this->assertFalse($scopedNote->has('modifiedById'), '#159 R2 B1: Scoped OAuth SuperAdmin must NOT bypass NoteAccessControl::scrubNoteModifiedBy().');
        $this->assertFalse($scopedNote->has('modifiedByName'), '#159 R2 B1: Scoped OAuth SuperAdmin must NOT leak modifiedByName.');
    }

    public function testQueryHelperGuardsAttachmentsCreatedByWhereOracle(): void
    {
        $em = $this->createMock(EntityManager::class);
        $em->method('getQueryBuilder')->willReturnCallback(static fn (): QueryBuilder => new QueryBuilder());

        $lastFrom = Note::ENTITY_TYPE;
        $filteredEntities = [];
        $coreSb = $this->createMock(CoreSelectBuilder::class);
        $coreSb->method('from')->willReturnCallback(static function (string $e) use ($coreSb, &$lastFrom): CoreSelectBuilder {
            $lastFrom = $e;

            return $coreSb;
        });
        $coreSb->method('withComplexExpressionsForbidden')->willReturn($coreSb);
        $coreSb->method('withWherePermissionCheck')->willReturn($coreSb);
        $coreSb->method('withSearchParams')->willReturn($coreSb);
        $coreSb->method('withAccessControlFilter')->willReturnCallback(static function () use ($coreSb, &$lastFrom, &$filteredEntities): CoreSelectBuilder {
            $filteredEntities[] = $lastFrom;

            return $coreSb;
        });
        $coreSb->method('buildQueryBuilder')->willReturnCallback(static fn (): SelectBuilder => SelectBuilder::create()->from($lastFrom));
        $sbf = $this->createMock(SelectBuilderFactory::class);
        $sbf->method('create')->willReturn($coreSb);

        $regularUser = $this->createMock(User::class);
        $regularUser->method('isSuperAdmin')->willReturn(false);

        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')->willReturn(true);
        $acl->method('getLevel')->willReturn(Table::LEVEL_ALL);
        $acl->method('getScopeForbiddenFieldList')->willReturn([]);
        $acl->method('getScopeForbiddenAttributeList')->willReturn([]);
        $acl->method('getScopeForbiddenLinkList')->willReturn([]);
        $acl->method('checkField')->willReturn(true);

        $qh = new QueryHelper($em, $sbf, $this->createMock(AclManager::class), $this->createMock(StreamHelper::class), new Scanner($em));
        $qh->setAcl($acl);
        $qh->setUser($regularUser);

        $where = Item::createBuilder()
            ->setType(WhereItemType::EQUALS)
            ->setAttribute('attachments.createdById')
            ->setValue('u-super-admin')
            ->build();

        $qRaw = $qh->buildBaseQueryBuilder(SearchParams::create()->withWhere($where))->build()->getRaw();
        $this->assertContains(User::ENTITY_TYPE, $filteredEntities, 'Retro-Audit #3: attachments.createdById must run User withAccessControlFilter().');
        $notExistsSub = $qRaw['whereClause']['NOT']['EXISTS'] ?? null;
        $this->assertInstanceOf(Select::class, $notExistsSub, 'Retro-Audit #3: attachments.createdById must apply NOT EXISTS Attachment ACL guard.');
        $this->assertSame('attAuthorAcl', $notExistsSub->getRaw()['fromAlias'] ?? null, 'Retro-Audit #3: Expected attAuthorAcl alias on Attachment NOT EXISTS guard.');

        // QA #157 HIGH-1: SuperAdmin using a scoped OAuth token (isEffectiveAdmin()=false or acl->checkAdmin()=false)
        // MUST NOT bypass User ACL constraint!
        $scopedSuperAdmin = $this->createMock(User::class);
        $scopedSuperAdmin->method('isSuperAdmin')->willReturn(true);
        $scopedSuperAdmin->method('isEffectiveAdmin')->willReturn(false);

        $aclScopedToken = $this->createMock(Acl::class);
        $aclScopedToken->method('checkAdmin')->willReturn(false);
        $aclScopedToken->method('checkScope')->willReturn(false); // User scope stripped by OAuth token!
        $aclScopedToken->method('getLevel')->willReturn(Table::LEVEL_NO);
        $aclScopedToken->method('getScopeForbiddenFieldList')->willReturn([]);
        $aclScopedToken->method('getScopeForbiddenAttributeList')->willReturn([]);
        $aclScopedToken->method('getScopeForbiddenLinkList')->willReturn([]);
        $aclScopedToken->method('checkField')->willReturn(false);

        $qhScoped = new QueryHelper($em, $sbf, $this->createMock(AclManager::class), $this->createMock(StreamHelper::class), new Scanner($em));
        $qhScoped->setAcl($aclScopedToken);
        $qhScoped->setUser($scopedSuperAdmin);
        $cbWhere = Item::createBuilder()->setType(WhereItemType::EQUALS)->setAttribute('createdById')->setValue('u-target')->build();
        $qScopedJson = (string) json_encode($qhScoped->buildBaseQueryBuilder(SearchParams::create()->withWhere($cbWhere))->build()->getRaw());
        $this->assertStringContainsString(
            'IS_NULL:(createdById):',
            $qScopedJson,
            'QA #157 HIGH-1: Scoped OAuth SuperAdmin (isEffectiveAdmin=false / checkAdmin=false) must NOT bypass applyUserColumnAclConstraint().'
        );
    }

    public function testResolveUserActorAccessFailsClosedOnSoftDeletedSuperAdminUser(): void
    {
        $regularAdmin = $this->createMock(User::class);
        $regularAdmin->method('getId')->willReturn('u-admin');
        $regularAdmin->method('isSuperAdmin')->willReturn(false);

        $deletedSuperAdmin = $this->createMock(User::class);
        $deletedSuperAdmin->method('getId')->willReturn('u-deleted-super');
        $deletedSuperAdmin->method('isSystem')->willReturn(false);

        $account = $this->createMock(Entity::class);
        $account->method('getId')->willReturn('acc-1');
        $account->method('getEntityType')->willReturn('Account');

        $userSb = $this->createMock(RDBSelectBuilder::class);
        $userSb->method('findOne')->willReturn($deletedSuperAdmin);

        $userRepo = $this->createMock(RDBRepository::class);
        $userRepo->method('clone')->willReturn($userSb);

        $em = $this->createMock(EntityManager::class);
        $em->method('hasRepository')->willReturn(true);
        $em->method('getRepository')->willReturn($userRepo);
        $em->method('getRDBRepositoryByClass')->with(User::class)->willReturn($userRepo);
        // getEntityById returns null for soft-deleted user!
        $em->method('getEntityById')->willReturnCallback(static fn (string $t, string $id): ?Entity => $t === 'Account' ? $account : null);

        // User READ=all, BUT tryCheck($deletedSuperAdmin) === false (regular admin cannot read super-admin!)
        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')->willReturn(true);
        $acl->method('getLevel')->willReturn(Table::LEVEL_ALL);
        $acl->method('tryCheck')->willReturnCallback(static fn (Entity $e): bool => $e->getId() !== 'u-deleted-super');
        $acl->method('getScopeForbiddenFieldList')->willReturn([]);
        $acl->method('getScopeForbiddenAttributeList')->willReturn([]);
        $acl->method('getScopeForbiddenLinkList')->willReturn([]);
        $acl->method('checkField')->willReturn(true);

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

        $notif = $this->makeNotification('n-del-super', Notification::TYPE_ASSIGN, [
            'relatedType' => 'Account',
            'relatedId' => 'acc-1',
            'createdById' => 'u-deleted-super',
            'createdByName' => 'Deleted SuperAdmin',
            'data' => (object) [
                'entityType' => 'Account',
                'entityId' => 'acc-1',
                'userId' => 'u-deleted-super',
                'userName' => 'Deleted SuperAdmin',
            ],
        ], LinkParent::create('Account', 'acc-1'));

        $svc->prepareCollection(new EntityCollection([$notif], Notification::ENTITY_TYPE), $regularAdmin);

        $this->assertFalse($notif->has('createdById'), 'Retro-Audit #4: Soft-deleted super-admin must NOT fail open to readable under User READ=all.');
        $this->assertObjectNotHasProperty('userId', $notif->getData(), 'Retro-Audit #4: Soft-deleted super-admin data->userId must be scrubbed.');

        // #159 R1 B2: When DI $currentUser is SuperAdmin, prepareCollection($collection, $regularAdmin) MUST NOT
        //             fail open for a hard-deleted/absent user; AND when 7-arg BC ctor has null $currentUser,
        //             prepareCollection($collection, $superAdminViewer) MUST preserve absent actor!
        $superAdminUser = $this->createMock(User::class);
        $superAdminUser->method('getId')->willReturn('u-super');
        $superAdminUser->method('isSuperAdmin')->willReturn(true);
        $superAdminUser->method('isEffectiveAdmin')->willReturn(true);

        $absentSb = $this->createMock(RDBSelectBuilder::class);
        $absentSb->method('findOne')->willReturn(null);
        $absentRepo = $this->createMock(RDBRepository::class);
        $absentRepo->method('clone')->willReturn($absentSb);
        $emAbsent = $this->createMock(EntityManager::class);
        $emAbsent->method('hasRepository')->willReturn(true);
        $emAbsent->method('getRepository')->willReturn($absentRepo);
        $emAbsent->method('getEntityById')->willReturnCallback(static fn (string $t, string $id): ?Entity => $t === 'Account' ? $account : null);

        $aclSuper = $this->createMock(Acl::class);
        $aclSuper->method('checkScope')->willReturn(true);
        $aclSuper->method('checkAdmin')->willReturn(true);
        $aclSuper->method('getLevel')->willReturn(Table::LEVEL_ALL);
        $aclSuper->method('tryCheck')->willReturn(true);
        $aclSuper->method('getScopeForbiddenFieldList')->willReturn([]);
        $aclSuper->method('getScopeForbiddenAttributeList')->willReturn([]);
        $aclSuper->method('getScopeForbiddenLinkList')->willReturn([]);
        $aclSuper->method('checkField')->willReturn(true);

        // Case 2a: DI currentUser = SuperAdmin, viewer = regularAdmin -> absent user MUST be scrubbed!
        $svcWithSuperDi = new NotificationRecordService(
            $emAbsent,
            $aclSuper,
            $meta,
            $this->createMock(NoteAccessControl::class),
            $this->createMock(SelectBuilderFactory::class),
            $cfg,
            $this->createMock(PreferencesProvider::class),
        );
        $aclMgrSuper = $this->createMock(AclManager::class);
        $aclMgrSuper->method('createUserAcl')->willReturn($aclSuper);
        $svcWithSuperDi->setUser($superAdminUser);
        $svcWithSuperDi->setAclManager($aclMgrSuper);
        $notifForRegular = $this->makeNotification('n-abs-reg', Notification::TYPE_ASSIGN, [
            'relatedType' => 'Account',
            'relatedId' => 'acc-1',
            'createdById' => 'u-purged',
            'createdByName' => 'Purged User',
            'data' => (object) ['entityType' => 'Account', 'entityId' => 'acc-1', 'userId' => 'u-purged', 'userName' => 'Purged User'],
        ], LinkParent::create('Account', 'acc-1'));
        $svcWithSuperDi->prepareCollection(new EntityCollection([$notifForRegular], Notification::ENTITY_TYPE), $regularAdmin);
        $this->assertFalse($notifForRegular->has('createdById'), '#159 R1 B2: DI SuperAdmin context preparing for regular viewer must NOT fail open on absent actor.');

        // Case 2b: 7-arg BC ctor (currentUser = null), viewer = SuperAdmin -> absent user MUST be preserved!
        $svcBcNoCurrentUser = new NotificationRecordService(
            $emAbsent,
            $aclSuper,
            $meta,
            $this->createMock(NoteAccessControl::class),
            $this->createMock(SelectBuilderFactory::class),
            $cfg,
            $this->createMock(PreferencesProvider::class),
        );
        $notifForSuper = $this->makeNotification('n-abs-sup', Notification::TYPE_ASSIGN, [
            'relatedType' => 'Account',
            'relatedId' => 'acc-1',
            'createdById' => 'u-purged',
            'createdByName' => 'Purged User',
            'data' => (object) ['entityType' => 'Account', 'entityId' => 'acc-1', 'userId' => 'u-purged', 'userName' => 'Purged User'],
        ], LinkParent::create('Account', 'acc-1'));
        $svcBcNoCurrentUser->prepareCollection(new EntityCollection([$notifForSuper], Notification::ENTITY_TYPE), $superAdminUser);
        $this->assertSame('u-purged', $notifForSuper->get('createdById'), '#159 R1 B2: 7-arg BC ctor without setUser() must preserve absent actor when viewer is SuperAdmin.');
    }

    public function testQueryHelperBlocksIsNotLinkedExistenceSideChannelOnRestrictedTargets(): void
    {
        $em = $this->createMock(EntityManager::class);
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

        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')->willReturn(true);
        $acl->method('getLevel')->willReturnCallback(static fn (string $s): string => $s === Team::ENTITY_TYPE ? Table::LEVEL_TEAM : Table::LEVEL_ALL);
        $acl->method('getScopeForbiddenFieldList')->willReturn([]);
        $acl->method('getScopeForbiddenAttributeList')->willReturn([]);
        $acl->method('getScopeForbiddenLinkList')->willReturn([]);
        $acl->method('checkField')->willReturn(true);

        $qh = new QueryHelper($em, $sbf, $this->createMock(AclManager::class), $this->createMock(StreamHelper::class), new Scanner($em));
        $qh->setAcl($acl);
        $qh->setUser($regularUser);

        foreach (['users', 'teams'] as $link) {
            $cases = [
                'isNotLinked' => Item::createBuilder()->setType(WhereItemType::IS_LINKED_WITH_NONE)->setAttribute($link)->build(),
                'NOT(isLinked)' => Item::fromRaw(['type' => WhereItemType::NOT, 'value' => [['type' => WhereItemType::IS_LINKED_WITH_ANY, 'attribute' => $link]]]),
                'SUBQUERY_NOT_IN(isLinked)' => Item::fromRaw(['type' => WhereItemType::SUBQUERY_NOT_IN, 'value' => [['type' => WhereItemType::IS_LINKED_WITH_ANY, 'attribute' => $link]]]),
                'isNull(link.id)' => Item::createBuilder()->setType(WhereItemType::IS_NULL)->setAttribute($link . '.id')->build(),
                'NOT(isNotNull(link.id))' => Item::fromRaw(['type' => WhereItemType::NOT, 'value' => [['type' => WhereItemType::IS_NOT_NULL, 'attribute' => $link . '.id']]]),
                'SUBQUERY_NOT_IN(isNotNull(link.id))' => Item::fromRaw(['type' => WhereItemType::SUBQUERY_NOT_IN, 'value' => [['type' => WhereItemType::IS_NOT_NULL, 'attribute' => $link . '.id']]]),
            ];

            foreach ($cases as $label => $where) {
                $threw = false;
                try {
                    $qh->buildBaseQueryBuilder(SearchParams::create()->withWhere($where));
                } catch (Forbidden) {
                    $threw = true;
                }
                $this->assertTrue($threw, "Retro-Audit #5 / #159 R1 B3: $label on restricted '$link' must throw Forbidden to close existence side-channel.");
            }
        }
    }

    public function testQueryHelperCreatedByFilterAlsoExcludesEmailReceivedWhenEmailFromForbidden(): void
    {
        $em = $this->createMock(EntityManager::class);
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

        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')->willReturn(true);
        $acl->method('getLevel')->willReturn(Table::LEVEL_ALL);
        $acl->method('getScopeForbiddenFieldList')->willReturnCallback(static fn (string $s): array => $s === Email::ENTITY_TYPE ? ['from'] : []);
        $acl->method('getScopeForbiddenAttributeList')->willReturn([]);
        $acl->method('getScopeForbiddenLinkList')->willReturn([]);
        $acl->method('checkField')->willReturnCallback(static fn (string $s, string $f): bool => !($s === Email::ENTITY_TYPE && $f === 'from'));

        $qh = new QueryHelper($em, $sbf, $this->createMock(AclManager::class), $this->createMock(StreamHelper::class), new Scanner($em));
        $qh->setAcl($acl);

        $where = Item::createBuilder()->setType(WhereItemType::EQUALS)->setAttribute('createdById')->setValue('u-1')->build();
        $qJson = (string) json_encode($qh->buildBaseQueryBuilder(SearchParams::create()->withWhere($where))->build()->getRaw());

        $this->assertStringContainsString(Note::TYPE_EMAIL_SENT, $qJson);
        $this->assertStringContainsString(
            Note::TYPE_EMAIL_RECEIVED,
            $qJson,
            'Retro-Audit #6: createdBy* filter when Email.from is forbidden must exclude EmailReceived alongside EmailSent.'
        );

        // #159 R2 B2: When Email.from IS allowed, User READ=all, but User.userName is READ-forbidden ->
        // canReadAllUsers() MUST be false so EmailSent/EmailReceived remain excluded on createdBy* filter!
        $aclNoUserLogin = $this->createMock(Acl::class);
        $aclNoUserLogin->method('checkScope')->willReturn(true);
        $aclNoUserLogin->method('getLevel')->willReturn(Table::LEVEL_ALL);
        $aclNoUserLogin->method('getScopeForbiddenFieldList')->willReturnCallback(static fn (string $s): array => $s === User::ENTITY_TYPE ? ['userName'] : []);
        $aclNoUserLogin->method('getScopeForbiddenAttributeList')->willReturnCallback(static fn (string $s): array => $s === User::ENTITY_TYPE ? ['userName'] : []);
        $aclNoUserLogin->method('getScopeForbiddenLinkList')->willReturn([]);
        $aclNoUserLogin->method('checkField')->willReturnCallback(static fn (string $s, string $f): bool => !($s === User::ENTITY_TYPE && $f === 'userName'));

        $qhNoLogin = new QueryHelper($em, $sbf, $this->createMock(AclManager::class), $this->createMock(StreamHelper::class), new Scanner($em));
        $qhNoLogin->setAcl($aclNoUserLogin);
        $qNoLoginJson = (string) json_encode($qhNoLogin->buildBaseQueryBuilder(SearchParams::create()->withWhere($where))->build()->getRaw());
        $this->assertStringContainsString(
            Note::TYPE_EMAIL_SENT,
            $qNoLoginJson,
            '#159 R2 B2: Forbidding User.userName must keep canReadAllUsers() false and exclude EmailSent/EmailReceived on createdBy*.'
        );
    }

    public function testQueryHelperStripsOrderByAndSelectBeforeWithSearchParams(): void
    {
        $em = $this->createMock(EntityManager::class);
        $em->method('getQueryBuilder')->willReturnCallback(static fn (): QueryBuilder => new QueryBuilder());

        $capturedSearchParams = null;
        $coreSb = $this->createMock(CoreSelectBuilder::class);
        $coreSb->method('from')->willReturn($coreSb);
        $coreSb->method('withComplexExpressionsForbidden')->willReturn($coreSb);
        $coreSb->method('withWherePermissionCheck')->willReturn($coreSb);
        $coreSb->method('withSearchParams')->willReturnCallback(static function (SearchParams $sp) use ($coreSb, &$capturedSearchParams): CoreSelectBuilder {
            $capturedSearchParams = $sp;

            return $coreSb;
        });
        $coreSb->method('buildQueryBuilder')->willReturnCallback(static fn (): SelectBuilder => SelectBuilder::create()->from(Note::ENTITY_TYPE));
        $sbf = $this->createMock(SelectBuilderFactory::class);
        $sbf->method('create')->willReturn($coreSb);

        $qh = new QueryHelper($em, $sbf, $this->createMock(AclManager::class), $this->createMock(StreamHelper::class), new Scanner($em));

        $sp = SearchParams::create()
            ->withPrimaryFilter('posts')
            ->withOrderBy('createdByName')
            ->withSelect(['id', 'data']);

        $qh->buildBaseQueryBuilder($sp);

        $this->assertInstanceOf(SearchParams::class, $capturedSearchParams);
        $this->assertNull($capturedSearchParams->getOrderBy(), 'Retro-Audit #7: buildBaseQueryBuilder must strip orderBy before withSearchParams().');
        $this->assertNull($capturedSearchParams->getSelect(), 'Retro-Audit #7: buildBaseQueryBuilder must strip select before withSearchParams().');
    }
}
