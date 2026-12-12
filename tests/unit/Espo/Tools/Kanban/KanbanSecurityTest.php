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

namespace tests\unit\Espo\Tools\Kanban;

use Closure;
use Espo\Core\Acl\Exceptions\NotImplemented;
use Espo\Core\Acl\Table;
use Espo\Core\AclManager;
use Espo\Core\Api\Request;
use Espo\Core\Api\Route\ContentType;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\ForbiddenSilent;
use Espo\Core\Exceptions\NotFound;
use Espo\Core\FieldProcessing\ListLoadProcessor;
use Espo\Core\InjectableFactory;
use Espo\Core\ORM\EntityManager;
use Espo\Core\Record\Collection;
use Espo\Core\Record\EntityProvider;
use Espo\Core\Record\SearchParamsFetcher;
use Espo\Core\Record\Select\ApplierClassNameListProvider;
use Espo\Core\Record\Service as RecordService;
use Espo\Core\Record\ServiceContainer as RecordServiceContainer;
use Espo\Core\Select\SearchParams;
use Espo\Core\Select\SelectBuilder;
use Espo\Core\Select\SelectBuilderFactory;
use Espo\Core\Select\Where\Item as WhereItem;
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
use Espo\ORM\Mapper\BaseMapper;
use Espo\ORM\Query\Delete;
use Espo\ORM\Query\DeleteBuilder;
use Espo\ORM\Query\Select;
use Espo\ORM\Query\SelectBuilder as OrmSelectBuilder;
use Espo\ORM\Query\Update;
use Espo\ORM\Query\UpdateBuilder;
use Espo\ORM\QueryComposer\QueryComposer;
use Espo\ORM\QueryBuilder;
use Espo\ORM\Repository\RDBRepository;
use Espo\ORM\Repository\RDBSelectBuilder;
use Espo\ORM\Executor\QueryExecutor;
use Espo\ORM\TransactionManager;
use Espo\Tools\Kanban\Api\GetData;
use Espo\Tools\Kanban\Api\PutOrder;
use Espo\Tools\Kanban\Kanban;
use Espo\Tools\Kanban\KanbanService;
use Espo\Tools\Kanban\MetadataProvider;
use Espo\Tools\Kanban\Orderer;
use Espo\Tools\Kanban\OrdererProcessor;
use Espo\Tools\Kanban\Result;
use Espo\Tools\Pipeline\Data\PipelineData;
use Espo\Tools\Pipeline\Data\StageData;
use Espo\Tools\Pipeline\MetadataProvider as PipelineMetadataProvider;
use Espo\Tools\Pipeline\PipelineDataProvider;
use PDO;
use PDOStatement;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use stdClass;

class KanbanSecurityTest extends TestCase
{
    private function createUserMock(string $id = 'user1', bool $isPortal = false): User&MockObject
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn($id);
        $user->method('isPortal')->willReturn($isPortal);

        return $user;
    }

    /**
     * @param array<string, mixed> $map
     */
    private function createMetadataMock(array $map): Metadata&MockObject
    {
        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')->willReturnCallback(
            static function ($key, $default = null) use ($map): mixed {
                $normalized = is_array($key) ? implode('.', $key) : (string) $key;

                return array_key_exists($normalized, $map) ? $map[$normalized] : $default;
            }
        );

        return $metadata;
    }

    /**
     * @param array{
     *     user?: User&MockObject,
     *     aclManager?: AclManager&MockObject,
     *     injectableFactory?: InjectableFactory&MockObject,
     *     config?: Config&MockObject,
     *     metadata?: Metadata&MockObject,
     *     orderer?: Orderer&MockObject,
     *     entityProvider?: EntityProvider&MockObject,
     *     pipelineMetadata?: PipelineMetadataProvider&MockObject,
     * } $deps
     */
    private function createKanbanService(array $deps = []): KanbanService
    {
        $user = $deps['user'] ?? $this->createUserMock();
        $aclManager = $deps['aclManager'] ?? $this->createMock(AclManager::class);
        $injectableFactory = $deps['injectableFactory'] ?? $this->createMock(InjectableFactory::class);
        $config = $deps['config'] ?? $this->createMock(Config::class);
        $metadata = $deps['metadata'] ?? $this->createMetadataMock([]);
        $orderer = $deps['orderer'] ?? $this->createMock(Orderer::class);
        $entityProvider = $deps['entityProvider'] ?? $this->createMock(EntityProvider::class);
        $pipelineMetadata = $deps['pipelineMetadata'] ?? $this->createMock(PipelineMetadataProvider::class);

        return new KanbanService(
            user: $user,
            aclManager: $aclManager,
            injectableFactory: $injectableFactory,
            config: $config,
            metadata: $metadata,
            orderer: $orderer,
            entityProvider: $entityProvider,
            pipelineMetadata: $pipelineMetadata,
        );
    }

    private function createPermissiveAclManager(): AclManager&MockObject
    {
        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('tryCheck')->willReturn(true);
        $aclManager->method('check')->willReturn(true);
        $aclManager->method('checkField')->willReturn(true);
        $aclManager->method('getScopeForbiddenFieldList')->willReturn([]);
        $aclManager->method('getScopeForbiddenAttributeList')->willReturn([]);
        $aclManager->method('getScopeForbiddenLinkList')->willReturn([]);

        return $aclManager;
    }

    private function createPipelineWhereSearchParams(string $pipelineId): SearchParams
    {
        return SearchParams::create()->withWhere(
            WhereItem::fromRaw([
                'type' => 'and',
                'value' => [
                    [
                        'type' => 'equals',
                        'attribute' => 'pipelineId',
                        'value' => $pipelineId,
                    ],
                ],
            ])
        );
    }

    // -------------------------------------------------------------------------
    // 1. Field-level READ ACL bypass on statusField & pipelineStage / pipeline
    // -------------------------------------------------------------------------

    public function testGetDataBlocksWhenStatusFieldReadForbiddenByCheckField(): void
    {
        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('tryCheck')->willReturn(true);
        $aclManager->method('check')->willReturn(true);
        $aclManager->method('getScopeForbiddenFieldList')->willReturn([]);
        $aclManager->method('getScopeForbiddenAttributeList')->willReturn([]);
        $aclManager->method('getScopeForbiddenLinkList')->willReturn([]);
        $aclManager
            ->expects($this->atLeastOnce())
            ->method('checkField')
            ->with($this->anything(), 'Opportunity', 'stage', Table::ACTION_READ)
            ->willReturn(false);

        $injectableFactory = $this->createMock(InjectableFactory::class);
        $injectableFactory->expects($this->never())->method('create');

        $metadata = $this->createMetadataMock([
            'scopes.Opportunity.object' => true,
            'scopes.Opportunity.statusField' => 'stage',
        ]);

        $pipelineMetadata = $this->createMock(PipelineMetadataProvider::class);
        $pipelineMetadata->method('isEnabled')->with('Opportunity')->willReturn(false);

        $service = $this->createKanbanService([
            'aclManager' => $aclManager,
            'injectableFactory' => $injectableFactory,
            'metadata' => $metadata,
            'pipelineMetadata' => $pipelineMetadata,
        ]);

        $this->expectException(ForbiddenSilent::class);
        $service->getData('Opportunity', SearchParams::create());
    }

    public function testGetDataBlocksWhenStatusFieldInForbiddenFieldList(): void
    {
        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('tryCheck')->willReturn(true);
        $aclManager->method('check')->willReturn(true);
        $aclManager->method('checkField')->willReturn(true);
        $aclManager->method('getScopeForbiddenFieldList')->willReturn(['stage']);
        $aclManager->method('getScopeForbiddenAttributeList')->willReturn([]);
        $aclManager->method('getScopeForbiddenLinkList')->willReturn([]);

        $injectableFactory = $this->createMock(InjectableFactory::class);
        $injectableFactory->expects($this->never())->method('create');

        $metadata = $this->createMetadataMock([
            'scopes.Opportunity.object' => true,
            'scopes.Opportunity.statusField' => 'stage',
        ]);

        $pipelineMetadata = $this->createMock(PipelineMetadataProvider::class);
        $pipelineMetadata->method('isEnabled')->with('Opportunity')->willReturn(false);

        $service = $this->createKanbanService([
            'aclManager' => $aclManager,
            'injectableFactory' => $injectableFactory,
            'metadata' => $metadata,
            'pipelineMetadata' => $pipelineMetadata,
        ]);

        $this->expectException(ForbiddenSilent::class);
        $service->getData('Opportunity', SearchParams::create());
    }

    public function testGetDataBlocksWhenStatusFieldInForbiddenAttributeList(): void
    {
        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('tryCheck')->willReturn(true);
        $aclManager->method('check')->willReturn(true);
        $aclManager->method('checkField')->willReturn(true);
        $aclManager->method('getScopeForbiddenFieldList')->willReturn([]);
        $aclManager->method('getScopeForbiddenAttributeList')->willReturn(['stage']);
        $aclManager->method('getScopeForbiddenLinkList')->willReturn([]);

        $injectableFactory = $this->createMock(InjectableFactory::class);
        $injectableFactory->expects($this->never())->method('create');

        $metadata = $this->createMetadataMock([
            'scopes.Opportunity.object' => true,
            'scopes.Opportunity.statusField' => 'stage',
        ]);

        $pipelineMetadata = $this->createMock(PipelineMetadataProvider::class);
        $pipelineMetadata->method('isEnabled')->with('Opportunity')->willReturn(false);

        $service = $this->createKanbanService([
            'aclManager' => $aclManager,
            'injectableFactory' => $injectableFactory,
            'metadata' => $metadata,
            'pipelineMetadata' => $pipelineMetadata,
        ]);

        $this->expectException(ForbiddenSilent::class);
        $service->getData('Opportunity', SearchParams::create());
    }

    public function testOrderBlocksWhenStatusFieldReadForbidden(): void
    {
        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('tryCheck')->willReturn(true);
        $aclManager->method('check')->willReturn(true);
        $aclManager->method('checkField')->willReturn(false);
        $aclManager->method('getScopeForbiddenFieldList')->willReturn(['status']);
        $aclManager->method('getScopeForbiddenAttributeList')->willReturn(['status']);
        $aclManager->method('getScopeForbiddenLinkList')->willReturn([]);

        $orderer = $this->createMock(Orderer::class);
        $orderer->expects($this->never())->method('setEntityType');

        $metadata = $this->createMetadataMock([
            'scopes.Lead.object' => true,
            'scopes.Lead.statusField' => 'status',
        ]);

        $pipelineMetadata = $this->createMock(PipelineMetadataProvider::class);
        $pipelineMetadata->method('isEnabled')->with('Lead')->willReturn(false);

        $service = $this->createKanbanService([
            'aclManager' => $aclManager,
            'metadata' => $metadata,
            'orderer' => $orderer,
            'pipelineMetadata' => $pipelineMetadata,
        ]);

        $this->expectException(ForbiddenSilent::class);
        $service->order('Lead', 'New', ['lead1']);
    }

    public function testGetDataBlocksWhenStatusFieldMissingOnNonPipelineEntity(): void
    {
        $aclManager = $this->createPermissiveAclManager();

        $injectableFactory = $this->createMock(InjectableFactory::class);
        $injectableFactory->expects($this->never())->method('create');

        $metadata = $this->createMetadataMock([
            'scopes.Account.object' => true,
        ]);

        $pipelineMetadata = $this->createMock(PipelineMetadataProvider::class);
        $pipelineMetadata->method('isEnabled')->with('Account')->willReturn(false);

        $service = $this->createKanbanService([
            'aclManager' => $aclManager,
            'injectableFactory' => $injectableFactory,
            'metadata' => $metadata,
            'pipelineMetadata' => $pipelineMetadata,
        ]);

        $this->expectException(ForbiddenSilent::class);
        $service->getData('Account', SearchParams::create());
    }

    public function testGetDataBlocksWhenPipelineStageFieldReadForbidden(): void
    {
        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('tryCheck')->willReturn(true);
        $aclManager->method('check')->willReturn(true);
        $aclManager->method('getScopeForbiddenFieldList')->willReturn([]);
        $aclManager->method('getScopeForbiddenAttributeList')->willReturn([]);
        $aclManager->method('getScopeForbiddenLinkList')->willReturn([]);
        $aclManager->method('checkField')->willReturnCallback(
            static fn (User $user, string $scope, string $field): bool => $field !== 'pipelineStage'
        );

        $entityProvider = $this->createMock(EntityProvider::class);
        $entityProvider->expects($this->never())->method('getByClass');

        $injectableFactory = $this->createMock(InjectableFactory::class);
        $injectableFactory->expects($this->never())->method('create');

        $metadata = $this->createMetadataMock([
            'scopes.Opportunity.object' => true,
            'scopes.Opportunity.statusField' => 'stage',
        ]);

        $pipelineMetadata = $this->createMock(PipelineMetadataProvider::class);
        $pipelineMetadata->method('isEnabled')->with('Opportunity')->willReturn(true);

        $service = $this->createKanbanService([
            'aclManager' => $aclManager,
            'injectableFactory' => $injectableFactory,
            'metadata' => $metadata,
            'entityProvider' => $entityProvider,
            'pipelineMetadata' => $pipelineMetadata,
        ]);

        $this->expectException(ForbiddenSilent::class);
        $service->getData('Opportunity', $this->createPipelineWhereSearchParams('pipe1'));
    }

    public function testGetDataBlocksWhenPipelineStageIdAttributeForbidden(): void
    {
        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('tryCheck')->willReturn(true);
        $aclManager->method('check')->willReturn(true);
        $aclManager->method('checkField')->willReturn(true);
        $aclManager->method('getScopeForbiddenFieldList')->willReturn([]);
        $aclManager->method('getScopeForbiddenAttributeList')->willReturn(['pipelineStageId']);
        $aclManager->method('getScopeForbiddenLinkList')->willReturn([]);

        $injectableFactory = $this->createMock(InjectableFactory::class);
        $injectableFactory->expects($this->never())->method('create');

        $metadata = $this->createMetadataMock([
            'scopes.Opportunity.object' => true,
            'scopes.Opportunity.statusField' => 'stage',
        ]);

        $pipelineMetadata = $this->createMock(PipelineMetadataProvider::class);
        $pipelineMetadata->method('isEnabled')->with('Opportunity')->willReturn(true);

        $service = $this->createKanbanService([
            'aclManager' => $aclManager,
            'injectableFactory' => $injectableFactory,
            'metadata' => $metadata,
            'pipelineMetadata' => $pipelineMetadata,
        ]);

        $this->expectException(ForbiddenSilent::class);
        $service->getData('Opportunity', $this->createPipelineWhereSearchParams('pipe1'));
    }

    public function testGetDataBlocksWhenPipelineFieldReadForbidden(): void
    {
        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('tryCheck')->willReturn(true);
        $aclManager->method('check')->willReturn(true);
        $aclManager->method('getScopeForbiddenFieldList')->willReturn([]);
        $aclManager->method('getScopeForbiddenAttributeList')->willReturn([]);
        $aclManager->method('getScopeForbiddenLinkList')->willReturn([]);
        $aclManager->method('checkField')->willReturnCallback(
            static fn (User $user, string $scope, string $field): bool => $field !== 'pipeline'
        );

        $entityProvider = $this->createMock(EntityProvider::class);
        $entityProvider->expects($this->never())->method('getByClass');

        $metadata = $this->createMetadataMock([
            'scopes.Opportunity.object' => true,
            'scopes.Opportunity.statusField' => 'stage',
        ]);

        $pipelineMetadata = $this->createMock(PipelineMetadataProvider::class);
        $pipelineMetadata->method('isEnabled')->with('Opportunity')->willReturn(true);

        $service = $this->createKanbanService([
            'aclManager' => $aclManager,
            'metadata' => $metadata,
            'entityProvider' => $entityProvider,
            'pipelineMetadata' => $pipelineMetadata,
        ]);

        $this->expectException(ForbiddenSilent::class);
        $service->getData('Opportunity', $this->createPipelineWhereSearchParams('pipe1'));
    }

    // -------------------------------------------------------------------------
    // 2. Scope tryCheck vs uncaught NotImplemented
    // -------------------------------------------------------------------------

    public function testProcessAccessCheckUsesTryCheckInsteadOfUncaughtNotImplemented(): void
    {
        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('check')->willThrowException(new NotImplemented("No read checker."));
        $aclManager
            ->expects($this->once())
            ->method('tryCheck')
            ->with($this->anything(), 'CustomEntity', Table::ACTION_READ)
            ->willReturn(false);

        $metadata = $this->createMetadataMock([
            'scopes.CustomEntity.object' => true,
            'scopes.CustomEntity.statusField' => 'status',
        ]);

        $service = $this->createKanbanService([
            'aclManager' => $aclManager,
            'metadata' => $metadata,
        ]);

        $this->expectException(ForbiddenSilent::class);
        $service->getData('CustomEntity', SearchParams::create());
    }

    // -------------------------------------------------------------------------
    // 3. Cross-entity Pipeline / PipelineStage mismatch
    // -------------------------------------------------------------------------

    public function testGetDataRejectsCrossEntityPipeline(): void
    {
        $aclManager = $this->createPermissiveAclManager();

        $casePipeline = $this->createMock(Pipeline::class);
        $casePipeline->method('getId')->willReturn('casePipe1');
        $casePipeline->method('get')->willReturnCallback(
            static fn (string $attr): mixed => match ($attr) {
                Pipeline::FIELD_ENTITY_TYPE => 'Case',
                Pipeline::FIELD_STATUS => Pipeline::STATUS_ACTIVE,
                default => null,
            }
        );
        $casePipeline->method('getTargetEntityType')->willReturn('Case');

        $entityProvider = $this->createMock(EntityProvider::class);
        $entityProvider
            ->expects($this->once())
            ->method('getByClass')
            ->with(Pipeline::class, 'casePipe1')
            ->willReturn($casePipeline);

        $injectableFactory = $this->createMock(InjectableFactory::class);
        $injectableFactory->expects($this->never())->method('create');

        $metadata = $this->createMetadataMock([
            'scopes.Opportunity.object' => true,
            'scopes.Opportunity.statusField' => 'stage',
        ]);

        $pipelineMetadata = $this->createMock(PipelineMetadataProvider::class);
        $pipelineMetadata->method('isEnabled')->with('Opportunity')->willReturn(true);

        $service = $this->createKanbanService([
            'aclManager' => $aclManager,
            'injectableFactory' => $injectableFactory,
            'metadata' => $metadata,
            'entityProvider' => $entityProvider,
            'pipelineMetadata' => $pipelineMetadata,
        ]);

        $this->expectException(ForbiddenSilent::class);
        $service->getData('Opportunity', $this->createPipelineWhereSearchParams('casePipe1'));
    }

    public function testOrderRejectsCrossEntityPipelineStage(): void
    {
        $aclManager = $this->createPermissiveAclManager();

        $caseStage = $this->createMock(PipelineStage::class);
        $caseStage->method('getId')->willReturn('caseStage1');
        $caseStage->method('get')->willReturnCallback(
            static fn (string $attr): mixed => match ($attr) {
                PipelineStage::ATTR_PIPELINE_ID => 'casePipe1',
                PipelineStage::FIELD_MAPPED_STATUS => 'New',
                default => null,
            }
        );

        $casePipeline = $this->createMock(Pipeline::class);
        $casePipeline->method('getId')->willReturn('casePipe1');
        $casePipeline->method('get')->willReturnCallback(
            static fn (string $attr): mixed => match ($attr) {
                Pipeline::FIELD_ENTITY_TYPE => 'Case',
                Pipeline::FIELD_STATUS => Pipeline::STATUS_ACTIVE,
                default => null,
            }
        );
        $casePipeline->method('getTargetEntityType')->willReturn('Case');

        $entityProvider = $this->createMock(EntityProvider::class);
        $entityProvider->method('getByClass')->willReturnCallback(
            static fn (string $class, string $id): Entity => match ([$class, $id]) {
                [PipelineStage::class, 'caseStage1'] => $caseStage,
                [Pipeline::class, 'casePipe1'] => $casePipeline,
                default => throw new \RuntimeException("Unexpected getByClass($class, $id)"),
            }
        );

        $orderer = $this->createMock(Orderer::class);
        $orderer->expects($this->never())->method('setEntityType');

        $metadata = $this->createMetadataMock([
            'scopes.Opportunity.object' => true,
            'scopes.Opportunity.statusField' => 'stage',
        ]);

        $pipelineMetadata = $this->createMock(PipelineMetadataProvider::class);
        $pipelineMetadata->method('isEnabled')->with('Opportunity')->willReturn(true);

        $service = $this->createKanbanService([
            'aclManager' => $aclManager,
            'metadata' => $metadata,
            'orderer' => $orderer,
            'entityProvider' => $entityProvider,
            'pipelineMetadata' => $pipelineMetadata,
        ]);

        $this->expectException(ForbiddenSilent::class);
        $service->order('Opportunity', 'caseStage1', ['opp1']);
    }

    public function testOrderRejectsOrphanedPipelineStageWithoutPipelineId(): void
    {
        $aclManager = $this->createPermissiveAclManager();

        $orphanStage = $this->createMock(PipelineStage::class);
        $orphanStage->method('getId')->willReturn('orphanStage1');
        $orphanStage->method('get')->willReturn(null);

        $entityProvider = $this->createMock(EntityProvider::class);
        $entityProvider
            ->expects($this->once())
            ->method('getByClass')
            ->with(PipelineStage::class, 'orphanStage1')
            ->willReturn($orphanStage);

        $orderer = $this->createMock(Orderer::class);
        $orderer->expects($this->never())->method('setEntityType');

        $metadata = $this->createMetadataMock([
            'scopes.Opportunity.object' => true,
            'scopes.Opportunity.statusField' => 'stage',
        ]);

        $pipelineMetadata = $this->createMock(PipelineMetadataProvider::class);
        $pipelineMetadata->method('isEnabled')->with('Opportunity')->willReturn(true);

        $service = $this->createKanbanService([
            'aclManager' => $aclManager,
            'metadata' => $metadata,
            'orderer' => $orderer,
            'entityProvider' => $entityProvider,
            'pipelineMetadata' => $pipelineMetadata,
        ]);

        $this->expectException(ForbiddenSilent::class);
        $service->order('Opportunity', 'orphanStage1', ['opp1']);
    }

    public function testOrderRejectsIgnoredPipelineStageMappedStatus(): void
    {
        $aclManager = $this->createPermissiveAclManager();

        $stage = $this->createMock(PipelineStage::class);
        $stage->method('getId')->willReturn('oppStageLost');
        $stage->method('get')->willReturnCallback(
            static fn (string $attr): mixed => match ($attr) {
                PipelineStage::ATTR_PIPELINE_ID => 'oppPipe1',
                PipelineStage::FIELD_MAPPED_STATUS => 'Closed Lost',
                default => null,
            }
        );

        $pipeline = $this->createMock(Pipeline::class);
        $pipeline->method('getId')->willReturn('oppPipe1');
        $pipeline->method('get')->willReturnCallback(
            static fn (string $attr): mixed => match ($attr) {
                Pipeline::FIELD_ENTITY_TYPE => 'Opportunity',
                Pipeline::FIELD_STATUS => Pipeline::STATUS_ACTIVE,
                default => null,
            }
        );
        $pipeline->method('getTargetEntityType')->willReturn('Opportunity');

        $entityProvider = $this->createMock(EntityProvider::class);
        $entityProvider->method('getByClass')->willReturnCallback(
            static fn (string $class, string $id): Entity => match ([$class, $id]) {
                [PipelineStage::class, 'oppStageLost'] => $stage,
                [Pipeline::class, 'oppPipe1'] => $pipeline,
                default => throw new \RuntimeException("Unexpected getByClass($class, $id)"),
            }
        );

        $orderer = $this->createMock(Orderer::class);
        $orderer->expects($this->never())->method('setEntityType');

        $metadata = $this->createMetadataMock([
            'scopes.Opportunity.object' => true,
            'scopes.Opportunity.statusField' => 'stage',
            'scopes.Opportunity.kanbanStatusIgnoreList' => ['Closed Lost'],
        ]);

        $pipelineMetadata = $this->createMock(PipelineMetadataProvider::class);
        $pipelineMetadata->method('isEnabled')->with('Opportunity')->willReturn(true);

        $service = $this->createKanbanService([
            'aclManager' => $aclManager,
            'metadata' => $metadata,
            'orderer' => $orderer,
            'entityProvider' => $entityProvider,
            'pipelineMetadata' => $pipelineMetadata,
        ]);

        $this->expectException(ForbiddenSilent::class);
        $service->order('Opportunity', 'oppStageLost', ['opp1']);
    }

    public function testGetDataAllowsMatchingEntityPipeline(): void
    {
        $aclManager = $this->createPermissiveAclManager();

        $oppPipeline = $this->createMock(Pipeline::class);
        $oppPipeline->method('getId')->willReturn('oppPipe1');
        $oppPipeline->method('get')->willReturnCallback(
            static fn (string $attr): mixed => match ($attr) {
                Pipeline::FIELD_ENTITY_TYPE => 'Opportunity',
                Pipeline::FIELD_STATUS => Pipeline::STATUS_ACTIVE,
                default => null,
            }
        );
        $oppPipeline->method('getTargetEntityType')->willReturn('Opportunity');

        $entityProvider = $this->createMock(EntityProvider::class);
        $entityProvider
            ->expects($this->once())
            ->method('getByClass')
            ->with(Pipeline::class, 'oppPipe1')
            ->willReturn($oppPipeline);

        $expectedResult = new Result([], 0);
        $kanban = $this->createMock(Kanban::class);
        $kanban->method('setEntityType')->willReturnSelf();
        $kanban->method('setSearchParams')->willReturnSelf();
        $kanban->expects($this->once())->method('setPipelineId')->with('oppPipe1')->willReturnSelf();
        $kanban->method('setCountDisabled')->willReturnSelf();
        $kanban->method('setOrderDisabled')->willReturnSelf();
        $kanban->method('setUserId')->willReturnSelf();
        $kanban->method('setMaxOrderNumber')->willReturnSelf();
        $kanban->method('getResult')->willReturn($expectedResult);

        $injectableFactory = $this->createMock(InjectableFactory::class);
        $injectableFactory->method('create')->with(Kanban::class)->willReturn($kanban);

        $metadata = $this->createMetadataMock([
            'scopes.Opportunity.object' => true,
            'scopes.Opportunity.statusField' => 'stage',
        ]);

        $pipelineMetadata = $this->createMock(PipelineMetadataProvider::class);
        $pipelineMetadata->method('isEnabled')->with('Opportunity')->willReturn(true);

        $service = $this->createKanbanService([
            'aclManager' => $aclManager,
            'injectableFactory' => $injectableFactory,
            'metadata' => $metadata,
            'entityProvider' => $entityProvider,
            'pipelineMetadata' => $pipelineMetadata,
        ]);

        $result = $service->getData('Opportunity', $this->createPipelineWhereSearchParams('oppPipe1'));
        $this->assertSame($expectedResult, $result);
    }

    public function testOrderAllowsMatchingEntityPipelineStage(): void
    {
        $aclManager = $this->createPermissiveAclManager();

        $stage = $this->createMock(PipelineStage::class);
        $stage->method('getId')->willReturn('oppStage1');
        $stage->method('get')->willReturnCallback(
            static fn (string $attr): mixed => match ($attr) {
                PipelineStage::ATTR_PIPELINE_ID => 'oppPipe1',
                PipelineStage::FIELD_MAPPED_STATUS => 'Prospecting',
                default => null,
            }
        );

        $pipeline = $this->createMock(Pipeline::class);
        $pipeline->method('getId')->willReturn('oppPipe1');
        $pipeline->method('get')->willReturnCallback(
            static fn (string $attr): mixed => match ($attr) {
                Pipeline::FIELD_ENTITY_TYPE => 'Opportunity',
                Pipeline::FIELD_STATUS => Pipeline::STATUS_ACTIVE,
                default => null,
            }
        );
        $pipeline->method('getTargetEntityType')->willReturn('Opportunity');

        $entityProvider = $this->createMock(EntityProvider::class);
        $entityProvider->method('getByClass')->willReturnCallback(
            static fn (string $class, string $id): Entity => match ([$class, $id]) {
                [PipelineStage::class, 'oppStage1'] => $stage,
                [Pipeline::class, 'oppPipe1'] => $pipeline,
                default => throw new \RuntimeException("Unexpected getByClass($class, $id)"),
            }
        );

        $processor = $this->createMock(OrdererProcessor::class);
        $processor->method('setGroup')->with('oppStage1')->willReturnSelf();
        $processor->method('setIsPipeline')->with(true)->willReturnSelf();
        $processor->method('setUserId')->with('user1')->willReturnSelf();
        $processor->method('setMaxNumber')->willReturnSelf();
        $processor->expects($this->once())->method('order')->with(['opp1']);

        $orderer = $this->createMock(Orderer::class);
        $orderer->expects($this->once())->method('setEntityType')->with('Opportunity')->willReturn($processor);

        $metadata = $this->createMetadataMock([
            'scopes.Opportunity.object' => true,
            'scopes.Opportunity.statusField' => 'stage',
        ]);

        $pipelineMetadata = $this->createMock(PipelineMetadataProvider::class);
        $pipelineMetadata->method('isEnabled')->with('Opportunity')->willReturn(true);

        $service = $this->createKanbanService([
            'aclManager' => $aclManager,
            'metadata' => $metadata,
            'orderer' => $orderer,
            'entityProvider' => $entityProvider,
            'pipelineMetadata' => $pipelineMetadata,
        ]);

        $service->order('Opportunity', 'oppStage1', ['opp1']);
    }

    // -------------------------------------------------------------------------
    // 4. PutOrder API validation (group '0', non-list arrays, item types)
    // -------------------------------------------------------------------------

    private function createRequestWithBody(stdClass $body): Request&MockObject
    {
        $request = $this->createMock(Request::class);
        $request->method('getParsedBody')->willReturn($body);

        return $request;
    }

    public function testPutOrderAllowsGroupStringZero(): void
    {
        $service = $this->createMock(KanbanService::class);
        $service
            ->expects($this->once())
            ->method('order')
            ->with('Lead', '0', ['id1', 'id2']);

        $action = new PutOrder($service);

        $request = $this->createRequestWithBody((object) [
            'entityType' => 'Lead',
            'group' => '0',
            'ids' => ['id1', 'id2'],
        ]);

        $response = $action->process($request);
        $this->assertSame('true', (string) $response->getBody());
    }

    public function testPutOrderRejectsEmptyGroup(): void
    {
        $service = $this->createMock(KanbanService::class);
        $service->expects($this->never())->method('order');

        $action = new PutOrder($service);

        $request = $this->createRequestWithBody((object) [
            'entityType' => 'Lead',
            'group' => '',
            'ids' => ['id1'],
        ]);

        $this->expectException(BadRequest::class);
        $action->process($request);
    }

    public function testPutOrderRejectsNonListIdsArray(): void
    {
        $service = $this->createMock(KanbanService::class);
        $service->expects($this->never())->method('order');

        $action = new PutOrder($service);

        $request = $this->createRequestWithBody((object) [
            'entityType' => 'Lead',
            'group' => 'New',
            'ids' => ['a' => 'id1'],
        ]);

        $this->expectException(BadRequest::class);
        $action->process($request);
    }

    public function testPutOrderRejectsSparseNonListIdsArray(): void
    {
        $service = $this->createMock(KanbanService::class);
        $service->expects($this->never())->method('order');

        $action = new PutOrder($service);

        $request = $this->createRequestWithBody((object) [
            'entityType' => 'Lead',
            'group' => 'New',
            'ids' => [1 => 'id1'],
        ]);

        $this->expectException(BadRequest::class);
        $action->process($request);
    }

    /**
     * @return array<string, array{array<int, mixed>}>
     */
    public static function invalidIdsProvider(): array
    {
        return [
            'integer item' => [['id1', 123]],
            'null item' => [['id1', null]],
            'bool item' => [['id1', true]],
            'nested array item' => [['id1', ['id2']]],
            'object item' => [['id1', (object) ['id' => 'id2']]],
            'empty string item' => [['id1', '']],
        ];
    }

    /**
     * @param array<int, mixed> $invalidIds
     */
    #[DataProvider('invalidIdsProvider')]
    public function testPutOrderRejectsInvalidIdElements(array $invalidIds): void
    {
        $service = $this->createMock(KanbanService::class);
        $service->expects($this->never())->method('order');

        $action = new PutOrder($service);

        $request = $this->createRequestWithBody((object) [
            'entityType' => 'Lead',
            'group' => 'New',
            'ids' => $invalidIds,
        ]);

        $this->expectException(BadRequest::class);
        $action->process($request);
    }

    // -------------------------------------------------------------------------
    // 5. OrdererProcessor security, validation, transaction, overflow hardening
    // -------------------------------------------------------------------------

    /**
     * @param string[] $statusList
     * @param array<string, mixed> $extraMetadata
     * @return array{
     *     processor: OrdererProcessor,
     *     entityManager: EntityManager&MockObject,
     *     txManager: TransactionManager&MockObject,
     *     executedQueries: list<array{type: string, where: mixed, set?: mixed}>,
     *     insertedItems: list<array<string, mixed>>,
     *     forUpdateCalled: bool,
     *     kanbanSelectWhere: mixed,
     *     userLockForUpdateCalled: bool,
     *     userLockSelect: mixed,
     *     userLockWhere: mixed,
     *     operationLog: list<string>,
     * }
     */
    private function buildOrdererHarness(
        array $statusList = ['New', 'Assigned', 'In Process'],
        ?int $existingMinOrder = null,
        array $extraMetadata = [],
    ): array {
        $executedQueries = [];
        $insertedItems = [];
        $forUpdateCalled = false;
        $kanbanSelectWhere = null;
        $userLockForUpdateCalled = false;
        $userLockSelect = null;
        $userLockWhere = null;
        /** @var list<string> $operationLog */
        $operationLog = [];

        $metadata = $this->createMetadataMock(array_merge([
            'scopes.Lead.object' => true,
            'scopes.Lead.statusField' => 'status',
            'scopes.Lead.kanbanOrderDisabled' => false,
        ], $extraMetadata));

        $metadataProvider = $this->createMock(MetadataProvider::class);
        $metadataProvider->method('getStatusField')->with('Lead')->willReturn('status');
        $metadataProvider->method('getStatusList')->with('Lead')->willReturn($statusList);

        $idCounter = 0;
        $idGenerator = $this->createMock(RecordIdGenerator::class);
        $idGenerator->method('generate')->willReturnCallback(
            static function () use (&$idCounter): string {
                $idCounter++;

                return 'ko' . $idCounter;
            }
        );

        $txManager = $this->createMock(TransactionManager::class);
        $txManager->method('run')->willReturnCallback(
            static fn (Closure $fn): mixed => $fn()
        );

        $queryBuilder = $this->createMock(QueryBuilder::class);
        $queryBuilder->method('delete')->willReturnCallback(
            function () use (&$executedQueries): DeleteBuilder {
                $capturedWhere = null;
                $deleteQuery = $this->createMock(Delete::class);
                $deleteBuilder = $this->createMock(DeleteBuilder::class);
                $deleteBuilder->method('from')->willReturnSelf();
                $deleteBuilder->method('where')->willReturnCallback(
                    static function ($where) use (&$capturedWhere, $deleteBuilder): DeleteBuilder {
                        $capturedWhere = $where;

                        return $deleteBuilder;
                    }
                );
                $deleteBuilder->method('build')->willReturnCallback(
                    static function () use (&$capturedWhere, &$executedQueries, $deleteQuery): Delete {
                        $deleteQuery->method('getWhere')->willReturn(null);
                        $executedQueries[] = [
                            'type' => 'delete_built',
                            'where' => $capturedWhere,
                        ];

                        return $deleteQuery;
                    }
                );

                return $deleteBuilder;
            }
        );
        $queryBuilder->method('update')->willReturnCallback(
            function () use (&$executedQueries): UpdateBuilder {
                $capturedWhere = null;
                $capturedSet = null;
                $updateQuery = $this->createMock(Update::class);
                $updateBuilder = $this->createMock(UpdateBuilder::class);
                $updateBuilder->method('in')->willReturnSelf();
                $updateBuilder->method('where')->willReturnCallback(
                    static function ($where) use (&$capturedWhere, $updateBuilder): UpdateBuilder {
                        $capturedWhere = $where;

                        return $updateBuilder;
                    }
                );
                $updateBuilder->method('set')->willReturnCallback(
                    static function ($set) use (&$capturedSet, $updateBuilder): UpdateBuilder {
                        $capturedSet = $set;

                        return $updateBuilder;
                    }
                );
                $updateBuilder->method('build')->willReturnCallback(
                    static function () use (&$capturedWhere, &$capturedSet, &$executedQueries, $updateQuery): Update {
                        $executedQueries[] = [
                            'type' => 'update_built',
                            'where' => $capturedWhere,
                            'set' => $capturedSet,
                        ];

                        return $updateQuery;
                    }
                );

                return $updateBuilder;
            }
        );

        $queryExecutor = $this->createMock(QueryExecutor::class);
        $pdoStmt = $this->createMock(PDOStatement::class);
        $queryExecutor->method('execute')->willReturnCallback(
            static function () use (&$executedQueries, &$operationLog, $pdoStmt): PDOStatement {
                $idx = count($executedQueries) - 1;
                if ($idx >= 0) {
                    $rawType = $executedQueries[$idx]['type'];
                    $type = str_replace('_built', '', is_string($rawType) ? $rawType : '');
                    $executedQueries[$idx]['type'] = $type;
                    $operationLog[] = $type;
                }

                return $pdoStmt;
            }
        );

        $userSelectBuilder = $this->createMock(RDBSelectBuilder::class);
        $userSelectBuilder->method('forUpdate')->willReturnCallback(
            static function () use (&$userLockForUpdateCalled, $userSelectBuilder): RDBSelectBuilder {
                $userLockForUpdateCalled = true;

                return $userSelectBuilder;
            }
        );
        $userSelectBuilder->method('select')->willReturnCallback(
            static function ($select) use (&$userLockSelect, $userSelectBuilder): RDBSelectBuilder {
                $userLockSelect = $select;

                return $userSelectBuilder;
            }
        );
        $userSelectBuilder->method('where')->willReturnCallback(
            static function ($where) use (&$userLockWhere, $userSelectBuilder): RDBSelectBuilder {
                $userLockWhere = $where;

                return $userSelectBuilder;
            }
        );
        $userSelectBuilder->method('findOne')->willReturnCallback(
            static function () use (&$operationLog): ?Entity {
                $operationLog[] = 'user_lock_for_update';

                return null;
            }
        );

        $userRepository = $this->createMock(RDBRepository::class);
        $userRepository->method('forUpdate')->willReturnCallback(
            static function () use (&$userLockForUpdateCalled, $userSelectBuilder): RDBSelectBuilder {
                $userLockForUpdateCalled = true;

                return $userSelectBuilder;
            }
        );
        $userRepository->method('select')->willReturnCallback(
            static function ($select) use (&$userLockSelect, $userSelectBuilder): RDBSelectBuilder {
                $userLockSelect = $select;

                return $userSelectBuilder;
            }
        );

        $selectBuilder = $this->createMock(RDBSelectBuilder::class);
        $selectBuilder->method('select')->willReturnSelf();
        $selectBuilder->method('where')->willReturnCallback(
            static function ($where) use (&$kanbanSelectWhere, $selectBuilder): RDBSelectBuilder {
                $kanbanSelectWhere = $where;

                return $selectBuilder;
            }
        );
        $selectBuilder->method('order')->willReturnSelf();
        $selectBuilder->method('forUpdate')->willReturnCallback(
            static function () use (&$forUpdateCalled, $selectBuilder): RDBSelectBuilder {
                $forUpdateCalled = true;

                return $selectBuilder;
            }
        );

        $firstEntity = null;
        if ($existingMinOrder !== null) {
            $firstEntity = $this->createMock(Entity::class);
            $firstEntity->method('get')->with('order')->willReturn($existingMinOrder);
        }

        $selectBuilder->method('findOne')->willReturnCallback(
            static function () use (&$operationLog, $firstEntity): ?Entity {
                $operationLog[] = 'kanban_order_select';

                return $firstEntity;
            }
        );

        $repository = $this->createMock(RDBRepository::class);
        $repository->method('select')->willReturn($selectBuilder);
        $repository->method('forUpdate')->willReturnCallback(
            static function () use (&$forUpdateCalled, $selectBuilder): RDBSelectBuilder {
                $forUpdateCalled = true;

                return $selectBuilder;
            }
        );

        $collectionFactory = $this->createMock(CollectionFactory::class);
        $collectionFactory->method('create')->willReturnCallback(
            static fn (): EntityCollection => new EntityCollection()
        );

        $mapper = $this->createMock(BaseMapper::class);
        $mapper->method('massInsert')->willReturnCallback(
            static function (EntityCollection $collection) use (&$insertedItems, &$operationLog): void {
                $operationLog[] = 'mass_insert';

                foreach ($collection as $entity) {
                    $insertedItems[] = [
                        'id' => $entity->get('id'),
                        'entityId' => $entity->get('entityId'),
                        'entityType' => $entity->get('entityType'),
                        'group' => $entity->get('group'),
                        'userId' => $entity->get('userId'),
                        'order' => $entity->get('order'),
                    ];
                }
            }
        );

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getTransactionManager')->willReturn($txManager);
        $entityManager->method('getQueryBuilder')->willReturn($queryBuilder);
        $entityManager->method('getQueryExecutor')->willReturn($queryExecutor);
        $entityManager->method('getRDBRepository')->willReturnCallback(
            static fn (string $entityType): RDBRepository => match ($entityType) {
                User::ENTITY_TYPE => $userRepository,
                KanbanOrder::ENTITY_TYPE => $repository,
                default => throw new RuntimeException("Unexpected getRDBRepository($entityType)"),
            }
        );
        $entityManager->method('getCollectionFactory')->willReturn($collectionFactory);
        $entityManager->method('getMapper')->willReturn($mapper);
        $entityManager->method('getNewEntity')->with(KanbanOrder::ENTITY_TYPE)->willReturnCallback(
            function (): KanbanOrder {
                $data = [];
                $entity = $this->createMock(KanbanOrder::class);
                $entity->method('set')->willReturnCallback(
                    static function ($p1, $p2 = null) use (&$data, $entity): KanbanOrder {
                        if (is_array($p1)) {
                            foreach ($p1 as $k => $v) {
                                $data[$k] = $v;
                            }
                        } elseif (is_string($p1)) {
                            $data[$p1] = $p2;
                        }

                        return $entity;
                    }
                );
                $entity->method('get')->willReturnCallback(
                    static function (string $k) use (&$data): mixed {
                        return $data[$k] ?? null;
                    }
                );

                return $entity;
            }
        );

        $processor = new OrdererProcessor(
            entityManager: $entityManager,
            metadata: $metadata,
            idGenerator: $idGenerator,
            metadataProvider: $metadataProvider,
        );

        /** @var list<array{type: string, where: mixed, set?: mixed}> $executedQueries */
        return [
            'processor' => $processor,
            'entityManager' => $entityManager,
            'txManager' => $txManager,
            'executedQueries' => &$executedQueries,
            'insertedItems' => &$insertedItems,
            'forUpdateCalled' => &$forUpdateCalled,
            'kanbanSelectWhere' => &$kanbanSelectWhere,
            'userLockForUpdateCalled' => &$userLockForUpdateCalled,
            'userLockSelect' => &$userLockSelect,
            'userLockWhere' => &$userLockWhere,
            'operationLog' => &$operationLog,
        ];
    }

    public function testOrdererThrowsForbiddenSilentWhenKanbanOrderDisabled(): void
    {
        $harness = $this->buildOrdererHarness(
            extraMetadata: ['scopes.Lead.kanbanOrderDisabled' => true]
        );

        $this->expectException(ForbiddenSilent::class);

        $harness['processor']
            ->setEntityType('Lead')
            ->setGroup('New')
            ->setUserId('user1')
            ->order(['id1']);
    }

    public function testOrdererUsesTransactionManagerRunAndForUpdate(): void
    {
        $harness = $this->buildOrdererHarness(existingMinOrder: 0);

        $harness['txManager']->expects($this->never())->method('start');
        $harness['txManager']->expects($this->never())->method('commit');
        $harness['txManager']->expects($this->once())->method('run');

        $harness['processor']
            ->setEntityType('Lead')
            ->setGroup('New')
            ->setUserId('user1')
            ->order(['id1', 'id2']);

        $this->assertTrue($harness['userLockForUpdateCalled'], 'Expected User row forUpdate() lock.');
        $this->assertSame(['id'], $harness['userLockSelect']);
        $this->assertSame(['id' => 'user1'], $harness['userLockWhere']);
        $this->assertGreaterThanOrEqual(2, count($harness['operationLog']));
        $this->assertSame('user_lock_for_update', $harness['operationLog'][0]);
        $this->assertSame('delete', $harness['operationLog'][1]);

        $this->assertTrue($harness['forUpdateCalled'], 'Expected forUpdate() on KanbanOrder select query.');
        $this->assertSame([
            'entityType' => 'Lead',
            'userId' => 'user1',
            'group' => 'New',
            'order!=' => null,
        ], $harness['kanbanSelectWhere']);
    }

    public function testOrdererRejectsInvalidIdElementsWithBadRequestBeforeTransaction(): void
    {
        $harness = $this->buildOrdererHarness();
        $harness['txManager']->expects($this->never())->method('run');
        $harness['txManager']->expects($this->never())->method('start');

        $this->expectException(BadRequest::class);

        /** @phpstan-ignore argument.type */
        $harness['processor']
            ->setEntityType('Lead')
            ->setGroup('New')
            ->setUserId('user1')
            ->order(['id1', '']);
    }

    public function testOrdererDeduplicatesPreservingOrderAndCapsToMaxNumberBeforeDbOps(): void
    {
        $harness = $this->buildOrdererHarness();

        $harness['processor']
            ->setEntityType('Lead')
            ->setGroup('New')
            ->setUserId('user1')
            ->setMaxNumber(3)
            ->order(['a', 'b', 'a', 'c', 'b', 'd', 'e']);

        // First delete query must receive deduped & capped IDs only
        $this->assertSame(['a', 'b', 'c'], $harness['executedQueries'][0]['where']['entityId']);

        // Inserted items must be deduped, order-preserved, capped to 3
        $this->assertCount(3, $harness['insertedItems']);
        $this->assertSame('a', $harness['insertedItems'][0]['entityId']);
        $this->assertSame(0, $harness['insertedItems'][0]['order']);
        $this->assertSame('b', $harness['insertedItems'][1]['entityId']);
        $this->assertSame(1, $harness['insertedItems'][1]['order']);
        $this->assertSame('c', $harness['insertedItems'][2]['entityId']);
        $this->assertSame(2, $harness['insertedItems'][2]['order']);
    }

    public function testOrdererClampsMaxNumberUpperBoundToSmallintSafeRange(): void
    {
        $harness = $this->buildOrdererHarness();

        $harness['processor']
            ->setEntityType('Lead')
            ->setGroup('New')
            ->setUserId('user1')
            ->setMaxNumber(100000)
            ->order(['id1']);

        $lastDelete = end($harness['executedQueries']);
        $this->assertIsArray($lastDelete);
        $this->assertSame('delete', $lastDelete['type']);
        $this->assertSame(32766, $lastDelete['where']['order>']);
    }

    public function testOrdererClampsMaxNumberLowerBoundToOne(): void
    {
        $harness = $this->buildOrdererHarness();

        $harness['processor']
            ->setEntityType('Lead')
            ->setGroup('New')
            ->setUserId('user1')
            ->setMaxNumber(0)
            ->order(['id1', 'id2', 'id3']);

        $this->assertCount(1, $harness['insertedItems']);
        $this->assertSame('id1', $harness['insertedItems'][0]['entityId']);

        $lastDelete = end($harness['executedQueries']);
        $this->assertIsArray($lastDelete);
        $this->assertSame(1, $lastDelete['where']['order>']);
    }

    public function testOrdererPrunesOverflowRowsBeforeUpdateToPreventSmallintOverflow(): void
    {
        $harness = $this->buildOrdererHarness(existingMinOrder: 0);

        $harness['processor']
            ->setEntityType('Lead')
            ->setGroup('New')
            ->setUserId('user1')
            ->setMaxNumber(32766)
            ->order(['id1', 'id2', 'id3']);

        // Expect:
        // [0] delete entityId IN [...]
        // [1] delete order > (32766 - 3) = 32763 BEFORE update
        // [2] update SET order = ADD:(order, 3)
        // [3] delete order > 32766
        $this->assertCount(4, $harness['executedQueries']);
        $this->assertSame('delete', $harness['executedQueries'][1]['type']);
        $this->assertSame(32763, $harness['executedQueries'][1]['where']['order>']);
        $this->assertSame('update', $harness['executedQueries'][2]['type']);
        $this->assertSame(['order:' => 'ADD:(order, 3)'], $harness['executedQueries'][2]['set'] ?? null);
    }

    public function testOrdererRejectsOverlongInvalidGroupInsteadOfMatchingAfterMbSubstr(): void
    {
        $validStatus100 = str_repeat('a', 100);
        $invalidStatus101 = $validStatus100 . 'X';

        $harness = $this->buildOrdererHarness(statusList: [$validStatus100]);

        $this->expectException(ForbiddenSilent::class);

        $harness['processor']
            ->setEntityType('Lead')
            ->setGroup($invalidStatus101)
            ->setUserId('user1')
            ->order(['id1']);
    }

    public function testOrdererAcceptsValidStatusOver100CharsAndTruncatesOnlyForStorage(): void
    {
        $validStatus105 = str_repeat('b', 105);

        $harness = $this->buildOrdererHarness(statusList: [$validStatus105]);

        $harness['processor']
            ->setEntityType('Lead')
            ->setGroup($validStatus105)
            ->setUserId('user1')
            ->order(['id1']);

        $this->assertCount(1, $harness['insertedItems']);
        $this->assertSame(str_repeat('b', 100), $harness['insertedItems'][0]['group']);
    }

    public function testOrdererUsesStrictInArrayForGroupValidation(): void
    {
        $harness = $this->buildOrdererHarness(statusList: ['1']);

        $this->expectException(ForbiddenSilent::class);

        $harness['processor']
            ->setEntityType('Lead')
            ->setGroup('01')
            ->setUserId('user1')
            ->order(['id1']);
    }

    public function testOrdererAllowsGroupZeroString(): void
    {
        $harness = $this->buildOrdererHarness(statusList: ['0', '1']);

        $harness['processor']
            ->setEntityType('Lead')
            ->setGroup('0')
            ->setUserId('user1')
            ->order(['id1']);

        $this->assertCount(1, $harness['insertedItems']);
        $this->assertSame('0', $harness['insertedItems'][0]['group']);
    }

    // -------------------------------------------------------------------------
    // 6. Kanban & MetadataProvider hardening
    // -------------------------------------------------------------------------

    public function testKanbanClampsMaxOrderNumberToSmallintSafeRange(): void
    {
        $capturedOrders = [];

        $baseQuery = Select::fromRaw(['from' => 'Lead']);

        $selectBuilder = $this->createMock(SelectBuilder::class);
        $selectBuilder->method('from')->willReturnSelf();
        $selectBuilder->method('withStrictAccessControl')->willReturnSelf();
        $selectBuilder->method('withSearchParams')->willReturnSelf();
        $selectBuilder->method('withAdditionalApplierClassNameList')->willReturnSelf();
        $selectBuilder->method('build')->willReturn($baseQuery);

        $selectBuilderFactory = $this->createMock(SelectBuilderFactory::class);
        $selectBuilderFactory->method('create')->willReturn($selectBuilder);

        $ormSelectBuilder = $this->createMock(OrmSelectBuilder::class);
        $ormSelectBuilder->method('clone')->willReturnSelf();
        $ormSelectBuilder->method('where')->willReturnSelf();
        $ormSelectBuilder->method('leftJoin')->willReturnSelf();
        $ormSelectBuilder->method('order')->willReturnCallback(
            static function ($order) use (&$capturedOrders, $ormSelectBuilder): OrmSelectBuilder {
                $capturedOrders[] = $order;

                return $ormSelectBuilder;
            }
        );
        $ormSelectBuilder->method('build')->willReturn($baseQuery);

        $queryBuilder = $this->createMock(QueryBuilder::class);
        $queryBuilder->method('select')->willReturn($ormSelectBuilder);

        $rdbSelectBuilder = $this->createMock(RDBSelectBuilder::class);
        $rdbSelectBuilder->method('find')->willReturn(new EntityCollection());
        $rdbSelectBuilder->method('count')->willReturn(0);

        $repository = $this->createMock(RDBRepository::class);
        $repository->method('clone')->willReturn($rdbSelectBuilder);

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getQueryBuilder')->willReturn($queryBuilder);
        $entityManager->method('getRDBRepository')->willReturn($repository);

        $listLoadProcessor = $this->createMock(ListLoadProcessor::class);
        $recordService = $this->createMock(RecordService::class);
        $recordServiceContainer = $this->createMock(RecordServiceContainer::class);
        $recordServiceContainer->method('get')->willReturn($recordService);

        $applierProvider = $this->createMock(ApplierClassNameListProvider::class);
        $applierProvider->method('get')->willReturn([]);

        $metadataProvider = $this->createMock(MetadataProvider::class);
        $metadataProvider->method('getStatusField')->willReturn('status');
        $metadataProvider->method('getStatusList')->willReturn(['New']);

        $pipelineDataProvider = $this->createMock(PipelineDataProvider::class);
        $pipelineDataProvider->method('get')->willReturn([]);

        $kanban = new Kanban(
            selectBuilderFactory: $selectBuilderFactory,
            entityManager: $entityManager,
            listLoadProcessor: $listLoadProcessor,
            recordServiceContainer: $recordServiceContainer,
            applierClassNameListProvider: $applierProvider,
            metadataProvider: $metadataProvider,
            pipelineDataProvider: $pipelineDataProvider,
        );

        $kanban
            ->setEntityType('Lead')
            ->setSearchParams(SearchParams::create())
            ->setUserId('user1')
            ->setMaxOrderNumber(PHP_INT_MAX)
            ->getResult();

        $this->assertCount(1, $capturedOrders);
        $this->assertSame('COALESCE:(kanbanOrder.order, 32767)', $capturedOrders[0][0][0]);

        $capturedOrders = [];
        $kanban
            ->setMaxOrderNumber(0)
            ->getResult();

        $this->assertCount(1, $capturedOrders);
        $this->assertSame('COALESCE:(kanbanOrder.order, 2)', $capturedOrders[0][0][0]);
    }

    public function testMetadataProviderUsesStrictIgnoreListAndAllowsZeroPipelineId(): void
    {
        $pipelineMetadata = $this->createMock(PipelineMetadataProvider::class);
        $pipelineMetadata->method('isEnabled')->willReturnCallback(
            static fn (string $entityType): bool => $entityType === 'Opportunity'
        );

        $pipelineDataProvider = $this->createMock(PipelineDataProvider::class);
        $pipelineDataProvider->method('get')->willReturn([
            'Opportunity' => [
                new PipelineData(
                    id: '0',
                    name: 'Zero Pipeline',
                    entityType: 'Opportunity',
                    stages: [
                        new StageData(id: 'st1', name: 'One', mappedStatus: '1', style: null),
                        new StageData(id: 'st01', name: 'ZeroOne', mappedStatus: '01', style: null),
                    ],
                    isAvailableForAll: true,
                    teamIds: [],
                    color: null,
                ),
            ],
        ]);

        $oppMetadata = $this->createMetadataMock([
            'scopes.Lead.statusField' => 'status',
            'scopes.Lead.kanbanStatusIgnoreList' => ['1'],
            'entityDefs.Lead.fields.status.options' => ['0', '1', '01'],
            'scopes.Opportunity.kanbanStatusIgnoreList' => ['1'],
        ]);

        $provider = new MetadataProvider(
            metadata: $oppMetadata,
            pipelineMetadata: $pipelineMetadata,
            pipelineDataProvider: $pipelineDataProvider,
        );

        $this->assertSame(['0', '01'], $provider->getStatusList('Lead'));
        $this->assertSame(['st01'], $provider->getStatusList('Opportunity', '0'));
    }

    public function testKanbanServiceOrderThrowsForbiddenSilentWhenKanbanOrderDisabled(): void
    {
        $aclManager = $this->createPermissiveAclManager();

        $orderer = $this->createMock(Orderer::class);
        $orderer->expects($this->never())->method('setEntityType');

        $metadata = $this->createMetadataMock([
            'scopes.Lead.object' => true,
            'scopes.Lead.statusField' => 'status',
            'scopes.Lead.kanbanOrderDisabled' => true,
        ]);

        $pipelineMetadata = $this->createMock(PipelineMetadataProvider::class);
        $pipelineMetadata->method('isEnabled')->with('Lead')->willReturn(false);

        $service = $this->createKanbanService([
            'aclManager' => $aclManager,
            'metadata' => $metadata,
            'orderer' => $orderer,
            'pipelineMetadata' => $pipelineMetadata,
        ]);

        $this->expectException(ForbiddenSilent::class);
        $service->order('Lead', 'New', ['lead1']);
    }

    public function testOrdererRejectsInvalidIdEvenBeyondMaxNumber(): void
    {
        $harness = $this->buildOrdererHarness();
        $harness['txManager']->expects($this->never())->method('run');

        $this->expectException(BadRequest::class);

        /** @phpstan-ignore argument.type */
        $harness['processor']
            ->setEntityType('Lead')
            ->setGroup('New')
            ->setUserId('user1')
            ->setMaxNumber(2)
            ->order(['id1', 'id2', 999]);
    }

    public function testOrdererSkipsUpdateWhenOffsetIsZero(): void
    {
        $harness = $this->buildOrdererHarness(existingMinOrder: 2);

        $harness['processor']
            ->setEntityType('Lead')
            ->setGroup('New')
            ->setUserId('user1')
            ->order(['id1', 'id2']);

        $types = array_column($harness['executedQueries'], 'type');
        $this->assertSame(['delete', 'delete'], $types);
    }

    public function testOrdererRollsBackRealTransactionOnMidQueryFailure(): void
    {
        $pdo = $this->createMock(PDO::class);
        $pdo->expects($this->once())->method('beginTransaction')->willReturn(true);
        $pdo->expects($this->once())->method('rollBack')->willReturn(true);
        $pdo->expects($this->never())->method('commit');

        $queryComposer = $this->createMock(QueryComposer::class);
        $realTxManager = new TransactionManager($pdo, $queryComposer);

        $metadata = $this->createMetadataMock([
            'scopes.Lead.object' => true,
            'scopes.Lead.statusField' => 'status',
            'scopes.Lead.kanbanOrderDisabled' => false,
        ]);

        $metadataProvider = $this->createMock(MetadataProvider::class);
        $metadataProvider->method('getStatusField')->with('Lead')->willReturn('status');
        $metadataProvider->method('getStatusList')->with('Lead')->willReturn(['New']);

        $idGenerator = $this->createMock(RecordIdGenerator::class);

        $deleteBuilder = $this->createMock(DeleteBuilder::class);
        $deleteBuilder->method('from')->willReturnSelf();
        $deleteBuilder->method('where')->willReturnSelf();
        $deleteBuilder->method('build')->willReturn($this->createMock(Delete::class));

        $queryBuilder = $this->createMock(QueryBuilder::class);
        $queryBuilder->method('delete')->willReturn($deleteBuilder);

        $queryExecutor = $this->createMock(QueryExecutor::class);
        $queryExecutor->method('execute')->willThrowException(new RuntimeException('DB failure mid-tx'));

        $userSelectBuilder = $this->createMock(RDBSelectBuilder::class);
        $userSelectBuilder->method('select')->willReturnSelf();
        $userSelectBuilder->method('where')->willReturnSelf();
        $userSelectBuilder->method('findOne')->willReturn(null);

        $userRepository = $this->createMock(RDBRepository::class);
        $userRepository->method('forUpdate')->willReturn($userSelectBuilder);

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getTransactionManager')->willReturn($realTxManager);
        $entityManager->method('getQueryBuilder')->willReturn($queryBuilder);
        $entityManager->method('getQueryExecutor')->willReturn($queryExecutor);
        $entityManager->method('getRDBRepository')->willReturn($userRepository);

        $processor = new OrdererProcessor(
            entityManager: $entityManager,
            metadata: $metadata,
            idGenerator: $idGenerator,
            metadataProvider: $metadataProvider,
        );

        try {
            $processor
                ->setEntityType('Lead')
                ->setGroup('New')
                ->setUserId('user1')
                ->order(['id1']);

            $this->fail('Expected RuntimeException to be rethrown.');
        } catch (RuntimeException $e) {
            $this->assertSame('DB failure mid-tx', $e->getMessage());
        }

        $this->assertFalse($realTxManager->isStarted(), 'Transaction must not leak after mid-query exception.');
        $this->assertSame(0, $realTxManager->getLevel());
    }

    public function testGetDataApiRejectsMissingEntityType(): void
    {
        $service = $this->createMock(KanbanService::class);
        $service->expects($this->never())->method('getData');

        $fetcher = $this->createMock(SearchParamsFetcher::class);
        $fetcher->expects($this->never())->method('fetch');

        $request = $this->createMock(Request::class);
        $request->method('getRouteParam')->with('entityType')->willReturn('');

        $action = new GetData($service, $fetcher);

        $this->expectException(BadRequest::class);
        $action->process($request);
    }

    // -------------------------------------------------------------------------
    // 7. K1: User row lock serialization (empty group & cross-column) & index
    // -------------------------------------------------------------------------

    public function testOrdererAcquiresUserRowLockBeforeDeleteOnEmptyGroup(): void
    {
        $harness = $this->buildOrdererHarness(existingMinOrder: null);

        $harness['processor']
            ->setEntityType('Lead')
            ->setGroup('New')
            ->setUserId('user1')
            ->order(['id1']);

        $this->assertTrue($harness['userLockForUpdateCalled']);
        $this->assertSame(['id'], $harness['userLockSelect']);
        $this->assertSame(['id' => 'user1'], $harness['userLockWhere']);
        $this->assertSame(
            ['user_lock_for_update', 'delete', 'kanban_order_select', 'mass_insert', 'delete'],
            $harness['operationLog']
        );
    }

    public function testKanbanOrderEntityDefsHasCompositeIndexForOrderer(): void
    {
        $path = dirname(__DIR__, 5) . '/application/Espo/Resources/metadata/entityDefs/KanbanOrder.json';
        $raw = file_get_contents($path);
        $this->assertIsString($raw);

        $defs = json_decode($raw, true);
        $this->assertIsArray($defs);
        $this->assertArrayHasKey('indexes', $defs);
        $this->assertArrayHasKey('entityUserGroupOrder', $defs['indexes']);
        $this->assertSame(
            ['entityType', 'userId', 'group', 'order'],
            $defs['indexes']['entityUserGroupOrder']['columns'] ?? null
        );
    }

    // -------------------------------------------------------------------------
    // 8. K2: Pipeline statusField READ ACL, Inactive pipeline, 404/403 oracle
    // -------------------------------------------------------------------------

    public function testGetDataInPipelineModeBlocksWhenStatusFieldReadForbiddenByCheckField(): void
    {
        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('tryCheck')->willReturn(true);
        $aclManager->method('check')->willReturn(true);
        $aclManager->method('getScopeForbiddenFieldList')->willReturn([]);
        $aclManager->method('getScopeForbiddenAttributeList')->willReturn([]);
        $aclManager->method('getScopeForbiddenLinkList')->willReturn([]);
        $aclManager->method('checkField')->willReturnCallback(
            static fn (User $user, string $scope, string $field): bool => $field !== 'stage'
        );

        $entityProvider = $this->createMock(EntityProvider::class);
        $entityProvider->expects($this->never())->method('getByClass');

        $injectableFactory = $this->createMock(InjectableFactory::class);
        $injectableFactory->expects($this->never())->method('create');

        $metadata = $this->createMetadataMock([
            'scopes.Opportunity.object' => true,
            'scopes.Opportunity.statusField' => 'stage',
        ]);

        $pipelineMetadata = $this->createMock(PipelineMetadataProvider::class);
        $pipelineMetadata->method('isEnabled')->with('Opportunity')->willReturn(true);
        $pipelineMetadata->method('getStatusField')->with('Opportunity')->willReturn('stage');

        $service = $this->createKanbanService([
            'aclManager' => $aclManager,
            'injectableFactory' => $injectableFactory,
            'metadata' => $metadata,
            'entityProvider' => $entityProvider,
            'pipelineMetadata' => $pipelineMetadata,
        ]);

        $this->expectException(ForbiddenSilent::class);
        $service->getData('Opportunity', $this->createPipelineWhereSearchParams('pipe1'));
    }

    public function testOrderInPipelineModeBlocksWhenStatusFieldInForbiddenFieldList(): void
    {
        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('tryCheck')->willReturn(true);
        $aclManager->method('check')->willReturn(true);
        $aclManager->method('checkField')->willReturn(true);
        $aclManager->method('getScopeForbiddenFieldList')->willReturn(['stage']);
        $aclManager->method('getScopeForbiddenAttributeList')->willReturn([]);
        $aclManager->method('getScopeForbiddenLinkList')->willReturn([]);

        $entityProvider = $this->createMock(EntityProvider::class);
        $entityProvider->expects($this->never())->method('getByClass');

        $orderer = $this->createMock(Orderer::class);
        $orderer->expects($this->never())->method('setEntityType');

        $metadata = $this->createMetadataMock([
            'scopes.Opportunity.object' => true,
            'scopes.Opportunity.statusField' => 'stage',
        ]);

        $pipelineMetadata = $this->createMock(PipelineMetadataProvider::class);
        $pipelineMetadata->method('isEnabled')->with('Opportunity')->willReturn(true);
        $pipelineMetadata->method('getStatusField')->with('Opportunity')->willReturn('stage');

        $service = $this->createKanbanService([
            'aclManager' => $aclManager,
            'metadata' => $metadata,
            'orderer' => $orderer,
            'entityProvider' => $entityProvider,
            'pipelineMetadata' => $pipelineMetadata,
        ]);

        $this->expectException(ForbiddenSilent::class);
        $service->order('Opportunity', 'stage1', ['opp1']);
    }

    public function testGetDataInPipelineModeBlocksWhenStatusFieldInForbiddenAttributeList(): void
    {
        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('tryCheck')->willReturn(true);
        $aclManager->method('check')->willReturn(true);
        $aclManager->method('checkField')->willReturn(true);
        $aclManager->method('getScopeForbiddenFieldList')->willReturn([]);
        $aclManager->method('getScopeForbiddenAttributeList')->willReturn(['stage']);
        $aclManager->method('getScopeForbiddenLinkList')->willReturn([]);

        $entityProvider = $this->createMock(EntityProvider::class);
        $entityProvider->expects($this->never())->method('getByClass');

        $metadata = $this->createMetadataMock([
            'scopes.Opportunity.object' => true,
            'scopes.Opportunity.statusField' => 'stage',
        ]);

        $pipelineMetadata = $this->createMock(PipelineMetadataProvider::class);
        $pipelineMetadata->method('isEnabled')->with('Opportunity')->willReturn(true);
        $pipelineMetadata->method('getStatusField')->with('Opportunity')->willReturn('stage');

        $service = $this->createKanbanService([
            'aclManager' => $aclManager,
            'metadata' => $metadata,
            'entityProvider' => $entityProvider,
            'pipelineMetadata' => $pipelineMetadata,
        ]);

        $this->expectException(ForbiddenSilent::class);
        $service->getData('Opportunity', $this->createPipelineWhereSearchParams('pipe1'));
    }

    public function testGetDataInPipelineModeAllowsWhenNoStatusFieldConfigured(): void
    {
        $aclManager = $this->createPermissiveAclManager();

        $pipeline = $this->createMock(Pipeline::class);
        $pipeline->method('getId')->willReturn('pipeNoStatus1');
        $pipeline->method('get')->willReturnCallback(
            static fn (string $attr): mixed => match ($attr) {
                Pipeline::FIELD_ENTITY_TYPE => 'CustomPipeEntity',
                Pipeline::FIELD_STATUS => Pipeline::STATUS_ACTIVE,
                default => null,
            }
        );

        $entityProvider = $this->createMock(EntityProvider::class);
        $entityProvider->method('getByClass')->with(Pipeline::class, 'pipeNoStatus1')->willReturn($pipeline);

        $expectedResult = new Result([], 0);
        $kanban = $this->createMock(Kanban::class);
        $kanban->method('setEntityType')->willReturnSelf();
        $kanban->method('setSearchParams')->willReturnSelf();
        $kanban->method('setPipelineId')->with('pipeNoStatus1')->willReturnSelf();
        $kanban->method('setCountDisabled')->willReturnSelf();
        $kanban->method('setOrderDisabled')->willReturnSelf();
        $kanban->method('setUserId')->willReturnSelf();
        $kanban->method('setMaxOrderNumber')->willReturnSelf();
        $kanban->method('getResult')->willReturn($expectedResult);

        $injectableFactory = $this->createMock(InjectableFactory::class);
        $injectableFactory->method('create')->with(Kanban::class)->willReturn($kanban);

        $metadata = $this->createMetadataMock([
            'scopes.CustomPipeEntity.object' => true,
        ]);

        $pipelineMetadata = $this->createMock(PipelineMetadataProvider::class);
        $pipelineMetadata->method('isEnabled')->with('CustomPipeEntity')->willReturn(true);
        $pipelineMetadata->method('getStatusField')->with('CustomPipeEntity')->willReturn(null);

        $service = $this->createKanbanService([
            'aclManager' => $aclManager,
            'injectableFactory' => $injectableFactory,
            'metadata' => $metadata,
            'entityProvider' => $entityProvider,
            'pipelineMetadata' => $pipelineMetadata,
        ]);

        $this->assertSame(
            $expectedResult,
            $service->getData('CustomPipeEntity', $this->createPipelineWhereSearchParams('pipeNoStatus1'))
        );
    }

    public function testGetDataRejectsInactivePipeline(): void
    {
        $aclManager = $this->createPermissiveAclManager();

        $inactivePipeline = $this->createMock(Pipeline::class);
        $inactivePipeline->method('getId')->willReturn('inactivePipe1');
        $inactivePipeline->method('get')->willReturnCallback(
            static fn (string $attr): mixed => match ($attr) {
                Pipeline::FIELD_ENTITY_TYPE => 'Opportunity',
                Pipeline::FIELD_STATUS => 'Inactive',
                default => null,
            }
        );

        $entityProvider = $this->createMock(EntityProvider::class);
        $entityProvider
            ->expects($this->once())
            ->method('getByClass')
            ->with(Pipeline::class, 'inactivePipe1')
            ->willReturn($inactivePipeline);

        $injectableFactory = $this->createMock(InjectableFactory::class);
        $injectableFactory->expects($this->never())->method('create');

        $metadata = $this->createMetadataMock([
            'scopes.Opportunity.object' => true,
            'scopes.Opportunity.statusField' => 'stage',
        ]);

        $pipelineMetadata = $this->createMock(PipelineMetadataProvider::class);
        $pipelineMetadata->method('isEnabled')->with('Opportunity')->willReturn(true);

        $service = $this->createKanbanService([
            'aclManager' => $aclManager,
            'injectableFactory' => $injectableFactory,
            'metadata' => $metadata,
            'entityProvider' => $entityProvider,
            'pipelineMetadata' => $pipelineMetadata,
        ]);

        $this->expectException(ForbiddenSilent::class);
        $service->getData('Opportunity', $this->createPipelineWhereSearchParams('inactivePipe1'));
    }

    public function testOrderRejectsStageOfInactivePipeline(): void
    {
        $aclManager = $this->createPermissiveAclManager();

        $stage = $this->createMock(PipelineStage::class);
        $stage->method('getId')->willReturn('inactiveStage1');
        $stage->method('get')->willReturnCallback(
            static fn (string $attr): mixed => match ($attr) {
                PipelineStage::ATTR_PIPELINE_ID => 'inactivePipe1',
                PipelineStage::FIELD_MAPPED_STATUS => 'Prospecting',
                default => null,
            }
        );

        $inactivePipeline = $this->createMock(Pipeline::class);
        $inactivePipeline->method('getId')->willReturn('inactivePipe1');
        $inactivePipeline->method('get')->willReturnCallback(
            static fn (string $attr): mixed => match ($attr) {
                Pipeline::FIELD_ENTITY_TYPE => 'Opportunity',
                Pipeline::FIELD_STATUS => 'Inactive',
                default => null,
            }
        );

        $entityProvider = $this->createMock(EntityProvider::class);
        $entityProvider->method('getByClass')->willReturnCallback(
            static fn (string $class, string $id): Entity => match ([$class, $id]) {
                [PipelineStage::class, 'inactiveStage1'] => $stage,
                [Pipeline::class, 'inactivePipe1'] => $inactivePipeline,
                default => throw new RuntimeException("Unexpected getByClass($class, $id)"),
            }
        );

        $orderer = $this->createMock(Orderer::class);
        $orderer->expects($this->never())->method('setEntityType');

        $metadata = $this->createMetadataMock([
            'scopes.Opportunity.object' => true,
            'scopes.Opportunity.statusField' => 'stage',
        ]);

        $pipelineMetadata = $this->createMock(PipelineMetadataProvider::class);
        $pipelineMetadata->method('isEnabled')->with('Opportunity')->willReturn(true);

        $service = $this->createKanbanService([
            'aclManager' => $aclManager,
            'metadata' => $metadata,
            'orderer' => $orderer,
            'entityProvider' => $entityProvider,
            'pipelineMetadata' => $pipelineMetadata,
        ]);

        $this->expectException(ForbiddenSilent::class);
        $service->order('Opportunity', 'inactiveStage1', ['opp1']);
    }

    public function testGetDataNormalizesPipelineNotFoundToForbiddenSilentForNonAdmin(): void
    {
        $aclManager = $this->createPermissiveAclManager();
        $aclManager->method('checkAdmin')->willReturn(false);

        $entityProvider = $this->createMock(EntityProvider::class);
        $entityProvider
            ->expects($this->once())
            ->method('getByClass')
            ->with(Pipeline::class, 'missingPipe1')
            ->willThrowException(new NotFound());

        $injectableFactory = $this->createMock(InjectableFactory::class);
        $injectableFactory->expects($this->never())->method('create');

        $metadata = $this->createMetadataMock([
            'scopes.Opportunity.object' => true,
            'scopes.Opportunity.statusField' => 'stage',
        ]);

        $pipelineMetadata = $this->createMock(PipelineMetadataProvider::class);
        $pipelineMetadata->method('isEnabled')->with('Opportunity')->willReturn(true);

        $service = $this->createKanbanService([
            'aclManager' => $aclManager,
            'injectableFactory' => $injectableFactory,
            'metadata' => $metadata,
            'entityProvider' => $entityProvider,
            'pipelineMetadata' => $pipelineMetadata,
        ]);

        $this->expectException(ForbiddenSilent::class);
        $service->getData('Opportunity', $this->createPipelineWhereSearchParams('missingPipe1'));
    }

    public function testOrderNormalizesPipelineStageNotFoundToForbiddenSilentForNonAdmin(): void
    {
        $aclManager = $this->createPermissiveAclManager();
        $aclManager->method('checkAdmin')->willReturn(false);

        $entityProvider = $this->createMock(EntityProvider::class);
        $entityProvider
            ->expects($this->once())
            ->method('getByClass')
            ->with(PipelineStage::class, 'missingStage1')
            ->willThrowException(new NotFound());

        $orderer = $this->createMock(Orderer::class);
        $orderer->expects($this->never())->method('setEntityType');

        $metadata = $this->createMetadataMock([
            'scopes.Opportunity.object' => true,
            'scopes.Opportunity.statusField' => 'stage',
        ]);

        $pipelineMetadata = $this->createMock(PipelineMetadataProvider::class);
        $pipelineMetadata->method('isEnabled')->with('Opportunity')->willReturn(true);

        $service = $this->createKanbanService([
            'aclManager' => $aclManager,
            'metadata' => $metadata,
            'orderer' => $orderer,
            'entityProvider' => $entityProvider,
            'pipelineMetadata' => $pipelineMetadata,
        ]);

        $this->expectException(ForbiddenSilent::class);
        $service->order('Opportunity', 'missingStage1', ['opp1']);
    }

    public function testOrderNormalizesStageParentPipelineNotFoundToForbiddenSilentForNonAdmin(): void
    {
        $aclManager = $this->createPermissiveAclManager();
        $aclManager->method('checkAdmin')->willReturn(false);

        $stage = $this->createMock(PipelineStage::class);
        $stage->method('getId')->willReturn('stageWithMissingPipe');
        $stage->method('get')->willReturnCallback(
            static fn (string $attr): mixed => match ($attr) {
                PipelineStage::ATTR_PIPELINE_ID => 'missingPipe1',
                PipelineStage::FIELD_MAPPED_STATUS => 'Prospecting',
                default => null,
            }
        );

        $entityProvider = $this->createMock(EntityProvider::class);
        $entityProvider->method('getByClass')->willReturnCallback(
            static function (string $class, string $id) use ($stage): Entity {
                if ($class === PipelineStage::class && $id === 'stageWithMissingPipe') {
                    return $stage;
                }

                throw new NotFound();
            }
        );

        $orderer = $this->createMock(Orderer::class);
        $orderer->expects($this->never())->method('setEntityType');

        $metadata = $this->createMetadataMock([
            'scopes.Opportunity.object' => true,
            'scopes.Opportunity.statusField' => 'stage',
        ]);

        $pipelineMetadata = $this->createMock(PipelineMetadataProvider::class);
        $pipelineMetadata->method('isEnabled')->with('Opportunity')->willReturn(true);

        $service = $this->createKanbanService([
            'aclManager' => $aclManager,
            'metadata' => $metadata,
            'orderer' => $orderer,
            'entityProvider' => $entityProvider,
            'pipelineMetadata' => $pipelineMetadata,
        ]);

        $this->expectException(ForbiddenSilent::class);
        $service->order('Opportunity', 'stageWithMissingPipe', ['opp1']);
    }

    public function testGetDataPreservesPipelineNotFoundForAdmin(): void
    {
        $aclManager = $this->createPermissiveAclManager();
        $aclManager->method('checkAdmin')->willReturn(true);

        $entityProvider = $this->createMock(EntityProvider::class);
        $entityProvider
            ->expects($this->once())
            ->method('getByClass')
            ->with(Pipeline::class, 'missingPipeAdmin')
            ->willThrowException(new NotFound());

        $metadata = $this->createMetadataMock([
            'scopes.Opportunity.object' => true,
            'scopes.Opportunity.statusField' => 'stage',
        ]);

        $pipelineMetadata = $this->createMock(PipelineMetadataProvider::class);
        $pipelineMetadata->method('isEnabled')->with('Opportunity')->willReturn(true);

        $service = $this->createKanbanService([
            'aclManager' => $aclManager,
            'metadata' => $metadata,
            'entityProvider' => $entityProvider,
            'pipelineMetadata' => $pipelineMetadata,
        ]);

        $this->expectException(NotFound::class);
        $service->getData('Opportunity', $this->createPipelineWhereSearchParams('missingPipeAdmin'));
    }

    // -------------------------------------------------------------------------
    // 9. K3: Edge-case crashes, portability, nested AND, input validation
    // -------------------------------------------------------------------------

    public function testOrdererMinOrderQueryFiltersNullOrderRows(): void
    {
        $harness = $this->buildOrdererHarness(existingMinOrder: 1);

        $harness['processor']
            ->setEntityType('Lead')
            ->setGroup('New')
            ->setUserId('user1')
            ->order(['id1']);

        $this->assertSame([
            'entityType' => 'Lead',
            'userId' => 'user1',
            'group' => 'New',
            'order!=' => null,
        ], $harness['kanbanSelectWhere']);
    }

    public function testOrdererHandlesNegativeOffsetWhenMinOrderExceedsCount(): void
    {
        $harness = $this->buildOrdererHarness(existingMinOrder: 5);

        $harness['processor']
            ->setEntityType('Lead')
            ->setGroup('New')
            ->setUserId('user1')
            ->order(['id1', 'id2']);

        // Expect: [0] delete entityId IN [...], [1] update ADD:(order, -3), [2] delete order > 50
        // No overflow delete before update since offset = 2 - 5 = -3 <= 0
        $this->assertCount(3, $harness['executedQueries']);
        $this->assertSame('delete', $harness['executedQueries'][0]['type']);
        $this->assertSame('update', $harness['executedQueries'][1]['type']);
        $this->assertSame(['order:' => 'ADD:(order, -3)'], $harness['executedQueries'][1]['set'] ?? null);
        $this->assertSame('delete', $harness['executedQueries'][2]['type']);
        $this->assertSame(50, $harness['executedQueries'][2]['where']['order>']);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function nonObjectJsonBodyProvider(): array
    {
        return [
            'json array' => ['["Lead", "New", ["id1"]]'],
            'json empty array' => ['[]'],
            'json int' => ['123'],
            'json string' => ['"Lead"'],
            'json null' => ['null'],
            'invalid json' => ['{invalid'],
        ];
    }

    #[DataProvider('nonObjectJsonBodyProvider')]
    public function testPutOrderRejectsNonObjectOrInvalidJsonBody(string $rawBody): void
    {
        $service = $this->createMock(KanbanService::class);
        $service->expects($this->never())->method('order');

        $request = $this->createMock(Request::class);
        $request->method('getContentType')->willReturn(ContentType::APPLICATION_JSON);
        $request->method('getBodyContents')->willReturn($rawBody);
        $request->method('getParsedBody')->willReturn((object) [
            'entityType' => 'Lead',
            'group' => 'New',
            'ids' => ['id1'],
        ]);

        $action = new PutOrder($service);

        $this->expectException(BadRequest::class);
        $action->process($request);
    }

    public function testPutOrderRejectsExcessiveIdsCount(): void
    {
        $service = $this->createMock(KanbanService::class);
        $service->expects($this->never())->method('order');

        $action = new PutOrder($service);

        $request = $this->createRequestWithBody((object) [
            'entityType' => 'Lead',
            'group' => 'New',
            'ids' => array_fill(0, 10001, 'id1'),
        ]);

        $this->expectException(BadRequest::class);
        $action->process($request);
    }

    public function testPutOrderRejectsOverlongId(): void
    {
        $service = $this->createMock(KanbanService::class);
        $service->expects($this->never())->method('order');

        $action = new PutOrder($service);

        $request = $this->createRequestWithBody((object) [
            'entityType' => 'Lead',
            'group' => 'New',
            'ids' => [str_repeat('a', 256)],
        ]);

        $this->expectException(BadRequest::class);
        $action->process($request);
    }

    public function testOrdererRejectsOverlongIdBeyondDefaultLength(): void
    {
        $harness = $this->buildOrdererHarness();
        $harness['txManager']->expects($this->never())->method('run');

        $this->expectException(BadRequest::class);

        $harness['processor']
            ->setEntityType('Lead')
            ->setGroup('New')
            ->setUserId('user1')
            ->order([str_repeat('a', 25)]);
    }

    public function testOrdererRespectsConfiguredRecordIdLengthAndUuidLength(): void
    {
        $uuidHarness = $this->buildOrdererHarness(
            extraMetadata: ['app.recordId.type' => 'uuid4']
        );

        $validUuid = '550e8400-e29b-41d4-a716-446655440000';
        $uuidHarness['processor']
            ->setEntityType('Lead')
            ->setGroup('New')
            ->setUserId('user1')
            ->order([$validUuid]);

        $this->assertCount(1, $uuidHarness['insertedItems']);
        $this->assertSame($validUuid, $uuidHarness['insertedItems'][0]['entityId']);

        $shortHarness = $this->buildOrdererHarness(
            extraMetadata: ['app.recordId.length' => 17]
        );
        $shortHarness['txManager']->expects($this->never())->method('run');

        $this->expectException(BadRequest::class);

        $shortHarness['processor']
            ->setEntityType('Lead')
            ->setGroup('New')
            ->setUserId('user1')
            ->order([str_repeat('x', 18)]);
    }

    public function testOrdererRejectsExcessiveIdsCount(): void
    {
        $harness = $this->buildOrdererHarness();
        $harness['txManager']->expects($this->never())->method('run');

        $this->expectException(BadRequest::class);

        $harness['processor']
            ->setEntityType('Lead')
            ->setGroup('New')
            ->setUserId('user1')
            ->order(array_fill(0, 10001, 'id1'));
    }

    public function testGetDataExtractsPipelineIdFromNestedAndWhereGroups(): void
    {
        $aclManager = $this->createPermissiveAclManager();

        $oppPipeline = $this->createMock(Pipeline::class);
        $oppPipeline->method('getId')->willReturn('oppPipeNested');
        $oppPipeline->method('get')->willReturnCallback(
            static fn (string $attr): mixed => match ($attr) {
                Pipeline::FIELD_ENTITY_TYPE => 'Opportunity',
                Pipeline::FIELD_STATUS => Pipeline::STATUS_ACTIVE,
                default => null,
            }
        );

        $entityProvider = $this->createMock(EntityProvider::class);
        $entityProvider
            ->expects($this->once())
            ->method('getByClass')
            ->with(Pipeline::class, 'oppPipeNested')
            ->willReturn($oppPipeline);

        $expectedResult = new Result([], 0);
        $kanban = $this->createMock(Kanban::class);
        $kanban->method('setEntityType')->willReturnSelf();
        $kanban->method('setSearchParams')->willReturnSelf();
        $kanban->expects($this->once())->method('setPipelineId')->with('oppPipeNested')->willReturnSelf();
        $kanban->method('setCountDisabled')->willReturnSelf();
        $kanban->method('setOrderDisabled')->willReturnSelf();
        $kanban->method('setUserId')->willReturnSelf();
        $kanban->method('setMaxOrderNumber')->willReturnSelf();
        $kanban->method('getResult')->willReturn($expectedResult);

        $injectableFactory = $this->createMock(InjectableFactory::class);
        $injectableFactory->method('create')->with(Kanban::class)->willReturn($kanban);

        $metadata = $this->createMetadataMock([
            'scopes.Opportunity.object' => true,
            'scopes.Opportunity.statusField' => 'stage',
        ]);

        $pipelineMetadata = $this->createMock(PipelineMetadataProvider::class);
        $pipelineMetadata->method('isEnabled')->with('Opportunity')->willReturn(true);

        $service = $this->createKanbanService([
            'aclManager' => $aclManager,
            'injectableFactory' => $injectableFactory,
            'metadata' => $metadata,
            'entityProvider' => $entityProvider,
            'pipelineMetadata' => $pipelineMetadata,
        ]);

        $searchParams = SearchParams::create()->withWhere(
            WhereItem::fromRaw([
                'type' => 'and',
                'value' => [
                    [
                        'type' => 'equals',
                        'attribute' => 'assignedUserId',
                        'value' => 'user1',
                    ],
                    [
                        'type' => 'and',
                        'value' => [
                            [
                                'type' => 'and',
                                'value' => [
                                    [
                                        'type' => 'equals',
                                        'attribute' => 'pipelineId',
                                        'value' => 'oppPipeNested',
                                    ],
                                ],
                            ],
                        ],
                    ],
                ],
            ])
        );

        $this->assertSame($expectedResult, $service->getData('Opportunity', $searchParams));
    }

    public function testGetDataIgnoresPipelineIdInOrGroupAndBeyondDepthCap(): void
    {
        $aclManager = $this->createPermissiveAclManager();

        $entityProvider = $this->createMock(EntityProvider::class);
        $entityProvider->expects($this->never())->method('getByClass');

        $expectedResult = new Result([], 0);
        $kanban = $this->createMock(Kanban::class);
        $kanban->method('setEntityType')->willReturnSelf();
        $kanban->method('setSearchParams')->willReturnSelf();
        $kanban->expects($this->exactly(2))->method('setPipelineId')->with(null)->willReturnSelf();
        $kanban->method('setCountDisabled')->willReturnSelf();
        $kanban->method('setOrderDisabled')->willReturnSelf();
        $kanban->method('setUserId')->willReturnSelf();
        $kanban->method('setMaxOrderNumber')->willReturnSelf();
        $kanban->method('getResult')->willReturn($expectedResult);

        $injectableFactory = $this->createMock(InjectableFactory::class);
        $injectableFactory->method('create')->with(Kanban::class)->willReturn($kanban);

        $metadata = $this->createMetadataMock([
            'scopes.Opportunity.object' => true,
            'scopes.Opportunity.statusField' => 'stage',
        ]);

        $pipelineMetadata = $this->createMock(PipelineMetadataProvider::class);
        $pipelineMetadata->method('isEnabled')->with('Opportunity')->willReturn(true);

        $service = $this->createKanbanService([
            'aclManager' => $aclManager,
            'injectableFactory' => $injectableFactory,
            'metadata' => $metadata,
            'entityProvider' => $entityProvider,
            'pipelineMetadata' => $pipelineMetadata,
        ]);

        $orSearchParams = SearchParams::create()->withWhere(
            WhereItem::fromRaw([
                'type' => 'and',
                'value' => [
                    [
                        'type' => 'or',
                        'value' => [
                            [
                                'type' => 'equals',
                                'attribute' => 'pipelineId',
                                'value' => 'pipeInOr',
                            ],
                        ],
                    ],
                ],
            ])
        );
        $service->getData('Opportunity', $orSearchParams);

        $node = [
            'type' => 'equals',
            'attribute' => 'pipelineId',
            'value' => 'tooDeepPipe',
        ];
        for ($i = 0; $i < 12; $i++) {
            $node = [
                'type' => 'and',
                'value' => [$node],
            ];
        }
        $deepSearchParams = SearchParams::create()->withWhere(WhereItem::fromRaw($node));
        $service->getData('Opportunity', $deepSearchParams);
    }

    public function testKanbanServiceParsesNumericStringKanbanMaxOrderNumberInGetDataAndOrder(): void
    {
        $aclManager = $this->createPermissiveAclManager();

        $config = $this->createMock(Config::class);
        $config->method('get')->with('kanbanMaxOrderNumber')->willReturn(' 120 ');

        $expectedResult = new Result([], 0);
        $kanban = $this->createMock(Kanban::class);
        $kanban->method('setEntityType')->willReturnSelf();
        $kanban->method('setSearchParams')->willReturnSelf();
        $kanban->method('setPipelineId')->willReturnSelf();
        $kanban->method('setCountDisabled')->willReturnSelf();
        $kanban->method('setOrderDisabled')->willReturnSelf();
        $kanban->method('setUserId')->willReturnSelf();
        $kanban->expects($this->once())->method('setMaxOrderNumber')->with(120)->willReturnSelf();
        $kanban->method('getResult')->willReturn($expectedResult);

        $injectableFactory = $this->createMock(InjectableFactory::class);
        $injectableFactory->method('create')->with(Kanban::class)->willReturn($kanban);

        $processor = $this->createMock(OrdererProcessor::class);
        $processor->method('setGroup')->willReturnSelf();
        $processor->method('setIsPipeline')->willReturnSelf();
        $processor->method('setUserId')->willReturnSelf();
        $processor->expects($this->once())->method('setMaxNumber')->with(120)->willReturnSelf();
        $processor->expects($this->once())->method('order')->with(['lead1']);

        $orderer = $this->createMock(Orderer::class);
        $orderer->method('setEntityType')->willReturn($processor);

        $metadata = $this->createMetadataMock([
            'scopes.Lead.object' => true,
            'scopes.Lead.statusField' => 'status',
        ]);

        $pipelineMetadata = $this->createMock(PipelineMetadataProvider::class);
        $pipelineMetadata->method('isEnabled')->with('Lead')->willReturn(false);

        $service = $this->createKanbanService([
            'aclManager' => $aclManager,
            'injectableFactory' => $injectableFactory,
            'config' => $config,
            'metadata' => $metadata,
            'orderer' => $orderer,
            'pipelineMetadata' => $pipelineMetadata,
        ]);

        $this->assertSame($expectedResult, $service->getData('Lead', SearchParams::create()));
        $service->order('Lead', 'New', ['lead1']);
    }

    public function testKanbanServiceRejectsNonDigitOrOverflowKanbanMaxOrderNumberStrings(): void
    {
        $aclManager = $this->createPermissiveAclManager();

        $config = $this->createMock(Config::class);
        $config->method('get')->with('kanbanMaxOrderNumber')->willReturnOnConsecutiveCalls(
            '-5',
            '99999999999999999999999999999999',
            'abc',
        );

        $expectedResult = new Result([], 0);
        $kanban = $this->createMock(Kanban::class);
        $kanban->method('setEntityType')->willReturnSelf();
        $kanban->method('setSearchParams')->willReturnSelf();
        $kanban->method('setPipelineId')->willReturnSelf();
        $kanban->method('setCountDisabled')->willReturnSelf();
        $kanban->method('setOrderDisabled')->willReturnSelf();
        $kanban->method('setUserId')->willReturnSelf();
        $kanban->expects($this->exactly(3))->method('setMaxOrderNumber')->with(null)->willReturnSelf();
        $kanban->method('getResult')->willReturn($expectedResult);

        $injectableFactory = $this->createMock(InjectableFactory::class);
        $injectableFactory->method('create')->with(Kanban::class)->willReturn($kanban);

        $metadata = $this->createMetadataMock([
            'scopes.Lead.object' => true,
            'scopes.Lead.statusField' => 'status',
        ]);

        $pipelineMetadata = $this->createMock(PipelineMetadataProvider::class);
        $pipelineMetadata->method('isEnabled')->with('Lead')->willReturn(false);

        $service = $this->createKanbanService([
            'aclManager' => $aclManager,
            'injectableFactory' => $injectableFactory,
            'config' => $config,
            'metadata' => $metadata,
            'pipelineMetadata' => $pipelineMetadata,
        ]);

        $service->getData('Lead', SearchParams::create());
        $service->getData('Lead', SearchParams::create());
        $service->getData('Lead', SearchParams::create());
    }

    public function testKanbanCountDisabledGuardsPhpIntMaxOverflow(): void
    {
        $capturedMaxSize = null;

        $baseQuery = Select::fromRaw(['from' => 'Lead']);

        $selectBuilder = $this->createMock(SelectBuilder::class);
        $selectBuilder->method('from')->willReturnSelf();
        $selectBuilder->method('withStrictAccessControl')->willReturnSelf();
        $selectBuilder->method('withSearchParams')->willReturnCallback(
            static function (SearchParams $params) use (&$capturedMaxSize, $selectBuilder): SelectBuilder {
                $capturedMaxSize = $params->getMaxSize();

                return $selectBuilder;
            }
        );
        $selectBuilder->method('withAdditionalApplierClassNameList')->willReturnSelf();
        $selectBuilder->method('build')->willReturn($baseQuery);

        $selectBuilderFactory = $this->createMock(SelectBuilderFactory::class);
        $selectBuilderFactory->method('create')->willReturn($selectBuilder);

        $ormSelectBuilder = $this->createMock(OrmSelectBuilder::class);
        $ormSelectBuilder->method('clone')->willReturnSelf();
        $ormSelectBuilder->method('where')->willReturnSelf();
        $ormSelectBuilder->method('leftJoin')->willReturnSelf();
        $ormSelectBuilder->method('order')->willReturnSelf();
        $ormSelectBuilder->method('build')->willReturn($baseQuery);

        $queryBuilder = $this->createMock(QueryBuilder::class);
        $queryBuilder->method('select')->willReturn($ormSelectBuilder);

        $rdbSelectBuilder = $this->createMock(RDBSelectBuilder::class);
        $rdbSelectBuilder->method('find')->willReturn(new EntityCollection());

        $repository = $this->createMock(RDBRepository::class);
        $repository->method('clone')->willReturn($rdbSelectBuilder);

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getQueryBuilder')->willReturn($queryBuilder);
        $entityManager->method('getRDBRepository')->willReturn($repository);

        $listLoadProcessor = $this->createMock(ListLoadProcessor::class);
        $recordService = $this->createMock(RecordService::class);
        $recordServiceContainer = $this->createMock(RecordServiceContainer::class);
        $recordServiceContainer->method('get')->willReturn($recordService);

        $applierProvider = $this->createMock(ApplierClassNameListProvider::class);
        $applierProvider->method('get')->willReturn([]);

        $metadataProvider = $this->createMock(MetadataProvider::class);
        $metadataProvider->method('getStatusField')->willReturn('status');
        $metadataProvider->method('getStatusList')->willReturn(['New']);

        $pipelineDataProvider = $this->createMock(PipelineDataProvider::class);
        $pipelineDataProvider->method('get')->willReturn([]);

        $kanban = new Kanban(
            selectBuilderFactory: $selectBuilderFactory,
            entityManager: $entityManager,
            listLoadProcessor: $listLoadProcessor,
            recordServiceContainer: $recordServiceContainer,
            applierClassNameListProvider: $applierProvider,
            metadataProvider: $metadataProvider,
            pipelineDataProvider: $pipelineDataProvider,
        );

        $result = $kanban
            ->setEntityType('Lead')
            ->setSearchParams(SearchParams::create()->withMaxSize(PHP_INT_MAX))
            ->setCountDisabled(true)
            ->setOrderDisabled(true)
            ->getResult();

        $this->assertSame(PHP_INT_MAX, $capturedMaxSize);
        $this->assertSame(Collection::TOTAL_HAS_NO_MORE, $result->getTotal());
    }
}
