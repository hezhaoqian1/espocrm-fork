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
 * Section 7(b) of the GNU Affero General Public License version 3.
 *
 * In accordance with Section 7(b) of the GNU Affero General Public License version 3,
 * these Appropriate Legal Notices must retain the display of the "EspoCRM" word.
 ************************************************************************/

namespace tests\unit\Espo\Tools\Stream;

use Espo\Core\Acl;
use Espo\Core\Acl\Exceptions\NotAvailable;
use Espo\Core\Acl\Exceptions\NotImplemented;
use Espo\Core\Acl\Table;
use Espo\Core\AclManager;
use Espo\Core\Utils\Config\ApplicationConfig;
use Espo\Core\Htmlizer\Htmlizer;
use Espo\Core\InjectableFactory;
use Espo\Core\Mail\EmailSender;
use Espo\Core\ORM\Type\FieldType;
use Espo\Core\Record\Collection as RecordCollection;
use Espo\Core\Select\SearchParams;
use Espo\Core\Select\SelectBuilder as CoreSelectBuilder;
use Espo\Core\Select\SelectBuilderFactory;
use Espo\Core\Utils\Acl\UserAclManagerProvider;
use Espo\Core\Utils\Config;
use Espo\Core\Utils\FieldUtil;
use Espo\Core\Utils\Language;
use Espo\Core\Utils\Language\LanguageFactory;
use Espo\Core\Utils\Log;
use Espo\Core\Utils\Metadata;
use Espo\Core\Utils\TemplateFileManager;
use Espo\Entities\Email;
use Espo\Entities\Note;
use Espo\Entities\User;
use Espo\ORM\BaseEntity;
use Espo\ORM\CollectionFactory;
use Espo\ORM\Defs\Defs;
use Espo\ORM\Defs\EntityDefs;
use Espo\ORM\Defs\RelationDefs;
use Espo\ORM\Entity;
use Espo\ORM\EntityCollection;
use Espo\ORM\EntityManager;
use Espo\ORM\Query\SelectBuilder;
use Espo\ORM\QueryBuilder;
use Espo\ORM\QueryComposer\QueryComposerWrapper;
use Espo\ORM\Repository\RDBRelation;
use Espo\ORM\Repository\RDBRepository;
use Espo\ORM\Repository\RDBSelectBuilder;
use Espo\ORM\SthCollection;
use Espo\Tools\EmailNotification\Processor as EmailNotificationProcessor;
use Espo\Tools\Stream\MassNotePreparator;
use Espo\Tools\Stream\NoteAccessControl;
use Espo\Tools\Stream\RecordService as StreamRecordService;
use Espo\Tools\Stream\RecordService\Helper as StreamHelper;
use Espo\Tools\Stream\RecordService\NoteHelper;
use Espo\Tools\Stream\RecordService\QueryHelper;
use Espo\Tools\Stream\UserRecordService;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

class StreamAndEmailNotificationAclHardeningTest extends TestCase
{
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
                        'relatedName' => ['type' => Entity::VARCHAR, 'notStorable' => true],
                        'post' => ['type' => Entity::TEXT],
                        'data' => ['type' => Entity::JSON_OBJECT],
                        'isInternal' => ['type' => Entity::BOOL],
                        'createdById' => ['type' => Entity::FOREIGN_ID],
                        'createdByName' => ['type' => Entity::VARCHAR, 'notStorable' => true],
                        'createdByGender' => ['type' => Entity::VARCHAR, 'notStorable' => true],
                        'attachmentsIds' => ['type' => Entity::JSON_ARRAY, 'notStorable' => true],
                        'attachmentsNames' => ['type' => Entity::JSON_OBJECT, 'notStorable' => true],
                        'attachmentsTypes' => ['type' => Entity::JSON_OBJECT, 'notStorable' => true],
                    ],
                ],
            ])
            ->onlyMethods(['loadAdditionalFields'])
            ->getMock();

        $note->set(array_merge([
            'id' => $id,
            'type' => $type,
            'parentType' => 'Case',
            'parentId' => 'case-1',
            'isInternal' => false,
            'data' => (object) [],
        ], $extra));

        return $note;
    }

    public function testUserRecordServiceUsesCallerAclAndScrubsAsCaller(): void
    {
        $caller = $this->createMock(User::class);
        $caller->method('getId')->willReturn('u-caller');
        $caller->method('isEffectiveAdmin')->willReturn(false);
        $caller->method('isPortal')->willReturn(false);

        $targetAdmin = $this->createMock(User::class);
        $targetAdmin->method('getId')->willReturn('u-admin');
        $targetAdmin->method('isEffectiveAdmin')->willReturn(true);
        $targetAdmin->method('isPortal')->willReturn(false);

        $secretNote = $this->makeNote('n-secret', Note::TYPE_EMAIL_RECEIVED, [
            'post' => 'Admin secret email body',
            'data' => (object) ['emailId' => 'em-1', 'emailName' => 'Admin Secret'],
        ]);
        $publicNote = $this->makeNote('n-public', Note::TYPE_POST, [
            'post' => 'Shared post',
        ]);

        $userRepo = $this->createMock(RDBRepository::class);
        $userRepo->method('getById')->with('u-admin')->willReturn($targetAdmin);

        $noteRepo = $this->createMock(RDBRepository::class);
        $sthMock = $this->createMock(SthCollection::class);
        $noteRepo->method('findBySql')->willReturn($sthMock);

        $collFactory = $this->createMock(CollectionFactory::class);
        $collFactory->method('createFromSthCollection')
            ->willReturnCallback(static fn (): EntityCollection => new EntityCollection([$secretNote, $publicNote], Note::ENTITY_TYPE));

        $composer = $this->createMock(QueryComposerWrapper::class);
        $composer->method('compose')->willReturn('SELECT 1');

        $em = $this->createMock(EntityManager::class);
        $em->method('getRDBRepositoryByClass')->willReturnCallback(
            static fn (string $cls): RDBRepository => $cls === User::class ? $userRepo : $noteRepo
        );
        $em->method('getQueryBuilder')->willReturn(new QueryBuilder());
        $em->method('getQueryComposer')->willReturn($composer);
        $em->method('getCollectionFactory')->willReturn($collFactory);

        $acl = $this->createMock(Acl::class);
        $acl->method('checkUserPermission')->willReturn(true);
        $acl->method('tryCheck')->willReturnCallback(
            static fn (mixed $subject): bool => $subject instanceof Note && $subject->getId() === 'n-public'
        );

        $appliedUsers = [];
        $noteAcl = $this->createMock(NoteAccessControl::class);
        $noteAcl->method('apply')->willReturnCallback(
            static function (Note $n, User $u) use (&$appliedUsers): void {
                $appliedUsers[$n->getId()] = $u->getId();
            }
        );

        $queryHelper = $this->createMock(QueryHelper::class);
        $queryHelper->method('buildBaseQueryBuilder')->willReturnCallback(
            static fn (): SelectBuilder => SelectBuilder::create()->from(Note::ENTITY_TYPE)
        );
        $queryHelper->method('getUserQuerySelect')->willReturn(['id', 'number', 'type', 'post', 'data']);
        $queryHelper->method('buildPostedToUserQuery')->willReturnCallback(
            static fn (User $u, SelectBuilder $b) => (clone $b)->build()
        );
        $queryHelper->method('buildPostedByUserQuery')->willReturnCallback(
            static fn (User $u, SelectBuilder $b) => (clone $b)->build()
        );

        $helper = $this->createMock(StreamHelper::class);
        $helper->method('getIgnoreScopeList')->willReturn([]);

        $svc = new UserRecordService(
            $em,
            $caller,
            $acl,
            $this->createMock(UserAclManagerProvider::class),
            $noteAcl,
            $helper,
            $queryHelper,
            $this->createMock(NoteHelper::class),
            $this->createMock(MassNotePreparator::class),
        );

        // 1. find() on another user's stream must filter by caller's tryCheck() and call NoteAccessControl with $caller.
        $resFind = $svc->find('u-admin', SearchParams::create()->withMaxSize(10));
        $findIds = array_map(static fn (Entity $e): string => $e->getId(), [...$resFind->getCollection()]);
        $this->assertSame(['n-public'], $findIds, 'R37-F1 / BUG-35: find() on target user stream must filter out notes unreadable by caller.');
        $this->assertSame('u-caller', $appliedUsers['n-public'] ?? null, 'R37-F1 / BUG-35: NoteAccessControl::apply() must receive caller $this->user, NOT target $user.');

        // 2. findOwn() on another user's posts must also filter by caller's tryCheck() and scrub as $caller.
        $appliedUsers = [];
        $resOwn = $svc->findOwn('u-admin', SearchParams::create()->withMaxSize(10));
        $ownIds = array_map(static fn (Entity $e): string => $e->getId(), [...$resOwn->getCollection()]);
        $this->assertSame(['n-public'], $ownIds, 'R37-F1 / BUG-35: findOwn() must filter out notes unreadable by caller.');
        $this->assertSame('u-caller', $appliedUsers['n-public'] ?? null, 'R37-F1 / BUG-35: findOwn() must run NoteAccessControl::apply() as caller $this->user.');

        // 3. #140 R1 Blocker #1: offset = 1000, maxSize = 20 on 1,200 readable notes must NOT silently truncate
        //    to [] / TOTAL_HAS_NO_MORE (-2), and must advance via keyset cursor (number < $lastNumber).
        $allNotes = [];
        for ($n = 1200; $n >= 1; $n--) {
            $allNotes[] = $this->makeNote('n-' . $n, Note::TYPE_POST, ['number' => $n]);
        }

        $capturedSqlCursor = [];
        $pagedComposer = $this->createMock(QueryComposerWrapper::class);
        $pagedComposer->method('compose')->willReturnCallback(
            static function (\Espo\ORM\Query\Query $q) use (&$capturedSqlCursor): string {
                $raw = $q->getRaw();
                $firstSubRaw = isset($raw['queries'][0]) ? $raw['queries'][0]->getRaw() : [];
                $cursor = $firstSubRaw['whereClause']['number<'] ?? null;
                $offset = $raw['offset'] ?? 0;
                $limit = $raw['limit'] ?? 10000;
                $capturedSqlCursor[] = ['cursor' => $cursor, 'offset' => $offset, 'limit' => $limit];

                return json_encode(['cursor' => $cursor, 'offset' => $offset, 'limit' => $limit], JSON_THROW_ON_ERROR);
            }
        );

        $lastSql = '';
        $pagedNoteRepo = $this->createMock(RDBRepository::class);
        $pagedNoteRepo->method('findBySql')->willReturnCallback(
            static function (string $sql) use (&$lastSql, $sthMock): SthCollection {
                $lastSql = $sql;

                return $sthMock;
            }
        );

        $pagedCollFactory = $this->createMock(CollectionFactory::class);
        $pagedCollFactory->method('createFromSthCollection')->willReturnCallback(
            static function () use (&$lastSql, $allNotes): EntityCollection {
                /** @var array{cursor: ?int, offset: int, limit: int} $meta */
                $meta = json_decode($lastSql, true, 512, JSON_THROW_ON_ERROR);
                $filtered = $meta['cursor'] !== null
                    ? array_values(array_filter($allNotes, static fn (Note $nt): bool => $nt->get('number') < $meta['cursor']))
                    : $allNotes;
                $slice = array_slice($filtered, $meta['offset'], $meta['limit']);

                return new EntityCollection($slice, Note::ENTITY_TYPE);
            }
        );

        $pagedEm = $this->createMock(EntityManager::class);
        $pagedEm->method('getRDBRepositoryByClass')->willReturnCallback(
            static fn (string $cls): RDBRepository => $cls === User::class ? $userRepo : $pagedNoteRepo
        );
        $pagedEm->method('getQueryBuilder')->willReturn(new QueryBuilder());
        $pagedEm->method('getQueryComposer')->willReturn($pagedComposer);
        $pagedEm->method('getCollectionFactory')->willReturn($pagedCollFactory);

        $aclAllReadable = $this->createMock(Acl::class);
        $aclAllReadable->method('checkAdmin')->willReturn(false);
        $aclAllReadable->method('checkUserPermission')->willReturn(true);
        $aclAllReadable->method('tryCheck')->willReturn(true);

        $pagedSvc = new UserRecordService(
            $pagedEm,
            $caller,
            $aclAllReadable,
            $this->createMock(UserAclManagerProvider::class),
            $noteAcl,
            $helper,
            $queryHelper,
            $this->createMock(NoteHelper::class),
            $this->createMock(MassNotePreparator::class),
        );

        $deepPage = $pagedSvc->findOwn('u-admin', SearchParams::create()->withOffset(1000)->withMaxSize(20));
        $deepIds = array_map(static fn (Entity $e): string => $e->getId(), [...$deepPage->getCollection()]);
        $this->assertCount(20, $deepIds, '#140 R1 Blocker #1: offset=1000 on 1,200 readable notes must return full 20-row page.');
        $this->assertSame('n-200', $deepIds[0]);
        $this->assertSame('n-181', $deepIds[19]);
        $this->assertSame(
            \Espo\Core\Record\Collection::TOTAL_HAS_MORE,
            $deepPage->getTotal(),
            '#140 R1 Blocker #1: Must report TOTAL_HAS_MORE (-1) when more readable notes follow.'
        );
        $this->assertGreaterThan(1, count($capturedSqlCursor));
        $this->assertNotNull($capturedSqlCursor[1]['cursor'], '#140 R1 Blocker #1: Subsequent batches must advance via keyset cursor number < lastNumber.');
        $this->assertSame(0, $capturedSqlCursor[1]['offset'], '#140 R1 Blocker #1: Keyset cursor batches must use SQL offset 0.');
    }

    public function testNoteHelperEnforcesForeignScopeRecordAndNameAcl(): void
    {
        $cAllowed = new BaseEntity('Contact', [
            'attributes' => ['id' => ['type' => Entity::ID], 'name' => ['type' => Entity::VARCHAR], 'assignedUserId' => ['type' => Entity::FOREIGN_ID]],
        ]);
        $cAllowed->set(['id' => 'c-1', 'name' => 'Visible Contact', 'assignedUserId' => 'u-1']);

        $cSecret = new BaseEntity('Contact', [
            'attributes' => ['id' => ['type' => Entity::ID], 'name' => ['type' => Entity::VARCHAR], 'assignedUserId' => ['type' => Entity::FOREIGN_ID]],
        ]);
        $cSecret->set(['id' => 'c-2', 'name' => 'Secret CEO', 'assignedUserId' => 'u-admin']);

        $selectCalledWithNarrow = false;
        $contactRepo = $this->createMock(RDBRepository::class);
        $sb = $this->createMock(RDBSelectBuilder::class);
        $sb->method('select')->willReturnCallback(static function () use ($sb, &$selectCalledWithNarrow): RDBSelectBuilder {
            $selectCalledWithNarrow = true;

            return $sb;
        });
        $sb->method('where')->willReturn($sb);
        $sb->method('find')->willReturn(new EntityCollection([$cAllowed, $cSecret], 'Contact'));
        $contactRepo->method('select')->willReturnCallback(static function () use ($sb, &$selectCalledWithNarrow): RDBSelectBuilder {
            $selectCalledWithNarrow = true;

            return $sb;
        });
        $contactRepo->method('where')->willReturn($sb);

        $relDefs = $this->createMock(RelationDefs::class);
        $relDefs->method('tryGetForeignEntityType')->willReturn('Contact');

        $caseDefs = $this->createMock(EntityDefs::class);
        $caseDefs->method('tryGetRelation')->with('contacts')->willReturn($relDefs);

        $defs = $this->createMock(Defs::class);
        $defs->method('getEntity')->with('Case')->willReturn($caseDefs);

        $em = $this->createMock(EntityManager::class);
        $em->method('getDefs')->willReturn($defs);
        $em->method('getRDBRepository')->with('Contact')->willReturn($contactRepo);

        $fieldUtil = $this->createMock(FieldUtil::class);
        $fieldUtil->method('getFieldType')->willReturnCallback(
            static fn (string $s, string $f): ?string => match ([$s, $f]) {
                ['Case', 'contacts'] => FieldType::LINK_MULTIPLE,
                ['Contact', 'name'] => FieldType::PERSON_NAME,
                default => null,
            }
        );

        $makeUpdateNote = fn (): Note => $this->makeNote('n-upd', Note::TYPE_UPDATE, [
            'data' => (object) [
                'fields' => ['contacts'],
                'attributes' => (object) [
                    'was' => (object) ['contactsIds' => ['c-1', 'c-2']],
                    'became' => (object) ['contactsIds' => []],
                ],
            ],
        ]);

        // 1. Fail-closed when no Acl is injected or passed.
        $helperNoAcl = new NoteHelper($em, $fieldUtil);
        $noteNoAcl = $makeUpdateNote();
        $helperNoAcl->prepare($noteNoAcl);
        $this->assertSame(
            [],
            get_object_vars($noteNoAcl->getData()->attributes->was->contactsNames ?? (object) []),
            'R37-F4: NoteHelper must fail closed when Acl is absent.'
        );

        // 2. LEVEL_OWN: must NOT narrow select (needs owner attrs) and must exclude unauthorized c-2.
        $aclOwn = $this->createMock(Acl::class);
        $aclOwn->method('getLevel')->with('Contact', Table::ACTION_READ)->willReturn(Table::LEVEL_OWN);
        $aclOwn->method('checkField')->willReturn(true);
        $aclOwn->method('getScopeForbiddenFieldList')->willReturn([]);
        $aclOwn->method('getScopeForbiddenAttributeList')->willReturn([]);
        $aclOwn->method('tryCheck')->willReturnCallback(
            static fn (mixed $subject): bool => $subject === 'Contact' || ($subject instanceof Entity && $subject->getId() === 'c-1')
        );

        $selectCalledWithNarrow = false;
        $noteOwn = $makeUpdateNote();
        $helperOwn = new NoteHelper($em, $fieldUtil);
        if (method_exists($helperOwn, 'setAcl')) {
            $helperOwn->setAcl($aclOwn);
        }
        $helperOwn->prepare($noteOwn);
        $this->assertFalse($selectCalledWithNarrow, 'R37-F4: Non-ALL Contact read must fetch full row for checkEntityRead().');
        $this->assertSame(
            ['c-1' => 'Visible Contact'],
            get_object_vars($noteOwn->getData()->attributes->was->contactsNames ?? (object) []),
            'R37-F4: Unauthorized Contact c-2 must NOT leak into was.contactsNames.'
        );

        // 3. Contact.name read=no -> must omit all names.
        $aclNoName = $this->createMock(Acl::class);
        $aclNoName->method('getLevel')->willReturn(Table::LEVEL_ALL);
        $aclNoName->method('tryCheck')->willReturn(true);
        $aclNoName->method('checkField')->willReturnCallback(static fn (string $s, string $f): bool => $f !== 'name');
        $aclNoName->method('getScopeForbiddenFieldList')->willReturn(['name']);
        $aclNoName->method('getScopeForbiddenAttributeList')->willReturn(['name']);

        $noteNoName = $makeUpdateNote();
        $helperNoName = new NoteHelper($em, $fieldUtil);
        if (method_exists($helperNoName, 'setAcl')) {
            $helperNoName->setAcl($aclNoName);
        }
        $helperNoName->prepare($noteNoName);
        $this->assertSame(
            [],
            get_object_vars($noteNoName->getData()->attributes->was->contactsNames ?? (object) []),
            'R37-F4: Forbidden Contact.name must NOT leak into was.contactsNames.'
        );
    }

    public function testEmailNotificationProcessorAppliesNoteAccessControlAndBlocksOrphanPersonName(): void
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('u-1');
        $user->method('isActive')->willReturn(true);
        $user->method('isPortal')->willReturn(false);
        $user->method('getEmailAddress')->willReturn('u1@corp.test');

        $aclMgr = $this->createMock(AclManager::class);
        $aclMgr->method('tryCheck')->willReturn(true);
        $aclMgr->method('checkEntityStream')->willReturn(true);
        $aclMgr->method('checkEntityRead')->willReturn(true);
        $aclMgr->method('checkField')->willReturn(true);
        $aclMgr->method('getScopeForbiddenFieldList')->willReturn([]);
        $aclMgr->method('getScopeForbiddenAttributeList')->willReturn([]);
        $aclMgr->method('getScopeForbiddenLinkList')->willReturn([]);

        $aclProvider = $this->createMock(UserAclManagerProvider::class);
        $aclProvider->method('get')->with($user)->willReturn($aclMgr);

        $emailEntity = new Email(Email::ENTITY_TYPE, ['attributes' => ['id' => ['type' => Entity::ID]]]);
        $emailEntity->set('id', 'em-1');

        $parentCase = new BaseEntity('Case', ['attributes' => ['id' => ['type' => Entity::ID], 'name' => ['type' => Entity::VARCHAR]]]);
        $parentCase->set(['id' => 'case-1', 'name' => 'Case One']);

        $emptyRel = $this->createMock(RDBRelation::class);
        $emptyRel->method('find')->willReturn(new EntityCollection([], 'EmailAddress'));

        $em = $this->createMock(EntityManager::class);
        $em->method('hasRepository')->willReturn(true);
        $em->method('getEntityById')->willReturnCallback(
            static fn (string $t, string $id): ?Entity => match ([$t, $id]) {
                [Email::ENTITY_TYPE, 'em-1'] => $emailEntity,
                ['Case', 'case-1'] => $parentCase,
                default => null,
            }
        );
        $em->method('getRelation')->willReturn($emptyRel);
        $em->method('getNewEntity')->with(Email::ENTITY_TYPE)->willReturnCallback(
            function (): Email {
                $mockEmail = $this->createMock(Email::class);
                $mockEmail->method('setSubject')->willReturnSelf();
                $mockEmail->method('setBody')->willReturnSelf();
                $mockEmail->method('setIsHtml')->willReturnSelf();
                $mockEmail->method('addToAddress')->willReturnSelf();
                $mockEmail->method('setParent')->willReturnSelf();

                return $mockEmail;
            }
        );

        $applyCalled = false;
        $noteAcl = $this->createMock(NoteAccessControl::class);
        $noteAcl->method('apply')->willReturnCallback(
            static function (Note $n) use (&$applyCalled): void {
                $applyCalled = true;
                $d = $n->getData();
                unset($d->{Note::DATA_ATTR_PERSON_NAME}, $d->emailName);
                $n->setData($d);
                $n->clear('post');
            }
        );

        $renderedData = [];
        $htmlizer = $this->createMock(Htmlizer::class);
        $htmlizer->method('render')->willReturnCallback(
            static function (Entity $e, string $tpl, array $data) use (&$renderedData): string {
                $renderedData = $data;

                return 'rendered';
            }
        );

        $tplMgr = $this->createMock(TemplateFileManager::class);
        $tplMgr->method('getTemplate')->willReturn('tpl');

        $lang = $this->createMock(Language::class);
        $lang->method('translateLabel')->willReturn('Case');
        $langFactory = $this->createMock(LanguageFactory::class);

        $mailSender = $this->createMock(\Espo\Core\Mail\Sender::class);
        $sender = $this->createMock(EmailSender::class);
        $sender->method('withParams')->willReturn($mailSender);

        $appConfig = $this->createMock(ApplicationConfig::class);
        $appConfig->method('getSiteUrl')->willReturn('http://127.0.0.1:8080');

        $htmlizerFactory = $this->createMock(\Espo\Core\Htmlizer\HtmlizerFactory::class);
        $htmlizerFactory->method('createForUser')->willReturn($htmlizer);

        $proc = new EmailNotificationProcessor(
            $em,
            $htmlizerFactory,
            $sender,
            $this->createMock(Config::class),
            $this->createMock(InjectableFactory::class),
            $tplMgr,
            $this->createMock(Metadata::class),
            $lang,
            $this->createMock(Log::class),
            $noteAcl,
            $appConfig,
            $aclProvider,
            $langFactory,
        );

        $sharedNote = $this->makeNote('n-em', Note::TYPE_EMAIL_RECEIVED, [
            'post' => 'Secret body',
            'data' => (object) [
                'emailId' => 'em-1',
                'emailName' => 'Secret Subject',
                // Missing personEntityType/personEntityId (triggers line 917 leak before fix!)
                Note::DATA_ATTR_PERSON_NAME => 'Orphan Secret Sender',
            ],
        ]);

        $rm = new ReflectionMethod($proc, 'processNotificationNoteEmailReceived');
        $rm->invoke($proc, $sharedNote, $user);

        $this->assertTrue($applyCalled, 'R37-F5: processNotificationNoteEmailReceived() must invoke NoteAccessControl::apply().');
        $this->assertSame('', $renderedData['fromName'] ?? null, 'R37-F5: Unguarded orphan personEntityName must NOT leak into email notification.');
        $this->assertSame('', $renderedData['subject'] ?? null, 'R37-F5: Scrubbed emailName must NOT leak into subject.');
        $this->assertSame('', $renderedData['post'] ?? null, 'R37-F5: Cleared post must NOT leak into body.');
        $this->assertSame('Secret body', $sharedNote->get('post'), 'R37-F5: Shared Note instance passed by caller must not be mutated across recipients.');
    }

    public function testNoteAccessControlHandlesNotImplementedNotAvailableAndEmailSentCreatedBy(): void
    {
        $user = $this->createMock(User::class);
        $meta = $this->createMock(Metadata::class);
        $meta->method('get')->willReturn(null);

        // 1. NotImplemented on non-CRUD personEntityType must not bubble out; EmailSent clears createdBy*.
        $emailEnt = new Email(Email::ENTITY_TYPE, ['attributes' => ['id' => ['type' => Entity::ID]]]);
        $emailEnt->set('id', 'em-1');
        $customEntity = new BaseEntity('CustomNoAcl', ['attributes' => ['id' => ['type' => Entity::ID], 'name' => ['type' => Entity::VARCHAR]]]);
        $customEntity->set(['id' => 'x-1', 'name' => 'Secret Sender']);

        $em = $this->createMock(EntityManager::class);
        $em->method('hasRepository')->willReturn(true);
        $em->method('getRepository')->willReturn($this->createMock(RDBRepository::class));
        $em->method('getEntityById')->willReturnCallback(
            static fn (string $type): ?Entity => $type === Email::ENTITY_TYPE ? $emailEnt : $customEntity
        );

        $aclMgr = $this->createMock(AclManager::class);
        $aclMgr->method('checkScope')->willReturnCallback(static function (User $u, string $s): bool {
            if ($s === 'CustomNoAcl') {
                throw new NotImplemented();
            }

            return true;
        });
        $aclMgr->method('getLevel')->willReturn(Table::LEVEL_ALL);
        $aclMgr->method('tryCheck')->willReturnCallback(
            static fn (User $u, mixed $subj): bool => $subj !== 'CustomNoAcl' && $subj !== $customEntity
        );
        $aclMgr->method('checkField')->willReturn(true);
        $aclMgr->method('getScopeForbiddenFieldList')->willReturn([]);
        $aclMgr->method('getScopeForbiddenAttributeList')->willReturn([]);
        $aclMgr->method('getScopeForbiddenLinkList')->willReturn([]);

        $provider = $this->createMock(UserAclManagerProvider::class);
        $provider->method('get')->willReturn($aclMgr);

        $ctrl = new NoteAccessControl($provider, $meta);
        $ctrl->setEntityManager($em);

        $sentNote = $this->makeNote('n-sent', Note::TYPE_EMAIL_SENT, [
            'createdById' => 'u-agent',
            'createdByName' => 'Support Agent',
            'createdByGender' => 'Female',
            'data' => (object) [
                'emailId' => 'em-1',
                'emailName' => 'Reply',
                Note::DATA_ATTR_PERSON_TYPE => 'CustomNoAcl',
                Note::DATA_ATTR_PERSON_ID => 'x-1',
                Note::DATA_ATTR_PERSON_NAME => 'Secret Sender',
            ],
        ]);

        $threwNotImplemented = false;
        try {
            $ctrl->apply($sentNote, $user);
        } catch (NotImplemented) {
            $threwNotImplemented = true;
        }
        $this->assertFalse($threwNotImplemented, 'R37/QA: NoteAccessControl must use tryCheck() and not throw NotImplemented.');
        $this->assertObjectNotHasProperty(Note::DATA_ATTR_PERSON_NAME, $sentNote->getData());
        $this->assertFalse($sentNote->has('createdById'), 'QA 20:37 #6: EmailSent with scrubbed sender must clear createdById.');
        $this->assertFalse($sentNote->has('createdByName'), 'QA 20:37 #6: EmailSent with scrubbed sender must clear createdByName.');
        $this->assertFalse($sentNote->has('createdByGender'), 'QA 20:37 #6: EmailSent with scrubbed sender must clear createdByGender.');

        // 2. Disabled portal (NotAvailable from UserAclManagerProvider) must fail closed without throwing.
        $providerUnavail = $this->createMock(UserAclManagerProvider::class);
        $providerUnavail->method('get')->willThrowException(new NotAvailable('Portal disabled.'));

        $ctrlUnavail = new NoteAccessControl($providerUnavail, $meta);
        $unavailNote = $this->makeNote('n-unavail', Note::TYPE_EMAIL_RECEIVED, [
            'relatedType' => Email::ENTITY_TYPE,
            'relatedId' => 'em-1',
            'relatedName' => 'Secret Subject',
            'post' => 'Secret Body',
            'data' => (object) [
                'emailId' => 'em-1',
                'emailName' => 'Secret Subject',
                Note::DATA_ATTR_FROM_STRING => 'ceo@corp.test',
                Note::DATA_ATTR_PERSON_NAME => 'CEO',
            ],
        ]);
        $threwNotAvailable = false;
        try {
            $ctrlUnavail->apply($unavailNote, $user);
        } catch (NotAvailable) {
            $threwNotAvailable = true;
        }
        $this->assertFalse($threwNotAvailable, 'QA 20:37 #6: NotAvailable must fail closed cleanly.');
        $this->assertObjectNotHasProperty('emailName', $unavailNote->getData());
        $this->assertFalse($unavailNote->has('relatedName'));
        $this->assertFalse($unavailNote->has('post'));
    }

    public function testStreamRecordServiceApplyIgnoreEnforcesParentStreamAclEvenWhenAllScopesReadable(): void
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('u-1');
        $user->method('isPortal')->willReturn(false);
        $user->method('isEffectiveAdmin')->willReturn(false);

        $account = $this->createMock(Entity::class);
        $account->method('getId')->willReturn('acc-1');
        $account->method('getEntityType')->willReturn('Account');

        $capturedQueries = [];

        $noteSelectBuilder = $this->createMock(RDBSelectBuilder::class);
        $noteSelectBuilder->method('find')->willReturn(new EntityCollection([], Note::ENTITY_TYPE));
        $noteSelectBuilder->method('count')->willReturn(0);

        $noteRepo = $this->createMock(RDBRepository::class);
        $noteRepo->method('clone')->willReturnCallback(
            static function (\Espo\ORM\Query\Select $query) use (&$capturedQueries, $noteSelectBuilder): RDBSelectBuilder {
                $capturedQueries[] = $query;

                return $noteSelectBuilder;
            }
        );

        $attachmentSelectBuilder = $this->createMock(RDBSelectBuilder::class);
        $attachmentSelectBuilder->method('find')->willReturn(new EntityCollection([], 'Attachment'));
        $attachmentSelectBuilder->method('count')->willReturn(0);

        $attachmentRepo = $this->createMock(RDBRepository::class);
        $attachmentRepo->method('clone')->willReturnCallback(
            static function (\Espo\ORM\Query\Select $query) use (&$capturedQueries, $attachmentSelectBuilder): RDBSelectBuilder {
                $capturedQueries[] = $query;

                return $attachmentSelectBuilder;
            }
        );

        $em = $this->createMock(EntityManager::class);
        $em->method('getEntityById')->with('Account', 'acc-1')->willReturn($account);
        $em->method('getRDBRepositoryByClass')->willReturnCallback(
            static fn (string $cls): RDBRepository => $cls === Note::class ? $noteRepo : $attachmentRepo
        );

        $acl = $this->createMock(Acl::class);
        $acl->method('checkEntity')->willReturn(true);
        $acl->method('checkEntityRead')->willReturn(true);
        $acl->method('getPermissionLevel')->with(Acl\Permission::AUDIT)->willReturn(Table::LEVEL_YES);

        $ignoreParentScopes = ['Opportunity', 'Case'];
        $ignoreRelatedScopes = [];

        $helper = $this->createMock(StreamHelper::class);
        $helper->method('getOnlyTeamEntityTypeList')->willReturn([]);
        $helper->method('getOnlyOwnEntityTypeList')->willReturn([]);
        $helper->method('getIgnoreScopeList')->willReturnCallback(
            static function (User $u, bool $forParent = false) use (&$ignoreParentScopes, &$ignoreRelatedScopes): array {
                return $forParent ? $ignoreParentScopes : $ignoreRelatedScopes;
            }
        );

        $queryHelper = $this->createMock(QueryHelper::class);
        $queryHelper->method('buildBaseQueryBuilder')->willReturnCallback(
            static fn (): SelectBuilder => SelectBuilder::create()->from(Note::ENTITY_TYPE)
        );

        $coreSelectBuilder = $this->createMock(CoreSelectBuilder::class);
        $coreSelectBuilder->method('from')->willReturnSelf();
        $coreSelectBuilder->method('withSearchParams')->willReturnSelf();
        $coreSelectBuilder->method('withComplexExpressionsForbidden')->willReturnSelf();
        $coreSelectBuilder->method('withWherePermissionCheck')->willReturnSelf();
        $coreSelectBuilder->method('buildQueryBuilder')->willReturnCallback(
            static fn (): SelectBuilder => SelectBuilder::create()->from('Attachment')
        );

        $selectBuilderFactory = $this->createMock(SelectBuilderFactory::class);
        $selectBuilderFactory->method('create')->willReturn($coreSelectBuilder);

        $service = new StreamRecordService(
            $em,
            $user,
            $acl,
            $this->createMock(NoteAccessControl::class),
            $helper,
            $queryHelper,
            $this->createMock(NoteHelper::class),
            $this->createMock(MassNotePreparator::class),
            $selectBuilderFactory,
        );

        // 1. find(): READ!=no for all scopes ($ignoreRelatedScopes=[]), STREAM=no for Opportunity/Case.
        $capturedQueries = [];
        $service->find('Account', 'acc-1', SearchParams::create());
        $this->assertNotEmpty($capturedQueries);
        $findWhere = json_encode($capturedQueries[0]->getRaw()['whereClause'] ?? []);
        $this->assertIsString($findWhere);
        $this->assertStringContainsString(
            '"parentType!=":["Opportunity","Case"]',
            $findWhere,
            'Stream RecordService::find() must enforce ACTION_STREAM=no parentType exclusion even when all scopes are readable.'
        );
        $this->assertStringNotContainsString(
            '"relatedType!=":[]',
            $findWhere,
            'Stream RecordService::find() must not emit empty relatedType!= [] predicates.'
        );

        // 2. getPinned(): same protection.
        $capturedQueries = [];
        $service->getPinned('Account', 'acc-1');
        $this->assertNotEmpty($capturedQueries);
        $pinnedWhere = json_encode($capturedQueries[0]->getRaw()['whereClause'] ?? []);
        $this->assertIsString($pinnedWhere);
        $this->assertStringContainsString(
            '"parentType!=":["Opportunity","Case"]',
            $pinnedWhere,
            'Stream RecordService::getPinned() must enforce parentType exclusion when all scopes are readable.'
        );

        // 3. findUpdates(): when Account itself has read=all, stream=no, audit=yes, Account updates remain allowed
        // while child Opportunity (stream=no) updates stay excluded.
        $ignoreParentScopes = ['Account', 'Opportunity'];
        $capturedQueries = [];
        $service->findUpdates('Account', 'acc-1', SearchParams::create());
        $this->assertNotEmpty($capturedQueries);
        $updatesWhere = json_encode($capturedQueries[0]->getRaw()['whereClause'] ?? []);
        $this->assertIsString($updatesWhere);
        $this->assertStringContainsString(
            '"parentType!=":["Opportunity"]',
            $updatesWhere,
            'Stream RecordService::findUpdates() must exclude child stream=no scopes while keeping audited target scope.'
        );
        $this->assertStringNotContainsString(
            '"parentType!=":["Account"',
            $updatesWhere,
            'Stream RecordService::findUpdates() must not hide target scope own audit updates when stream=no.'
        );
    }

    public function testUserRecordServiceGetSubscriptionIgnoreWhereClauseGuardsBothListsIndependently(): void
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('u-1');

        $ignoreParentScopes = ['Opportunity'];
        $ignoreRelatedScopes = [];

        $helper = $this->createMock(StreamHelper::class);
        $helper->method('getIgnoreScopeList')->willReturnCallback(
            static function (User $u, bool $forParent = false) use (&$ignoreParentScopes, &$ignoreRelatedScopes): array {
                return $forParent ? $ignoreParentScopes : $ignoreRelatedScopes;
            }
        );

        $svc = new UserRecordService(
            $this->createMock(EntityManager::class),
            $user,
            $this->createMock(Acl::class),
            $this->createMock(UserAclManagerProvider::class),
            $this->createMock(NoteAccessControl::class),
            $helper,
            $this->createMock(QueryHelper::class),
            $this->createMock(NoteHelper::class),
            $this->createMock(MassNotePreparator::class),
        );

        $method = new ReflectionMethod($svc, 'getSubscriptionIgnoreWhereClause');

        // Case A: parent stream=no only ($ignoreRelatedScopes=[]). Must emit parentType!= without empty relatedType!= [].
        $clauseA = $method->invoke($svc, $user);
        $jsonA = json_encode($clauseA);
        $this->assertIsString($jsonA);
        $this->assertStringContainsString('"parentType!=":["Opportunity"]', $jsonA);
        $this->assertStringNotContainsString('"relatedType!=":[]', $jsonA);

        // Case B: related read=no only ($ignoreParentScopes=[]). Must still emit relatedType!= and Email exclusion.
        $ignoreParentScopes = [];
        $ignoreRelatedScopes = [Email::ENTITY_TYPE, 'Opportunity'];

        $clauseB = $method->invoke($svc, $user);
        $jsonB = json_encode($clauseB);
        $this->assertIsString($jsonB);
        $this->assertStringContainsString('"relatedType!=":["Email","Opportunity"]', $jsonB);
        $this->assertStringContainsString('"type!=":["EmailReceived","EmailSent"]', $jsonB);
        $this->assertStringNotContainsString('"parentType!=":[]', $jsonB);
    }

    public function testUserRecordServiceReturnsHasMoreWhenDeniedScanBudgetStopsWithPartialPage(): void
    {
        $caller = $this->createMock(User::class);
        $caller->method('getId')->willReturn('u-caller');
        $caller->method('isEffectiveAdmin')->willReturn(false);
        $caller->method('isPortal')->willReturn(false);

        $target = $this->createMock(User::class);
        $target->method('getId')->willReturn('u-target');
        $target->method('isEffectiveAdmin')->willReturn(false);
        $target->method('isPortal')->willReturn(false);

        // Stream: 2 readable notes at top (numbers 5000, 4999), followed by 2,000 denied notes (4998..2999),
        // followed by more readable notes (2998..). With maxSize=5, denied scan budget (2000) stops at 2 kept notes.
        $allNotes = [
            $this->makeNote('n-ok-1', Note::TYPE_POST, ['number' => 5000]),
            $this->makeNote('n-ok-2', Note::TYPE_POST, ['number' => 4999]),
        ];
        for ($i = 0; $i < 2100; $i++) {
            $allNotes[] = $this->makeNote('n-deny-' . $i, Note::TYPE_POST, ['number' => 4998 - $i]);
        }
        $allNotes[] = $this->makeNote('n-ok-3', Note::TYPE_POST, ['number' => 100]);

        $userRepo = $this->createMock(RDBRepository::class);
        $userRepo->method('getById')->with('u-target')->willReturn($target);

        $cursorIndex = 0;
        $noteRepo = $this->createMock(RDBRepository::class);
        $sthMock = $this->createMock(SthCollection::class);
        $noteRepo->method('findBySql')->willReturn($sthMock);

        $collFactory = $this->createMock(CollectionFactory::class);
        $collFactory->method('createFromSthCollection')->willReturnCallback(
            static function () use (&$allNotes, &$cursorIndex): EntityCollection {
                $slice = array_slice($allNotes, $cursorIndex, 50);
                $cursorIndex += count($slice);

                return new EntityCollection($slice, Note::ENTITY_TYPE);
            }
        );

        $composer = $this->createMock(QueryComposerWrapper::class);
        $composer->method('compose')->willReturn('SELECT 1');

        $em = $this->createMock(EntityManager::class);
        $em->method('getRDBRepositoryByClass')->willReturnCallback(
            static fn (string $cls): RDBRepository => $cls === User::class ? $userRepo : $noteRepo
        );
        $em->method('getQueryBuilder')->willReturn(new QueryBuilder());
        $em->method('getQueryComposer')->willReturn($composer);
        $em->method('getCollectionFactory')->willReturn($collFactory);

        $acl = $this->createMock(Acl::class);
        $acl->method('checkUserPermission')->willReturn(true);
        $acl->method('checkAdmin')->willReturn(false);
        $acl->method('tryCheck')->willReturnCallback(
            static fn (mixed $subject): bool => $subject instanceof Note && str_starts_with($subject->getId(), 'n-ok-')
        );

        $helper = $this->createMock(StreamHelper::class);
        $helper->method('getIgnoreScopeList')->willReturn([]);

        $queryHelper = $this->createMock(QueryHelper::class);
        $queryHelper->method('buildBaseQueryBuilder')->willReturnCallback(
            static fn (): SelectBuilder => SelectBuilder::create()->from(Note::ENTITY_TYPE)
        );
        $queryHelper->method('getUserQuerySelect')->willReturn(['id', 'number', 'type', 'post', 'data']);
        $queryHelper->method('buildPostedToUserQuery')->willReturnCallback(
            static fn (User $u, SelectBuilder $b) => (clone $b)->build()
        );
        $queryHelper->method('buildPostedByUserQuery')->willReturnCallback(
            static fn (User $u, SelectBuilder $b) => (clone $b)->build()
        );

        $svc = new UserRecordService(
            $em,
            $caller,
            $acl,
            $this->createMock(UserAclManagerProvider::class),
            $this->createMock(NoteAccessControl::class),
            $helper,
            $queryHelper,
            $this->createMock(NoteHelper::class),
            $this->createMock(MassNotePreparator::class),
        );

        $result = $svc->find('u-target', SearchParams::create()->withMaxSize(5)->withOffset(0));

        $this->assertCount(2, $result->getCollection());
        $this->assertSame(
            RecordCollection::TOTAL_HAS_MORE,
            $result->getTotal(),
            'UserRecordService must return TOTAL_HAS_MORE when MAX_DENIED_SCAN stops with a non-empty partial page.'
        );

        // When 0 readable notes were found before hitting MAX_DENIED_SCAN, return TOTAL_HAS_NO_MORE to prevent infinite loop.
        $allNotes = array_slice($allNotes, 2);
        $cursorIndex = 0;

        $emptyResult = $svc->find('u-target', SearchParams::create()->withMaxSize(5)->withOffset(0));
        $this->assertCount(0, $emptyResult->getCollection());
        $this->assertSame(
            RecordCollection::TOTAL_HAS_NO_MORE,
            $emptyResult->getTotal(),
            'UserRecordService must return TOTAL_HAS_NO_MORE when 0 readable items were found before budget stop.'
        );
    }
}
