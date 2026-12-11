<?php

namespace tests\unit\Espo\Tools\Notification;

use Espo\Core\Acl;
use Espo\Core\Acl\Table;
use Espo\Core\AclManager;
use Espo\Core\Api\Request;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Field\LinkParent;
use Espo\Core\ORM\EntityManager;
use Espo\Core\ORM\Helper as OrmHelper;
use Espo\Core\Record\Collection as RecordCollection;
use Espo\Core\Record\SearchParamsFetcher;
use Espo\Core\Select\SearchParams;
use Espo\Core\Select\SelectBuilder as CoreSelectBuilder;
use Espo\Core\Select\SelectBuilderFactory;
use Espo\Core\Select\Where\Item;
use Espo\Core\Select\Where\Item\Type as WhereItemType;
use Espo\Core\Select\Where\Scanner;
use Espo\Core\Utils\Config;
use Espo\Core\Utils\Metadata;
use Espo\Entities\Attachment;
use Espo\Entities\Email;
use Espo\Entities\Note;
use Espo\Entities\Notification;
use Espo\Entities\Portal;
use Espo\Entities\Team;
use Espo\Entities\User;
use Espo\ORM\Entity;
use Espo\ORM\EntityCollection;
use Espo\ORM\Executor\QueryExecutor;
use Espo\ORM\Query\Select;
use Espo\ORM\Query\SelectBuilder;
use Espo\ORM\QueryBuilder;
use Espo\ORM\Repository\RDBRepository;
use Espo\ORM\Repository\RDBSelectBuilder;
use Espo\ORM\Type\AttributeType;
use Espo\Tools\Notification\Api\GetGroupAll;
use Espo\Tools\Notification\GroupAllService;
use Espo\Tools\Notification\RecordService as NotificationRecordService;
use Espo\Tools\Stream\NoteAccessControl;
use Espo\Tools\Stream\RecordService\Helper as StreamHelper;
use Espo\Tools\Stream\RecordService\QueryHelper;
use Espo\Tools\User\PreferencesProvider;
use PHPUnit\Framework\TestCase;
use stdClass;

class RetroF2F3F4AndQa0251HardeningTest extends TestCase
{
    public function testQueryHelperClosesCreatedByAndAttachmentsOraclesHandlesMalformedAndOrAndCaseInsensitiveNotePrefix(): void
    {
        $em = $this->createMock(EntityManager::class);
        $em->method('getQueryBuilder')->willReturnCallback(static fn (): QueryBuilder => new QueryBuilder());

        $coreSb = $this->createMock(CoreSelectBuilder::class);
        $coreSb->method('from')->willReturn($coreSb);
        $coreSb->method('withComplexExpressionsForbidden')->willReturn($coreSb);
        $coreSb->method('withWherePermissionCheck')->willReturn($coreSb);
        $coreSb->method('withAccessControlFilter')->willReturn($coreSb);
        $coreSb->method('withSearchParams')->willReturn($coreSb);
        $coreSb->method('buildQueryBuilder')->willReturnCallback(static fn (): SelectBuilder => SelectBuilder::create()->from(Note::ENTITY_TYPE));
        $sbf = $this->createMock(SelectBuilderFactory::class);
        $sbf->method('create')->willReturn($coreSb);

        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')->willReturn(true);
        $acl->method('getLevel')->willReturnCallback(static fn (string $scope, string $action): string => $scope === User::ENTITY_TYPE ? Table::LEVEL_TEAM : Table::LEVEL_ALL);
        $acl->method('getScopeForbiddenFieldList')->willReturnCallback(static fn (string $scope): array => $scope === Email::ENTITY_TYPE ? ['attachments'] : []);
        $acl->method('getScopeForbiddenAttributeList')->willReturn([]);
        $acl->method('getScopeForbiddenLinkList')->willReturn([]);
        $acl->method('checkField')->willReturnCallback(static fn (string $scope, string $field): bool => !($scope === Email::ENTITY_TYPE && $field === 'attachments'));

        $qh = new QueryHelper(
            $em,
            $sbf,
            $this->createMock(AclManager::class),
            $this->createMock(StreamHelper::class),
            new Scanner($em),
        );
        $qh->setAcl($acl);

        // 1. Retro-F2: createdById filter with User READ=team (< ALL) MUST exclude EmailSent
        $createdByWhere = Item::createBuilder()
            ->setType(WhereItemType::EQUALS)
            ->setAttribute('createdById')
            ->setValue('u-1')
            ->build();
        $qCreated = $qh->buildBaseQueryBuilder(SearchParams::create()->withWhere($createdByWhere))->build();
        $this->assertStringContainsString(
            Note::TYPE_EMAIL_SENT,
            (string) json_encode($qCreated->getRaw()),
            'Retro-F2: QueryHelper must exclude EmailSent when filtering createdBy* with restricted User READ.'
        );

        // 2. Retro-F2: NOTE.attachmentsIds (case-insensitive prefix!) with Email.attachments forbidden MUST exclude EmailReceived & EmailSent
        $attWhere = Item::createBuilder()
            ->setType(WhereItemType::IS_NOT_NULL)
            ->setAttribute('NOTE.attachmentsIds')
            ->build();
        $qAtt = $qh->buildBaseQueryBuilder(SearchParams::create()->withWhere($attWhere))->build();
        $attRaw = (string) json_encode($qAtt->getRaw());
        $this->assertStringContainsString(Note::TYPE_EMAIL_RECEIVED, $attRaw, 'Retro-F2: QueryHelper must exclude EmailReceived when filtering attachments* with Email.attachments forbidden.');
        $this->assertStringContainsString(Note::TYPE_EMAIL_SENT, $attRaw, 'Retro-F2: QueryHelper must exclude EmailSent when filtering attachments* with Email.attachments forbidden.');

        // 3. QA 02:51 MEDIUM-1: Uppercase NOTE.data must throw Forbidden
        $dataWhere = Item::createBuilder()
            ->setType(WhereItemType::CONTAINS)
            ->setAttribute('NOTE.data')
            ->setValue('secret')
            ->build();
        $forbiddenThrown = false;
        try {
            $qh->buildBaseQueryBuilder(SearchParams::create()->withWhere($dataWhere));
        } catch (Forbidden) {
            $forbiddenThrown = true;
        }
        $this->assertTrue($forbiddenThrown, 'QA 02:51 MEDIUM-1: NOTE.data (case-insensitive prefix) must throw Forbidden.');

        // 4. QA 02:51 MEDIUM-1: Malformed nested AND/OR must throw BadRequest (400), NOT 500 InvalidArgumentException/TypeError!
        $malformed = Item::fromRaw([
            'type' => WhereItemType::AND,
            'value' => [
                ['type' => WhereItemType::OR, 'value' => 'not-an-array'],
            ],
        ]);
        $badRequestThrown = false;
        try {
            $qh->buildBaseQueryBuilder(SearchParams::create()->withWhere($malformed));
        } catch (BadRequest) {
            $badRequestThrown = true;
        }
        $this->assertTrue($badRequestThrown, 'QA 02:51 MEDIUM-1: Malformed nested AND must throw BadRequest (400) instead of 500.');

        // 5. #152 R1 W1: Programmatic Item instance inside NOT must still be inspected by whereReferencesAnyAttribute()
        $notItemWrapped = Item::createBuilder()
            ->setType(WhereItemType::NOT)
            ->setValue(
                Item::createBuilder()
                    ->setType(WhereItemType::EQUALS)
                    ->setAttribute('data')
                    ->setValue('x')
                    ->build()
            )
            ->build();
        $notForbidden = false;
        try {
            $qh->buildBaseQueryBuilder(SearchParams::create()->withWhere($notItemWrapped));
        } catch (Forbidden) {
            $notForbidden = true;
        }
        $this->assertTrue($notForbidden, '#152 R1 W1: NOT wrapping an Item object referencing data must throw Forbidden.');

        // 6. #152 R1 W2: User READ=all + Email.from readable, but User.name field READ-forbidden -> must exclude EmailSent on createdBy* filter!
        $aclFieldDenied = $this->createMock(Acl::class);
        $aclFieldDenied->method('checkScope')->willReturn(true);
        $aclFieldDenied->method('getLevel')->willReturn(Table::LEVEL_ALL);
        $aclFieldDenied->method('getScopeForbiddenFieldList')->willReturnCallback(static fn (string $s): array => $s === User::ENTITY_TYPE ? ['name'] : []);
        $aclFieldDenied->method('getScopeForbiddenAttributeList')->willReturn([]);
        $aclFieldDenied->method('getScopeForbiddenLinkList')->willReturn([]);
        $aclFieldDenied->method('checkField')->willReturnCallback(static fn (string $s, string $f): bool => !($s === User::ENTITY_TYPE && $f === 'name'));
        $qhFieldDenied = new QueryHelper($em, $sbf, $this->createMock(AclManager::class), $this->createMock(StreamHelper::class), new Scanner($em));
        $qhFieldDenied->setAcl($aclFieldDenied);
        $qCreatedField = $qhFieldDenied->buildBaseQueryBuilder(SearchParams::create()->withWhere($createdByWhere))->build();
        $this->assertStringContainsString(
            Note::TYPE_EMAIL_SENT,
            (string) json_encode($qCreatedField->getRaw()),
            '#152 R1 W2: User.name field forbidden must still exclude EmailSent when filtering createdBy*.'
        );

        // 7. #152 R2 B1: Email READ=team (< ALL) with User READ=all & full field access MUST STILL exclude EmailSent
        // on createdBy* and [EmailReceived, EmailSent] on attachments* (closes record-level Email READ oracle)!
        $aclEmailTeam = $this->createMock(Acl::class);
        $aclEmailTeam->method('checkScope')->willReturn(true);
        $aclEmailTeam->method('getLevel')->willReturnCallback(static fn (string $s, string $a): string => $s === Email::ENTITY_TYPE ? Table::LEVEL_TEAM : Table::LEVEL_ALL);
        $aclEmailTeam->method('getScopeForbiddenFieldList')->willReturn([]);
        $aclEmailTeam->method('getScopeForbiddenAttributeList')->willReturn([]);
        $aclEmailTeam->method('getScopeForbiddenLinkList')->willReturn([]);
        $aclEmailTeam->method('checkField')->willReturn(true);
        $qhEmailTeam = new QueryHelper($em, $sbf, $this->createMock(AclManager::class), $this->createMock(StreamHelper::class), new Scanner($em));
        $qhEmailTeam->setAcl($aclEmailTeam);

        $qTeamCreated = $qhEmailTeam->buildBaseQueryBuilder(SearchParams::create()->withWhere($createdByWhere))->build();
        $this->assertStringContainsString(
            Note::TYPE_EMAIL_SENT,
            (string) json_encode($qTeamCreated->getRaw()),
            '#152 R2 B1: Email READ=team (< ALL) must exclude EmailSent on createdBy* filter.'
        );
        $qTeamAtt = $qhEmailTeam->buildBaseQueryBuilder(SearchParams::create()->withWhere($attWhere))->build();
        $teamAttRaw = (string) json_encode($qTeamAtt->getRaw());
        $this->assertStringContainsString(Note::TYPE_EMAIL_RECEIVED, $teamAttRaw, '#152 R2 B1: Email READ=team (< ALL) must exclude EmailReceived on attachments* filter.');
        $this->assertStringContainsString(Note::TYPE_EMAIL_SENT, $teamAttRaw, '#152 R2 B1: Email READ=team (< ALL) must exclude EmailSent on attachments* filter.');
    }

    public function testRecordServiceRetroF3PerRecordUserAclQa0251High1LoadNoteFieldsRetroF4PaginationAndOrderReset(): void
    {
        $ormHelper = $this->createMock(OrmHelper::class);
        $userEm = $this->createMock(EntityManager::class);
        $makeUser = static function (string $id, string $name) use ($userEm, $ormHelper): User {
            $u = new User(User::ENTITY_TYPE, [
                'attributes' => [
                    'id' => ['type' => AttributeType::ID],
                    'name' => ['type' => AttributeType::VARCHAR],
                    'gender' => ['type' => AttributeType::VARCHAR],
                ],
            ], $userEm, $ormHelper);
            $u->set(['id' => $id, 'name' => $name, 'gender' => 'Male']);
            $u->setAsFetched();

            return $u;
        };

        $viewer = $makeUser('u-viewer', 'Viewer');
        $uOk = $makeUser('u-ok', 'Allowed User');
        $uSecret = $makeUser('u-secret', 'Hidden User');

        $attOk = new Attachment(Attachment::ENTITY_TYPE, ['attributes' => ['id' => ['type' => AttributeType::ID], 'name' => ['type' => AttributeType::VARCHAR]]]);
        $attOk->set(['id' => 'att-ok', 'name' => 'public.txt']);
        $attOk->setAsFetched();

        $attSecret = new Attachment(Attachment::ENTITY_TYPE, ['attributes' => ['id' => ['type' => AttributeType::ID], 'name' => ['type' => AttributeType::VARCHAR]]]);
        $attSecret->set(['id' => 'att-secret', 'name' => 'payroll.pdf']);
        $attSecret->setAsFetched();

        $caseEntity = new \Espo\Core\ORM\Entity('Case', ['attributes' => ['id' => ['type' => AttributeType::ID], 'name' => ['type' => AttributeType::VARCHAR]]]);
        $caseEntity->set(['id' => 'c-1', 'name' => 'Top Secret Case']);
        $caseEntity->setAsFetched();

        // Build Note mock whose loadLinkMultipleField populates mixed allowed/denied IDs & names
        $note = $this->getMockBuilder(Note::class)
            ->setConstructorArgs([
                Note::ENTITY_TYPE,
                [
                    'attributes' => [
                        'id' => ['type' => AttributeType::ID],
                        'type' => ['type' => AttributeType::VARCHAR],
                        'targetType' => ['type' => AttributeType::VARCHAR],
                        'isGlobal' => ['type' => AttributeType::BOOL],
                        'isInternal' => ['type' => AttributeType::BOOL],
                        'parentId' => ['type' => AttributeType::FOREIGN_ID],
                        'parentType' => ['type' => AttributeType::VARCHAR],
                        'parentName' => ['type' => AttributeType::VARCHAR],
                        'createdById' => ['type' => AttributeType::FOREIGN_ID],
                        'createdByName' => ['type' => AttributeType::VARCHAR],
                        'createdByGender' => ['type' => AttributeType::VARCHAR],
                        'usersIds' => ['type' => AttributeType::JSON_ARRAY],
                        'usersNames' => ['type' => AttributeType::JSON_OBJECT],
                        'attachmentsIds' => ['type' => AttributeType::JSON_ARRAY],
                        'attachmentsNames' => ['type' => AttributeType::JSON_OBJECT],
                        'attachmentsTypes' => ['type' => AttributeType::JSON_OBJECT],
                        'data' => ['type' => AttributeType::JSON_OBJECT],
                    ],
                ],
            ])
            ->onlyMethods(['loadParentNameField', 'loadLinkMultipleField'])
            ->getMock();
        $note->set([
            'id' => 'note-1',
            'type' => Note::TYPE_POST,
            'targetType' => Note::TARGET_USERS,
            'isGlobal' => false,
            'isInternal' => false,
            'parentId' => null,
            'parentType' => null,
            'createdById' => 'u-secret',
            'createdByName' => 'Hidden User',
            'createdByGender' => 'Male',
        ]);
        $note->setAsFetched();
        $note->method('loadLinkMultipleField')->willReturnCallback(static function (string $field) use ($note): void {
            if ($field === 'users') {
                $note->set('usersIds', ['u-ok', 'u-secret']);
                $note->set('usersNames', (object) ['u-ok' => 'Allowed User', 'u-secret' => 'Hidden User']);
            } elseif ($field === 'attachments') {
                $note->set('attachmentsIds', ['att-ok', 'att-secret']);
                $note->set('attachmentsNames', (object) ['att-ok' => 'public.txt', 'att-secret' => 'payroll.pdf']);
                $note->set('attachmentsTypes', (object) ['att-ok' => 'text/plain', 'att-secret' => 'application/pdf']);
            }
        });

        $noteRepo = $this->createMock(RDBRepository::class);
        $noteRepo->method('getById')->with('note-1')->willReturn($note);

        $dummyRdb = $this->createMock(RDBRepository::class);

        // Setup 20 lookahead batches (batch 1 returns 1 allowed + 2 denied, batches 2..20 return 3 denied each -> kept=1 < limit=2, rawHasMore=true!)
        $capturedQueryBuilders = [];
        $batchIndex = 0;
        $notifRepo = $this->createMock(RDBRepository::class);
        $notifRepo->method('clone')->willReturnCallback(function (Select $q) use (&$capturedQueryBuilders, &$batchIndex): RDBSelectBuilder {
            $capturedQueryBuilders[] = $q;
            $batchIndex++;
            $b = $batchIndex;
            $sb = $this->createMock(RDBSelectBuilder::class);
            $sb->method('find')->willReturnCallback(function () use ($b): EntityCollection {
                $base = 1000 - ($b * 10);
                if ($b === 1) {
                    $items = [
                        $this->makeNotification("ok-$b", Notification::TYPE_ASSIGN, ['number' => $base, 'relatedType' => 'Case', 'relatedId' => 'c-1'], LinkParent::create('Case', 'c-1')),
                        $this->makeNotification("d1-$b", Notification::TYPE_ASSIGN, ['number' => $base - 1, 'relatedType' => 'Lead', 'relatedId' => 'l-denied'], LinkParent::create('Lead', 'l-denied')),
                        $this->makeNotification("d2-$b", Notification::TYPE_ASSIGN, ['number' => $base - 2, 'relatedType' => 'Lead', 'relatedId' => 'l-denied'], LinkParent::create('Lead', 'l-denied')),
                    ];
                } else {
                    $items = [
                        $this->makeNotification("d0-$b", Notification::TYPE_ASSIGN, ['number' => $base, 'relatedType' => 'Lead', 'relatedId' => 'l-denied'], LinkParent::create('Lead', 'l-denied')),
                        $this->makeNotification("d1-$b", Notification::TYPE_ASSIGN, ['number' => $base - 1, 'relatedType' => 'Lead', 'relatedId' => 'l-denied'], LinkParent::create('Lead', 'l-denied')),
                        $this->makeNotification("d2-$b", Notification::TYPE_ASSIGN, ['number' => $base - 2, 'relatedType' => 'Lead', 'relatedId' => 'l-denied'], LinkParent::create('Lead', 'l-denied')),
                    ];
                }

                return new EntityCollection($items, Notification::ENTITY_TYPE);
            });

            return $sb;
        });

        $em = $this->createMock(EntityManager::class);
        $em->method('hasRepository')->willReturnCallback(static fn (string $t): bool => in_array($t, [User::ENTITY_TYPE, Attachment::ENTITY_TYPE, 'Case', Note::ENTITY_TYPE, 'Lead'], true));
        $em->method('getRepository')->willReturn($dummyRdb);
        $em->method('getRDBRepositoryByClass')->willReturnCallback(static fn (string $cls): RDBRepository => $cls === Note::class ? $noteRepo : $notifRepo);
        $em->method('getEntityById')->willReturnCallback(static fn (string $t, string $id): ?Entity => match ("$t:$id") {
            'User:u-ok' => $uOk,
            'User:u-secret' => $uSecret,
            'Attachment:att-ok' => $attOk,
            'Attachment:att-secret' => $attSecret,
            'Case:c-1' => $caseEntity,
            default => null,
        });
        $em->method('getQueryBuilder')->willReturnCallback(static fn (): QueryBuilder => new QueryBuilder());
        $em->method('getQueryExecutor')->willReturn($this->createMock(QueryExecutor::class));

        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')->willReturnCallback(static fn (string $scope): bool => $scope !== 'Lead');
        $acl->method('tryCheck')->willReturnCallback(static function (Entity $e): bool {
            if ($e->getId() === 'u-secret' || $e->getId() === 'att-secret') {
                return false;
            }

            return true;
        });
        $acl->method('getLevel')->willReturn(Table::LEVEL_TEAM);
        $acl->method('getScopeForbiddenFieldList')->willReturn([]);
        $acl->method('getScopeForbiddenAttributeList')->willReturn([]);
        $acl->method('getScopeForbiddenLinkList')->willReturn([]);
        $acl->method('checkField')->willReturn(true);

        $coreSb = $this->createMock(CoreSelectBuilder::class);
        $coreSb->method('from')->willReturn($coreSb);
        $coreSb->method('withSearchParams')->willReturn($coreSb);
        $coreSb->method('withComplexExpressionsForbidden')->willReturn($coreSb);
        $coreSb->method('buildQueryBuilder')->willReturnCallback(static fn (): SelectBuilder => SelectBuilder::create()->from(Notification::ENTITY_TYPE)->order('createdAt', 'ASC'));
        $sbf = $this->createMock(SelectBuilderFactory::class);
        $sbf->method('create')->willReturn($coreSb);

        $meta = $this->createMock(Metadata::class);
        $meta->method('get')->willReturnCallback(static fn (mixed $k): mixed => $k === 'scopes' ? [] : null);
        $cfg = $this->createMock(Config::class);
        $cfg->method('get')->willReturn(false);
        $prefs = $this->createMock(PreferencesProvider::class);
        $prefs->method('tryGet')->willReturn(null);

        $svc = new NotificationRecordService($em, $acl, $meta, $this->createMock(NoteAccessControl::class), $sbf, $cfg, $prefs);

        // 1. Retro-F3: prepareSetFields() MUST enforce per-record User ACL on createdById & data->userId!
        $assignNotif = $this->makeNotification('n-assign', Notification::TYPE_ASSIGN, [
            'relatedType' => 'Case',
            'relatedId' => 'c-1',
            'createdById' => 'u-secret',
            'createdByName' => 'Hidden User',
            'data' => (object) [
                'entityType' => 'Case',
                'entityId' => 'c-1',
                'relatedName' => 'Top Secret Case',
                'userId' => 'u-secret',
                'userName' => 'Hidden User',
                'createdByName' => 'Hidden User',
            ],
        ], LinkParent::create('Case', 'c-1'));

        $svc->prepareCollection(new EntityCollection([$assignNotif], Notification::ENTITY_TYPE), $viewer);
        $assignData = $assignNotif->getData();
        $this->assertFalse($assignNotif->has('createdByName'), 'Retro-F3: Unreadable createdBy User record must scrub createdByName.');
        $this->assertFalse($assignNotif->has('createdById'), 'Retro-F3: Unreadable createdBy User record must scrub createdById.');
        $this->assertObjectNotHasProperty('userId', $assignData, 'Retro-F3: Unreadable data->userId User record must scrub data->userId.');
        $this->assertObjectNotHasProperty('userName', $assignData, 'Retro-F3: Unreadable data->userId User record must scrub data->userName.');

        // 1b. #152 R1 W4: Unreadable createdById with data->userName present (without data->userId) must also scrub data->userName!
        $orphanNameNotif = $this->makeNotification('n-orphan-name', Notification::TYPE_ASSIGN, [
            'relatedType' => 'Case',
            'relatedId' => 'c-1',
            'createdById' => 'u-secret',
            'data' => (object) [
                'entityType' => 'Case',
                'entityId' => 'c-1',
                'userName' => 'Hidden User',
            ],
        ], LinkParent::create('Case', 'c-1'));
        $svc->prepareCollection(new EntityCollection([$orphanNameNotif], Notification::ENTITY_TYPE), $viewer);
        $this->assertObjectNotHasProperty('userName', $orphanNameNotif->getData(), '#152 R1 W4: Unreadable createdById without data->userId must scrub data->userName.');

        // 2. QA 02:51 HIGH-1: loadNoteFields() MUST filter users/attachments by record READ ACL and scrub unreadable note createdBy*!
        $noteNotif = $this->makeNotification('n-note', Notification::TYPE_NOTE, [
            'relatedType' => Note::ENTITY_TYPE,
            'relatedId' => 'note-1',
            'data' => (object) ['noteId' => 'note-1'],
        ], LinkParent::create(Note::ENTITY_TYPE, 'note-1'));

        $svc->prepareCollection(new EntityCollection([$noteNotif], Notification::ENTITY_TYPE), $viewer);
        $noteData = $noteNotif->get('noteData');
        $this->assertInstanceOf(stdClass::class, $noteData);
        $this->assertSame(['u-ok'], $noteData->usersIds ?? null, 'QA 02:51 HIGH-1: loadNoteFields() must filter usersIds by record READ ACL.');
        $this->assertSame(['u-ok' => 'Allowed User'], (array) ($noteData->usersNames ?? []));
        $this->assertSame(['att-ok'], $noteData->attachmentsIds ?? null, 'QA 02:51 HIGH-1: loadNoteFields() must filter attachmentsIds by record READ ACL.');
        $this->assertSame(['att-ok' => 'public.txt'], (array) ($noteData->attachmentsNames ?? []));
        $this->assertObjectNotHasProperty('createdByName', $noteData, 'QA 02:51 HIGH-1: Unreadable note author must scrub noteData.createdByName.');
        $this->assertObjectNotHasProperty('createdById', $noteData, 'QA 02:51 HIGH-1: Unreadable note author must scrub noteData.createdById.');
        $this->assertObjectNotHasProperty('createdByGender', $noteData, 'QA 02:51 HIGH-1: Unreadable note author must scrub noteData.createdByGender.');

        // 3. Retro-F4 + QA 02:51 MEDIUM-3: Exhausting 20 lookahead batches with 1 kept item (< limit=2) and rawHasMore=true
        // MUST return TOTAL_HAS_MORE (NOT truncate!), AND prepareQueryBuilder() must reset caller orderBy via order([])!
        $res = $svc->get($viewer, SearchParams::create()->withMaxSize(2));
        $this->assertCount(1, [...$res->getCollection()]);
        $this->assertSame(
            RecordCollection::TOTAL_HAS_MORE,
            $res->getTotal(),
            'Retro-F4: Budget-exhausted partial non-empty page with rawHasMore must return TOTAL_HAS_MORE so older items are not truncated.'
        );
        $firstOrder = $capturedQueryBuilders[0]->getRaw()['orderBy'] ?? [];
        $this->assertSame(
            [[Notification::ATTR_NUMBER, SearchParams::ORDER_DESC]],
            $firstOrder,
            'QA 02:51 MEDIUM-3: prepareQueryBuilder() must clear caller orderBy via order([]) before ordering by number DESC.'
        );
    }

    public function testGroupAllServiceLeafWhereItemBudgetPaginationAndGetGroupAllBeforeNumberZero(): void
    {
        $ormHelper = $this->createMock(OrmHelper::class);
        $userEm = $this->createMock(EntityManager::class);
        $viewer = new User(User::ENTITY_TYPE, ['attributes' => ['id' => ['type' => AttributeType::ID]]], $userEm, $ormHelper);
        $viewer->set('id', 'u-1');
        $viewer->setAsFetched();

        $batch = 0;
        $gRepo = $this->createMock(RDBRepository::class);
        $gRepo->method('clone')->willReturnCallback(function (Select $q) use (&$batch): RDBSelectBuilder {
            $batch++;
            $b = $batch;
            $sb = $this->createMock(RDBSelectBuilder::class);
            $sb->method('find')->willReturnCallback(function () use ($b): EntityCollection {
                $base = 500 - ($b * 10);
                if ($b === 1) {
                    return new EntityCollection([
                        $this->makeNotification("g-ok-$b", Notification::TYPE_EMAIL_RECEIVED, ['number' => $base, 'relatedType' => Email::ENTITY_TYPE, 'relatedId' => 'e-ok']),
                        $this->makeNotification("g-d1-$b", Notification::TYPE_EMAIL_RECEIVED, ['number' => $base - 1, 'relatedType' => Email::ENTITY_TYPE, 'relatedId' => 'e-denied']),
                        $this->makeNotification("g-d2-$b", Notification::TYPE_EMAIL_RECEIVED, ['number' => $base - 2, 'relatedType' => Email::ENTITY_TYPE, 'relatedId' => 'e-denied']),
                    ], Notification::ENTITY_TYPE);
                }

                return new EntityCollection([
                    $this->makeNotification("g-d0-$b", Notification::TYPE_EMAIL_RECEIVED, ['number' => $base, 'relatedType' => Email::ENTITY_TYPE, 'relatedId' => 'e-denied']),
                    $this->makeNotification("g-d1-$b", Notification::TYPE_EMAIL_RECEIVED, ['number' => $base - 1, 'relatedType' => Email::ENTITY_TYPE, 'relatedId' => 'e-denied']),
                    $this->makeNotification("g-d2-$b", Notification::TYPE_EMAIL_RECEIVED, ['number' => $base - 2, 'relatedType' => Email::ENTITY_TYPE, 'relatedId' => 'e-denied']),
                ], Notification::ENTITY_TYPE);
            });

            return $sb;
        });

        $em = $this->createMock(EntityManager::class);
        $em->method('getRDBRepositoryByClass')->with(Notification::class)->willReturn($gRepo);
        $em->method('getQueryBuilder')->willReturnCallback(static fn (): QueryBuilder => new QueryBuilder());
        $em->method('getQueryExecutor')->willReturn($this->createMock(QueryExecutor::class));

        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')->willReturn(true);

        $recSvc = $this->createMock(NotificationRecordService::class);
        $recSvc->method('prepareCollection')->willReturnCallback(
            static fn (\Espo\ORM\Collection $col): EntityCollection => new EntityCollection(
                array_values(array_filter([...$col], static fn (Notification $n): bool => $n->get(Notification::ATTR_RELATED_ID) === 'e-ok')),
                Notification::ENTITY_TYPE,
            )
        );

        $coreSb = $this->createMock(CoreSelectBuilder::class);
        $coreSb->method('from')->willReturn($coreSb);
        $coreSb->method('withSearchParams')->willReturn($coreSb);
        $coreSb->method('withComplexExpressionsForbidden')->willReturn($coreSb);
        $coreSb->method('buildQueryBuilder')->willReturnCallback(static fn (): SelectBuilder => SelectBuilder::create()->from(Notification::ENTITY_TYPE));
        $sbf = $this->createMock(SelectBuilderFactory::class);
        $sbf->method('create')->willReturn($coreSb);

        $groupSvc = new GroupAllService($em, $acl, $viewer, $recSvc, $sbf);

        // 1. QA 02:51 MEDIUM-2 + Retro-F4: Leaf Where\Item (NOT an AND group!) must NOT crash with RuntimeException
        // and budget-exhausted partial page must return TOTAL_HAS_MORE!
        $leafWhere = Item::createBuilder()
            ->setType(WhereItemType::LESS_THAN)
            ->setAttribute(Notification::ATTR_NUMBER)
            ->setValue('999')
            ->build();

        $res = $groupSvc->get(
            Notification::GROUP_TYPE_EMAIL_RECEIVED,
            'EmailReceived_',
            SearchParams::create()->withWhere($leafWhere)->withMaxSize(2)
        );
        $this->assertCount(1, [...$res->getCollection()]);
        $this->assertSame(
            RecordCollection::TOTAL_HAS_MORE,
            $res->getTotal(),
            'Retro-F4: GroupAllService budget-exhausted partial non-empty page must return TOTAL_HAS_MORE.'
        );

        // 2. QA 02:51 MEDIUM-2: GetGroupAll::process() with beforeNumber='0' MUST NOT drop '0' as falsy!
        $capturedParams = null;
        $mockGroupSvc = $this->createMock(GroupAllService::class);
        $mockGroupSvc->method('get')->willReturnCallback(static function (string $t, string $id, SearchParams $sp) use (&$capturedParams): RecordCollection {
            $capturedParams = $sp;

            return RecordCollection::create(new EntityCollection([], Notification::ENTITY_TYPE), 0);
        });
        $fetcher = $this->createMock(SearchParamsFetcher::class);
        $fetcher->method('fetch')->willReturn(SearchParams::create());

        $req = $this->createMock(Request::class);
        $req->method('getQueryParam')->willReturnCallback(static fn (string $k): ?string => match ($k) {
            'type' => Notification::GROUP_TYPE_EMAIL_RECEIVED,
            'id' => 'EmailReceived_',
            'beforeNumber' => '0',
            default => null,
        });

        $action = new GetGroupAll($mockGroupSvc, $fetcher);
        $action->process($req);

        $this->assertInstanceOf(SearchParams::class, $capturedParams);
        $whereJson = (string) json_encode($capturedParams->getWhere()?->getRaw());
        $this->assertStringContainsString(
            '"number"',
            $whereJson,
            'QA 02:51 MEDIUM-2: GetGroupAll must keep beforeNumber="0" instead of dropping it with truthy if ($beforeNumber).'
        );

        // 3. Finding 4: Non-digit beforeNumber='abc' must throw BadRequest (400) instead of PG 22P02 500 / MariaDB coercion!
        $badReq = $this->createMock(Request::class);
        $badReq->method('getQueryParam')->willReturnCallback(static fn (string $k): ?string => match ($k) {
            'type' => Notification::GROUP_TYPE_EMAIL_RECEIVED,
            'id' => 'EmailReceived_',
            'beforeNumber' => 'abc',
            default => null,
        });
        $badBeforeThrown = false;
        try {
            $action->process($badReq);
        } catch (BadRequest) {
            $badBeforeThrown = true;
        }
        $this->assertTrue($badBeforeThrown, 'Finding 4: Non-digit beforeNumber must throw BadRequest (400).');
    }

    public function testRetroAudit152SystemUserAttributionPreservedAndLoadNoteFieldsChecksRelatedRecordAcl(): void
    {
        $ormHelper = $this->createMock(OrmHelper::class);
        $userEm = $this->createMock(EntityManager::class);

        $viewer = new User(User::ENTITY_TYPE, [
            'attributes' => [
                'id' => ['type' => AttributeType::ID],
                'name' => ['type' => AttributeType::VARCHAR],
                'type' => ['type' => AttributeType::VARCHAR],
            ],
        ], $userEm, $ormHelper);
        $viewer->set(['id' => 'u-regular', 'name' => 'Regular User', 'type' => User::TYPE_REGULAR]);
        $viewer->setAsFetched();

        $systemUser = new User(User::ENTITY_TYPE, [
            'attributes' => [
                'id' => ['type' => AttributeType::ID],
                'name' => ['type' => AttributeType::VARCHAR],
                'type' => ['type' => AttributeType::VARCHAR],
            ],
        ], $userEm, $ormHelper);
        $systemUser->set(['id' => 'system', 'name' => 'System', 'type' => User::TYPE_SYSTEM]);
        $systemUser->setAsFetched();

        $accountOk = new \Espo\Core\ORM\Entity('Account', ['attributes' => ['id' => ['type' => AttributeType::ID], 'name' => ['type' => AttributeType::VARCHAR]]]);
        $accountOk->set(['id' => 'acc-1', 'name' => 'Public Account']);
        $accountOk->setAsFetched();

        $secretTask = new \Espo\Core\ORM\Entity('Task', ['attributes' => ['id' => ['type' => AttributeType::ID], 'name' => ['type' => AttributeType::VARCHAR]]]);
        $secretTask->set(['id' => 'task-secret', 'name' => 'Executive Layoff Plan']);
        $secretTask->setAsFetched();

        // Note authored by 'system' on readable Account, relating an UNREADABLE Task (Task READ=own -> denied)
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
                        'relatedName' => ['type' => AttributeType::VARCHAR],
                        'createdById' => ['type' => AttributeType::FOREIGN_ID],
                        'createdByName' => ['type' => AttributeType::VARCHAR],
                        'createdByGender' => ['type' => AttributeType::VARCHAR],
                        'data' => ['type' => AttributeType::JSON_OBJECT],
                    ],
                ],
            ])
            ->onlyMethods(['loadParentNameField', 'loadLinkMultipleField'])
            ->getMock();
        $note->set([
            'id' => 'note-sys-1',
            'type' => Note::TYPE_CREATE_RELATED,
            'isGlobal' => false,
            'isInternal' => false,
            'parentId' => 'acc-1',
            'parentType' => 'Account',
            'relatedId' => 'task-secret',
            'relatedType' => 'Task',
            'relatedName' => 'Executive Layoff Plan',
            'createdById' => 'system',
            'createdByName' => 'System',
            'data' => (object) [],
        ]);
        $note->setAsFetched();
        $note->method('loadParentNameField')->willReturnCallback(static function (string $field) use ($note): void {
            if ($field === 'parent') {
                $note->set('parentName', 'Public Account');
            } elseif ($field === 'related') {
                $note->set('relatedName', 'Executive Layoff Plan');
            }
        });

        $noteRepo = $this->createMock(RDBRepository::class);
        $noteRepo->method('getById')->with('note-sys-1')->willReturn($note);

        $dummyRdb = $this->createMock(RDBRepository::class);

        $em = $this->createMock(EntityManager::class);
        $em->method('hasRepository')->willReturnCallback(static fn (string $t): bool => in_array($t, [User::ENTITY_TYPE, 'Account', 'Task', Note::ENTITY_TYPE], true));
        $em->method('getRepository')->willReturn($dummyRdb);
        $em->method('getRDBRepositoryByClass')->with(Note::class)->willReturn($noteRepo);
        $em->method('getEntityById')->willReturnCallback(static fn (string $t, string $id): ?Entity => match ("$t:$id") {
            'User:system' => $systemUser,
            'Account:acc-1' => $accountOk,
            'Task:task-secret' => $secretTask,
            default => null,
        });

        // Simulate real User\AccessChecker: non-admin tryCheck($systemUser, READ) ALWAYS returns false!
        // Also Task READ=own -> tryCheck($secretTask, READ) returns false!
        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')->willReturn(true);
        $acl->method('tryCheck')->willReturnCallback(static function (Entity $e): bool {
            if ($e instanceof User && $e->isSystem()) {
                return false;
            }
            if ($e->getEntityType() === 'Task' && $e->getId() === 'task-secret') {
                return false;
            }

            return true;
        });
        $acl->method('getLevel')->willReturn(Table::LEVEL_OWN);
        $acl->method('getScopeForbiddenFieldList')->willReturn([]);
        $acl->method('getScopeForbiddenAttributeList')->willReturn([]);
        $acl->method('getScopeForbiddenLinkList')->willReturn([]);
        $acl->method('checkField')->willReturn(true);

        $cfg = $this->createMock(Config::class);
        $cfg->method('get')->willReturnCallback(static fn (string $k): mixed => $k === 'systemUserId' ? 'system' : false);

        $meta = $this->createMock(Metadata::class);
        $meta->method('get')->willReturnCallback(static fn (mixed $k): mixed => $k === 'scopes' ? [] : null);

        $svc = new NotificationRecordService(
            $em,
            $acl,
            $meta,
            $this->createMock(NoteAccessControl::class),
            $this->createMock(SelectBuilderFactory::class),
            $cfg,
            $this->createMock(PreferencesProvider::class),
        );

        // 1. Retro-Audit HIGH-1: Assign notification from System user MUST preserve createdById/Name and data->userId/userName!
        $assignNotif = $this->makeNotification('n-sys-assign', Notification::TYPE_ASSIGN, [
            'relatedType' => 'Account',
            'relatedId' => 'acc-1',
            'createdById' => 'system',
            'createdByName' => 'System',
            'data' => (object) [
                'entityType' => 'Account',
                'entityId' => 'acc-1',
                'entityName' => 'Public Account',
                'userId' => 'system',
                'userName' => 'System',
                'createdByName' => 'System',
            ],
        ], LinkParent::create('Account', 'acc-1'));

        $svc->prepareCollection(new EntityCollection([$assignNotif], Notification::ENTITY_TYPE), $viewer);
        $this->assertSame('system', $assignNotif->get('createdById'), 'Retro-Audit HIGH-1: System actor createdById must not be stripped.');
        $this->assertSame('System', $assignNotif->get('createdByName'), 'Retro-Audit HIGH-1: System actor createdByName must not be stripped.');
        $this->assertSame('system', $assignNotif->getData()?->userId ?? null, 'Retro-Audit HIGH-1: System actor data->userId must not be stripped.');
        $this->assertSame('System', $assignNotif->getData()?->userName ?? null, 'Retro-Audit HIGH-1: System actor data->userName must not be stripped.');

        // 2. Retro-Audit HIGH-1 + QA 13:24 MEDIUM-2: Note notification from System relating an unreadable Task:
        //    - noteData.createdById/createdByName ('system'/'System') MUST be preserved;
        //    - noteData.relatedName ('Executive Layoff Plan') MUST be cleared because Task:task-secret is unreadable!
        $noteNotif = $this->makeNotification('n-sys-note', Notification::TYPE_NOTE, [
            'relatedType' => Note::ENTITY_TYPE,
            'relatedId' => 'note-sys-1',
            'data' => (object) ['noteId' => 'note-sys-1'],
        ], LinkParent::create(Note::ENTITY_TYPE, 'note-sys-1'));

        $svc->prepareCollection(new EntityCollection([$noteNotif], Notification::ENTITY_TYPE), $viewer);
        $noteData = $noteNotif->get('noteData');
        $this->assertInstanceOf(stdClass::class, $noteData);
        $this->assertSame('system', $noteData->createdById ?? null, 'Retro-Audit HIGH-1: Note created by System must keep createdById.');
        $this->assertSame('System', $noteData->createdByName ?? null, 'Retro-Audit HIGH-1: Note created by System must keep createdByName.');
        $this->assertObjectNotHasProperty(
            'relatedName',
            $noteData,
            'QA 13:24 MEDIUM-2: loadNoteFields() must clear relatedName when related Task record is unreadable.'
        );
    }

    public function testQueryHelperClosesEmailBodyTeamOracleCreatedByGenderAndNonEmailSentUserOracles(): void
    {
        $em = $this->createMock(EntityManager::class);
        $em->method('getQueryBuilder')->willReturnCallback(static fn (): QueryBuilder => new QueryBuilder());

        $lastFrom = Note::ENTITY_TYPE;
        $userFilterApplied = false;

        $coreSb = $this->createMock(CoreSelectBuilder::class);
        $coreSb->method('from')->willReturnCallback(static function (string $entityType) use ($coreSb, &$lastFrom): CoreSelectBuilder {
            $lastFrom = $entityType;

            return $coreSb;
        });
        $coreSb->method('withComplexExpressionsForbidden')->willReturn($coreSb);
        $coreSb->method('withWherePermissionCheck')->willReturn($coreSb);
        $coreSb->method('withSearchParams')->willReturn($coreSb);
        $coreSb->method('withAccessControlFilter')->willReturnCallback(static function () use ($coreSb, &$lastFrom, &$userFilterApplied): CoreSelectBuilder {
            if ($lastFrom === User::ENTITY_TYPE) {
                $userFilterApplied = true;
            }

            return $coreSb;
        });
        $coreSb->method('buildQueryBuilder')->willReturnCallback(static function () use (&$lastFrom): SelectBuilder {
            return SelectBuilder::create()->from($lastFrom);
        });
        $sbf = $this->createMock(SelectBuilderFactory::class);
        $sbf->method('create')->willReturn($coreSb);

        // 1. QA 13:24 MEDIUM-1: Email READ=own (< LEVEL_ALL) with body readable must STILL exclude EmailReceived/EmailSent on textFilter & post!
        $aclEmailOwn = $this->createMock(Acl::class);
        $aclEmailOwn->method('checkScope')->willReturn(true);
        $aclEmailOwn->method('getLevel')->willReturnCallback(static fn (string $s): string => $s === Email::ENTITY_TYPE ? Table::LEVEL_OWN : Table::LEVEL_ALL);
        $aclEmailOwn->method('getScopeForbiddenFieldList')->willReturn([]);
        $aclEmailOwn->method('getScopeForbiddenAttributeList')->willReturn([]);
        $aclEmailOwn->method('getScopeForbiddenLinkList')->willReturn([]);
        $aclEmailOwn->method('checkField')->willReturn(true);

        $qhEmailOwn = new QueryHelper($em, $sbf, $this->createMock(AclManager::class), $this->createMock(StreamHelper::class), new Scanner($em));
        $qhEmailOwn->setAcl($aclEmailOwn);

        $qBodyText = $qhEmailOwn->buildBaseQueryBuilder(SearchParams::create()->withTextFilter('confidential'))->build()->getRaw();
        $bodyJson = (string) json_encode($qBodyText);
        $this->assertStringContainsString(Note::TYPE_EMAIL_RECEIVED, $bodyJson, 'QA 13:24 MEDIUM-1: Email READ=own must exclude EmailReceived on textFilter.');
        $this->assertStringContainsString(Note::TYPE_EMAIL_SENT, $bodyJson, 'QA 13:24 MEDIUM-1: Email READ=own must exclude EmailSent on textFilter.');

        // 2. Retro-Audit HIGH-2a: User.gender forbidden with User READ=all & Email READ=all -> filtering createdByGender MUST throw Forbidden!
        $aclNoGender = $this->createMock(Acl::class);
        $aclNoGender->method('checkScope')->willReturn(true);
        $aclNoGender->method('checkAdmin')->willReturn(false);
        $aclNoGender->method('getLevel')->willReturn(Table::LEVEL_ALL);
        $aclNoGender->method('getScopeForbiddenFieldList')->willReturnCallback(static fn (string $s): array => $s === User::ENTITY_TYPE ? ['gender'] : []);
        $aclNoGender->method('getScopeForbiddenAttributeList')->willReturnCallback(static fn (string $s): array => $s === User::ENTITY_TYPE ? ['gender'] : []);
        $aclNoGender->method('getScopeForbiddenLinkList')->willReturn([]);
        $aclNoGender->method('checkField')->willReturnCallback(static fn (string $s, string $f): bool => !($s === User::ENTITY_TYPE && $f === 'gender'));

        $qhNoGender = new QueryHelper($em, $sbf, $this->createMock(AclManager::class), $this->createMock(StreamHelper::class), new Scanner($em));
        $qhNoGender->setAcl($aclNoGender);

        $genderWhere = Item::createBuilder()->setType(WhereItemType::EQUALS)->setAttribute('createdByGender')->setValue('Female')->build();
        $genderForbidden = false;
        try {
            $qhNoGender->buildBaseQueryBuilder(SearchParams::create()->withWhere($genderWhere));
        } catch (Forbidden) {
            $genderForbidden = true;
        }
        $this->assertTrue($genderForbidden, 'Retro-Audit HIGH-2a: Filtering createdByGender when User.gender is READ-forbidden must throw Forbidden.');

        // 3. Retro-Audit HIGH-2b + QA 13:24 MEDIUM-3: Non-admin filtering createdById must constrain createdById to ACL-readable Users across ALL note types!
        $aclUserTeam = $this->createMock(Acl::class);
        $aclUserTeam->method('checkScope')->willReturn(true);
        $aclUserTeam->method('checkAdmin')->willReturn(false);
        $aclUserTeam->method('getLevel')->willReturnCallback(static fn (string $s): string => $s === User::ENTITY_TYPE ? Table::LEVEL_TEAM : Table::LEVEL_ALL);
        $aclUserTeam->method('getScopeForbiddenFieldList')->willReturn([]);
        $aclUserTeam->method('getScopeForbiddenAttributeList')->willReturn([]);
        $aclUserTeam->method('getScopeForbiddenLinkList')->willReturn([]);
        $aclUserTeam->method('checkField')->willReturn(true);

        $qhUserTeam = new QueryHelper($em, $sbf, $this->createMock(AclManager::class), $this->createMock(StreamHelper::class), new Scanner($em));
        $qhUserTeam->setAcl($aclUserTeam);

        $userFilterApplied = false;
        $createdByWhere = Item::createBuilder()->setType(WhereItemType::EQUALS)->setAttribute('createdById')->setValue('u-other-team')->build();
        $qCreated = $qhUserTeam->buildBaseQueryBuilder(SearchParams::create()->withWhere($createdByWhere))->build()->getRaw();
        $qCreatedJson = (string) json_encode($qCreated);
        $this->assertTrue($userFilterApplied, 'Retro-Audit HIGH-2b: createdById filter for non-admin must build a User withAccessControlFilter() subquery.');
        $this->assertStringContainsString('createdById=s', $qCreatedJson, 'Retro-Audit HIGH-2b: createdById filter must constrain createdById via IN (SELECT id FROM User ...).');
        // #155 R1 B1: Must preserve NULL-authored and system-authored notes via OrGroup alongside readable Users subquery.
        $this->assertStringContainsString(
            'IS_NULL:(createdById):',
            $qCreatedJson,
            '#155 R1 B1: createdById ACL constraint must allow NULL-authored notes in OrGroup so createdById IS NULL / notEquals / OR do not silently drop them.'
        );
        $foundSystemSubquery = false;
        $walkWhere = static function (mixed $node) use (&$walkWhere, &$foundSystemSubquery): void {
            if ($node instanceof Select) {
                $subRaw = $node->getRaw();
                if (($subRaw['whereClause']['type'] ?? null) === User::TYPE_SYSTEM) {
                    $foundSystemSubquery = true;
                }

                return;
            }

            if (is_array($node)) {
                foreach ($node as $k => $v) {
                    if ($k === 'createdById=s' && $v instanceof Select) {
                        $walkWhere($v);
                    } elseif (is_array($v)) {
                        $walkWhere($v);
                    }
                }
            }
        };
        $walkWhere($qCreated['whereClause'] ?? []);
        $this->assertTrue(
            $foundSystemSubquery,
            '#155 R1 B1: createdById ACL constraint must allow system-authored notes (type=system) in OrGroup so createdById=system works for non-admins.'
        );

        // #155 R1 NB1: Multi-hop dotted createdBy.emailAddresses.lower with emailAddresses link forbidden must throw Forbidden.
        $aclNoEmailLink = $this->createMock(Acl::class);
        $aclNoEmailLink->method('checkScope')->willReturn(true);
        $aclNoEmailLink->method('checkAdmin')->willReturn(false);
        $aclNoEmailLink->method('getLevel')->willReturn(Table::LEVEL_ALL);
        $aclNoEmailLink->method('getScopeForbiddenFieldList')->willReturn([]);
        $aclNoEmailLink->method('getScopeForbiddenAttributeList')->willReturn([]);
        $aclNoEmailLink->method('getScopeForbiddenLinkList')->willReturnCallback(static fn (string $s): array => $s === User::ENTITY_TYPE ? ['emailAddresses'] : []);
        $aclNoEmailLink->method('checkField')->willReturn(true);

        $qhNoEmailLink = new QueryHelper($em, $sbf, $this->createMock(AclManager::class), $this->createMock(StreamHelper::class), new Scanner($em));
        $qhNoEmailLink->setAcl($aclNoEmailLink);

        $multiHopWhere = Item::createBuilder()->setType(WhereItemType::EQUALS)->setAttribute('createdBy.emailAddresses.lower')->setValue('ceo@corp.test')->build();
        $multiHopForbidden = false;
        try {
            $qhNoEmailLink->buildBaseQueryBuilder(SearchParams::create()->withWhere($multiHopWhere));
        } catch (Forbidden) {
            $multiHopForbidden = true;
        }
        $this->assertTrue($multiHopForbidden, '#155 R1 NB1: Multi-hop createdBy.emailAddresses.lower with emailAddresses forbidden must throw Forbidden.');
    }

    public function testQueryHelperThrowsBadRequestOnMalformedNotAndSubqueryWhereItems(): void
    {
        $em = $this->createMock(EntityManager::class);
        $em->method('getQueryBuilder')->willReturnCallback(static fn (): QueryBuilder => new QueryBuilder());

        $coreSb = $this->createMock(CoreSelectBuilder::class);
        $coreSb->method('from')->willReturn($coreSb);
        $coreSb->method('withComplexExpressionsForbidden')->willReturn($coreSb);
        $coreSb->method('withWherePermissionCheck')->willReturn($coreSb);
        $coreSb->method('withAccessControlFilter')->willReturn($coreSb);
        $coreSb->method('withSearchParams')->willReturn($coreSb);
        $coreSb->method('buildQueryBuilder')->willReturnCallback(static fn (): SelectBuilder => SelectBuilder::create()->from(Note::ENTITY_TYPE));
        $sbf = $this->createMock(SelectBuilderFactory::class);
        $sbf->method('create')->willReturn($coreSb);

        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')->willReturn(true);
        $acl->method('getLevel')->willReturn(Table::LEVEL_ALL);
        $acl->method('checkField')->willReturn(true);
        $acl->method('getScopeForbiddenFieldList')->willReturn([]);
        $acl->method('getScopeForbiddenAttributeList')->willReturn([]);
        $acl->method('getScopeForbiddenLinkList')->willReturn([]);

        $qh = new QueryHelper($em, $sbf, $this->createMock(AclManager::class), $this->createMock(StreamHelper::class), new Scanner($em));
        $qh->setAcl($acl);

        foreach ([WhereItemType::NOT, WhereItemType::SUBQUERY_IN, WhereItemType::SUBQUERY_NOT_IN] as $type) {
            foreach (['not-an-array', ['bad'], [['value' => 'no-type']]] as $badValue) {
                $badItem = Item::fromRaw(['type' => $type, 'value' => $badValue]);
                $threwBadRequest = false;
                try {
                    $qh->buildBaseQueryBuilder(SearchParams::create()->withWhere($badItem));
                } catch (BadRequest) {
                    $threwBadRequest = true;
                }
                $this->assertTrue($threwBadRequest, "QA 13:24 MEDIUM-3 / #155 MEDIUM-2: Malformed $type where item must throw BadRequest (400).");
            }
        }
    }

    public function testQueryHelperClosesModifiedByUsersTeamsPortalsAndRegularAdminSuperAdminOracles(): void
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

        $lastFrom = Note::ENTITY_TYPE;
        $filteredEntityTypes = [];

        $coreSb = $this->createMock(CoreSelectBuilder::class);
        $coreSb->method('from')->willReturnCallback(static function (string $entityType) use ($coreSb, &$lastFrom): CoreSelectBuilder {
            $lastFrom = $entityType;

            return $coreSb;
        });
        $coreSb->method('withComplexExpressionsForbidden')->willReturn($coreSb);
        $coreSb->method('withWherePermissionCheck')->willReturn($coreSb);
        $coreSb->method('withSearchParams')->willReturn($coreSb);
        $coreSb->method('withAccessControlFilter')->willReturnCallback(static function () use ($coreSb, &$lastFrom, &$filteredEntityTypes): CoreSelectBuilder {
            $filteredEntityTypes[] = $lastFrom;

            return $coreSb;
        });
        $coreSb->method('buildQueryBuilder')->willReturnCallback(static function () use (&$lastFrom): SelectBuilder {
            return SelectBuilder::create()->from($lastFrom);
        });
        $sbf = $this->createMock(SelectBuilderFactory::class);
        $sbf->method('create')->willReturn($coreSb);

        // 1. QA #155 HIGH-1: modifiedById, users.userName, teams.name, portals.name must enforce record-level ACL!
        $aclRestricted = $this->createMock(Acl::class);
        $aclRestricted->method('checkScope')->willReturn(true);
        $aclRestricted->method('checkAdmin')->willReturn(false);
        $aclRestricted->method('getLevel')->willReturnCallback(static fn (string $s): string => match ($s) {
            User::ENTITY_TYPE, Team::ENTITY_TYPE, Portal::ENTITY_TYPE => Table::LEVEL_TEAM,
            default => Table::LEVEL_ALL,
        });
        $aclRestricted->method('getScopeForbiddenFieldList')->willReturn([]);
        $aclRestricted->method('getScopeForbiddenAttributeList')->willReturn([]);
        $aclRestricted->method('getScopeForbiddenLinkList')->willReturn([]);
        $aclRestricted->method('checkField')->willReturn(true);

        $regularUser = $this->createMock(User::class);
        $regularUser->method('isSuperAdmin')->willReturn(false);

        $cfg = $this->createMock(Config::class);
        $cfg->method('get')->willReturnCallback(static fn (string $k): mixed => match ($k) {
            'systemUserId' => 'custom-sys-id',
            'personNameFormat' => 'firstLast',
            default => null,
        });

        $qh = new QueryHelper($em, $sbf, $this->createMock(AclManager::class), $this->createMock(StreamHelper::class), new Scanner($em));
        $qh->setAcl($aclRestricted);
        if (method_exists($qh, 'setConfig')) {
            $qh->setConfig($cfg);
        }
        if (method_exists($qh, 'setUser')) {
            $qh->setUser($regularUser);
        }

        // 1a. modifiedById must constrain modifiedById via User withAccessControlFilter() OR IS NULL OR system
        $filteredEntityTypes = [];
        $modWhere = Item::createBuilder()->setType(WhereItemType::EQUALS)->setAttribute('modifiedById')->setValue('u-other')->build();
        $qMod = $qh->buildBaseQueryBuilder(SearchParams::create()->withWhere($modWhere))->build()->getRaw();
        $qModJson = (string) json_encode($qMod);
        $this->assertContains(User::ENTITY_TYPE, $filteredEntityTypes, 'QA #155 HIGH-1: modifiedById filter must run User withAccessControlFilter().');
        $this->assertStringContainsString('modifiedById=s', $qModJson, 'QA #155 HIGH-1: modifiedById filter must constrain modifiedById via readable Users subquery.');
        $this->assertStringContainsString('IS_NULL:(modifiedById):', $qModJson);
        $this->assertStringContainsString('custom-sys-id', $qModJson, 'QA #155 LOW: Custom config systemUserId must be exempted alongside type=system.');

        // 1b. users.userName must add NOT EXISTS NoteUser ACL guard against unreadable users (exempting system & custom systemUserId!)
        $filteredEntityTypes = [];
        $usersWhere = Item::createBuilder()->setType(WhereItemType::EQUALS)->setAttribute('users.userName')->setValue('secret')->build();
        $qUsers = $qh->buildBaseQueryBuilder(SearchParams::create()->withWhere($usersWhere))->build()->getRaw();
        $qUsersJson = (string) json_encode($qUsers);
        $this->assertContains(User::ENTITY_TYPE, $filteredEntityTypes, 'QA #155 HIGH-1: users.* filter must run User withAccessControlFilter().');
        $this->assertStringContainsString('NOT', $qUsersJson, 'QA #155 HIGH-1: users.* filter must apply NOT EXISTS NoteUser ACL constraint.');

        // #157 R1 B1: NoteUser NOT EXISTS guard must exempt type=system & custom systemUserId so system-linked notes aren't dropped!
        $notExistsSub = $qUsers['whereClause']['NOT']['EXISTS'] ?? null;
        $this->assertInstanceOf(Select::class, $notExistsSub, '#157 R1 B1: Expected Select inside NOT EXISTS.');
        $notExistsJson = (string) json_encode($notExistsSub->getRaw());
        $this->assertStringContainsString('custom-sys-id', $notExistsJson, '#157 R1 B1: NoteUser guard must exempt configured systemUserId.');
        $this->assertStringContainsString('nuAcl.userId!=s', $notExistsJson, '#157 R1 B1: NoteUser guard must exempt type=system users.');

        // #157 R1 B2: Explicit-ID linkedWith on users=[readableId] must NOT attach blanket NOT EXISTS (which drops shared multi-user notes)!
        $filteredEntityTypes = [];
        $linkedUserWhere = Item::createBuilder()->setType(WhereItemType::IS_LINKED_WITH)->setAttribute('users')->setValue(['u-readable'])->build();
        $qLinkedUser = $qh->buildBaseQueryBuilder(SearchParams::create()->withWhere($linkedUserWhere))->build()->getRaw();
        $this->assertStringNotContainsString(
            'EXISTS',
            (string) json_encode($qLinkedUser),
            '#157 R1 B2: Explicit-ID linkedWith on users must not add blanket NOT EXISTS that silently drops shared multi-user notes.'
        );

        // #157 R1 B3: isUserFromTeams on createdBy when User.teams is READ-forbidden must throw Forbidden!
        $aclNoUserTeams = $this->createMock(Acl::class);
        $aclNoUserTeams->method('checkScope')->willReturn(true);
        $aclNoUserTeams->method('checkAdmin')->willReturn(false);
        $aclNoUserTeams->method('getLevel')->willReturn(Table::LEVEL_ALL);
        $aclNoUserTeams->method('getScopeForbiddenFieldList')->willReturnCallback(static fn (string $s): array => $s === User::ENTITY_TYPE ? ['teams'] : []);
        $aclNoUserTeams->method('getScopeForbiddenAttributeList')->willReturn([]);
        $aclNoUserTeams->method('getScopeForbiddenLinkList')->willReturnCallback(static fn (string $s): array => $s === User::ENTITY_TYPE ? ['teams'] : []);
        $aclNoUserTeams->method('checkField')->willReturnCallback(static fn (string $s, string $f): bool => !($s === User::ENTITY_TYPE && $f === 'teams'));

        $qhNoUserTeams = new QueryHelper($em, $sbf, $this->createMock(AclManager::class), $this->createMock(StreamHelper::class), new Scanner($em));
        $qhNoUserTeams->setAcl($aclNoUserTeams);
        if (method_exists($qhNoUserTeams, 'setUser')) {
            $qhNoUserTeams->setUser($regularUser);
        }
        $isUserFromTeamsWhere = Item::createBuilder()->setType('isUserFromTeams')->setAttribute('createdBy')->setValue(['team-1'])->build();
        $teamsForbidden = false;
        try {
            $qhNoUserTeams->buildBaseQueryBuilder(SearchParams::create()->withWhere($isUserFromTeamsWhere));
        } catch (Forbidden) {
            $teamsForbidden = true;
        }
        $this->assertTrue($teamsForbidden, '#157 R1 B3: isUserFromTeams on createdBy must throw Forbidden when User.teams is READ-forbidden.');

        // 1c. teams.name with Team READ=team (< LEVEL_ALL) must add NOT EXISTS NoteTeam ACL guard
        $filteredEntityTypes = [];
        $teamsWhere = Item::createBuilder()->setType(WhereItemType::EQUALS)->setAttribute('teams.name')->setValue('Exec')->build();
        $qTeams = $qh->buildBaseQueryBuilder(SearchParams::create()->withWhere($teamsWhere))->build()->getRaw();
        $this->assertContains(Team::ENTITY_TYPE, $filteredEntityTypes, 'QA #155 HIGH-1: teams.* filter with Team READ < ALL must run Team withAccessControlFilter().');
        $this->assertStringContainsString('NOT', (string) json_encode($qTeams));

        // 2. QA #155 MEDIUM-1: Regular admin (checkAdmin=true, isSuperAdmin=false) MUST STILL get User withAccessControlFilter()
        //    so super-admin cannot be probed via createdById!
        $aclAdmin = $this->createMock(Acl::class);
        $aclAdmin->method('checkScope')->willReturn(true);
        $aclAdmin->method('checkAdmin')->willReturn(true);
        $aclAdmin->method('getLevel')->willReturn(Table::LEVEL_ALL);
        $aclAdmin->method('getScopeForbiddenFieldList')->willReturn([]);
        $aclAdmin->method('getScopeForbiddenAttributeList')->willReturn([]);
        $aclAdmin->method('getScopeForbiddenLinkList')->willReturn([]);
        $aclAdmin->method('checkField')->willReturn(true);

        $regularAdmin = $this->createMock(User::class);
        $regularAdmin->method('isSuperAdmin')->willReturn(false);

        $qhAdmin = new QueryHelper($em, $sbf, $this->createMock(AclManager::class), $this->createMock(StreamHelper::class), new Scanner($em));
        $qhAdmin->setAcl($aclAdmin);
        if (method_exists($qhAdmin, 'setUser')) {
            $qhAdmin->setUser($regularAdmin);
        }

        $filteredEntityTypes = [];
        $cbWhere = Item::createBuilder()->setType(WhereItemType::EQUALS)->setAttribute('createdById')->setValue('super-admin-id')->build();
        $qAdmin = $qhAdmin->buildBaseQueryBuilder(SearchParams::create()->withWhere($cbWhere))->build()->getRaw();
        $this->assertContains(User::ENTITY_TYPE, $filteredEntityTypes, 'QA #155 MEDIUM-1: Regular admin (not super-admin) must still get User withAccessControlFilter() on createdById.');
        $this->assertStringContainsString('createdById=s', (string) json_encode($qAdmin));

        // 3. QA #155 LOW-1 + Retro-Audit #2:
        //    - Bare 'createdBy' link filter (e.g. isUserFromTeams) must NOT 403 when User.userName is forbidden!
        //    - createdByName with personNameFormat='firstLast' must NOT 403 when only User.middleName or User.userName is forbidden!
        $aclNoMiddleOrLogin = $this->createMock(Acl::class);
        $aclNoMiddleOrLogin->method('checkScope')->willReturn(true);
        $aclNoMiddleOrLogin->method('checkAdmin')->willReturn(false);
        $aclNoMiddleOrLogin->method('getLevel')->willReturn(Table::LEVEL_ALL);
        $aclNoMiddleOrLogin->method('getScopeForbiddenFieldList')->willReturnCallback(static fn (string $s): array => $s === User::ENTITY_TYPE ? ['middleName', 'userName'] : []);
        $aclNoMiddleOrLogin->method('getScopeForbiddenAttributeList')->willReturnCallback(static fn (string $s): array => $s === User::ENTITY_TYPE ? ['middleName', 'userName'] : []);
        $aclNoMiddleOrLogin->method('getScopeForbiddenLinkList')->willReturn([]);
        $aclNoMiddleOrLogin->method('checkField')->willReturnCallback(static fn (string $s, string $f): bool => !($s === User::ENTITY_TYPE && in_array($f, ['middleName', 'userName'], true)));

        $qhName = new QueryHelper($em, $sbf, $this->createMock(AclManager::class), $this->createMock(StreamHelper::class), new Scanner($em));
        $qhName->setAcl($aclNoMiddleOrLogin);
        if (method_exists($qhName, 'setConfig')) {
            $qhName->setConfig($cfg);
        }
        if (method_exists($qhName, 'setUser')) {
            $qhName->setUser($regularUser);
        }

        $linkWhere = Item::createBuilder()->setType('isUserFromTeams')->setAttribute('createdBy')->setValue(['team-1'])->build();
        $this->assertNotNull($qhName->buildBaseQueryBuilder(SearchParams::create()->withWhere($linkWhere))->build());

        $nameWhere = Item::createBuilder()->setType(WhereItemType::CONTAINS)->setAttribute('createdByName')->setValue('Alice')->build();
        $this->assertNotNull($qhName->buildBaseQueryBuilder(SearchParams::create()->withWhere($nameWhere))->build());
    }

    public function testNotificationSystemActorViaIsSystemEntityFailClosedNoRepoAndOrphanSystemDataUserName(): void
    {
        $ormHelper = $this->createMock(OrmHelper::class);
        $userEm = $this->createMock(EntityManager::class);

        $viewer = new User(User::ENTITY_TYPE, ['attributes' => ['id' => ['type' => AttributeType::ID]]], $userEm, $ormHelper);
        $viewer->set('id', 'u-viewer');
        $viewer->setAsFetched();

        // Second type='system' user whose ID does NOT match config('systemUserId') -> tests isSystem() branch!
        $secondSystemUser = new User(User::ENTITY_TYPE, [
            'attributes' => [
                'id' => ['type' => AttributeType::ID],
                'name' => ['type' => AttributeType::VARCHAR],
                'type' => ['type' => AttributeType::VARCHAR],
            ],
        ], $userEm, $ormHelper);
        $secondSystemUser->set(['id' => 'bot-sys-2', 'name' => 'Automation Bot', 'type' => User::TYPE_SYSTEM]);
        $secondSystemUser->setAsFetched();

        $account = new \Espo\Core\ORM\Entity('Account', ['attributes' => ['id' => ['type' => AttributeType::ID], 'name' => ['type' => AttributeType::VARCHAR]]]);
        $account->set(['id' => 'acc-1', 'name' => 'Corp']);
        $account->setAsFetched();

        $dummyRdb = $this->createMock(RDBRepository::class);
        $em = $this->createMock(EntityManager::class);
        $em->method('hasRepository')->willReturn(true);
        $em->method('getRepository')->willReturn($dummyRdb);
        $em->method('getEntityById')->willReturnCallback(static fn (string $t, string $id): ?Entity => match ("$t:$id") {
            'User:bot-sys-2' => $secondSystemUser,
            'Account:acc-1' => $account,
            default => null,
        });

        // User READ=no (so $canReadUserName === false) and tryCheck($secondSystemUser) === false
        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')->willReturnCallback(static fn (string $s): bool => $s !== User::ENTITY_TYPE);
        $acl->method('tryCheck')->willReturnCallback(static fn (Entity $e): bool => $e->getEntityType() === 'Account');
        $acl->method('getLevel')->willReturn(Table::LEVEL_ALL);
        $acl->method('getScopeForbiddenFieldList')->willReturn([]);
        $acl->method('getScopeForbiddenAttributeList')->willReturn([]);
        $acl->method('getScopeForbiddenLinkList')->willReturn([]);
        $acl->method('checkField')->willReturn(true);

        $cfg = $this->createMock(Config::class);
        $cfg->method('get')->willReturnCallback(static fn (string $k): mixed => $k === 'systemUserId' ? 'system' : false);
        $meta = $this->createMock(Metadata::class);
        $meta->method('get')->willReturnCallback(static fn (mixed $k): mixed => $k === 'scopes' ? [] : null);

        $svc = new NotificationRecordService(
            $em,
            $acl,
            $meta,
            $this->createMock(NoteAccessControl::class),
            $this->createMock(SelectBuilderFactory::class),
            $cfg,
            $this->createMock(PreferencesProvider::class),
        );

        // Notification created by secondSystemUser with data->userName='Automation Bot' and NO data->userId!
        $notif = $this->makeNotification('n-bot', Notification::TYPE_ASSIGN, [
            'relatedType' => 'Account',
            'relatedId' => 'acc-1',
            'createdById' => 'bot-sys-2',
            'createdByName' => 'Automation Bot',
            'data' => (object) [
                'entityType' => 'Account',
                'entityId' => 'acc-1',
                'userName' => 'Automation Bot',
            ],
        ], LinkParent::create('Account', 'acc-1'));

        $svc->prepareCollection(new EntityCollection([$notif], Notification::ENTITY_TYPE), $viewer);
        $this->assertSame('bot-sys-2', $notif->get('createdById'), 'QA #155 MEDIUM-2: Non-default type=system user must preserve createdById.');
        $this->assertSame('Automation Bot', $notif->get('createdByName'), 'QA #155 MEDIUM-2: Non-default type=system user must preserve createdByName.');
        $this->assertSame(
            'Automation Bot',
            $notif->getData()?->userName ?? null,
            'Retro-Audit #3: System-authored notification without data->userId must preserve data->userName even when User READ=no.'
        );

        // Also verify !hasRepository(User) fails closed (returns 'denied') for non-system user IDs!
        $emNoRepo = $this->createMock(EntityManager::class);
        $emNoRepo->method('hasRepository')->willReturnCallback(static fn (string $t): bool => $t !== User::ENTITY_TYPE);
        $emNoRepo->method('getRepository')->willReturn($dummyRdb);
        $emNoRepo->method('getEntityById')->willReturn($account);

        $svcNoRepo = new NotificationRecordService(
            $emNoRepo,
            $acl,
            $meta,
            $this->createMock(NoteAccessControl::class),
            $this->createMock(SelectBuilderFactory::class),
            $cfg,
            $this->createMock(PreferencesProvider::class),
        );
        $humanNotif = $this->makeNotification('n-human', Notification::TYPE_ASSIGN, [
            'relatedType' => 'Account',
            'relatedId' => 'acc-1',
            'createdById' => 'u-human',
            'createdByName' => 'Secret Human',
            'data' => (object) ['entityType' => 'Account', 'entityId' => 'acc-1', 'userId' => 'u-human', 'userName' => 'Secret Human'],
        ], LinkParent::create('Account', 'acc-1'));

        $svcNoRepo->prepareCollection(new EntityCollection([$humanNotif], Notification::ENTITY_TYPE), $viewer);
        $this->assertFalse($humanNotif->has('createdById'), 'QA #155 MEDIUM-2: Missing User repository must fail closed and scrub human createdById.');
        $this->assertObjectNotHasProperty('userId', $humanNotif->getData());
    }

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
                        'relatedParentId' => ['type' => AttributeType::FOREIGN_ID],
                        'relatedParentType' => ['type' => AttributeType::VARCHAR],
                        'relatedParentName' => ['type' => AttributeType::VARCHAR, 'notStorable' => true],
                        'createdById' => ['type' => AttributeType::FOREIGN_ID],
                        'createdByName' => ['type' => AttributeType::VARCHAR, 'notStorable' => true],
                        'data' => ['type' => AttributeType::JSON_OBJECT],
                        'noteData' => ['type' => AttributeType::JSON_OBJECT, 'notStorable' => true],
                        'groupType' => ['type' => AttributeType::VARCHAR, 'notStorable' => true],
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
}
