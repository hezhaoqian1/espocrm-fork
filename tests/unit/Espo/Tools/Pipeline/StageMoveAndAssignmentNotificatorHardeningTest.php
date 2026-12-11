<?php

namespace tests\unit\Espo\Tools\Pipeline;

use Closure;
use Espo\Core\Acl\Table;
use Espo\Core\AclManager;
use Espo\Core\Notification\AssignmentNotificator\Params;
use Espo\Core\Notification\DefaultAssignmentNotificator;
use Espo\Core\Notification\UserEnabledChecker;
use Espo\Core\ORM\EntityManager;
use Espo\Core\ORM\Helper as OrmHelper;
use Espo\Core\Utils\Config;
use Espo\Core\Utils\Metadata;
use Espo\Entities\Email;
use Espo\Entities\Notification;
use Espo\Entities\Pipeline;
use Espo\Entities\PipelineStage;
use Espo\Entities\User;
use Espo\Modules\Crm\Classes\AssignmentNotificators\Meeting as MeetingAssignmentNotificator;
use Espo\Modules\Crm\Entities\Lead;
use Espo\Modules\Crm\Entities\Meeting;
use Espo\ORM\Defs;
use Espo\ORM\Defs\AttributeDefs;
use Espo\ORM\Defs\EntityDefs;
use Espo\ORM\Entity;
use Espo\ORM\EntityCollection;
use Espo\ORM\Repository\RDBRepository;
use Espo\ORM\Repository\RDBSelectBuilder;
use Espo\ORM\TransactionManager;
use Espo\ORM\Type\AttributeType;
use Espo\ORM\Value\ValueAccessor;
use Espo\ORM\Value\ValueAccessorFactory;
use Espo\Tools\Pipeline\CacheClearer;
use Espo\Tools\Pipeline\StageMoveService;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class StageMoveAndAssignmentNotificatorHardeningTest extends TestCase
{
    public function testStageMoveServiceRunsInTransactionLocksStagesSavesInIdOrderResolvesDuplicatesAndClearsCacheOnMoveDown(): void
    {
        $stageDefs = [
            'attributes' => [
                'id' => ['type' => AttributeType::ID],
                'name' => ['type' => AttributeType::VARCHAR],
                'pipelineId' => ['type' => AttributeType::FOREIGN_ID],
                'mappedStatus' => ['type' => AttributeType::VARCHAR],
                'order' => ['type' => AttributeType::INT],
                'createdById' => ['type' => AttributeType::FOREIGN_ID],
                'createdByName' => ['type' => AttributeType::FOREIGN, 'relation' => 'createdBy', 'foreign' => 'name'],
            ],
        ];

        $makeStage = function (string $id, string $pipelineId, string $status, ?int $order) use ($stageDefs): PipelineStage {
            $pipe = new Pipeline(Pipeline::ENTITY_TYPE, ['attributes' => ['id' => ['type' => AttributeType::ID]]]);
            $pipe->set('id', $pipelineId);
            $s = $this->getMockBuilder(PipelineStage::class)
                ->setConstructorArgs([PipelineStage::ENTITY_TYPE, $stageDefs])
                ->onlyMethods(['getPipeline'])
                ->getMock();
            $s->method('getPipeline')->willReturn($pipe);
            $s->set([
                'id' => $id,
                'name' => "Stage $id",
                'pipelineId' => $pipelineId,
                'mappedStatus' => $status,
                'order' => $order,
                'createdById' => 'u-1',
            ]);
            $s->setAsFetched();

            return $s;
        };

        // Live DB rows: s-a (order=1) and s-b (order=2), both mappedStatus='Open'.
        $liveRows = [
            's-a' => $makeStage('s-a', 'pipe-1', 'Open', 1),
            's-b' => $makeStage('s-b', 'pipe-1', 'Open', 2),
        ];

        $txRuns = 0;
        $forUpdateQueries = 0;
        $selectedColumns = [];
        $saveOrder = [];
        $afterCommitCallbacks = [];
        $afterRollbackCallbacks = [];
        $cacheClears = 0;

        $repo = $this->createMock(RDBRepository::class);
        $makeSb = function () use (&$liveRows, &$forUpdateQueries, &$selectedColumns): RDBSelectBuilder {
            $isForUpdate = false;
            $selected = null;
            $where = [];

            $sb = $this->createMock(RDBSelectBuilder::class);
            $sb->method('select')->willReturnCallback(static function (mixed $cols) use ($sb, &$selected): RDBSelectBuilder {
                $selected = $cols;

                return $sb;
            });
            $sb->method('where')->willReturnCallback(static function (array $w) use ($sb, &$where): RDBSelectBuilder {
                $where = array_merge($where, $w);

                return $sb;
            });
            $sb->method('order')->willReturn($sb);
            $sb->method('forUpdate')->willReturnCallback(static function () use ($sb, &$isForUpdate): RDBSelectBuilder {
                $isForUpdate = true;

                return $sb;
            });
            $sb->method('find')->willReturnCallback(static function () use (&$liveRows, &$isForUpdate, &$forUpdateQueries, &$selected, &$selectedColumns, &$where): EntityCollection {
                if ($isForUpdate) {
                    $forUpdateQueries++;
                    $selectedColumns[] = $selected;
                }
                $out = [];
                foreach ($liveRows as $row) {
                    if (!isset($where['pipelineId']) || $row->get('pipelineId') === $where['pipelineId']) {
                        $out[] = clone $row;
                    }
                }

                return new EntityCollection($out, PipelineStage::ENTITY_TYPE);
            });
            $sb->method('findOne')->willReturnCallback(static function () use (&$liveRows, &$isForUpdate, &$forUpdateQueries, &$selected, &$selectedColumns, &$where): ?PipelineStage {
                if ($isForUpdate) {
                    $forUpdateQueries++;
                    $selectedColumns[] = $selected;
                }
                if (isset($where['id']) && is_string($where['id']) && isset($liveRows[$where['id']])) {
                    return clone $liveRows[$where['id']];
                }

                return null;
            });

            return $sb;
        };

        $repo->method('select')->willReturnCallback(static fn (mixed $cols): RDBSelectBuilder => $makeSb()->select($cols));
        $repo->method('where')->willReturnCallback(static fn (array $w): RDBSelectBuilder => $makeSb()->where($w));

        $makeAttr = function (string $name, string $type): AttributeDefs {
            $a = $this->createMock(AttributeDefs::class);
            $a->method('getName')->willReturn($name);
            $a->method('getType')->willReturn($type);
            $a->method('isNotStorable')->willReturn(false);
            $a->method('getParam')->willReturn(null);

            return $a;
        };
        $entityDefs = $this->createMock(EntityDefs::class);
        $entityDefs->method('getAttributeList')->willReturn([
            $makeAttr('id', AttributeType::ID),
            $makeAttr('name', AttributeType::VARCHAR),
            $makeAttr('pipelineId', AttributeType::FOREIGN_ID),
            $makeAttr('mappedStatus', AttributeType::VARCHAR),
            $makeAttr('order', AttributeType::INT),
            $makeAttr('createdById', AttributeType::FOREIGN_ID),
            $makeAttr('createdByName', AttributeType::FOREIGN),
        ]);
        $defsMock = $this->createMock(Defs::class);
        $defsMock->method('tryGetEntity')->with(PipelineStage::ENTITY_TYPE)->willReturn($entityDefs);

        $tm = $this->createMock(TransactionManager::class);
        $tm->method('run')->willReturnCallback(static function (Closure $fn) use (&$txRuns, &$afterCommitCallbacks): mixed {
            $txRuns++;
            $res = $fn();
            $cbs = $afterCommitCallbacks;
            $afterCommitCallbacks = [];
            foreach ($cbs as $cb) {
                $cb();
            }

            return $res;
        });
        $tm->method('addAfterCommitCallback')->willReturnCallback(static function (Closure $cb) use (&$afterCommitCallbacks): void {
            $afterCommitCallbacks[] = $cb;
        });
        $tm->method('addAfterRollbackCallback')->willReturnCallback(static function (Closure $cb) use (&$afterRollbackCallbacks): void {
            $afterRollbackCallbacks[] = $cb;
        });

        $em = $this->createMock(EntityManager::class);
        $em->method('getTransactionManager')->willReturn($tm);
        $em->method('getRDBRepositoryByClass')->with(PipelineStage::class)->willReturn($repo);
        $em->method('getDefs')->willReturn($defsMock);
        $em->method('saveEntity')->willReturnCallback(static function (Entity $e) use (&$liveRows, &$saveOrder): void {
            $saveOrder[] = $e->getId();
            $liveRows[$e->getId()]->set('order', $e->get('order'));
            $liveRows[$e->getId()]->setFetched('order', $e->get('order'));
        });

        $cacheClearer = $this->createMock(CacheClearer::class);
        $cacheClearer->method('clear')->willReturnCallback(static function () use (&$cacheClears): void {
            $cacheClears++;
        });

        $svc = new StageMoveService($em, $cacheClearer);

        // Part A: moveUp(s-b) with STALE caller order=99 -> MUST run in tx, FOR UPDATE own cols (no createdByName),
        // use LIVE order (2), swap s-b(->1) & s-a(->2), save in ascending ID order ['s-a', 's-b']!
        $callerB = $makeStage('s-b', 'pipe-1', 'Open', 99);
        $svc->moveUp($callerB);

        $this->assertSame(1, $txRuns, 'StageMoveService::moveUp must run inside TransactionManager::run().');
        $this->assertGreaterThanOrEqual(1, $forUpdateQueries, 'StageMoveService must acquire FOR UPDATE locks.');
        $this->assertSame(
            ['id', 'name', 'pipelineId', 'mappedStatus', 'order', 'createdById'],
            $selectedColumns[0] ?? null,
            'StageMoveService FOR UPDATE must select only own storable columns (no LEFT JOIN user).'
        );
        $this->assertSame(['s-a', 's-b'], $saveOrder, 'StageMoveService must save swapped stages in deterministic ascending ID order.');
        $this->assertSame(1, $liveRows['s-b']->getOrder(), 's-b must swap from live order 2 -> 1 (not stale 99).');
        $this->assertSame(2, $liveRows['s-a']->getOrder(), 's-a must swap from live order 1 -> 2 (not stale 99!).');
        $this->assertSame(1, $callerB->getOrder());
        $this->assertFalse($callerB->isAttributeChanged('order'));
        $this->assertSame(1, $cacheClears);

        // Part B: Outer-tx rollback callback restores $callerB to S0 (order=99)
        $this->assertNotEmpty($afterRollbackCallbacks);
        foreach (array_reverse($afterRollbackCallbacks) as $cb) {
            $cb();
        }
        $this->assertSame(99, $callerB->getOrder(), 'Outer tx rollback must restore caller PipelineStage to S0.');

        // Part C: moveDown(s-b) MUST ALSO clear cache via afterCommitCallback!
        $saveOrder = [];
        $afterRollbackCallbacks = [];
        $callerB2 = $makeStage('s-b', 'pipe-1', 'Open', 1);
        $svc->moveDown($callerB2);

        $this->assertSame(2, $cacheClears, 'StageMoveService::moveDown must clear pipeline cache after commit.');
        $this->assertSame(['s-a', 's-b'], $saveOrder, 'StageMoveService::moveDown must also save in ascending ID order.');
        $this->assertSame(2, $liveRows['s-b']->getOrder());
        $this->assertSame(1, $liveRows['s-a']->getOrder());

        // Part D: Duplicate equal orders (both order=5) MUST NOT be a silent no-op!
        $liveRows = [
            's-a' => $makeStage('s-a', 'pipe-1', 'Open', 5),
            's-b' => $makeStage('s-b', 'pipe-1', 'Open', 5),
        ];
        $saveOrder = [];
        $callerDup = $makeStage('s-b', 'pipe-1', 'Open', 5);
        $svc->moveUp($callerDup);
        $this->assertLessThan(
            $liveRows['s-a']->getOrder(),
            $liveRows['s-b']->getOrder(),
            'StageMoveService must resolve duplicate equal orders instead of performing a silent no-op.'
        );

        // Part E (#150 R1 Blocker #2): 3rd-stage duplicate collision [s-z(1, Open), s-a(2, Open), s-b(2, Closed)]
        // moveUp(s-a) MUST NOT take fast-path swap leaving s-b(2, Closed) before s-z(2, Open)!
        $liveRows = [
            's-z' => $makeStage('s-z', 'pipe-1', 'Open', 1),
            's-a' => $makeStage('s-a', 'pipe-1', 'Open', 2),
            's-b' => $makeStage('s-b', 'pipe-1', 'Closed', 2),
        ];
        $saveOrder = [];
        $callerCollide = $makeStage('s-a', 'pipe-1', 'Open', 2);
        $svc->moveUp($callerCollide);
        $this->assertLessThan(
            $liveRows['s-z']->getOrder(),
            $liveRows['s-a']->getOrder(),
            '#150 R1 Blocker #2: s-a must be strictly before s-z after moveUp.'
        );
        $this->assertLessThan(
            $liveRows['s-b']->getOrder(),
            $liveRows['s-z']->getOrder(),
            '#150 R1 Blocker #2: s-z (Open) must remain strictly before s-b (Closed) instead of jumping across status boundary.'
        );
    }

    public function testDefaultAssignmentNotificatorEnforcesActiveReadAclAndScrubsForbiddenNames(): void
    {
        $userDefs = [
            'attributes' => [
                'id' => ['type' => AttributeType::ID],
                'name' => ['type' => AttributeType::VARCHAR],
                'userName' => ['type' => AttributeType::VARCHAR],
                'firstName' => ['type' => AttributeType::VARCHAR],
                'lastName' => ['type' => AttributeType::VARCHAR],
                'isActive' => ['type' => AttributeType::BOOL],
                'type' => ['type' => AttributeType::VARCHAR],
            ],
        ];
        $helper = $this->createMock(OrmHelper::class);
        $userEm = $this->createMock(EntityManager::class);
        $makeUser = static function (string $id, string $name, bool $active = true, string $type = User::TYPE_REGULAR) use ($userDefs, $userEm, $helper): User {
            $u = new User(User::ENTITY_TYPE, $userDefs, $userEm, $helper);
            $u->set(['id' => $id, 'name' => $name, 'userName' => $id, 'isActive' => $active, 'type' => $type]);
            $u->setAsFetched();

            return $u;
        };

        $actor = $makeUser('u-actor', 'Secret Actor');
        $users = [
            'u-inactive' => $makeUser('u-inactive', 'Inactive User', false),
            'u-portal' => $makeUser('u-portal', 'Portal User', true, User::TYPE_PORTAL),
            'u-denied' => $makeUser('u-denied', 'Denied User', true),
            'u-scrub' => $makeUser('u-scrub', 'Scrubbed User', true),
            'u-full' => $makeUser('u-full', 'Full Access User', true),
        ];

        $savedNotifications = [];

        $vaf = $this->createMock(ValueAccessorFactory::class);
        $vaf->method('create')->willReturn($this->createMock(ValueAccessor::class));
        $notifRepo = $this->createMock(RDBRepository::class);
        $notifRepo->method('getNew')->willReturnCallback(static function () use ($vaf): Notification {
            return new Notification(Notification::ENTITY_TYPE, [
                'attributes' => [
                    'id' => ['type' => AttributeType::ID],
                    'type' => ['type' => AttributeType::VARCHAR],
                    'userId' => ['type' => AttributeType::FOREIGN_ID],
                    'relatedId' => ['type' => AttributeType::FOREIGN_ID],
                    'relatedType' => ['type' => AttributeType::VARCHAR],
                    'data' => ['type' => AttributeType::JSON_OBJECT],
                ],
            ], null, $vaf);
        });

        $userRepo = $this->createMock(RDBRepository::class);
        $userRepo->method('getById')->willReturnCallback(static fn (string $id): ?User => $users[$id] ?? null);

        $em = $this->createMock(EntityManager::class);
        $em->method('getRDBRepositoryByClass')->willReturnCallback(static fn (string $cls): RDBRepository => $cls === User::class ? $userRepo : $notifRepo);
        $em->method('getDefs')->willReturn($this->createMock(Defs::class));
        $em->method('saveEntity')->willReturnCallback(static function (Entity $e) use (&$savedNotifications): void {
            if ($e instanceof Notification) {
                $savedNotifications[$e->getUserId()] = $e;
            }
        });

        $checker = $this->createMock(UserEnabledChecker::class);
        $checker->method('checkAssignment')->willReturn(true);

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('checkScope')->willReturnCallback(static function (User $u, string $scope, ?string $action = null): bool {
            if ($u->getId() === 'u-denied' && $scope === Email::ENTITY_TYPE) {
                return false;
            }

            return true;
        });
        $aclManager->method('tryCheck')->willReturnCallback(static function (User $u, Entity $e, ?string $action = null): bool {
            if ($u->getId() === 'u-denied') {
                return false;
            }
            if ($u->getId() === 'u-scrub' && $e->getEntityType() === User::ENTITY_TYPE) {
                return false;
            }

            return true;
        });
        $aclManager->method('getScopeForbiddenFieldList')->willReturnCallback(static function (User $u, string $scope): array {
            if ($u->getId() === 'u-scrub' && $scope === Email::ENTITY_TYPE) {
                return ['subject'];
            }

            return [];
        });
        $aclManager->method('getScopeForbiddenAttributeList')->willReturn([]);
        $aclManager->method('getScopeForbiddenLinkList')->willReturnCallback(static function (User $u, string $scope): array {
            if ($u->getId() === 'u-scrub' && $scope === Lead::ENTITY_TYPE) {
                return ['phoneNumbers'];
            }

            return [];
        });
        $aclManager->method('checkField')->willReturnCallback(static function (User $u, string $scope, string $field): bool {
            if ($u->getId() === 'u-scrub' && $scope === Email::ENTITY_TYPE && $field === 'subject') {
                return false;
            }

            return true;
        });

        $meta = $this->createMock(Metadata::class);
        $cfg = $this->createMock(Config::class);

        $notificator = new DefaultAssignmentNotificator($actor, $em, $checker, $aclManager, $meta, $cfg);

        $makeEmail = static function (string $assignedUserId): Email {
            $e = new Email(Email::ENTITY_TYPE, [
                'attributes' => [
                    'id' => ['type' => AttributeType::ID],
                    'name' => ['type' => AttributeType::VARCHAR],
                    'assignedUserId' => ['type' => AttributeType::FOREIGN_ID],
                    'createdById' => ['type' => AttributeType::FOREIGN_ID],
                    'modifiedById' => ['type' => AttributeType::FOREIGN_ID],
                ],
            ]);
            $e->set(['id' => 'em-1', 'name' => 'TOP SECRET SUBJECT', 'assignedUserId' => 'u-old', 'createdById' => 'u-actor', 'modifiedById' => 'u-actor']);
            $e->setAsFetched();
            $e->set('assignedUserId', $assignedUserId);

            return $e;
        };

        foreach (['u-inactive', 'u-portal', 'u-denied', 'u-scrub', 'u-full'] as $uid) {
            $notificator->process(
                $makeEmail($uid),
                Params::create()->withOption(DefaultAssignmentNotificator::OPTION_FORCE_ASSIGNED_USER, true)
            );
        }

        $this->assertArrayNotHasKey('u-inactive', $savedNotifications, 'Inactive user must NOT receive assignment notification.');
        $this->assertArrayNotHasKey('u-portal', $savedNotifications, '#150 R1 Blocker #1: Portal user must NOT receive assignment notification.');
        $this->assertArrayNotHasKey('u-denied', $savedNotifications, 'User without Email READ ACL must NOT receive assignment notification.');
        $this->assertArrayHasKey('u-scrub', $savedNotifications);
        $scrubData = $savedNotifications['u-scrub']->getData();
        $this->assertNotNull($scrubData);
        $this->assertObjectNotHasProperty('relatedName', $scrubData, 'Forbidden Email.subject must scrub relatedName in DefaultAssignmentNotificator.');
        $this->assertObjectNotHasProperty('userName', $scrubData, 'Unreadable actor User must scrub userName in DefaultAssignmentNotificator.');
        $this->assertObjectNotHasProperty('userId', $scrubData, 'Unreadable actor User must scrub userId in DefaultAssignmentNotificator.');

        $this->assertArrayHasKey('u-full', $savedNotifications);
        $fullData = $savedNotifications['u-full']->getData();
        $this->assertSame('TOP SECRET SUBJECT', $fullData->relatedName ?? null);
        $this->assertSame('u-actor', $fullData->userId ?? null);
        $this->assertSame('Secret Actor', $fullData->userName ?? null);

        // Lead with forbidden phoneNumbers link must scrub relatedName
        $savedNotifications = [];
        $lead = new Lead(Lead::ENTITY_TYPE, [
            'attributes' => [
                'id' => ['type' => AttributeType::ID],
                'name' => ['type' => AttributeType::VARCHAR],
                'assignedUserId' => ['type' => AttributeType::FOREIGN_ID],
                'createdById' => ['type' => AttributeType::FOREIGN_ID],
                'modifiedById' => ['type' => AttributeType::FOREIGN_ID],
            ],
        ], $userEm, $helper);
        $lead->set(['id' => 'lead-1', 'name' => '+1-555-SECRET', 'assignedUserId' => 'u-old', 'createdById' => 'u-actor', 'modifiedById' => 'u-actor']);
        $lead->setAsFetched();
        $lead->set('assignedUserId', 'u-scrub');
        $notificator->process($lead, Params::create());
        $this->assertArrayHasKey('u-scrub', $savedNotifications);
        $leadData = $savedNotifications['u-scrub']->getData();
        $this->assertNotNull($leadData);
        $this->assertObjectNotHasProperty('relatedName', $leadData, 'Forbidden Lead.phoneNumbers link must scrub relatedName.');
    }

    public function testMeetingAssignmentNotificatorEnforcesActiveReadAclAndScrubsForbiddenNames(): void
    {
        $userDefs = [
            'attributes' => [
                'id' => ['type' => AttributeType::ID],
                'name' => ['type' => AttributeType::VARCHAR],
                'userName' => ['type' => AttributeType::VARCHAR],
                'isActive' => ['type' => AttributeType::BOOL],
                'type' => ['type' => AttributeType::VARCHAR],
            ],
        ];
        $helper = $this->createMock(OrmHelper::class);
        $userEm = $this->createMock(EntityManager::class);
        $makeUser = static function (string $id, string $name, bool $active = true, string $type = User::TYPE_REGULAR) use ($userDefs, $userEm, $helper): User {
            $u = new User(User::ENTITY_TYPE, $userDefs, $userEm, $helper);
            $u->set(['id' => $id, 'name' => $name, 'userName' => $id, 'isActive' => $active, 'type' => $type]);
            $u->setAsFetched();

            return $u;
        };

        $actor = $makeUser('u-actor', 'Meeting Organizer');
        $users = [
            'u-inactive' => $makeUser('u-inactive', 'Inactive', false),
            'u-portal' => $makeUser('u-portal', 'Portal Attendee', true, User::TYPE_PORTAL),
            'u-denied' => $makeUser('u-denied', 'No Meeting Read', true),
            'u-scrub' => $makeUser('u-scrub', 'Name Forbidden', true),
            'u-full' => $makeUser('u-full', 'Full Attendee', true),
        ];

        $savedNotifications = [];

        $vaf = $this->createMock(ValueAccessorFactory::class);
        $vaf->method('create')->willReturn($this->createMock(ValueAccessor::class));
        $notifRepo = $this->createMock(RDBRepository::class);
        $notifRepo->method('getNew')->willReturnCallback(static function () use ($vaf): Notification {
            return new Notification(Notification::ENTITY_TYPE, [
                'attributes' => [
                    'id' => ['type' => AttributeType::ID],
                    'type' => ['type' => AttributeType::VARCHAR],
                    'userId' => ['type' => AttributeType::FOREIGN_ID],
                    'relatedId' => ['type' => AttributeType::FOREIGN_ID],
                    'relatedType' => ['type' => AttributeType::VARCHAR],
                    'relatedParentId' => ['type' => AttributeType::FOREIGN_ID],
                    'relatedParentType' => ['type' => AttributeType::VARCHAR],
                    'actionId' => ['type' => AttributeType::VARCHAR],
                    'data' => ['type' => AttributeType::JSON_OBJECT],
                ],
            ], null, $vaf);
        });
        $userRepo = $this->createMock(RDBRepository::class);
        $userRepo->method('getById')->willReturnCallback(static fn (string $id): ?User => $users[$id] ?? null);

        $em = $this->createMock(EntityManager::class);
        $em->method('getRDBRepositoryByClass')->willReturnCallback(static fn (string $cls): RDBRepository => $cls === User::class ? $userRepo : $notifRepo);
        $em->method('getDefs')->willReturn($this->createMock(Defs::class));
        $em->method('saveEntity')->willReturnCallback(static function (Entity $e) use (&$savedNotifications): void {
            if ($e instanceof Notification) {
                $savedNotifications[$e->getUserId()] = $e;
            }
        });

        $checker = $this->createMock(UserEnabledChecker::class);
        $checker->method('checkAssignment')->willReturn(true);

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('checkScope')->willReturnCallback(static fn (User $u, string $scope): bool => !($u->getId() === 'u-denied' && $scope === Meeting::ENTITY_TYPE));
        $aclManager->method('tryCheck')->willReturnCallback(static fn (User $u, Entity $e): bool => $u->getId() !== 'u-denied');
        $aclManager->method('getScopeForbiddenFieldList')->willReturnCallback(static fn (User $u, string $scope): array => ($u->getId() === 'u-scrub' && $scope === Meeting::ENTITY_TYPE) ? ['name'] : []);
        $aclManager->method('getScopeForbiddenAttributeList')->willReturn([]);
        $aclManager->method('getScopeForbiddenLinkList')->willReturnCallback(static function (User $u, string $scope): array {
            if ($u->getId() === 'u-scrub' && $scope === Lead::ENTITY_TYPE) {
                return ['phoneNumbers'];
            }

            return [];
        });
        $aclManager->method('checkField')->willReturnCallback(static fn (User $u, string $scope, string $field): bool => !($u->getId() === 'u-scrub' && $scope === Meeting::ENTITY_TYPE && $field === 'name'));

        $meta = $this->createMock(Metadata::class);
        $meta->method('get')->willReturnCallback(static fn (mixed $k): mixed => $k === ['scopes', Meeting::ENTITY_TYPE, 'stream'] ? true : null);

        $meeting = $this->getMockBuilder(Meeting::class)
            ->setConstructorArgs([
                Meeting::ENTITY_TYPE,
                [
                    'attributes' => [
                        'id' => ['type' => AttributeType::ID],
                        'name' => ['type' => AttributeType::VARCHAR],
                        'status' => ['type' => AttributeType::VARCHAR],
                        'usersIds' => ['type' => AttributeType::JSON_ARRAY],
                    ],
                ],
            ])
            ->onlyMethods(['getUsers', 'getAssignedUser', 'getCreatedBy', 'getModifiedBy'])
            ->getMock();
        $meeting->set(['id' => 'm-1', 'name' => 'Secret Layoff Sync', 'status' => Meeting::STATUS_PLANNED, 'usersIds' => []]);
        $meeting->setAsFetched();
        $meeting->set('usersIds', ['u-inactive', 'u-portal', 'u-denied', 'u-scrub', 'u-full']);

        $usersField = $this->createMock(\Espo\Core\Field\LinkMultiple::class);
        $usersField->method('getIdList')->willReturn(['u-inactive', 'u-portal', 'u-denied', 'u-scrub', 'u-full']);
        $meeting->method('getUsers')->willReturn($usersField);
        $meeting->method('getAssignedUser')->willReturn(null);
        $meeting->method('getCreatedBy')->willReturn(null);
        $meeting->method('getModifiedBy')->willReturn(null);

        $notificator = new MeetingAssignmentNotificator(
            $this->createMock(DefaultAssignmentNotificator::class),
            $checker,
            $em,
            $actor,
            $meta,
            $aclManager,
            $this->createMock(Config::class),
        );

        $notificator->process($meeting, Params::create());

        $this->assertArrayNotHasKey('u-inactive', $savedNotifications, 'Inactive attendee must NOT receive EventAttendee notification.');
        $this->assertArrayNotHasKey('u-portal', $savedNotifications, '#150 R1 Blocker #1: Portal user must NOT receive EventAttendee notification.');
        $this->assertArrayNotHasKey('u-denied', $savedNotifications, 'Attendee without Meeting READ ACL must NOT receive EventAttendee notification.');
        $this->assertArrayHasKey('u-scrub', $savedNotifications);
        $scrubData = $savedNotifications['u-scrub']->getData();
        $this->assertNotNull($scrubData);
        $this->assertObjectNotHasProperty('entityName', $scrubData, 'Forbidden Meeting.name must scrub entityName in Meeting AssignmentNotificator.');

        $this->assertArrayHasKey('u-full', $savedNotifications);
        $fullData = $savedNotifications['u-full']->getData();
        $this->assertSame('Secret Layoff Sync', $fullData->entityName ?? null);
        $this->assertSame('Meeting Organizer', $fullData->userName ?? null);
    }
}
