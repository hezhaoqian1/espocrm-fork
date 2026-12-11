<?php

namespace tests\unit\Espo\Tools\Notification;

use Espo\Classes\AssignmentNotificators\Email as EmailAssignmentNotificator;
use Espo\Core\Acl;
use Espo\Core\Acl\Table;
use Espo\Core\AclManager;
use Espo\Core\Field\LinkParent;
use Espo\Core\Name\Field;
use Espo\Core\Notification\AssignmentNotificator\Params as NotificatorParams;
use Espo\Core\Notification\DefaultAssignmentNotificator;
use Espo\Core\Notification\UserEnabledChecker;
use Espo\Core\ORM\EntityManager;
use Espo\Core\Record\Collection as RecordCollection;
use Espo\Core\Select\SearchParams;
use Espo\Core\Select\SelectBuilder as CoreSelectBuilder;
use Espo\Core\Select\SelectBuilderFactory;
use Espo\Core\Select\Where\Item;
use Espo\Core\Select\Where\Scanner;
use Espo\Core\Utils\Config;
use Espo\Core\Utils\Metadata;
use Espo\Modules\Crm\Entities\Contact;
use Espo\Modules\Crm\Entities\Lead;
use Espo\Entities\Email;
use Espo\Entities\EmailAddress;
use Espo\Entities\Note;
use Espo\Entities\Notification;
use Espo\Entities\User;
use Espo\ORM\CollectionFactory;
use Espo\ORM\Entity;
use Espo\ORM\EntityCollection;
use Espo\ORM\Executor\QueryExecutor;
use Espo\ORM\Query\Select;
use Espo\ORM\Query\SelectBuilder;
use Espo\ORM\QueryBuilder;
use Espo\ORM\Repository\RDBRepository;
use Espo\ORM\Repository\RDBSelectBuilder;
use Espo\ORM\Type\AttributeType;
use Espo\Repositories\Email as EmailRepository;
use Espo\Repositories\EmailAddress as EmailAddressRepository;
use Espo\Tools\Notification\GroupAllService;
use Espo\Tools\Notification\RecordService as NotificationRecordService;
use Espo\Tools\Stream\NoteAccessControl;
use Espo\Tools\Stream\RecordService\Helper as StreamHelper;
use Espo\Tools\Stream\RecordService\QueryHelper;
use Espo\Tools\Stream\Service as StreamService;
use Espo\Tools\User\PreferencesProvider;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use stdClass;

class NotificationAndQueryHelperAclHardeningTest extends TestCase
{
    private function makeNotification(string $id, string $type, array $attrs = [], ?LinkParent $related = null, ?bool $isRead = false): Notification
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
        $n->set(array_merge([
            'id' => $id,
            'type' => $type,
            'read' => $isRead,
        ], $attrs));
        $n->setAsFetched();

        return $n;
    }

    public function testNotificationRecordServiceFixesPrepareCollectionEarlyBreakAndEnforcesNonNoteAndGroupedAcl(): void
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('u-1');
        $user->method('isPortal')->willReturn(false);

        $caseEntity = new \Espo\Core\ORM\Entity('Case', [
            'attributes' => ['id' => ['type' => AttributeType::ID], 'name' => ['type' => AttributeType::VARCHAR]],
        ]);
        $caseEntity->set(['id' => 'case-1', 'name' => 'Secret Case']);
        $caseEntity->setAsFetched();

        $emailEntity = new Email(Email::ENTITY_TYPE, [
            'attributes' => ['id' => ['type' => AttributeType::ID], 'name' => ['type' => AttributeType::VARCHAR]],
        ]);
        $emailEntity->set(['id' => 'em-1', 'name' => 'Secret Email']);
        $emailEntity->setAsFetched();

        $note2 = $this->getMockBuilder(Note::class)
            ->setConstructorArgs([
                Note::ENTITY_TYPE,
                [
                    'attributes' => [
                        'id' => ['type' => AttributeType::ID],
                        'type' => ['type' => AttributeType::VARCHAR],
                        'post' => ['type' => AttributeType::TEXT],
                        'parentType' => ['type' => AttributeType::VARCHAR],
                        'parentId' => ['type' => AttributeType::FOREIGN_ID],
                        'relatedType' => ['type' => AttributeType::VARCHAR],
                        'relatedId' => ['type' => AttributeType::FOREIGN_ID],
                        'isInternal' => ['type' => AttributeType::BOOL],
                        'isGlobal' => ['type' => AttributeType::BOOL],
                        'data' => ['type' => AttributeType::JSON_OBJECT],
                    ],
                ],
            ])
            ->onlyMethods(['loadParentNameField', 'loadLinkMultipleField'])
            ->getMock();
        $note2->set(['id' => 'note-ok', 'type' => Note::TYPE_POST, 'post' => 'Hello', 'parentType' => 'Case', 'parentId' => 'case-1', 'isInternal' => false, 'isGlobal' => false]);
        $note2->setAsFetched();

        $noteRepo = $this->createMock(RDBRepository::class);
        $noteRepo->method('getById')->willReturnCallback(
            static fn (string $id): ?Note => $id === 'note-ok' ? $note2 : null
        );

        $removedEntities = [];
        $em = $this->createMock(EntityManager::class);
        $em->method('getRDBRepositoryByClass')->willReturn($noteRepo);
        $em->method('hasRepository')->willReturn(true);
        $em->method('getRepository')->willReturn($this->createMock(RDBRepository::class));
        $em->method('getEntityById')->willReturnCallback(static fn (string $t, string $id): ?Entity => match ([$t, $id]) {
            ['Case', 'case-1'] => $caseEntity,
            [Email::ENTITY_TYPE, 'em-1'] => $emailEntity,
            default => null,
        });
        $em->method('removeEntity')->willReturnCallback(static function (Entity $e) use (&$removedEntities): void {
            $removedEntities[] = $e->getId();
        });

        // Scope ACL: Case read=yes (name forbidden!), Email read=yes (subject & from forbidden!), Lead create=yes/read=no
        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')->willReturnCallback(
            static fn (string $scope, ?string $action = null): bool => match ([$scope, $action]) {
                ['Lead', Table::ACTION_READ] => false,
                ['Lead', null] => true, // enabled scope with create=yes, read=no!
                ['Case', Table::ACTION_READ], ['Case', null] => true,
                [Email::ENTITY_TYPE, Table::ACTION_READ], [Email::ENTITY_TYPE, null] => true,
                default => false,
            }
        );
        $acl->method('tryCheck')->willReturnCallback(
            static fn (Entity|string $subj, ?string $action = null): bool => match (true) {
                $subj instanceof Note => $subj->getId() === 'note-ok',
                $subj instanceof Entity => $subj->getId() === 'case-1' || $subj->getId() === 'em-1',
                is_string($subj) => $subj === 'Case' || $subj === Email::ENTITY_TYPE,
                default => false,
            }
        );
        $acl->method('checkEntityRead')->willReturnCallback(
            static fn (Entity $e): bool => $e->getId() === 'case-1' || $e->getId() === 'em-1'
        );
        $acl->method('checkField')->willReturnCallback(
            static function (string $scope, string $field, string $action = Table::ACTION_READ): bool {
                if ($scope === 'Case' && $field === Field::NAME && $action === Table::ACTION_READ) {
                    return false;
                }
                if ($scope === Email::ENTITY_TYPE && in_array($field, [Field::NAME, 'subject', 'from', 'fromString'], true) && $action === Table::ACTION_READ) {
                    return false;
                }

                return true;
            }
        );
        $acl->method('getScopeForbiddenFieldList')->willReturnCallback(
            static fn (string $scope, string $action = Table::ACTION_READ): array => match ($scope) {
                'Case' => [Field::NAME],
                Email::ENTITY_TYPE => [Field::NAME, 'subject', 'from'],
                default => [],
            }
        );
        $acl->method('getScopeForbiddenAttributeList')->willReturnCallback(
            static fn (string $scope, string $action = Table::ACTION_READ): array => match ($scope) {
                'Case' => [Field::NAME],
                Email::ENTITY_TYPE => [Field::NAME, 'subject', 'from', 'fromString', 'fromName', 'fromAddress'],
                default => [],
            }
        );

        $meta = $this->createMock(Metadata::class);
        $meta->method('get')->willReturnCallback(static function (mixed $key, mixed $default = null): mixed {
            if ($key === 'scopes') {
                return [
                    'Case' => ['entity' => true, 'object' => true],
                    'Lead' => ['entity' => true, 'object' => true],
                    Email::ENTITY_TYPE => ['entity' => true, 'object' => true],
                ];
            }

            return $default;
        });

        $appliedNotes = [];
        $noteAcl = $this->createMock(NoteAccessControl::class);
        $noteAcl->method('apply')->willReturnCallback(static function (Note $n) use (&$appliedNotes): void {
            $appliedNotes[] = $n->getId();
        });

        $coreSb = $this->createMock(CoreSelectBuilder::class);
        $coreSb->method('from')->willReturn($coreSb);
        $coreSb->method('withSearchParams')->willReturn($coreSb);
        $coreSb->method('withComplexExpressionsForbidden')->willReturn($coreSb);
        $coreSb->method('buildQueryBuilder')->willReturnCallback(
            static fn (): SelectBuilder => SelectBuilder::create()->from(Notification::ENTITY_TYPE)
        );
        $sbf = $this->createMock(SelectBuilderFactory::class);
        $sbf->method('create')->willReturn($coreSb);

        $svc = new NotificationRecordService(
            $em,
            $acl,
            $meta,
            $noteAcl,
            $sbf,
            $this->createMock(Config::class),
            $this->createMock(PreferencesProvider::class),
        );

        // 1. R38-F3: orphan note at index 0 MUST NOT cause trailing items (index 1 & 2) to be skipped!
        $orphanNotif = $this->makeNotification('n-orphan', Notification::TYPE_NOTE, [
            'relatedType' => Note::ENTITY_TYPE,
            'relatedId' => 'note-missing',
            'data' => (object) ['noteId' => 'note-missing'],
        ], LinkParent::create(Note::ENTITY_TYPE, 'note-missing'));

        $assignNotif = $this->makeNotification('n-assign', Notification::TYPE_ASSIGN, [
            'relatedType' => 'Case',
            'relatedId' => 'case-1',
            'data' => (object) ['entityType' => 'Case', 'entityId' => 'case-1', 'relatedName' => 'Secret Case', 'entityName' => 'Secret Case'],
        ], LinkParent::create('Case', 'case-1'));

        $trailingNoteNotif = $this->makeNotification('n-trailing', Notification::TYPE_NOTE, [
            'relatedType' => Note::ENTITY_TYPE,
            'relatedId' => 'note-ok',
            'data' => (object) ['noteId' => 'note-ok'],
        ], LinkParent::create(Note::ENTITY_TYPE, 'note-ok'));

        $emailNotif = $this->makeNotification('n-email', Notification::TYPE_EMAIL_RECEIVED, [
            'relatedType' => Email::ENTITY_TYPE,
            'relatedId' => 'em-1',
            'data' => (object) [
                'emailId' => 'em-1',
                'emailName' => 'Secret Email',
                'fromString' => 'Boss <boss@secret.example>',
                'personEntityType' => Contact::ENTITY_TYPE,
                'personEntityId' => 'c-1',
                'personEntityName' => 'Secret Boss',
            ],
        ], LinkParent::create(Email::ENTITY_TYPE, 'em-1'));

        $deniedLeadAssign = $this->makeNotification('n-denied-lead', Notification::TYPE_ASSIGN, [
            'relatedType' => 'Lead',
            'relatedId' => 'lead-1',
            'data' => (object) ['entityType' => 'Lead', 'entityId' => 'lead-1', 'relatedName' => 'Hidden Lead'],
        ], LinkParent::create('Lead', 'lead-1'));

        $prepared = $svc->prepareCollection(
            new EntityCollection([$orphanNotif, $assignNotif, $trailingNoteNotif, $emailNotif, $deniedLeadAssign], Notification::ENTITY_TYPE),
            $user,
        );

        $ids = array_map(static fn (Entity $e): string => $e->getId(), [...$prepared]);
        $this->assertSame(['n-assign', 'n-trailing', 'n-email'], $ids, 'R38-F2/F3: Denied Lead must be filtered without removeEntity, orphan deleted, trailing items retained.');
        $this->assertSame(['n-orphan'], $removedEntities, 'R38-F2: Only orphan Note notification may be deleted; ACL-denied notifications must NEVER be removeEntity()d.');
        $this->assertSame(['note-ok'], $appliedNotes, 'R38-F3: Trailing note notification after orphan MUST still run NoteAccessControl::apply() and hydrate noteData!');
        $this->assertNotNull($trailingNoteNotif->get('noteData'), 'R38-F3: Trailing note notification must have noteData hydrated.');

        // R38-F2: TYPE_ASSIGN must scrub forbidden Case.name (relatedName & data->entityName)
        $this->assertFalse($assignNotif->has('relatedName'), 'R38-F2: Forbidden Case.name must not populate relatedName on TYPE_ASSIGN.');
        $this->assertObjectNotHasProperty('relatedName', $assignNotif->getData());
        $this->assertObjectNotHasProperty('entityName', $assignNotif->getData());

        // R38-F2: TYPE_EMAIL_RECEIVED must scrub forbidden Email.subject/from/person*
        $emailData = $emailNotif->getData();
        $this->assertObjectNotHasProperty('emailName', $emailData, 'R38-F2: Forbidden Email.subject must be scrubbed from TYPE_EMAIL_RECEIVED.');
        $this->assertObjectNotHasProperty('fromString', $emailData, 'R38-F2: Forbidden Email.from must be scrubbed from TYPE_EMAIL_RECEIVED.');
        $this->assertObjectNotHasProperty('personEntityName', $emailData);

        // 2. R38-F2: getIgnoreScopeList() must include Lead (create=yes, read=no)
        $rmIgnore = new ReflectionMethod($svc, 'getIgnoreScopeList');
        $this->assertContains('Lead', $rmIgnore->invoke($svc), 'R38-F2: getIgnoreScopeList() must require ACTION_READ (ignoring create=yes/read=no Lead).');

        // 3. R38-F2: prepareRestBuilder() & prepareEmailGroupBuilder() must apply relatedAccess (filtering relatedType too!)
        $rmRest = new ReflectionMethod($svc, 'prepareRestBuilder');
        /** @var SelectBuilder $restBuilder */
        $restBuilder = $rmRest->invoke($svc, SearchParams::create(), $user, false, null);
        $restRaw = json_encode($restBuilder->build()->getRaw());
        $this->assertStringContainsString('relatedType!=', (string) $restRaw, 'R38-F2: applyRelatedAccess() must filter relatedType and be called in prepareRestBuilder().');
    }

    public function testGroupAllServiceEnforcesReadAclAndSlicesUnreadAfterFiltering(): void
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('u-1');

        $aclNoRead = $this->createMock(Acl::class);
        $aclNoRead->method('checkScope')->willReturnCallback(
            static fn (string $scope, ?string $action = null): bool => $action === null // enabled scope, read=no!
        );

        $cf = $this->createMock(CollectionFactory::class);
        $cf->method('create')->willReturnCallback(
            static fn (string $t): EntityCollection => new EntityCollection([], $t)
        );

        $dbQueriesNoRead = 0;
        $sbNoRead = $this->createMock(RDBSelectBuilder::class);
        $sbNoRead->method('find')->willReturnCallback(static function () use (&$dbQueriesNoRead): EntityCollection {
            $dbQueriesNoRead++;

            return new EntityCollection([], Notification::ENTITY_TYPE);
        });
        $repoNoRead = $this->createMock(RDBRepository::class);
        $repoNoRead->method('clone')->willReturn($sbNoRead);

        $coreSbNoRead = $this->createMock(CoreSelectBuilder::class);
        $coreSbNoRead->method('from')->willReturn($coreSbNoRead);
        $coreSbNoRead->method('withSearchParams')->willReturn($coreSbNoRead);
        $coreSbNoRead->method('withComplexExpressionsForbidden')->willReturn($coreSbNoRead);
        $coreSbNoRead->method('buildQueryBuilder')->willReturnCallback(
            static fn (): SelectBuilder => SelectBuilder::create()->from(Notification::ENTITY_TYPE)
        );
        $sbfNoRead = $this->createMock(SelectBuilderFactory::class);
        $sbfNoRead->method('create')->willReturn($coreSbNoRead);

        $emNoRead = $this->createMock(EntityManager::class);
        $emNoRead->method('getCollectionFactory')->willReturn($cf);
        $emNoRead->method('getRDBRepositoryByClass')->willReturn($repoNoRead);

        $recSvcNoRead = $this->createMock(NotificationRecordService::class);
        $recSvcNoRead->method('prepareCollection')->willReturnCallback(static fn ($col): EntityCollection => new EntityCollection([...$col], Notification::ENTITY_TYPE));
        $recSvcNoRead->method('getRecordGroupNoteTypes')->willReturn([Notification::TYPE_NOTE]);

        $svcNoRead = new GroupAllService(
            $emNoRead,
            $aclNoRead,
            $user,
            $recSvcNoRead,
            $sbfNoRead,
        );

        // 1. Record group with read=no scope must return empty without hitting DB.
        $resNote = $svcNoRead->get(Notification::GROUP_TYPE_RECORD, 'record_Case_case-1', SearchParams::create()->withMaxSize(10));
        $this->assertCount(0, $resNote->getCollection(), 'R38-F2: GroupAllService::getNote() must require ACTION_READ.');
        $this->assertSame(0, $dbQueriesNoRead, 'R38-F2: GroupAllService::getNote() must not query DB when scope READ is denied.');

        // 2. EmailReceived group with Email read=no must return empty without hitting DB.
        $resEmail = $svcNoRead->get(Notification::GROUP_TYPE_EMAIL_RECEIVED, 'emailReceived_', SearchParams::create()->withMaxSize(10));
        $this->assertCount(0, $resEmail->getCollection(), 'R38-F2: GroupAllService::getEmailReceived() must require Email ACTION_READ.');
        $this->assertSame(0, $dbQueriesNoRead, 'R38-F2: GroupAllService::getEmailReceived() must not query DB when Email READ is denied.');

        // 3. Post-filter unread slice: [unreadDenied0, readAllowed1] must return [readAllowed1] (NOT empty!)
        //    and [unreadAllowed0, unreadDenied1, unreadAllowed2, readAllowed3] must return [unreadAllowed0, unreadAllowed2] with TOTAL_HAS_MORE!
        $aclRead = $this->createMock(Acl::class);
        $aclRead->method('checkScope')->willReturn(true);
        $aclRead->method('tryCheck')->willReturn(true);
        $aclRead->method('checkEntityRead')->willReturn(true);

        $uDenied0 = $this->makeNotification('e-denied-0', Notification::TYPE_EMAIL_RECEIVED, ['number' => 40], isRead: false);
        $rAllowed1 = $this->makeNotification('e-read-1', Notification::TYPE_EMAIL_RECEIVED, ['number' => 30], isRead: true);

        $uAllowed0 = $this->makeNotification('e-ok-0', Notification::TYPE_EMAIL_RECEIVED, ['number' => 40], isRead: false);
        $uDenied1 = $this->makeNotification('e-denied-1', Notification::TYPE_EMAIL_RECEIVED, ['number' => 30], isRead: false);
        $uAllowed2 = $this->makeNotification('e-ok-2', Notification::TYPE_EMAIL_RECEIVED, ['number' => 20], isRead: false);
        $rAllowed3 = $this->makeNotification('e-read-3', Notification::TYPE_EMAIL_RECEIVED, ['number' => 10], isRead: true);

        $currentBatch = [$uDenied0, $rAllowed1];
        $queryCalls = 0;

        $notifSb = $this->createMock(RDBSelectBuilder::class);
        $notifSb->method('find')->willReturnCallback(static function () use (&$currentBatch, &$queryCalls): EntityCollection {
            $queryCalls++;

            return new EntityCollection($currentBatch, Notification::ENTITY_TYPE);
        });
        $notifRepo = $this->createMock(RDBRepository::class);
        $notifRepo->method('clone')->willReturn($notifSb);

        $markedReadQueries = [];
        $executor = $this->createMock(QueryExecutor::class);
        $executor->method('execute')->willReturnCallback(function ($q) use (&$markedReadQueries) {
            $markedReadQueries[] = $q->getRaw();

            return $this->createMock(\PDOStatement::class);
        });

        $emOk = $this->createMock(EntityManager::class);
        $emOk->method('getCollectionFactory')->willReturn($cf);
        $emOk->method('getRDBRepositoryByClass')->willReturn($notifRepo);
        $emOk->method('getQueryBuilder')->willReturn(new QueryBuilder());
        $emOk->method('getQueryExecutor')->willReturn($executor);

        $recordSvc = $this->createMock(NotificationRecordService::class);
        $recordSvc->method('prepareCollection')->willReturnCallback(
            static function ($col): EntityCollection {
                $kept = [];
                foreach ($col as $item) {
                    if (!str_contains($item->getId(), 'denied')) {
                        $kept[] = $item;
                    }
                }

                return new EntityCollection($kept, Notification::ENTITY_TYPE);
            }
        );

        $coreSb = $this->createMock(CoreSelectBuilder::class);
        $coreSb->method('from')->willReturn($coreSb);
        $coreSb->method('withSearchParams')->willReturn($coreSb);
        $coreSb->method('withComplexExpressionsForbidden')->willReturn($coreSb);
        $coreSb->method('buildQueryBuilder')->willReturnCallback(
            static fn (): SelectBuilder => SelectBuilder::create()->from(Notification::ENTITY_TYPE)
        );
        $sbf = $this->createMock(SelectBuilderFactory::class);
        $sbf->method('create')->willReturn($coreSb);

        $svcOk = new GroupAllService($emOk, $aclRead, $user, $recordSvc, $sbf);

        // Batch A: [unreadDenied0, readAllowed1] -> must NOT return empty!
        $resA = $svcOk->get(Notification::GROUP_TYPE_EMAIL_RECEIVED, 'emailReceived_', SearchParams::create()->withMaxSize(10));
        $idsA = array_map(static fn (Entity $e): string => $e->getId(), [...$resA->getCollection()]);
        $this->assertSame(['e-read-1'], $idsA, 'GroupAllService must slice unread AFTER ACL filtering so denied unread rows do not hide authorized read rows.');
        $this->assertSame(1, $queryCalls, 'GroupAllService::get() should execute SQL once instead of double-querying pre-filter amendMaxSize().');

        // Batch B: [unreadAllowed0, unreadDenied1, unreadAllowed2, readAllowed3] -> [unreadAllowed0, unreadAllowed2] with TOTAL_HAS_MORE
        $currentBatch = [$uAllowed0, $uDenied1, $uAllowed2, $rAllowed3];
        $resB = $svcOk->get(Notification::GROUP_TYPE_EMAIL_RECEIVED, 'emailReceived_', SearchParams::create()->withMaxSize(10));
        $idsB = array_map(static fn (Entity $e): string => $e->getId(), [...$resB->getCollection()]);
        $this->assertSame(['e-ok-0', 'e-ok-2'], $idsB, 'GroupAllService must keep all authorized unread rows before first authorized read row.');
        $this->assertSame(RecordCollection::TOTAL_HAS_MORE, $resB->getTotal());
    }

    public function testAssignmentNotificatorEmailEnforcesActiveReadAclAndPerRecipientScrubbing(): void
    {
        $senderUser = $this->createMock(User::class);
        $senderUser->method('getId')->willReturn('u-sender');

        $inactiveUser = $this->createMock(User::class);
        $inactiveUser->method('getId')->willReturn('u-inactive');
        $inactiveUser->method('isActive')->willReturn(false);
        $inactiveUser->method('isPortal')->willReturn(false);

        $noReadUser = $this->createMock(User::class);
        $noReadUser->method('getId')->willReturn('u-noread');
        $noReadUser->method('isActive')->willReturn(true);
        $noReadUser->method('isPortal')->willReturn(false);

        $restrictedUser = $this->createMock(User::class);
        $restrictedUser->method('getId')->willReturn('u-restricted');
        $restrictedUser->method('isActive')->willReturn(true);
        $restrictedUser->method('isPortal')->willReturn(false);

        $fullUser = $this->createMock(User::class);
        $fullUser->method('getId')->willReturn('u-full');
        $fullUser->method('isActive')->willReturn(true);
        $fullUser->method('isPortal')->willReturn(false);

        $contact = new \Espo\Core\ORM\Entity(Contact::ENTITY_TYPE, [
            'attributes' => ['id' => ['type' => AttributeType::ID], 'name' => ['type' => AttributeType::VARCHAR]],
        ]);
        $contact->set(['id' => 'c-1', 'name' => 'Secret VIP']);
        $contact->setAsFetched();

        $email = $this->getMockBuilder(Email::class)
            ->setConstructorArgs([
                Email::ENTITY_TYPE,
                [
                    'attributes' => [
                        'id' => ['type' => AttributeType::ID],
                        'name' => ['type' => AttributeType::VARCHAR],
                        'status' => ['type' => AttributeType::VARCHAR],
                        'from' => ['type' => AttributeType::VARCHAR],
                        'to' => ['type' => AttributeType::VARCHAR],
                        'fromString' => ['type' => AttributeType::VARCHAR],
                        'usersIds' => ['type' => AttributeType::JSON_ARRAY, 'notStorable' => true],
                    ],
                ],
            ])
            ->onlyMethods(['getParent', 'getAccount', 'getDateSent', 'getUserColumnInTrash', 'getUserColumnIsRead', 'getUserSkipNotification'])
            ->getMock();
        $email->method('getParent')->willReturn(null);
        $email->method('getAccount')->willReturn(null);
        $email->method('getDateSent')->willReturn(\Espo\Core\Field\DateTime::createNow());
        $email->method('getUserColumnInTrash')->willReturn(false);
        $email->method('getUserColumnIsRead')->willReturn(false);
        $email->method('getUserSkipNotification')->willReturn(false);
        $email->set([
            'id' => 'em-assign-1',
            'name' => 'Confidential Offer',
            'status' => Email::STATUS_ARCHIVED,
            'from' => 'vip@secret.example',
            'to' => 'team@example.com',
            'fromString' => 'VIP Person <vip@secret.example>',
            'usersIds' => ['u-inactive', 'u-noread', 'u-restricted', 'u-full'],
        ]);
        $email->setFetched('usersIds', []);

        $userRepo = $this->createMock(RDBRepository::class);
        $userRepo->method('getById')->willReturnCallback(static fn (string $id): ?User => match ($id) {
            'u-inactive' => $inactiveUser,
            'u-noread' => $noReadUser,
            'u-restricted' => $restrictedUser,
            'u-full' => $fullUser,
            default => null,
        });

        $notifRepo = $this->createMock(RDBRepository::class);
        $notifSb = $this->createMock(RDBSelectBuilder::class);
        $notifSb->method('select')->willReturn($notifSb);
        $notifSb->method('findOne')->willReturn(null);
        $notifRepo->method('where')->willReturn($notifSb);
        $notifRepo->method('getNew')->willReturnCallback(function (): Notification {
            $n = $this->getMockBuilder(Notification::class)
                ->setConstructorArgs([
                    Notification::ENTITY_TYPE,
                    [
                        'attributes' => [
                            'id' => ['type' => AttributeType::ID],
                            'type' => ['type' => AttributeType::VARCHAR],
                            'userId' => ['type' => AttributeType::FOREIGN_ID],
                            'data' => ['type' => AttributeType::JSON_OBJECT],
                            'relatedId' => ['type' => AttributeType::FOREIGN_ID],
                            'relatedType' => ['type' => AttributeType::VARCHAR],
                            'actionId' => ['type' => AttributeType::VARCHAR],
                        ],
                    ],
                ])
                ->onlyMethods(['setRelated'])
                ->getMock();
            $n->method('setRelated')->willReturn($n);

            return $n;
        });

        $emailAddrRepo = $this->createMock(EmailAddressRepository::class);
        $emailAddrRepo->method('getEntityByAddress')->willReturn($contact);

        $savedByUser = [];
        $em = $this->createMock(EntityManager::class);
        $em->method('getRepository')->willReturnCallback(fn (string $t) => match ($t) {
            Email::ENTITY_TYPE => $this->createMock(EmailRepository::class),
            EmailAddress::ENTITY_TYPE => $emailAddrRepo,
            default => $notifRepo,
        });
        $em->method('getRDBRepository')->willReturn($notifRepo);
        $em->method('getRDBRepositoryByClass')->willReturnCallback(static fn (string $c): RDBRepository => $c === User::class ? $userRepo : $notifRepo);
        $em->method('saveEntity')->willReturnCallback(static function (Entity $e) use (&$savedByUser): void {
            $savedByUser[$e->get('userId')] = $e->get('data');
        });

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('checkScope')->willReturnCallback(
            static function (User $u, string $scope, ?string $action = null): bool {
                if ($u->getId() === 'u-noread' && $scope === Email::ENTITY_TYPE) {
                    return $action === null; // create=yes, read=no!
                }
                if ($u->getId() === 'u-restricted' && $scope === Contact::ENTITY_TYPE) {
                    return false;
                }

                return true;
            }
        );
        $aclManager->method('tryCheck')->willReturnCallback(
            static function (User $u, Entity|string $subj, ?string $action = null): bool {
                if ($u->getId() === 'u-noread') {
                    return false;
                }
                if ($u->getId() === 'u-restricted' && $subj instanceof Entity && $subj->getEntityType() === Contact::ENTITY_TYPE) {
                    return false;
                }

                return true;
            }
        );
        $aclManager->method('checkField')->willReturnCallback(
            static function (User $u, string $scope, string $field, string $action = Table::ACTION_READ): bool {
                if ($u->getId() === 'u-restricted' && $scope === Email::ENTITY_TYPE && in_array($field, [Field::NAME, 'subject'], true)) {
                    return false;
                }

                return true;
            }
        );
        $aclManager->method('getScopeForbiddenFieldList')->willReturnCallback(
            static fn (User $u, string $scope): array => ($u->getId() === 'u-restricted' && $scope === Email::ENTITY_TYPE) ? [Field::NAME, 'subject'] : []
        );
        $aclManager->method('getScopeForbiddenAttributeList')->willReturnCallback(
            static fn (User $u, string $scope): array => ($u->getId() === 'u-restricted' && $scope === Email::ENTITY_TYPE) ? [Field::NAME, 'subject'] : []
        );

        $userChecker = $this->createMock(UserEnabledChecker::class);
        $userChecker->method('checkAssignment')->willReturn(true);

        $notificator = new EmailAssignmentNotificator(
            $senderUser,
            $em,
            $userChecker,
            $aclManager,
            $this->createMock(StreamService::class),
            $this->createMock(DefaultAssignmentNotificator::class),
        );
        $notificator->process($email, NotificatorParams::create());

        $this->assertArrayNotHasKey('u-inactive', $savedByUser, 'R38-F2: Inactive user must not receive Email notification.');
        $this->assertArrayNotHasKey('u-noread', $savedByUser, 'R38-F2: User with Email read=no must not receive Email notification.');
        $this->assertArrayHasKey('u-restricted', $savedByUser);
        $this->assertArrayHasKey('u-full', $savedByUser);

        // Restricted user: emailName omitted (subject forbidden), person* omitted (Contact denied), falls back to fromString (from allowed).
        $restrictedData = (object) (array) $savedByUser['u-restricted'];
        $this->assertObjectNotHasProperty('emailName', $restrictedData, 'R38-F2: Forbidden Email.subject must be omitted per recipient.');
        $this->assertObjectNotHasProperty('personEntityName', $restrictedData, 'R38-F2: Forbidden Contact must be omitted per recipient.');
        $this->assertSame('VIP Person', $restrictedData->fromString ?? null);

        // Full user still receives complete data!
        $fullData = (object) (array) $savedByUser['u-full'];
        $this->assertSame('Confidential Offer', $fullData->emailName ?? null);
        $this->assertSame('Secret VIP', $fullData->personEntityName ?? null);
    }

    public function testStreamQueryHelperClosesEmailBodyPostSideChannelWhileKeepingPostSearch(): void
    {
        $em = $this->createMock(EntityManager::class);
        $em->method('getQueryBuilder')->willReturn(new QueryBuilder());

        $coreSb = $this->createMock(CoreSelectBuilder::class);
        $coreSb->method('from')->willReturn($coreSb);
        $coreSb->method('withComplexExpressionsForbidden')->willReturn($coreSb);
        $coreSb->method('withWherePermissionCheck')->willReturn($coreSb);
        $coreSb->method('withSearchParams')->willReturn($coreSb);
        $coreSb->method('buildQueryBuilder')->willReturnCallback(
            static fn (): SelectBuilder => SelectBuilder::create()->from(Note::ENTITY_TYPE)
        );
        $sbf = $this->createMock(SelectBuilderFactory::class);
        $sbf->method('create')->willReturn($coreSb);

        $aclDeniedBody = $this->createMock(Acl::class);
        $aclDeniedBody->method('checkScope')->willReturn(true);
        $aclDeniedBody->method('checkField')->willReturnCallback(
            static fn (string $scope, string $field, string $action = Table::ACTION_READ): bool =>
                !($scope === Email::ENTITY_TYPE && $field === 'body' && $action === Table::ACTION_READ)
        );
        $aclDeniedBody->method('getScopeForbiddenFieldList')->willReturn(['body']);
        $aclDeniedBody->method('getScopeForbiddenAttributeList')->willReturn(['body']);

        $qh = new QueryHelper(
            $em,
            $sbf,
            $this->createMock(AclManager::class),
            $this->createMock(StreamHelper::class),
            new Scanner($em),
        );
        if (method_exists($qh, 'setAcl')) {
            $qh->setAcl($aclDeniedBody);
        }

        // 1. textFilter with Email.body forbidden -> excludes EmailReceived & EmailSent
        $qText = $qh->buildBaseQueryBuilder(SearchParams::create()->withTextFilter('secret-salary'))->build()->getRaw();
        $this->assertStringContainsString('EmailReceived', (string) json_encode($qText), 'QA 20:37 #4: textFilter must exclude EmailReceived when Email.body is READ-forbidden.');
        $this->assertStringContainsString('EmailSent', (string) json_encode($qText), 'QA 20:37 #4: textFilter must exclude EmailSent when Email.body is READ-forbidden.');

        // 2. Nested OR where referencing note.post -> excludes EmailReceived & EmailSent
        $wherePost = Item::fromRaw([
            'type' => 'or',
            'value' => [
                ['type' => 'contains', 'attribute' => 'note.post', 'value' => 'secret'],
            ],
        ]);
        $qWhere = $qh->buildBaseQueryBuilder(SearchParams::create()->withWhere($wherePost))->build()->getRaw();
        $this->assertStringContainsString('EmailReceived', (string) json_encode($qWhere), 'QA 20:37 #4: Nested note.post where must exclude EmailReceived/EmailSent when Email.body is forbidden.');

        // 3. Non-post where (e.g. createdAt) -> MUST NOT exclude EmailReceived/EmailSent
        $whereDate = Item::fromRaw(['type' => 'after', 'attribute' => 'createdAt', 'value' => '2026-01-01']);
        $qDate = $qh->buildBaseQueryBuilder(SearchParams::create()->withWhere($whereDate))->build()->getRaw();
        $this->assertStringNotContainsString('EmailReceived', (string) json_encode($qDate));

        // 4. Allowed Email.body + bodyPlain (with Email READ=all) -> textFilter does NOT exclude EmailReceived/EmailSent
        $aclAllowed = $this->createMock(Acl::class);
        $aclAllowed->method('checkScope')->willReturn(true);
        $aclAllowed->method('getLevel')->willReturn(Table::LEVEL_ALL);
        $aclAllowed->method('checkField')->willReturn(true);
        $aclAllowed->method('getScopeForbiddenFieldList')->willReturn([]);
        $aclAllowed->method('getScopeForbiddenAttributeList')->willReturn([]);
        if (method_exists($qh, 'setAcl')) {
            $qh->setAcl($aclAllowed);
        }
        $qAllowed = $qh->buildBaseQueryBuilder(SearchParams::create()->withTextFilter('invoice'))->build()->getRaw();
        $this->assertStringNotContainsString('EmailReceived', (string) json_encode($qAllowed));
    }

    public function testR2NotificationPaginationLookaheadPreservesHasMoreAndAdvancesPastAllDeniedPage(): void
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('u-page');
        $user->method('isPortal')->willReturn(false);

        $caseOk = new \Espo\Core\ORM\Entity('Case', [
            'attributes' => ['id' => ['type' => AttributeType::ID], 'name' => ['type' => AttributeType::VARCHAR]],
        ]);
        $caseOk->set(['id' => 'c-ok', 'name' => 'Visible Case']);
        $caseOk->setAsFetched();

        // Case A: RecordService::get() with limit=2, raw page returns 3 items [100 kept, 99 denied, 98 kept]
        $n100 = $this->makeNotification('n-100', Notification::TYPE_ASSIGN, ['number' => 100, 'relatedType' => 'Case', 'relatedId' => 'c-ok'], LinkParent::create('Case', 'c-ok'));
        $n99 = $this->makeNotification('n-99', Notification::TYPE_ASSIGN, ['number' => 99, 'relatedType' => 'Lead', 'relatedId' => 'l-denied'], LinkParent::create('Lead', 'l-denied'));
        $n98 = $this->makeNotification('n-98', Notification::TYPE_ASSIGN, ['number' => 98, 'relatedType' => 'Case', 'relatedId' => 'c-ok'], LinkParent::create('Case', 'c-ok'));

        $callIndex = 0;
        $capturedBeforeNumbers = [];
        $batches = [
            new EntityCollection([$n100, $n99, $n98], Notification::ENTITY_TYPE),
        ];

        $notifRepo = $this->createMock(RDBRepository::class);
        $notifRepo->method('clone')->willReturnCallback(function (Select $query) use (&$callIndex, &$batches, &$capturedBeforeNumbers): RDBSelectBuilder {
            $raw = $query->getRaw();
            $capturedBeforeNumbers[] = $raw['whereClause'] ?? null;
            $batch = $batches[$callIndex] ?? new EntityCollection([], Notification::ENTITY_TYPE);
            $callIndex++;
            $rb = $this->createMock(RDBSelectBuilder::class);
            $rb->method('find')->willReturn($batch);

            return $rb;
        });

        $em = $this->createMock(EntityManager::class);
        $em->method('getRDBRepositoryByClass')->with(Notification::class)->willReturn($notifRepo);
        $em->method('hasRepository')->willReturn(true);
        $em->method('getRepository')->willReturn($this->createMock(RDBRepository::class));
        $em->method('getEntityById')->willReturnCallback(static fn (string $t, string $id): ?Entity => $t === 'Case' && $id === 'c-ok' ? $caseOk : null);
        $em->method('getQueryBuilder')->willReturnCallback(static fn (): QueryBuilder => new QueryBuilder());
        $em->method('getQueryExecutor')->willReturn($this->createMock(QueryExecutor::class));

        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')->willReturnCallback(static fn (string $s, ?string $a = null): bool => $s === 'Case');
        $acl->method('tryCheck')->willReturnCallback(static fn (Entity|string $s, ?string $a = null): bool => $s instanceof Entity && $s->getId() === 'c-ok');
        $acl->method('checkField')->willReturn(true);
        $acl->method('getScopeForbiddenFieldList')->willReturn([]);
        $acl->method('getScopeForbiddenAttributeList')->willReturn([]);
        $acl->method('getScopeForbiddenLinkList')->willReturn([]);

        $meta = $this->createMock(Metadata::class);
        $meta->method('get')->willReturnCallback(static fn (mixed $k, mixed $d = null): mixed => $k === 'scopes' ? ['Case' => ['entity' => true, 'object' => true]] : $d);

        $coreSb = $this->createMock(CoreSelectBuilder::class);
        $coreSb->method('from')->willReturn($coreSb);
        $coreSb->method('withSearchParams')->willReturn($coreSb);
        $coreSb->method('withComplexExpressionsForbidden')->willReturn($coreSb);
        $coreSb->method('buildQueryBuilder')->willReturnCallback(static fn (): SelectBuilder => SelectBuilder::create()->from(Notification::ENTITY_TYPE));
        $sbf = $this->createMock(SelectBuilderFactory::class);
        $sbf->method('create')->willReturn($coreSb);

        $cfg = $this->createMock(Config::class);
        $cfg->method('get')->willReturnCallback(static fn (string $k): mixed => $k === 'notificationGrouping' ? false : null);

        $svc = new NotificationRecordService($em, $acl, $meta, $this->createMock(NoteAccessControl::class), $sbf, $cfg, $this->createMock(PreferencesProvider::class));

        $resA = $svc->get($user, SearchParams::create()->withMaxSize(2));
        $this->assertSame(['n-100', 'n-98'], array_map(static fn (Entity $e): string => $e->getId(), [...$resA->getCollection()]));
        $this->assertSame(
            RecordCollection::TOTAL_HAS_MORE,
            $resA->getTotal(),
            'R1 Blocker #1: Dropping 1 denied item from a limit+1 page must NOT turn TOTAL_HAS_MORE (-1) into TOTAL_HAS_NO_MORE (-2).'
        );

        // Case B: RecordService::get() all-denied first raw page [90,89,88] -> must lookahead with beforeNumber=88 and return [87,86] with TOTAL_HAS_MORE
        $callIndex = 0;
        $capturedBeforeNumbers = [];
        $batches = [
            new EntityCollection([
                $this->makeNotification('d-90', Notification::TYPE_ASSIGN, ['number' => 90, 'relatedType' => 'Lead', 'relatedId' => 'l-1'], LinkParent::create('Lead', 'l-1')),
                $this->makeNotification('d-89', Notification::TYPE_ASSIGN, ['number' => 89, 'relatedType' => 'Lead', 'relatedId' => 'l-2'], LinkParent::create('Lead', 'l-2')),
                $this->makeNotification('d-88', Notification::TYPE_ASSIGN, ['number' => 88, 'relatedType' => 'Lead', 'relatedId' => 'l-3'], LinkParent::create('Lead', 'l-3')),
            ], Notification::ENTITY_TYPE),
            new EntityCollection([
                $this->makeNotification('ok-87', Notification::TYPE_ASSIGN, ['number' => 87, 'relatedType' => 'Case', 'relatedId' => 'c-ok'], LinkParent::create('Case', 'c-ok')),
                $this->makeNotification('ok-86', Notification::TYPE_ASSIGN, ['number' => 86, 'relatedType' => 'Case', 'relatedId' => 'c-ok'], LinkParent::create('Case', 'c-ok')),
                $this->makeNotification('ok-85', Notification::TYPE_ASSIGN, ['number' => 85, 'relatedType' => 'Case', 'relatedId' => 'c-ok'], LinkParent::create('Case', 'c-ok')),
            ], Notification::ENTITY_TYPE),
        ];

        $resB = $svc->get($user, SearchParams::create()->withMaxSize(2));
        $this->assertSame(['ok-87', 'ok-86'], array_map(static fn (Entity $e): string => $e->getId(), [...$resB->getCollection()]), 'R1 Blocker #1: RecordService::get() must advance past an all-denied raw page via beforeNumber.');
        $this->assertSame(RecordCollection::TOTAL_HAS_MORE, $resB->getTotal());
        $this->assertStringContainsString('88', (string) json_encode($capturedBeforeNumbers[1] ?? null));

        // Case C: GroupAllService::get() all-denied first raw page -> advances past denied rows via beforeNumber, and returns TOTAL_HAS_NO_MORE if all batches denied
        $groupBatches = [
            new EntityCollection([
                $this->makeNotification('gd-50', Notification::TYPE_EMAIL_RECEIVED, ['number' => 50, 'relatedType' => Email::ENTITY_TYPE, 'relatedId' => 'e-denied', 'data' => (object) ['emailId' => 'e-denied']], LinkParent::create(Email::ENTITY_TYPE, 'e-denied'), false),
                $this->makeNotification('gd-49', Notification::TYPE_EMAIL_RECEIVED, ['number' => 49, 'relatedType' => Email::ENTITY_TYPE, 'relatedId' => 'e-denied', 'data' => (object) ['emailId' => 'e-denied']], LinkParent::create(Email::ENTITY_TYPE, 'e-denied'), false),
                $this->makeNotification('gd-48', Notification::TYPE_EMAIL_RECEIVED, ['number' => 48, 'relatedType' => Email::ENTITY_TYPE, 'relatedId' => 'e-denied', 'data' => (object) ['emailId' => 'e-denied']], LinkParent::create(Email::ENTITY_TYPE, 'e-denied'), false),
            ], Notification::ENTITY_TYPE),
            new EntityCollection([
                $this->makeNotification('gok-47', Notification::TYPE_EMAIL_RECEIVED, ['number' => 47, 'relatedType' => Email::ENTITY_TYPE, 'relatedId' => 'e-ok', 'data' => (object) ['emailId' => 'e-ok']], LinkParent::create(Email::ENTITY_TYPE, 'e-ok'), false),
                $this->makeNotification('gok-46', Notification::TYPE_EMAIL_RECEIVED, ['number' => 46, 'relatedType' => Email::ENTITY_TYPE, 'relatedId' => 'e-ok', 'data' => (object) ['emailId' => 'e-ok']], LinkParent::create(Email::ENTITY_TYPE, 'e-ok'), false),
                $this->makeNotification('gok-45', Notification::TYPE_EMAIL_RECEIVED, ['number' => 45, 'relatedType' => Email::ENTITY_TYPE, 'relatedId' => 'e-ok', 'data' => (object) ['emailId' => 'e-ok']], LinkParent::create(Email::ENTITY_TYPE, 'e-ok'), false),
            ], Notification::ENTITY_TYPE),
        ];
        $gCall = 0;
        $gRepo = $this->createMock(RDBRepository::class);
        $gRepo->method('clone')->willReturnCallback(function (Select $q) use (&$gCall, &$groupBatches): RDBSelectBuilder {
            $b = $groupBatches[$gCall] ?? new EntityCollection([], Notification::ENTITY_TYPE);
            $gCall++;
            $rb = $this->createMock(RDBSelectBuilder::class);
            $rb->method('find')->willReturn($b);

            return $rb;
        });

        $gEm = $this->createMock(EntityManager::class);
        $gEm->method('getRDBRepositoryByClass')->with(Notification::class)->willReturn($gRepo);
        $gEm->method('getQueryBuilder')->willReturnCallback(static fn (): QueryBuilder => new QueryBuilder());
        $gEm->method('getQueryExecutor')->willReturn($this->createMock(QueryExecutor::class));
        $gAcl = $this->createMock(Acl::class);
        $gAcl->method('checkScope')->willReturn(true);

        $gRecordSvc = $this->createMock(NotificationRecordService::class);
        $gRecordSvc->method('prepareCollection')->willReturnCallback(
            static function (\Espo\ORM\Collection $col): EntityCollection {
                $kept = [];
                foreach ($col as $n) {
                    if ($n->get(Notification::ATTR_RELATED_ID) === 'e-ok') {
                        $kept[] = $n;
                    }
                }

                return new EntityCollection($kept, Notification::ENTITY_TYPE);
            }
        );

        $groupSvc = new GroupAllService($gEm, $gAcl, $user, $gRecordSvc, $sbf);
        $gRes = $groupSvc->get(Notification::GROUP_TYPE_EMAIL_RECEIVED, 'EmailReceived_', SearchParams::create()->withMaxSize(2));
        $this->assertSame(['gok-47', 'gok-46'], array_map(static fn (Entity $e): string => $e->getId(), [...$gRes->getCollection()]), 'R1 Blocker #1: GroupAllService must advance past all-denied page instead of returning empty list with TOTAL_HAS_MORE.');
        $this->assertSame(RecordCollection::TOTAL_HAS_MORE, $gRes->getTotal());

        // Case D: Exhausting lookahead budget with 100% denied rows MUST return TOTAL_HAS_NO_MORE (-2) to prevent infinite UI cursor stalls
        $gCall = 0;
        $groupBatches = [];
        for ($b = 0; $b < 25; $b++) {
            $base = 500 - ($b * 3);
            $groupBatches[] = new EntityCollection([
                $this->makeNotification("ex-$base", Notification::TYPE_EMAIL_RECEIVED, ['number' => $base, 'relatedType' => Email::ENTITY_TYPE, 'relatedId' => 'e-denied', 'data' => (object) ['emailId' => 'e-denied']], LinkParent::create(Email::ENTITY_TYPE, 'e-denied'), false),
                $this->makeNotification('ex-' . ($base - 1), Notification::TYPE_EMAIL_RECEIVED, ['number' => $base - 1, 'relatedType' => Email::ENTITY_TYPE, 'relatedId' => 'e-denied', 'data' => (object) ['emailId' => 'e-denied']], LinkParent::create(Email::ENTITY_TYPE, 'e-denied'), false),
                $this->makeNotification('ex-' . ($base - 2), Notification::TYPE_EMAIL_RECEIVED, ['number' => $base - 2, 'relatedType' => Email::ENTITY_TYPE, 'relatedId' => 'e-denied', 'data' => (object) ['emailId' => 'e-denied']], LinkParent::create(Email::ENTITY_TYPE, 'e-denied'), false),
            ], Notification::ENTITY_TYPE);
        }
        $gResExhausted = $groupSvc->get(Notification::GROUP_TYPE_EMAIL_RECEIVED, 'EmailReceived_', SearchParams::create()->withMaxSize(2));
        $this->assertSame([], [...$gResExhausted->getCollection()]);
        $this->assertSame(RecordCollection::TOTAL_HAS_NO_MORE, $gResExhausted->getTotal(), 'R1 Blocker #1: Exhausting lookahead on all-denied pages must return TOTAL_HAS_NO_MORE (-2) rather than stalling the UI cursor.');
        $this->assertSame(20, $gCall, 'Lookahead must stop cleanly at MAX_LOOKAHEAD_BATCHES (20).');
    }

    public function testR2LeadDependeeFallbackNullNoteIdAndForbiddenLinkAclParity(): void
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('u-acl');
        $user->method('isPortal')->willReturn(false);
        $user->method('isActive')->willReturn(true);

        // Real Lead entity with empty first/last name -> Lead::get('name') falls back to accountName!
        $lead = new Lead(
            Lead::ENTITY_TYPE,
            [
                'attributes' => [
                    'id' => ['type' => AttributeType::ID],
                    'name' => ['type' => AttributeType::VARCHAR, 'notStorable' => true],
                    'firstName' => ['type' => AttributeType::VARCHAR],
                    'lastName' => ['type' => AttributeType::VARCHAR],
                    'accountName' => ['type' => AttributeType::VARCHAR],
                    'emailAddress' => ['type' => AttributeType::VARCHAR],
                    'phoneNumber' => ['type' => AttributeType::VARCHAR],
                ],
            ],
            $this->createMock(EntityManager::class),
            $this->createMock(\Espo\Core\ORM\Helper::class),
        );
        $lead->set([
            'id' => 'lead-1',
            'firstName' => '',
            'lastName' => '',
            'accountName' => 'Secret Stealth Acquisition Corp',
            'emailAddress' => 'ceo@stealth.example',
            'phoneNumber' => '+1-555-0199',
        ]);
        $lead->setAsFetched();
        $this->assertSame('Secret Stealth Acquisition Corp', $lead->get(Field::NAME));

        $emailEntity = $this->getMockBuilder(Email::class)
            ->setConstructorArgs([
                Email::ENTITY_TYPE,
                [
                    'attributes' => [
                        'id' => ['type' => AttributeType::ID],
                        'name' => ['type' => AttributeType::VARCHAR],
                        'subject' => ['type' => AttributeType::VARCHAR],
                        'status' => ['type' => AttributeType::VARCHAR],
                        'dateSent' => ['type' => AttributeType::DATETIME],
                        'from' => ['type' => AttributeType::VARCHAR],
                        'to' => ['type' => AttributeType::VARCHAR],
                        'fromString' => ['type' => AttributeType::VARCHAR],
                        'usersIds' => ['type' => AttributeType::JSON_ARRAY, 'notStorable' => true],
                    ],
                ],
            ])
            ->onlyMethods(['getParent', 'getAccount', 'getDateSent', 'getUserColumnInTrash', 'getUserColumnIsRead', 'getUserSkipNotification'])
            ->getMock();
        $emailEntity->method('getParent')->willReturn(null);
        $emailEntity->method('getAccount')->willReturn(null);
        $emailEntity->method('getDateSent')->willReturn(\Espo\Core\Field\DateTime::createNow());
        $emailEntity->method('getUserColumnInTrash')->willReturn(false);
        $emailEntity->method('getUserColumnIsRead')->willReturn(false);
        $emailEntity->method('getUserSkipNotification')->willReturn(false);
        $emailEntity->set([
            'id' => 'em-lead',
            'name' => 'Hello',
            'subject' => 'Hello',
            'status' => Email::STATUS_ARCHIVED,
            'dateSent' => gmdate('Y-m-d H:i:s'),
            'from' => 'ceo@stealth.example',
            'to' => 'team@example.com',
            'fromString' => 'CEO <ceo@stealth.example>',
            'usersIds' => ['u-acl'],
        ]);
        $emailEntity->setFetched('usersIds', []);

        // 1. AssignmentNotificators\Email: Lead.accountName READ-forbidden MUST block personEntityName!
        $aclMgr = $this->createMock(AclManager::class);
        $aclMgr->method('checkScope')->willReturn(true);
        $aclMgr->method('tryCheck')->willReturn(true);
        $aclMgr->method('checkField')->willReturnCallback(
            static fn (User $u, string $scope, string $field, string $action = Table::ACTION_READ): bool =>
                !($scope === Lead::ENTITY_TYPE && $field === 'accountName' && $action === Table::ACTION_READ)
        );
        $aclMgr->method('getScopeForbiddenFieldList')->willReturnCallback(
            static fn (User $u, string $scope, string $action = Table::ACTION_READ): array =>
                $scope === Lead::ENTITY_TYPE ? ['accountName'] : []
        );
        $aclMgr->method('getScopeForbiddenAttributeList')->willReturnCallback(
            static fn (User $u, string $scope, string $action = Table::ACTION_READ): array =>
                $scope === Lead::ENTITY_TYPE ? ['accountName'] : []
        );
        $aclMgr->method('getScopeForbiddenLinkList')->willReturn([]);

        $savedNotifs = [];
        $emailRepo = $this->createMock(EmailRepository::class);
        $eaRepo = $this->createMock(EmailAddressRepository::class);
        $eaRepo->method('getEntityByAddress')->willReturn($lead);

        $userRepo = $this->createMock(RDBRepository::class);
        $userRepo->method('getById')->with('u-acl')->willReturn($user);

        $notifRepo = $this->createMock(RDBRepository::class);
        $noExistSb = $this->createMock(RDBSelectBuilder::class);
        $noExistSb->method('where')->willReturn($noExistSb);
        $noExistSb->method('select')->willReturn($noExistSb);
        $noExistSb->method('findOne')->willReturn(null);
        $notifRepo->method('where')->willReturn($noExistSb);
        $notifRepo->method('getNew')->willReturnCallback(function () use (&$savedNotifs): Notification {
            $n = $this->getMockBuilder(Notification::class)
                ->setConstructorArgs([
                    Notification::ENTITY_TYPE,
                    [
                        'attributes' => [
                            'id' => ['type' => AttributeType::ID],
                            'type' => ['type' => AttributeType::VARCHAR],
                            'userId' => ['type' => AttributeType::FOREIGN_ID],
                            'data' => ['type' => AttributeType::JSON_OBJECT],
                            'relatedId' => ['type' => AttributeType::FOREIGN_ID],
                            'relatedType' => ['type' => AttributeType::VARCHAR],
                            'actionId' => ['type' => AttributeType::VARCHAR],
                        ],
                    ],
                ])
                ->onlyMethods(['setRelated'])
                ->getMock();
            $n->method('setRelated')->willReturn($n);

            return $n;
        });

        $emNotif = $this->createMock(EntityManager::class);
        $emNotif->method('getRepository')->willReturnCallback(static fn (string $t): mixed => match ($t) {
            Email::ENTITY_TYPE => $emailRepo,
            EmailAddress::ENTITY_TYPE => $eaRepo,
            default => $notifRepo,
        });
        $emNotif->method('getRDBRepository')->willReturn($notifRepo);
        $emNotif->method('getRDBRepositoryByClass')->willReturnCallback(
            static fn (string $c): RDBRepository => $c === User::class ? $userRepo : $notifRepo
        );
        $emNotif->method('saveEntity')->willReturnCallback(static function (Entity $e) use (&$savedNotifs): void {
            $savedNotifs[] = $e;
        });

        $uChecker = $this->createMock(UserEnabledChecker::class);
        $uChecker->method('checkAssignment')->willReturn(true);
        $callerUser = $this->createMock(User::class);
        $callerUser->method('getId')->willReturn('u-sender');

        $notificator = new EmailAssignmentNotificator(
            $callerUser,
            $emNotif,
            $uChecker,
            $aclMgr,
            $this->createMock(StreamService::class),
            $this->createMock(DefaultAssignmentNotificator::class),
        );
        $notificator->process($emailEntity, NotificatorParams::create());

        $this->assertCount(1, $savedNotifs);
        $dLead = $savedNotifs[0]->getData();
        $this->assertObjectNotHasProperty(
            Note::DATA_ATTR_PERSON_NAME,
            $dLead,
            'R1 Blocker #2: AssignmentNotificators\Email must NOT leak READ-forbidden Lead.accountName via Lead::get(name) fallback.'
        );

        // 2. Notification\RecordService:
        //    (a) TYPE_NOTE & TYPE_USER_REACTION with null/empty noteId MUST be dropped (not fall through non-Note branch!)
        //    (b) Lead with accountName forbidden MUST scrub relatedName / entityName on TYPE_ASSIGN & personEntityName on TYPE_EMAIL_RECEIVED
        //    (c) Email with fromEmailAddress in getScopeForbiddenLinkList() (and fromEmailAddressId in forbiddenAttrs) MUST scrub fromString!
        $aclSvc = $this->createMock(Acl::class);
        $aclSvc->method('checkScope')->willReturn(true);
        $aclSvc->method('tryCheck')->willReturn(true);
        $aclSvc->method('checkField')->willReturnCallback(
            static fn (string $scope, string $field, string $action = Table::ACTION_READ): bool =>
                !($scope === Lead::ENTITY_TYPE && $field === 'accountName' && $action === Table::ACTION_READ)
        );
        $aclSvc->method('getScopeForbiddenFieldList')->willReturnCallback(
            static fn (string $scope, string $action = Table::ACTION_READ): array =>
                $scope === Lead::ENTITY_TYPE ? ['accountName'] : []
        );
        $aclSvc->method('getScopeForbiddenAttributeList')->willReturnCallback(
            static fn (string $scope, string $action = Table::ACTION_READ): array => match ($scope) {
                Lead::ENTITY_TYPE => ['accountName'],
                Email::ENTITY_TYPE => ['fromEmailAddressId'],
                default => [],
            }
        );
        $aclSvc->method('getScopeForbiddenLinkList')->willReturnCallback(
            static fn (string $scope, string $action = Table::ACTION_READ): array => match ($scope) {
                Email::ENTITY_TYPE => ['fromEmailAddress'],
                default => [],
            }
        );

        $metaSvc = $this->createMock(Metadata::class);
        $metaSvc->method('get')->willReturnCallback(static function (mixed $key, mixed $default = null): mixed {
            if ($key === ['entityDefs', Lead::ENTITY_TYPE, 'fields', Field::NAME, 'dependeeAttributeList']) {
                return ['emailAddress', 'phoneNumber', 'accountName'];
            }
            if ($key === ['entityDefs', Lead::ENTITY_TYPE, 'fields', Field::NAME, 'type']) {
                return 'personName';
            }

            return $default;
        });

        $emSvc = $this->createMock(EntityManager::class);
        $emSvc->method('hasRepository')->willReturn(true);
        $emSvc->method('getRepository')->willReturn($this->createMock(RDBRepository::class));
        $emSvc->method('getEntityById')->willReturnCallback(static fn (string $t, string $id): ?Entity => match ($t) {
            Lead::ENTITY_TYPE => $lead,
            Email::ENTITY_TYPE => $emailEntity,
            default => null,
        });

        $recordSvc = new NotificationRecordService(
            $emSvc,
            $aclSvc,
            $metaSvc,
            $this->createMock(NoteAccessControl::class),
            $this->createMock(SelectBuilderFactory::class),
            $this->createMock(Config::class),
            $this->createMock(PreferencesProvider::class),
        );

        $nullNoteReaction = $this->makeNotification('n-null-note', Notification::TYPE_USER_REACTION, [
            'relatedType' => Note::ENTITY_TYPE,
            'relatedParentType' => Lead::ENTITY_TYPE,
            'relatedParentId' => 'lead-1',
            'data' => (object) ['entityName' => 'Secret Stealth Acquisition Corp'],
        ]);
        $leadAssign = $this->makeNotification('n-lead-assign', Notification::TYPE_ASSIGN, [
            'relatedType' => Lead::ENTITY_TYPE,
            'relatedId' => 'lead-1',
            'data' => (object) ['entityType' => Lead::ENTITY_TYPE, 'entityId' => 'lead-1', 'relatedName' => 'Secret Stealth Acquisition Corp', 'entityName' => 'Secret Stealth Acquisition Corp'],
        ], LinkParent::create(Lead::ENTITY_TYPE, 'lead-1'));
        $emailFromLinkForbidden = $this->makeNotification('n-email-link', Notification::TYPE_EMAIL_RECEIVED, [
            'relatedType' => Email::ENTITY_TYPE,
            'relatedId' => 'em-lead',
            'data' => (object) [
                'emailId' => 'em-lead',
                'emailName' => 'Hello',
                'fromString' => 'CEO <ceo@stealth.example>',
            ],
        ], LinkParent::create(Email::ENTITY_TYPE, 'em-lead'));

        $prepared = $recordSvc->prepareCollection(
            new EntityCollection([$nullNoteReaction, $leadAssign, $emailFromLinkForbidden], Notification::ENTITY_TYPE),
            $user,
        );

        $keptIds = array_map(static fn (Entity $e): string => $e->getId(), [...$prepared]);
        $this->assertNotContains('n-null-note', $keptIds, 'R1 Blocker #3: Note-type notification with null/empty noteId must be dropped, not fall through to non-Note branch.');
        $this->assertFalse($leadAssign->has('relatedName'), 'R1 Blocker #2: Lead.accountName forbidden must scrub Lead relatedName.');
        $this->assertObjectNotHasProperty('entityName', $leadAssign->getData(), 'R1 Blocker #2: Lead.accountName forbidden must scrub Lead entityName.');
        $this->assertObjectNotHasProperty('fromString', $emailFromLinkForbidden->getData(), 'R1 Blocker #4: Forbidden fromEmailAddress link / fromEmailAddressId attr must scrub fromString.');
    }

    public function testR3EmailInboxSubjectUserScopeReadOrderAscMaxSizeZeroAndBeforeNumberZero(): void
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('u-r3');
        $user->method('isPortal')->willReturn(false);

        $emailEntity = new Email(Email::ENTITY_TYPE, [
            'attributes' => ['id' => ['type' => AttributeType::ID], 'name' => ['type' => AttributeType::VARCHAR]],
        ]);
        $emailEntity->set(['id' => 'em-inbox', 'name' => 'Secret Inbox Subject']);
        $emailEntity->setAsFetched();

        $caseEntity = new \Espo\Core\ORM\Entity('Case', [
            'attributes' => ['id' => ['type' => AttributeType::ID], 'name' => ['type' => AttributeType::VARCHAR]],
        ]);
        $caseEntity->set(['id' => 'c-r3', 'name' => 'Public Case']);
        $caseEntity->setAsFetched();

        // ACL: Email read=yes (subject forbidden), Case read=yes, User scope read=NO (no per-field restrictions on User!)
        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')->willReturnCallback(
            static fn (string $scope, ?string $action = null): bool => match ($scope) {
                Email::ENTITY_TYPE, 'Case' => true,
                User::ENTITY_TYPE => false,
                default => false,
            }
        );
        $acl->method('tryCheck')->willReturn(true);
        $acl->method('checkField')->willReturnCallback(
            static fn (string $scope, string $field, string $action = Table::ACTION_READ): bool =>
                !($scope === Email::ENTITY_TYPE && in_array($field, ['subject', Field::NAME], true))
        );
        $acl->method('getScopeForbiddenFieldList')->willReturnCallback(
            static fn (string $scope): array => $scope === Email::ENTITY_TYPE ? ['subject', Field::NAME] : []
        );
        $acl->method('getScopeForbiddenAttributeList')->willReturnCallback(
            static fn (string $scope): array => $scope === Email::ENTITY_TYPE ? ['subject', Field::NAME] : []
        );
        $acl->method('getScopeForbiddenLinkList')->willReturn([]);

        $meta = $this->createMock(Metadata::class);
        $meta->method('get')->willReturnCallback(static fn (mixed $k, mixed $d = null): mixed => $k === 'scopes' ? [] : $d);

        $capturedWhere = [];
        $notifRepoCalls = 0;
        $notifRepo = $this->createMock(RDBRepository::class);
        $notifRepo->method('clone')->willReturnCallback(function (Select $q) use (&$capturedWhere, &$notifRepoCalls): RDBSelectBuilder {
            $notifRepoCalls++;
            $capturedWhere[] = $q->getRaw()['whereClause'] ?? null;
            $rb = $this->createMock(RDBSelectBuilder::class);
            $rb->method('find')->willReturn(new EntityCollection([], Notification::ENTITY_TYPE));

            return $rb;
        });

        $executorCalls = 0;
        $executor = $this->createMock(QueryExecutor::class);
        $executor->method('execute')->willReturnCallback(function () use (&$executorCalls): \PDOStatement {
            $executorCalls++;

            return $this->createMock(\PDOStatement::class);
        });

        $em = $this->createMock(EntityManager::class);
        $em->method('hasRepository')->willReturn(true);
        $em->method('getRepository')->willReturn($this->createMock(RDBRepository::class));
        $em->method('getRDBRepositoryByClass')->with(Notification::class)->willReturn($notifRepo);
        $em->method('getEntityById')->willReturnCallback(static fn (string $t, string $id): ?Entity => match ([$t, $id]) {
            [Email::ENTITY_TYPE, 'em-inbox'] => $emailEntity,
            ['Case', 'c-r3'] => $caseEntity,
            default => null,
        });
        $em->method('getQueryBuilder')->willReturnCallback(static fn (): QueryBuilder => new QueryBuilder());
        $em->method('getQueryExecutor')->willReturn($executor);

        $coreSb = $this->createMock(CoreSelectBuilder::class);
        $coreSb->method('from')->willReturn($coreSb);
        $coreSb->method('withSearchParams')->willReturn($coreSb);
        $coreSb->method('withComplexExpressionsForbidden')->willReturn($coreSb);
        $coreSb->method('buildQueryBuilder')->willReturnCallback(static fn (): SelectBuilder => SelectBuilder::create()->from(Notification::ENTITY_TYPE));
        $sbf = $this->createMock(SelectBuilderFactory::class);
        $sbf->method('create')->willReturn($coreSb);

        $prefs = $this->createMock(\Espo\Entities\Preferences::class);
        $prefs->method('get')->willReturnCallback(static fn (string $k): mixed => $k === 'notificationGrouping' ? true : null);
        $prefsProvider = $this->createMock(PreferencesProvider::class);
        $prefsProvider->method('tryGet')->willReturn($prefs);

        $cfg = $this->createMock(Config::class);
        $cfg->method('get')->willReturn(false);

        $svc = new NotificationRecordService($em, $acl, $meta, $this->createMock(NoteAccessControl::class), $sbf, $cfg, $prefsProvider);

        // 1 & 2: EmailInbox with forbidden Email.subject AND User scope READ = no
        $emailInbox = $this->makeNotification('n-email-inbox', 'EmailInbox', [
            'relatedType' => Email::ENTITY_TYPE,
            'relatedId' => 'em-inbox',
            'data' => (object) [
                'emailName' => 'Secret Inbox Subject',
                'userId' => 'u-other',
                'userName' => 'Hidden Admin',
                'createdByName' => 'Hidden Admin',
            ],
        ], LinkParent::create(Email::ENTITY_TYPE, 'em-inbox'));

        $prepared = $svc->prepareCollection(new EntityCollection([$emailInbox], Notification::ENTITY_TYPE), $user);
        $this->assertCount(1, $prepared);
        $inboxData = $emailInbox->getData();
        $this->assertObjectNotHasProperty('emailName', $inboxData, 'R2 Blocker #1: EmailInbox must scrub data->emailName when Email.subject is READ-forbidden.');
        $this->assertObjectNotHasProperty('userName', $inboxData, 'R2 Blocker #2: User scope READ=no must scrub data->userName even with empty fieldTable.');
        $this->assertObjectNotHasProperty('createdByName', $inboxData, 'R2 Blocker #2: User scope READ=no must scrub data->createdByName even with empty fieldTable.');

        // 4: maxSize = 0 with grouping enabled MUST return empty without running queries or marking read
        $resZero = $svc->get($user, SearchParams::create()->withMaxSize(0));
        $this->assertSame([], [...$resZero->getCollection()], 'R2 Blocker #4: maxSize=0 must return 0 notifications.');
        $this->assertSame(RecordCollection::TOTAL_HAS_NO_MORE, $resZero->getTotal());
        $this->assertSame(0, $executorCalls, 'R2 Blocker #4: maxSize=0 with grouping must NOT execute UNION query or markAsRead.');

        // 5: beforeNumber = '0' MUST NOT be dropped as falsy in non-grouped query builder
        $prefsOff = $this->createMock(PreferencesProvider::class);
        $prefsOff->method('tryGet')->willReturn(null);
        $svcNoGroup = new NotificationRecordService($em, $acl, $meta, $this->createMock(NoteAccessControl::class), $sbf, $cfg, $prefsOff);
        $svcNoGroup->get($user, SearchParams::create()->withMaxSize(5), beforeNumber: '0');
        $this->assertStringContainsString('number<', (string) json_encode($capturedWhere[0] ?? null), 'R2 Blocker #5: beforeNumber="0" must not be dropped by truthy if ($beforeNumber).');

        // 3: GroupAllService with orderBy='number', order=null (ASC) MUST NOT run backward number < lookahead!
        $gCalls = 0;
        $gRepo = $this->createMock(RDBRepository::class);
        $gRepo->method('clone')->willReturnCallback(function (Select $q) use (&$gCalls): RDBSelectBuilder {
            $gCalls++;
            $rb = $this->createMock(RDBSelectBuilder::class);
            $rb->method('find')->willReturn(new EntityCollection([
                $this->makeNotification('asc-1', Notification::TYPE_EMAIL_RECEIVED, ['number' => 1, 'relatedType' => Email::ENTITY_TYPE, 'relatedId' => 'e-ok']),
                $this->makeNotification('asc-2', Notification::TYPE_EMAIL_RECEIVED, ['number' => 2, 'relatedType' => Email::ENTITY_TYPE, 'relatedId' => 'e-denied']),
                $this->makeNotification('asc-3', Notification::TYPE_EMAIL_RECEIVED, ['number' => 3, 'relatedType' => Email::ENTITY_TYPE, 'relatedId' => 'e-denied']),
            ], Notification::ENTITY_TYPE));

            return $rb;
        });
        $gEm = $this->createMock(EntityManager::class);
        $gEm->method('getRDBRepositoryByClass')->with(Notification::class)->willReturn($gRepo);
        $gEm->method('getQueryBuilder')->willReturnCallback(static fn (): QueryBuilder => new QueryBuilder());
        $gEm->method('getQueryExecutor')->willReturn($this->createMock(QueryExecutor::class));
        $gAcl = $this->createMock(Acl::class);
        $gAcl->method('checkScope')->willReturn(true);
        $gRecSvc = $this->createMock(NotificationRecordService::class);
        $gRecSvc->method('prepareCollection')->willReturnCallback(
            static fn (\Espo\ORM\Collection $col): EntityCollection => new EntityCollection(
                array_values(array_filter([...$col], static fn (Notification $n): bool => $n->get(Notification::ATTR_RELATED_ID) === 'e-ok')),
                Notification::ENTITY_TYPE,
            )
        );

        $groupSvc = new GroupAllService($gEm, $gAcl, $user, $gRecSvc, $sbf);
        $gAsc = $groupSvc->get(
            Notification::GROUP_TYPE_EMAIL_RECEIVED,
            'EmailReceived_',
            SearchParams::create()->withOrderBy(Notification::ATTR_NUMBER)->withMaxSize(2)
        );
        $this->assertSame(1, $gCalls, 'R2 Blocker #3: orderBy=number with order=null (ASC) must NOT issue downward number < lookahead queries.');
        $this->assertSame(['asc-1'], array_map(static fn (Entity $e): string => $e->getId(), [...$gAsc->getCollection()]));

        // Also check GroupAllService maxSize=0 returns empty with 0 queries
        $gCalls = 0;
        $gZero = $groupSvc->get(Notification::GROUP_TYPE_EMAIL_RECEIVED, 'EmailReceived_', SearchParams::create()->withMaxSize(0));
        $this->assertSame([], [...$gZero->getCollection()]);
        $this->assertSame(0, $gCalls);
    }
}
