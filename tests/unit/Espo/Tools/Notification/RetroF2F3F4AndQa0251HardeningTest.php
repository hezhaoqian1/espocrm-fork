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
