<?php

namespace tests\unit\Espo\Tools\Kanban;

use Espo\Core\Acl\Table;
use Espo\Core\AclManager;
use Espo\Core\Api\Request;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\ForbiddenSilent;
use Espo\Core\InjectableFactory;
use Espo\Core\Name\Field;
use Espo\Core\ORM\EntityManager;
use Espo\Core\Record\EntityProvider;
use Espo\Core\Select\SearchParams;
use Espo\Core\Select\Where\Item as WhereItem;
use Espo\Core\Select\Where\Item\Type as WhereType;
use Espo\Core\Utils\Config;
use Espo\Core\Utils\Id\RecordIdGenerator;
use Espo\Core\Utils\Metadata;
use Espo\Entities\KanbanOrder;
use Espo\Entities\Pipeline;
use Espo\Entities\PipelineStage;
use Espo\Entities\User;
use Espo\ORM\CollectionFactory;
use Espo\ORM\Entity;
use Espo\ORM\EntityCollection;
use Espo\ORM\Exceptions\DeadlockException;
use Espo\ORM\Mapper\BaseMapper;
use Espo\ORM\Name\Attribute;
use Espo\ORM\Query\Delete;
use Espo\ORM\Query\Update;
use Espo\ORM\QueryBuilder;
use Espo\ORM\QueryComposer\QueryComposer;
use Espo\ORM\Executor\QueryExecutor;
use Espo\ORM\Repository\RDBRepository;
use Espo\ORM\Repository\RDBSelectBuilder;
use Espo\ORM\SthCollection;
use Espo\ORM\TransactionManager;
use Espo\ORM\Type\AttributeType;
use Espo\Tools\Kanban\Api\PutOrder;
use Espo\Tools\Kanban\Kanban;
use Espo\Tools\Kanban\KanbanService;
use Espo\Tools\Kanban\MetadataProvider as KanbanMetadataProvider;
use Espo\Tools\Kanban\Orderer;
use Espo\Tools\Kanban\OrdererProcessor;
use Espo\Tools\Kanban\Result;
use Espo\Tools\Pipeline\MetadataProvider as PipelineMetadataProvider;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use UnexpectedValueException;

class KanbanHardeningTest extends TestCase
{
    public function testKanbanServiceGetDataRejectsReadForbiddenStatusField(): void
    {
        $user = $this->createUser('user-1');
        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('check')->willReturn(true);
        $aclManager->method('checkField')
            ->with($user, 'Task', 'status', Table::ACTION_READ)
            ->willReturn(false);
        $aclManager->method('getScopeForbiddenFieldList')->willReturn(['status']);
        $aclManager->method('getScopeForbiddenAttributeList')->willReturn(['status']);

        $injectableFactory = $this->createMock(InjectableFactory::class);
        $injectableFactory->expects($this->never())->method('create');

        $service = $this->createKanbanService(
            user: $user,
            aclManager: $aclManager,
            injectableFactory: $injectableFactory,
            metadataMap: [
                'scopes.Task.object' => true,
                'scopes.Task.statusField' => 'status',
            ],
            pipelineEnabled: false,
        );

        $this->expectException(ForbiddenSilent::class);
        $service->getData('Task', SearchParams::create());
    }

    public function testKanbanServiceOrderRejectsReadForbiddenStatusAttribute(): void
    {
        $user = $this->createUser('user-1');
        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('check')->willReturn(true);
        $aclManager->method('checkField')->willReturn(true);
        $aclManager->method('getScopeForbiddenFieldList')->willReturn([]);
        $aclManager->method('getScopeForbiddenAttributeList')
            ->with($user, 'Opportunity', Table::ACTION_READ)
            ->willReturn(['stage']);

        $orderer = $this->createMock(Orderer::class);
        $orderer->expects($this->never())->method('setEntityType');

        $service = $this->createKanbanService(
            user: $user,
            aclManager: $aclManager,
            orderer: $orderer,
            metadataMap: [
                'scopes.Opportunity.object' => true,
                'scopes.Opportunity.statusField' => 'stage',
            ],
            pipelineEnabled: false,
        );

        $this->expectException(ForbiddenSilent::class);
        $service->order('Opportunity', 'Prospecting', ['opp-1']);
    }

    public function testKanbanServiceGetDataRejectsReadForbiddenPipelineStageField(): void
    {
        $user = $this->createUser('user-1');
        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('check')->willReturn(true);
        $aclManager->method('checkField')
            ->with($user, 'Opportunity', Field::PIPELINE_STAGE, Table::ACTION_READ)
            ->willReturn(false);
        $aclManager->method('getScopeForbiddenFieldList')->willReturn([Field::PIPELINE_STAGE]);
        $aclManager->method('getScopeForbiddenAttributeList')->willReturn([Field::PIPELINE_STAGE . 'Id']);
        $aclManager->method('getScopeForbiddenLinkList')->willReturn([]);

        $injectableFactory = $this->createMock(InjectableFactory::class);
        $injectableFactory->expects($this->never())->method('create');

        $service = $this->createKanbanService(
            user: $user,
            aclManager: $aclManager,
            injectableFactory: $injectableFactory,
            metadataMap: [
                'scopes.Opportunity.object' => true,
            ],
            pipelineEnabled: true,
        );

        $this->expectException(ForbiddenSilent::class);
        $service->getData('Opportunity', SearchParams::create());
    }

    public function testKanbanServiceGetDataRejectsReadForbiddenPipelineStageAttribute(): void
    {
        $user = $this->createUser('user-1');
        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('check')->willReturn(true);
        $aclManager->method('checkField')->willReturn(true);
        $aclManager->method('getScopeForbiddenFieldList')->willReturn([]);
        $aclManager->method('getScopeForbiddenAttributeList')
            ->with($user, 'Opportunity', Table::ACTION_READ)
            ->willReturn([Field::PIPELINE_STAGE . 'Id']);
        $aclManager->method('getScopeForbiddenLinkList')->willReturn([]);

        $injectableFactory = $this->createMock(InjectableFactory::class);
        $injectableFactory->expects($this->never())->method('create');

        $service = $this->createKanbanService(
            user: $user,
            aclManager: $aclManager,
            injectableFactory: $injectableFactory,
            metadataMap: [
                'scopes.Opportunity.object' => true,
            ],
            pipelineEnabled: true,
        );

        $this->expectException(ForbiddenSilent::class);
        $service->getData('Opportunity', SearchParams::create());
    }

    public function testKanbanServiceOrderRejectsCrossEntityPipelineStage(): void
    {
        $user = $this->createUser('user-1');
        $aclManager = $this->createAllowAllAclManager();

        $stage = $this->createMock(PipelineStage::class);
        $stage->method('get')
            ->willReturnCallback(fn (string $attr) => $attr === Pipeline::FIELD_ENTITY_TYPE ? 'Lead' : null);

        $entityProvider = $this->createMock(EntityProvider::class);
        $entityProvider->expects($this->once())
            ->method('getByClass')
            ->with(PipelineStage::class, 'stage-lead-1')
            ->willReturn($stage);

        $orderer = $this->createMock(Orderer::class);
        $orderer->expects($this->never())->method('setEntityType');

        $service = $this->createKanbanService(
            user: $user,
            aclManager: $aclManager,
            orderer: $orderer,
            entityProvider: $entityProvider,
            metadataMap: [
                'scopes.Opportunity.object' => true,
            ],
            pipelineEnabled: true,
        );

        $this->expectException(ForbiddenSilent::class);
        $service->order('Opportunity', 'stage-lead-1', ['opp-1']);
    }

    public function testKanbanServiceOrderRejectsCrossEntityPipelineStageViaFallbackPipelineRelation(): void
    {
        $user = $this->createUser('user-1');
        $aclManager = $this->createAllowAllAclManager();

        $pipeline = $this->createMock(Pipeline::class);
        $pipeline->method('get')
            ->willReturnCallback(fn (string $attr) => $attr === Pipeline::FIELD_ENTITY_TYPE ? 'Case' : null);

        $stage = $this->createMock(PipelineStage::class);
        $stage->method('get')->willReturn(null);
        $stage->method('getPipeline')->willReturn($pipeline);

        $entityProvider = $this->createMock(EntityProvider::class);
        $entityProvider->method('getByClass')
            ->with(PipelineStage::class, 'stage-case-1')
            ->willReturn($stage);

        $orderer = $this->createMock(Orderer::class);
        $orderer->expects($this->never())->method('setEntityType');

        $service = $this->createKanbanService(
            user: $user,
            aclManager: $aclManager,
            orderer: $orderer,
            entityProvider: $entityProvider,
            metadataMap: [
                'scopes.Opportunity.object' => true,
            ],
            pipelineEnabled: true,
        );

        $this->expectException(ForbiddenSilent::class);
        $service->order('Opportunity', 'stage-case-1', ['opp-1']);
    }

    public function testKanbanServiceOrderRejectsOrphanedPipelineStage(): void
    {
        $user = $this->createUser('user-1');
        $aclManager = $this->createAllowAllAclManager();

        $stage = $this->createMock(PipelineStage::class);
        $stage->method('get')->willReturn(null);
        $stage->method('getPipeline')->willThrowException(new UnexpectedValueException('No pipeline.'));

        $entityProvider = $this->createMock(EntityProvider::class);
        $entityProvider->method('getByClass')
            ->with(PipelineStage::class, 'stage-orphan')
            ->willReturn($stage);

        $orderer = $this->createMock(Orderer::class);
        $orderer->expects($this->never())->method('setEntityType');

        $service = $this->createKanbanService(
            user: $user,
            aclManager: $aclManager,
            orderer: $orderer,
            entityProvider: $entityProvider,
            metadataMap: [
                'scopes.Opportunity.object' => true,
            ],
            pipelineEnabled: true,
        );

        $this->expectException(ForbiddenSilent::class);
        $service->order('Opportunity', 'stage-orphan', ['opp-1']);
    }

    public function testKanbanServiceOrderAllowsMatchingEntityPipelineStage(): void
    {
        $user = $this->createUser('user-1');
        $aclManager = $this->createAllowAllAclManager();

        $stage = $this->createMock(PipelineStage::class);
        $stage->method('get')
            ->willReturnCallback(fn (string $attr) => $attr === Pipeline::FIELD_ENTITY_TYPE ? 'Opportunity' : null);

        $entityProvider = $this->createMock(EntityProvider::class);
        $entityProvider->expects($this->once())
            ->method('getByClass')
            ->with(PipelineStage::class, 'stage-opp-1')
            ->willReturn($stage);

        $processor = $this->createMock(OrdererProcessor::class);
        $processor->method('setGroup')->willReturnSelf();
        $processor->method('setIsPipeline')->willReturnSelf();
        $processor->method('setUserId')->willReturnSelf();
        $processor->method('setMaxNumber')->willReturnSelf();
        $processor->expects($this->once())->method('order')->with(['opp-1', 'opp-2']);

        $orderer = $this->createMock(Orderer::class);
        $orderer->expects($this->once())
            ->method('setEntityType')
            ->with('Opportunity')
            ->willReturn($processor);

        $service = $this->createKanbanService(
            user: $user,
            aclManager: $aclManager,
            orderer: $orderer,
            entityProvider: $entityProvider,
            metadataMap: [
                'scopes.Opportunity.object' => true,
            ],
            pipelineEnabled: true,
        );

        $service->order('Opportunity', 'stage-opp-1', ['opp-1', 'opp-2']);
    }

    public function testKanbanServiceGetDataRejectsCrossEntityPipeline(): void
    {
        $user = $this->createUser('user-1');
        $aclManager = $this->createAllowAllAclManager();

        $pipeline = $this->createMock(Pipeline::class);
        $pipeline->method('get')
            ->willReturnCallback(fn (string $attr) => $attr === Pipeline::FIELD_ENTITY_TYPE ? 'Lead' : null);
        $pipeline->method('getId')->willReturn('pipe-lead-1');

        $entityProvider = $this->createMock(EntityProvider::class);
        $entityProvider->expects($this->once())
            ->method('getByClass')
            ->with(Pipeline::class, 'pipe-lead-1')
            ->willReturn($pipeline);

        $injectableFactory = $this->createMock(InjectableFactory::class);
        $injectableFactory->expects($this->never())->method('create');

        $service = $this->createKanbanService(
            user: $user,
            aclManager: $aclManager,
            injectableFactory: $injectableFactory,
            entityProvider: $entityProvider,
            metadataMap: [
                'scopes.Opportunity.object' => true,
            ],
            pipelineEnabled: true,
        );

        $where = WhereItem::createBuilder()
            ->setType(WhereType::AND)
            ->setItemList([
                WhereItem::createBuilder()
                    ->setType(WhereType::EQUALS)
                    ->setAttribute(Field::PIPELINE . 'Id')
                    ->setValue('pipe-lead-1')
                    ->build(),
            ])
            ->build();

        $this->expectException(ForbiddenSilent::class);
        $service->getData('Opportunity', SearchParams::create()->withWhere($where));
    }

    public function testKanbanServiceGetDataAllowsMatchingEntityPipeline(): void
    {
        $user = $this->createUser('user-1');
        $aclManager = $this->createAllowAllAclManager();

        $pipeline = $this->createMock(Pipeline::class);
        $pipeline->method('get')
            ->willReturnCallback(fn (string $attr) => $attr === Pipeline::FIELD_ENTITY_TYPE ? 'Opportunity' : null);
        $pipeline->method('getId')->willReturn('pipe-opp-1');

        $entityProvider = $this->createMock(EntityProvider::class);
        $entityProvider->expects($this->once())
            ->method('getByClass')
            ->with(Pipeline::class, 'pipe-opp-1')
            ->willReturn($pipeline);

        $expectedResult = new Result([], 0);
        $kanban = $this->createMock(Kanban::class);
        $kanban->method('setEntityType')->willReturnSelf();
        $kanban->method('setSearchParams')->willReturnSelf();
        $kanban->expects($this->once())->method('setPipelineId')->with('pipe-opp-1')->willReturnSelf();
        $kanban->method('setCountDisabled')->willReturnSelf();
        $kanban->method('setOrderDisabled')->willReturnSelf();
        $kanban->method('setUserId')->willReturnSelf();
        $kanban->method('setMaxOrderNumber')->willReturnSelf();
        $kanban->expects($this->once())->method('getResult')->willReturn($expectedResult);

        $injectableFactory = $this->createMock(InjectableFactory::class);
        $injectableFactory->expects($this->once())
            ->method('create')
            ->with(Kanban::class)
            ->willReturn($kanban);

        $service = $this->createKanbanService(
            user: $user,
            aclManager: $aclManager,
            injectableFactory: $injectableFactory,
            entityProvider: $entityProvider,
            metadataMap: [
                'scopes.Opportunity.object' => true,
            ],
            pipelineEnabled: true,
        );

        $where = WhereItem::createBuilder()
            ->setType(WhereType::AND)
            ->setItemList([
                WhereItem::createBuilder()
                    ->setType(WhereType::EQUALS)
                    ->setAttribute(Field::PIPELINE . 'Id')
                    ->setValue('pipe-opp-1')
                    ->build(),
            ])
            ->build();

        $result = $service->getData('Opportunity', SearchParams::create()->withWhere($where));
        $this->assertSame($expectedResult, $result);
    }

    /**
     * @param array<mixed> $ids
     */
    #[DataProvider('invalidIdsProvider')]
    public function testOrdererProcessorRejectsInvalidIdsBeforeStartingTransaction(array $ids): void
    {
        $pdo = new FakePdo();
        $txManager = $this->createTransactionManager($pdo);
        $harness = $this->createOrdererProcessorHarness($txManager);

        try {
            $harness['processor']
                ->setEntityType('Task')
                ->setGroup('Not Started')
                ->setUserId('user-1')
                ->order($ids);

            $this->fail('Expected BadRequest for invalid IDs.');
        } catch (BadRequest) {
            $this->assertSame(0, $pdo->beginCount);
            $this->assertFalse($txManager->isStarted());
        }
    }

    /**
     * @return array<string, array{0: array<mixed>}>
     */
    public static function invalidIdsProvider(): array
    {
        return [
            'associative map' => [['a' => 'id-1']],
            'sparse keys' => [[0 => 'id-1', 2 => 'id-2']],
            'empty string element' => [['id-1', '']],
            'integer element' => [['id-1', 42]],
            'null element' => [['id-1', null]],
            'nested array element' => [[['id-1']]],
            'boolean element' => [[true]],
        ];
    }

    public function testOrdererProcessorDeduplicatesCapsLocksForUpdateAndCommits(): void
    {
        $pdo = new FakePdo();
        $txManager = $this->createTransactionManager($pdo);

        $existingFirst = $this->createKanbanOrderEntity('ko-existing', 'old-1', 2);
        $harness = $this->createOrdererProcessorHarness(
            txManager: $txManager,
            firstEntity: $existingFirst,
            lockedRows: [$existingFirst],
        );

        // maxNumber = 3 => max surviving items = 4 (order 0..3).
        // Input has duplicates and 6 unique IDs: order must preserve first-seen unique ['id-2', 'id-1', 'id-3', 'id-4'].
        $harness['processor']
            ->setEntityType('Task')
            ->setGroup('Not Started')
            ->setUserId('user-1')
            ->setMaxNumber(3)
            ->order(['id-2', 'id-1', 'id-2', 'id-3', 'id-1', 'id-4', 'id-5', 'id-6']);

        $this->assertSame(1, $pdo->beginCount);
        $this->assertSame(1, $pdo->commitCount);
        $this->assertSame(0, $pdo->rollbackCount);
        $this->assertFalse($txManager->isStarted());

        // Verify User row FOR UPDATE lock happens FIRST inside transaction (serializing empty groups too),
        // followed by KanbanOrder lock query BEFORE deleteQuery1.
        $events = $harness['events'];
        $this->assertGreaterThanOrEqual(7, count($events));
        $this->assertSame('lock_user_for_update', $events[0]['type']);
        $this->assertTrue($events[0]['inTransaction']);
        $this->assertTrue($events[0]['forUpdate']);
        $this->assertSame([Attribute::ID => 'user-1'], $events[0]['where']);

        $this->assertSame('lock_for_update_find', $events[1]['type']);
        $this->assertTrue($events[1]['inTransaction']);
        $this->assertTrue($events[1]['forUpdate']);
        $this->assertSame(Attribute::ID, $events[1]['orderBy']);
        $this->assertTrue($events[1]['drained']);
        $this->assertSame(
            [
                'entityType' => 'Task',
                'userId' => 'user-1',
                'OR' => [
                    'group' => 'Not Started',
                    'entityId' => ['id-2', 'id-1', 'id-3', 'id-4'],
                ],
            ],
            $events[1]['where']
        );

        // Next event is deleteQuery1 with deduplicated + capped IDs.
        $this->assertSame('execute_delete', $events[2]['type']);
        $this->assertSame(['id-2', 'id-1', 'id-3', 'id-4'], $events[2]['where']['entityId']);

        // Next event is findOne with FOR UPDATE for minOrder.
        $this->assertSame('find_one_min_order', $events[3]['type']);
        $this->assertTrue($events[3]['forUpdate']);

        // Next event is pre-update trim deleting rows where order > effectiveMaxNumber - offset (3 - 2 = 1)
        // so ADD:(order, 2) can never overflow SMALLINT.
        $this->assertSame('execute_delete', $events[4]['type']);
        $this->assertSame(1, $events[4]['where']['order>']);

        // Next event is update shifting existing rows by offset = 4 - 2 = 2.
        $this->assertSame('execute_update', $events[5]['type']);
        $this->assertSame(['order:' => 'ADD:(order, 2)'], $events[5]['set']);

        // Next event is massInsert with exactly 4 unique, order-preserved rows (0..3).
        $this->assertSame('mass_insert', $events[6]['type']);
        $this->assertSame(
            [
                ['entityId' => 'id-2', 'order' => 0],
                ['entityId' => 'id-1', 'order' => 1],
                ['entityId' => 'id-3', 'order' => 2],
                ['entityId' => 'id-4', 'order' => 3],
            ],
            $events[6]['rows']
        );

        // Final event is deleteQuery2 trimming order > effectiveMaxNumber (3).
        $this->assertSame('execute_delete', $events[7]['type']);
        $this->assertSame(3, $events[7]['where']['order>']);
    }

    public function testPipelineKanbanRejectsForbiddenPipelineFieldAttributeAndLink(): void
    {
        $cases = [
            'pipeline field forbidden' => [false, ['pipeline'], [], []],
            'pipelineId attribute forbidden' => [true, [], ['pipelineId'], []],
            'pipeline link forbidden' => [true, [], [], ['pipeline']],
        ];

        foreach ($cases as $label => [$checkPipelineField, $forbiddenFields, $forbiddenAttrs, $forbiddenLinks]) {
            $aclManager = $this->createMock(AclManager::class);
            $aclManager->method('check')->with($this->anything(), 'Opportunity', Table::ACTION_READ)->willReturn(true);
            $aclManager->method('checkField')->willReturnCallback(
                static fn (User $u, string $scope, string $field, string $action): bool =>
                    $field === Field::PIPELINE ? $checkPipelineField : true
            );
            $aclManager->method('getScopeForbiddenFieldList')->willReturn($forbiddenFields);
            $aclManager->method('getScopeForbiddenAttributeList')->willReturn($forbiddenAttrs);
            $aclManager->method('getScopeForbiddenLinkList')->willReturn($forbiddenLinks);

            $entityProvider = $this->createMock(EntityProvider::class);
            $entityProvider->expects($this->never())->method('getByClass');

            $orderer = $this->createMock(Orderer::class);
            $orderer->expects($this->never())->method('setEntityType');

            $pipelineMetadata = $this->createMock(PipelineMetadataProvider::class);
            $pipelineMetadata->method('isEnabled')->with('Opportunity')->willReturn(true);

            $metadata = $this->createMock(Metadata::class);
            $metadata->method('get')->willReturnCallback(
                static fn (string|array $key): mixed => $key === ['scopes', 'Opportunity', 'object'] ? true : null
            );

            $user = $this->createMock(User::class);
            $user->method('getId')->willReturn('user-1');
            $user->method('isPortal')->willReturn(false);

            $service = new KanbanService(
                $user,
                $aclManager,
                $this->createMock(InjectableFactory::class),
                $this->createMock(Config::class),
                $metadata,
                $orderer,
                $entityProvider,
                $pipelineMetadata,
            );

            $thrownGetData = false;
            try {
                $service->getData('Opportunity', SearchParams::create());
            } catch (ForbiddenSilent) {
                $thrownGetData = true;
            }
            $this->assertTrue($thrownGetData, "getData must reject ($label) before touching Pipeline.");

            $thrownOrder = false;
            try {
                $service->order('Opportunity', 'stage-1', ['opp-1']);
            } catch (ForbiddenSilent) {
                $thrownOrder = true;
            }
            $this->assertTrue($thrownOrder, "order must reject ($label) before touching PipelineStage.");
        }
    }

    public function testOrdererProcessorCapsHighMaxNumberForSmallintSafetyAndSkipsZeroOffsetUpdate(): void
    {
        // Case A: Config maxNumber = 50000 (> SMALLINT 32767) with positive offset -> capped to 10000 in pre-trim and deleteQuery2.
        $pdo1 = new FakePdo();
        $tx1 = $this->createTransactionManager($pdo1);
        $first1 = $this->createKanbanOrderEntity('ko-1', 'old-1', 0);
        $harness1 = $this->createOrdererProcessorHarness($tx1, firstEntity: $first1);

        $harness1['processor']
            ->setEntityType('Task')
            ->setGroup('Not Started')
            ->setUserId('user-1')
            ->setMaxNumber(50000)
            ->order(['id-1', 'id-2']);

        $events1 = $harness1['events'];
        $this->assertSame('lock_user_for_update', $events1[0]['type']);

        $deleteEvents1 = array_values(array_filter((array) $events1, static fn (array $e): bool => $e['type'] === 'execute_delete'));
        $this->assertCount(3, $deleteEvents1, 'Expected deleteQuery1, pre-update SMALLINT trim, and deleteQuery2.');
        $this->assertSame(9998, $deleteEvents1[1]['where']['order>'], 'Pre-update trim must enforce order <= 10000 - offset (2).');
        $this->assertSame(10000, $deleteEvents1[2]['where']['order>'], 'deleteQuery2 must cap order> to effectiveMaxNumber (10000).');

        // Case B: offset === 0 ($count === $minOrder = 2) -> skips no-op UPDATE and pre-update trim!
        $pdo2 = new FakePdo();
        $tx2 = $this->createTransactionManager($pdo2);
        $first2 = $this->createKanbanOrderEntity('ko-2', 'old-2', 2);
        $harness2 = $this->createOrdererProcessorHarness($tx2, firstEntity: $first2);

        $harness2['processor']
            ->setEntityType('Task')
            ->setGroup('Not Started')
            ->setUserId('user-1')
            ->setMaxNumber(50)
            ->order(['id-1', 'id-2']);

        $events2 = $harness2['events'];
        $updateEvents2 = array_values(array_filter((array) $events2, static fn (array $e): bool => $e['type'] === 'execute_update'));
        $this->assertCount(0, $updateEvents2, 'No-op UPDATE must be skipped when offset === 0.');
    }

    public function testOrdererProcessorRollsBackTransactionOnFailureAndNeverLeaksOpenTx(): void
    {
        $pdo = new FakePdo();
        $txManager = $this->createTransactionManager($pdo);
        $harness = $this->createOrdererProcessorHarness(
            txManager: $txManager,
            massInsertException: new RuntimeException('Simulated massInsert DB failure'),
        );

        try {
            $harness['processor']
                ->setEntityType('Task')
                ->setGroup('Not Started')
                ->setUserId('user-1')
                ->order(['id-1', 'id-2']);

            $this->fail('Expected RuntimeException to propagate.');
        } catch (RuntimeException $e) {
            $this->assertSame('Simulated massInsert DB failure', $e->getMessage());
        }

        $this->assertSame(1, $pdo->beginCount);
        $this->assertSame(0, $pdo->commitCount);
        $this->assertSame(1, $pdo->rollbackCount);
        $this->assertFalse($pdo->inTransaction());
        $this->assertFalse($txManager->isStarted());
    }

    public function testOrdererProcessorRetriesOnDeadlockException(): void
    {
        $pdo = new FakePdo();
        $txManager = $this->createTransactionManager($pdo);

        $attempt = 0;
        $harness = $this->createOrdererProcessorHarness(
            txManager: $txManager,
            massInsertCallback: function () use (&$attempt): void {
                $attempt++;

                if ($attempt === 1) {
                    throw new DeadlockException('Deadlock detected');
                }
            },
        );

        $harness['processor']
            ->setEntityType('Task')
            ->setGroup('Not Started')
            ->setUserId('user-1')
            ->order(['id-1', 'id-2']);

        $this->assertSame(2, $attempt);
        $this->assertSame(2, $pdo->beginCount);
        $this->assertSame(1, $pdo->rollbackCount);
        $this->assertSame(1, $pdo->commitCount);
        $this->assertFalse($txManager->isStarted());
    }

    #[DataProvider('putOrderInvalidIdsProvider')]
    public function testPutOrderRejectsInvalidIdsPayload(mixed $ids): void
    {
        $service = $this->createMock(KanbanService::class);
        $service->expects($this->never())->method('order');

        $request = $this->createMock(Request::class);
        $request->method('getParsedBody')->willReturn((object) [
            'entityType' => 'Task',
            'group' => 'Not Started',
            'ids' => $ids,
        ]);

        $action = new PutOrder($service);

        $this->expectException(BadRequest::class);
        $action->process($request);
    }

    /**
     * @return array<string, array{0: mixed}>
     */
    public static function putOrderInvalidIdsProvider(): array
    {
        return [
            'null' => [null],
            'string' => ['id-1'],
            'associative array' => [['k' => 'id-1']],
            'sparse keys' => [[1 => 'id-1']],
            'empty string element' => [['id-1', '']],
            'int element' => [['id-1', 123]],
            'bool element' => [[false]],
            'object element' => [[(object) ['id' => 'id-1']]],
            'nested array element' => [[['id-1']]],
        ];
    }

    public function testPutOrderAcceptsValidNonEmptyStringListIncludingZeroString(): void
    {
        $service = $this->createMock(KanbanService::class);
        $service->expects($this->once())
            ->method('order')
            ->with('Task', 'Not Started', ['0', 'id-1', 'id-2']);

        $request = $this->createMock(Request::class);
        $request->method('getParsedBody')->willReturn((object) [
            'entityType' => 'Task',
            'group' => 'Not Started',
            'ids' => ['0', 'id-1', 'id-2'],
        ]);

        $action = new PutOrder($service);
        $response = $action->process($request);

        $this->assertSame('true', (string) $response->getBody());
    }

    private function createUser(string $id, bool $isPortal = false): User
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn($id);
        $user->method('isPortal')->willReturn($isPortal);

        return $user;
    }

    private function createAllowAllAclManager(): AclManager
    {
        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('check')->willReturn(true);
        $aclManager->method('checkField')->willReturn(true);
        $aclManager->method('getScopeForbiddenFieldList')->willReturn([]);
        $aclManager->method('getScopeForbiddenAttributeList')->willReturn([]);
        $aclManager->method('getScopeForbiddenLinkList')->willReturn([]);

        return $aclManager;
    }

    /**
     * @param array<string, mixed> $metadataMap
     */
    private function createKanbanService(
        User $user,
        AclManager $aclManager,
        ?InjectableFactory $injectableFactory = null,
        ?Orderer $orderer = null,
        ?EntityProvider $entityProvider = null,
        array $metadataMap = [],
        bool $pipelineEnabled = false,
    ): KanbanService {
        $config = $this->createMock(Config::class);
        $config->method('get')->willReturn(50);

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')->willReturnCallback(
            function (string|array $key) use ($metadataMap): mixed {
                $dotKey = is_array($key) ? implode('.', $key) : $key;

                return $metadataMap[$dotKey] ?? null;
            }
        );

        $pipelineMetadata = $this->createMock(PipelineMetadataProvider::class);
        $pipelineMetadata->method('isEnabled')->willReturn($pipelineEnabled);

        return new KanbanService(
            user: $user,
            aclManager: $aclManager,
            injectableFactory: $injectableFactory ?? $this->createMock(InjectableFactory::class),
            config: $config,
            metadata: $metadata,
            orderer: $orderer ?? $this->createMock(Orderer::class),
            entityProvider: $entityProvider ?? $this->createMock(EntityProvider::class),
            pipelineMetadata: $pipelineMetadata,
        );
    }

    private function createTransactionManager(FakePdo $pdo): TransactionManager
    {
        $composer = $this->createMock(QueryComposer::class);
        $composer->method('composeCreateSavepoint')->willReturn('SAVEPOINT sp');
        $composer->method('composeReleaseSavepoint')->willReturn('RELEASE SAVEPOINT sp');
        $composer->method('composeRollbackToSavepoint')->willReturn('ROLLBACK TO SAVEPOINT sp');

        return new TransactionManager($pdo, $composer);
    }

    private function createKanbanOrderEntity(string $id, string $entityId, int $order): KanbanOrder
    {
        $defs = [
            'attributes' => [
                'id' => ['type' => AttributeType::ID],
                'entityId' => ['type' => AttributeType::FOREIGN_ID],
                'entityType' => ['type' => AttributeType::VARCHAR],
                'group' => ['type' => AttributeType::VARCHAR],
                'userId' => ['type' => AttributeType::FOREIGN_ID],
                'order' => ['type' => AttributeType::INT],
            ],
        ];

        $entity = new KanbanOrder(KanbanOrder::ENTITY_TYPE, $defs);
        $entity->set([
            'id' => $id,
            'entityId' => $entityId,
            'order' => $order,
        ]);

        return $entity;
    }

    /**
     * @param list<KanbanOrder> $lockedRows
     * @return array{processor: OrdererProcessor, events: \ArrayObject<int, array<string, mixed>>}
     */
    private function createOrdererProcessorHarness(
        TransactionManager $txManager,
        ?KanbanOrder $firstEntity = null,
        array $lockedRows = [],
        ?\Throwable $massInsertException = null,
        ?\Closure $massInsertCallback = null,
    ): array {
        /** @var \ArrayObject<int, array<string, mixed>> $events */
        $events = new \ArrayObject();

        $queryBuilder = new QueryBuilder();

        $queryExecutor = $this->createMock(QueryExecutor::class);
        $queryExecutor->method('execute')->willReturnCallback(
            function (object $query) use ($events, $txManager): \PDOStatement {
                if ($query instanceof Delete) {
                    $raw = $query->getRaw();
                    $events->append([
                        'type' => 'execute_delete',
                        'inTransaction' => $txManager->isStarted(),
                        'where' => $raw['whereClause'] ?? [],
                    ]);
                } elseif ($query instanceof Update) {
                    $raw = $query->getRaw();
                    $events->append([
                        'type' => 'execute_update',
                        'inTransaction' => $txManager->isStarted(),
                        'where' => $raw['whereClause'] ?? [],
                        'set' => $raw['set'] ?? [],
                    ]);
                }

                return $this->createMock(\PDOStatement::class);
            }
        );

        $mapper = $this->createMock(BaseMapper::class);
        $mapper->method('massInsert')->willReturnCallback(
            function (EntityCollection $collection) use ($events, $txManager, $massInsertException, $massInsertCallback): void {
                if ($massInsertCallback !== null) {
                    $massInsertCallback();
                }

                if ($massInsertException !== null) {
                    throw $massInsertException;
                }

                $rows = [];

                foreach ($collection as $item) {
                    $rows[] = [
                        'entityId' => $item->get('entityId'),
                        'order' => $item->get('order'),
                    ];
                }

                $events->append([
                    'type' => 'mass_insert',
                    'inTransaction' => $txManager->isStarted(),
                    'rows' => $rows,
                ]);
            }
        );

        $collectionFactory = $this->createMock(CollectionFactory::class);
        $collectionFactory->method('create')
            ->with(KanbanOrder::ENTITY_TYPE)
            ->willReturnCallback(fn () => new EntityCollection([], KanbanOrder::ENTITY_TYPE));

        $repository = $this->createMock(RDBRepository::class);
        $repository->method('select')->willReturnCallback(
            function (array $select) use ($events, $txManager, $firstEntity, $lockedRows): RDBSelectBuilder {
                $state = (object) [
                    'select' => $select,
                    'where' => null,
                    'orderBy' => null,
                    'forUpdate' => false,
                ];

                $builder = $this->createMock(RDBSelectBuilder::class);
                $builder->method('where')->willReturnCallback(
                    function (array $where) use ($state, $builder): RDBSelectBuilder {
                        $state->where = $where;

                        return $builder;
                    }
                );
                $builder->method('order')->willReturnCallback(
                    function (string $orderBy) use ($state, $builder): RDBSelectBuilder {
                        $state->orderBy = $orderBy;

                        return $builder;
                    }
                );
                $builder->method('forUpdate')->willReturnCallback(
                    function () use ($state, $builder): RDBSelectBuilder {
                        $state->forUpdate = true;

                        return $builder;
                    }
                );
                $builder->method('find')->willReturnCallback(
                    function () use ($state, $events, $txManager, $lockedRows): SthCollection {
                        $idx = count($events);
                        $events->append([
                            'type' => 'lock_for_update_find',
                            'inTransaction' => $txManager->isStarted(),
                            'forUpdate' => $state->forUpdate,
                            'orderBy' => $state->orderBy,
                            'where' => $state->where,
                            'drained' => false,
                        ]);

                        $sth = $this->createMock(SthCollection::class);
                        $sth->method('getIterator')->willReturnCallback(
                            function () use ($events, $idx, $lockedRows): \Generator {
                                $record = $events[$idx];
                                $record['drained'] = true;
                                $events[$idx] = $record;

                                foreach ($lockedRows as $row) {
                                    yield $row;
                                }
                            }
                        );

                        return $sth;
                    }
                );
                $builder->method('findOne')->willReturnCallback(
                    function () use ($state, $events, $txManager, $firstEntity): ?Entity {
                        $events->append([
                            'type' => 'find_one_min_order',
                            'inTransaction' => $txManager->isStarted(),
                            'forUpdate' => $state->forUpdate,
                            'orderBy' => $state->orderBy,
                            'where' => $state->where,
                        ]);

                        return $firstEntity;
                    }
                );

                return $builder;
            }
        );

        $userRepository = $this->createMock(RDBRepository::class);
        $userRepository->method('select')->willReturnCallback(
            function (array $select) use ($events, $txManager): RDBSelectBuilder {
                $state = (object) [
                    'select' => $select,
                    'where' => null,
                    'forUpdate' => false,
                ];

                $builder = $this->createMock(RDBSelectBuilder::class);
                $builder->method('where')->willReturnCallback(
                    function (array $where) use ($state, $builder): RDBSelectBuilder {
                        $state->where = $where;

                        return $builder;
                    }
                );
                $builder->method('forUpdate')->willReturnCallback(
                    function () use ($state, $builder): RDBSelectBuilder {
                        $state->forUpdate = true;

                        return $builder;
                    }
                );
                $builder->method('findOne')->willReturnCallback(
                    function () use ($state, $events, $txManager): ?Entity {
                        $events->append([
                            'type' => 'lock_user_for_update',
                            'inTransaction' => $txManager->isStarted(),
                            'forUpdate' => $state->forUpdate,
                            'where' => $state->where,
                        ]);

                        return $this->createMock(User::class);
                    }
                );

                return $builder;
            }
        );

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getTransactionManager')->willReturn($txManager);
        $entityManager->method('getQueryBuilder')->willReturn($queryBuilder);
        $entityManager->method('getQueryExecutor')->willReturn($queryExecutor);
        $entityManager->method('getRDBRepository')->willReturnMap([
            [KanbanOrder::ENTITY_TYPE, $repository],
            [User::ENTITY_TYPE, $userRepository],
        ]);
        $entityManager->method('getCollectionFactory')->willReturn($collectionFactory);
        $entityManager->method('getMapper')->willReturn($mapper);
        $entityManager->method('getNewEntity')
            ->with(KanbanOrder::ENTITY_TYPE)
            ->willReturnCallback(fn () => $this->createKanbanOrderEntity('', '', 0));

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')->willReturnCallback(
            function (string|array $key): mixed {
                $dotKey = is_array($key) ? implode('.', $key) : $key;

                return match ($dotKey) {
                    'scopes.Task.object' => true,
                    'scopes.Task.kanbanOrderDisabled' => false,
                    default => null,
                };
            }
        );

        $idCounter = 0;
        $idGenerator = $this->createMock(RecordIdGenerator::class);
        $idGenerator->method('generate')->willReturnCallback(function () use (&$idCounter): string {
            $idCounter++;

            return 'gen-' . $idCounter;
        });

        $metadataProvider = $this->createMock(KanbanMetadataProvider::class);
        $metadataProvider->method('getStatusField')->with('Task')->willReturn('status');
        $metadataProvider->method('getStatusList')->with('Task')->willReturn(['Not Started', 'Started', 'Completed']);

        $processor = new OrdererProcessor(
            entityManager: $entityManager,
            metadata: $metadata,
            idGenerator: $idGenerator,
            metadataProvider: $metadataProvider,
        );

        return [
            'processor' => $processor,
            'events' => $events,
        ];
    }
}

class FakePdo extends PDO
{
    public int $beginCount = 0;
    public int $commitCount = 0;
    public int $rollbackCount = 0;
    private bool $inTx = false;

    public function __construct()
    {
        // Bypass parent PDO connection constructor for pure unit testing.
    }

    public function beginTransaction(): bool
    {
        $this->beginCount++;
        $this->inTx = true;

        return true;
    }

    public function commit(): bool
    {
        $this->commitCount++;
        $this->inTx = false;

        return true;
    }

    public function rollBack(): bool
    {
        $this->rollbackCount++;
        $this->inTx = false;

        return true;
    }

    public function inTransaction(): bool
    {
        return $this->inTx;
    }

    public function exec(string $statement): int|false
    {
        return 0;
    }
}
