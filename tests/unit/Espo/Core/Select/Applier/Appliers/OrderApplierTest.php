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

namespace tests\unit\Espo\Core\Select\Applier\Appliers;

use Espo\Core\Acl\SystemRestriction;
use Espo\Core\AclManager;
use Espo\Core\Exceptions\BadRequest;
use Espo\Entities\User;
use Espo\ORM\Query\Part\OrderList;
use Espo\ORM\Query\Part\Order;
use Espo\Core\Select\Order\Applier as OrderApplier;
use Espo\Core\Select\Order\Item;
use Espo\Core\Select\Order\ItemConverter;
use Espo\Core\Select\Order\ItemConverterFactory;
use Espo\Core\Select\Order\MetadataProvider;
use Espo\Core\Select\Order\Orderer;
use Espo\Core\Select\Order\OrdererFactory;
use Espo\Core\Select\Order\Params as OrderParams;
use Espo\Core\Select\SearchParams;
use Espo\ORM\Query\SelectBuilder as QueryBuilder;
use PHPUnit\Framework\TestCase;

class OrderApplierTest extends TestCase
{
    private ?OrdererFactory $ordererFactory = null;

    private $metadataProvider;
    private $itemConverterFactory;
    private $queryBuilder;
    private $params;
    private $entityType;
    private $applier;

    protected function setUp(): void
    {
        $this->metadataProvider = $this->createMock(MetadataProvider::class);
        $this->itemConverterFactory = $this->createMock(ItemConverterFactory::class);
        $this->ordererFactory = $this->createMock(OrdererFactory::class);
        $this->queryBuilder = $this->createMock(QueryBuilder::class);
        $this->params = $this->createMock(OrderParams::class);

        $aclManager = $this->createMock(AclManager::class);
        $user = $this->createMock(User::class);

        $restriction = $this->createMock(SystemRestriction::class);
        $restriction
            ->method('checkFieldRead')
            ->willReturn(true);
        $restriction
            ->method('checkAttributeRead')
            ->willReturn(true);

        $this->entityType = 'Test';

        $this->applier = new OrderApplier(
            entityType: $this->entityType,
            metadataProvider: $this->metadataProvider,
            itemConverterFactory: $this->itemConverterFactory,
            ordererFactory: $this->ordererFactory,
            aclManager: $aclManager,
            user: $user,
            systemRestriction: $restriction,
        );
    }

    public function testApplyDefault()
    {
        $order = SearchParams::ORDER_DESC;

        $this->params
            ->expects($this->any())
            ->method('forceDefault')
            ->willReturn(true);

        $this->params
            ->expects($this->any())
            ->method('getOrder')
            ->willReturn($order);

        $this->metadataProvider
            ->expects($this->any())
            ->method('getDefaultOrderBy')
            ->with($this->entityType)
            ->willReturn('testField');

        $this->initApplyOrderTest('testField', $order, 'varchar');

        $this->applier->apply($this->queryBuilder, $this->params);
    }

    public function testApply1()
    {
        $order = SearchParams::ORDER_DESC;
        $orderBy = 'testField';

        $this->params
            ->expects($this->any())
            ->method('forceDefault')
            ->willReturn(false);

        $this->params
            ->expects($this->any())
            ->method('getOrder')
            ->willReturn($order);

        $this->params
            ->expects($this->any())
            ->method('getOrderBy')
            ->willReturn($orderBy);

        $this->metadataProvider
            ->expects($this->any())
            ->method('getDefaultOrderBy')
            ->with($this->entityType)
            ->willReturn($orderBy);

        $this->initApplyOrderTest($orderBy, $order, 'varchar');

        $this->applier->apply($this->queryBuilder, $this->params);
    }

    public function testApplyWithConverter()
    {
        $order = SearchParams::ORDER_DESC;
        $orderBy = 'testField';

        $this->params
            ->expects($this->any())
            ->method('forceDefault')
            ->willReturn(false);

        $this->params
            ->expects($this->any())
            ->method('getOrder')
            ->willReturn($order);

        $this->params
            ->expects($this->any())
            ->method('getOrderBy')
            ->willReturn($orderBy);

        $this->metadataProvider
            ->expects($this->any())
            ->method('getDefaultOrderBy')
            ->with($this->entityType)
            ->willReturn($orderBy);

        $converterResult = OrderList::create([
            Order::fromString('hello')->withDesc(),
        ]);

        $this->initApplyOrderTest($orderBy, $order, 'varchar', $converterResult);

        $this->applier->apply($this->queryBuilder, $this->params);
    }

    public function testApplyNotExisting()
    {
        $order = SearchParams::ORDER_DESC;
        $orderBy = 'testField';

        $this->params
            ->expects($this->any())
            ->method('forceDefault')
            ->willReturn(false);

        $this->params
            ->expects($this->any())
            ->method('getOrder')
            ->willReturn($order);

        $this->params
            ->expects($this->any())
            ->method('getOrderBy')
            ->willReturn($orderBy);

        $this->metadataProvider
            ->expects($this->any())
            ->method('getDefaultOrderBy')
            ->with($this->entityType)
            ->willReturn($orderBy);

        $this->initApplyOrderTest($orderBy, $order, 'varchar', null, true);

        $this->applier->apply($this->queryBuilder, $this->params);
    }

    public function testApplyWithOrderer()
    {
        $order = SearchParams::ORDER_DESC;
        $orderBy = 'testField';

        $this->params
            ->expects($this->any())
            ->method('forceDefault')
            ->willReturn(false);

        $this->params
            ->expects($this->any())
            ->method('getOrder')
            ->willReturn($order);

        $this->params
            ->expects($this->any())
            ->method('getOrderBy')
            ->willReturn($orderBy);

        $this->ordererFactory
            ->expects($this->once())
            ->method('has')
            ->with($this->entityType, $orderBy)
            ->willReturn(true);

        $orderer = $this->createMock(Orderer::class);

        $this->ordererFactory
            ->expects($this->once())
            ->method('create')
            ->with($this->entityType, $orderBy)
            ->willReturn($orderer);

        $orderer
            ->expects($this->once())
            ->method('apply')
            ->with($this->queryBuilder, Item::create($orderBy, $order));

        $this->applier->apply($this->queryBuilder, $this->params);
    }

    protected function initApplyOrderTest(
        string $orderBy,
        string $order,
        string $fieldType,
        ?OrderList $converterResult = null,
        bool $notExisting = false
    ) {
        $this->metadataProvider
            ->expects($this->any())
            ->method('getFieldType')
            ->with($this->entityType, $orderBy)
            ->willReturn($fieldType);

        $this->itemConverterFactory
            ->expects($this->once())
            ->method('has')
            ->with($this->entityType, $orderBy)
            ->willReturn(
                (bool) $converterResult
            );

            $this->metadataProvider
                ->expects($this->any())
                ->method('hasAttribute')
                ->willReturnMap(
                        [
                            [$this->entityType, $orderBy, !$notExisting],
                            [$this->entityType, 'id', true],
                        ]
                );

        if ($converterResult) {
            $converter = $this->createMock(ItemConverter::class);

            $this->itemConverterFactory
                ->expects($this->once())
                ->method('create')
                ->with($this->entityType, $orderBy)
                ->willReturn($converter);

            $item = Item::create($orderBy, $order);

            $converter
                ->expects($this->once())
                ->method('convert')
                ->with($item)
                ->willReturn($converterResult);
        } else {
            if ($notExisting) {
                $this->expectException(BadRequest::class);

                return;
            }

            $this->metadataProvider
                ->expects($this->once())
                ->method('isAttributeParamUniqueTrue')
                ->with($this->entityType, $orderBy)
                ->willReturn(false);
        }

        $expectedOrderBy = ($converterResult ? $this->orderListToArray($converterResult): null)
            ?? [[$orderBy, $order]];

        $expectedOrderBy[] = ['id', $order];

        $this->queryBuilder
            ->expects($this->once())
            ->method('order')
            ->with($expectedOrderBy);
    }

    private function orderListToArray(OrderList $orderList): array
    {
        $list = [];

        foreach ($orderList as $order) {
            $list[] = [
                $order->getExpression()->getValue(),
                $order->getDirection(),
            ];
        }

        return $list;
    }

    public function testB1lOrderApplierRejectsForbiddenAndRestrictedSubAttributes(): void
    {
        // 1. Permission-checked mode: field check returns true for sub-attribute 'lastName',
        //    but 'lastName' is in getScopeForbiddenAttributeList() -> must throw Forbidden.
        $metadataProvider = $this->createMock(MetadataProvider::class);
        $metadataProvider->method('hasAttribute')->willReturn(true);

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('checkField')->willReturn(true);
        $aclManager->method('getScopeForbiddenAttributeList')->willReturn(['lastName', 'firstName']);

        $restriction = $this->createMock(SystemRestriction::class);
        $restriction->method('checkFieldRead')->willReturn(true);
        $restriction->method('checkAttributeRead')->willReturn(true);

        $applier = new OrderApplier(
            entityType: 'Contact',
            metadataProvider: $metadataProvider,
            itemConverterFactory: $this->createMock(ItemConverterFactory::class),
            ordererFactory: $this->createMock(OrdererFactory::class),
            aclManager: $aclManager,
            user: $this->createMock(User::class),
            systemRestriction: $restriction,
        );

        $params = $this->createMock(OrderParams::class);
        $params->method('forceDefault')->willReturn(false);
        $params->method('getOrderBy')->willReturn('lastName');
        $params->method('getOrder')->willReturn(SearchParams::ORDER_ASC);
        $params->method('applyPermissionCheck')->willReturn(true);

        $aclBlocked = false;
        try {
            $applier->apply($this->createMock(QueryBuilder::class), $params);
        } catch (\Espo\Core\Exceptions\Forbidden) {
            $aclBlocked = true;
        }
        $this->assertTrue(
            $aclBlocked,
            'B1l/DEFECT-1: Order\\Applier must reject ordering by an attribute in getScopeForbiddenAttributeList().'
        );

        // 2. Non-permission-checked (Formula/system) mode: checkFieldRead('User', 'userDataId') is true,
        //    but checkAttributeRead('User', 'userDataId') is false -> must throw Forbidden.
        $restriction2 = $this->createMock(SystemRestriction::class);
        $restriction2->method('checkFieldRead')->willReturn(true);
        $restriction2->method('checkAttributeRead')
            ->willReturnCallback(static fn (string $et, string $attr): bool => $attr !== 'userDataId');

        $applier2 = new OrderApplier(
            entityType: 'User',
            metadataProvider: $metadataProvider,
            itemConverterFactory: $this->createMock(ItemConverterFactory::class),
            ordererFactory: $this->createMock(OrdererFactory::class),
            aclManager: $this->createMock(AclManager::class),
            user: $this->createMock(User::class),
            systemRestriction: $restriction2,
        );

        $params2 = $this->createMock(OrderParams::class);
        $params2->method('forceDefault')->willReturn(false);
        $params2->method('getOrderBy')->willReturn('userDataId');
        $params2->method('getOrder')->willReturn(SearchParams::ORDER_ASC);
        $params2->method('applyPermissionCheck')->willReturn(false);

        $sysBlocked = false;
        try {
            $applier2->apply($this->createMock(QueryBuilder::class), $params2);
        } catch (\Espo\Core\Exceptions\Forbidden) {
            $sysBlocked = true;
        }
        $this->assertTrue(
            $sysBlocked,
            'B1l/DEFECT-1: Order\\Applier must reject ordering by a SystemRestriction-forbidden attribute.'
        );
    }

    public function testOrderApplierEnforcesLinkForeignPersonNameAddressAndDefaultFallback(): void
    {
        $ormMetadata = new \Espo\ORM\Metadata(
            new class implements \Espo\ORM\MetadataDataProvider {
                /** @return array<string, mixed> */
                public function get(): array
                {
                        return [
                            'Case' => [
                                'fields' => [
                                    'account' => ['type' => 'link'],
                                    'contact' => ['type' => 'link'],
                                    'billingAddress' => ['type' => 'address'],
                                    'name' => ['type' => 'varchar'],
                                ],
                                'attributes' => [
                                    'id' => ['type' => 'id'],
                                    'name' => ['type' => 'varchar'],
                                    'accountId' => ['type' => 'foreignId'],
                                    'accountName' => ['type' => 'foreign', 'relation' => 'account', 'foreign' => 'name'],
                                    'contactId' => ['type' => 'foreignId'],
                                    'contactName' => ['type' => 'foreign', 'relation' => 'contact', 'foreign' => 'name'],
                                    'billingAddressCountry' => ['type' => 'varchar'],
                                    'billingAddressCity' => ['type' => 'varchar'],
                                    'billingAddressStreet' => ['type' => 'varchar'],
                                ],
                                'relations' => [
                                    'account' => ['type' => 'belongsTo', 'entity' => 'Account', 'key' => 'accountId'],
                                    'contact' => ['type' => 'belongsTo', 'entity' => 'Contact', 'key' => 'contactId'],
                                ],
                            ],
                            'Account' => [
                                'fields' => ['name' => ['type' => 'varchar']],
                                'attributes' => ['id' => ['type' => 'id'], 'name' => ['type' => 'varchar']],
                                'relations' => [],
                            ],
                            'Contact' => [
                                'fields' => ['name' => ['type' => 'personName']],
                                'attributes' => [
                                    'id' => ['type' => 'id'],
                                    'name' => ['type' => 'varchar', 'selectForeign' => ['select' => 'firstName']],
                                    'firstName' => ['type' => 'varchar'],
                                    'lastName' => ['type' => 'varchar'],
                                ],
                                'relations' => [],
                            ],
                        ];
                }
            }
        );

        $em = $this->createMock(\Espo\ORM\EntityManager::class);
        $em->method('getMetadata')->willReturn($ormMetadata);

        $meta = $this->createMock(\Espo\Core\Utils\Metadata::class);
        $meta->method('get')->willReturnCallback(static function (string|array $path): mixed {
            $key = is_array($path) ? implode('.', $path) : $path;

            return match ($key) {
                'entityDefs.Case.fields.account.type' => 'link',
                'entityDefs.Case.fields.contact.type' => 'link',
                'entityDefs.Case.fields.billingAddress.type' => 'address',
                'entityDefs.Contact.fields.name.type' => 'personName',
                'entityDefs.Contact.collection.orderBy' => 'name',
                'entityDefs.Contact.collection.order' => 'asc',
                default => null,
            };
        });

        $metadataProvider = new MetadataProvider($meta, $em);

        $restriction = $this->createMock(SystemRestriction::class);
        $restriction->method('checkFieldRead')->willReturn(true);
        $restriction->method('checkAttributeRead')->willReturn(true);
        $restriction->method('checkLinkRead')->willReturn(true);

        // 1. LINK orderBy='account' rewritten to accountName must check Account scope READ and Account.name READ.
        $user = $this->createMock(User::class);
        $aclDenyAccountScope = $this->createMock(AclManager::class);
        $aclDenyAccountScope->method('checkField')->willReturn(true);
        $aclDenyAccountScope->method('checkLink')->willReturn(true);
        $aclDenyAccountScope->method('checkScope')->willReturnCallback(
            static fn (User $u, string $scope): bool => $scope !== 'Account'
        );
        $aclDenyAccountScope->method('getScopeForbiddenFieldList')->willReturn([]);
        $aclDenyAccountScope->method('getScopeForbiddenAttributeList')->willReturn([]);
        $aclDenyAccountScope->method('getScopeForbiddenLinkList')->willReturn([]);

        $caseApplier = new OrderApplier(
            entityType: 'Case',
            metadataProvider: $metadataProvider,
            itemConverterFactory: $this->createMock(ItemConverterFactory::class),
            ordererFactory: $this->createMock(OrdererFactory::class),
            aclManager: $aclDenyAccountScope,
            user: $user,
            systemRestriction: $restriction,
        );

        $paramsAccount = $this->createMock(OrderParams::class);
        $paramsAccount->method('forceDefault')->willReturn(false);
        $paramsAccount->method('getOrderBy')->willReturn('account');
        $paramsAccount->method('getOrder')->willReturn(SearchParams::ORDER_ASC);
        $paramsAccount->method('applyPermissionCheck')->willReturn(true);

        $threwLinkScope = false;
        try {
            $caseApplier->apply($this->createMock(QueryBuilder::class), $paramsAccount);
        } catch (\Espo\Core\Exceptions\Forbidden) {
            $threwLinkScope = true;
        }
        $this->assertTrue($threwLinkScope, 'LINK orderBy=account must throw Forbidden when Account scope READ is denied.');

        // 2. Direct FOREIGN orderBy='accountName' must enforce Account.name READ ACL.
        $aclDenyAccountName = $this->createMock(AclManager::class);
        $aclDenyAccountName->method('checkField')->willReturnCallback(
            static fn (User $u, string $s, string $f): bool => !($s === 'Account' && $f === 'name')
        );
        $aclDenyAccountName->method('checkLink')->willReturn(true);
        $aclDenyAccountName->method('checkScope')->willReturn(true);
        $aclDenyAccountName->method('getScopeForbiddenFieldList')->willReturn([]);
        $aclDenyAccountName->method('getScopeForbiddenAttributeList')->willReturnCallback(
            static fn (User $u, string $s): array => $s === 'Account' ? ['name'] : []
        );
        $aclDenyAccountName->method('getScopeForbiddenLinkList')->willReturn([]);

        $caseApplier2 = new OrderApplier(
            entityType: 'Case',
            metadataProvider: $metadataProvider,
            itemConverterFactory: $this->createMock(ItemConverterFactory::class),
            ordererFactory: $this->createMock(OrdererFactory::class),
            aclManager: $aclDenyAccountName,
            user: $user,
            systemRestriction: $restriction,
        );

        $paramsAccountName = $this->createMock(OrderParams::class);
        $paramsAccountName->method('forceDefault')->willReturn(false);
        $paramsAccountName->method('getOrderBy')->willReturn('accountName');
        $paramsAccountName->method('getOrder')->willReturn(SearchParams::ORDER_ASC);
        $paramsAccountName->method('applyPermissionCheck')->willReturn(true);

        $threwForeignAttr = false;
        try {
            $caseApplier2->apply($this->createMock(QueryBuilder::class), $paramsAccountName);
        } catch (\Espo\Core\Exceptions\Forbidden) {
            $threwForeignAttr = true;
        }
        $this->assertTrue($threwForeignAttr, 'FOREIGN orderBy=accountName must throw Forbidden when Account.name is forbidden.');

        // 3. PERSON_NAME orderBy='name' must check firstName/lastName; default orderBy='name' falls back to id.
        $aclDenyFirstName = $this->createMock(AclManager::class);
        $aclDenyFirstName->method('checkField')->willReturn(true);
        $aclDenyFirstName->method('checkLink')->willReturn(true);
        $aclDenyFirstName->method('checkScope')->willReturn(true);
        $aclDenyFirstName->method('getScopeForbiddenFieldList')->willReturn([]);
        $aclDenyFirstName->method('getScopeForbiddenAttributeList')->willReturn(['firstName']);
        $aclDenyFirstName->method('getScopeForbiddenLinkList')->willReturn([]);

        $contactApplier = new OrderApplier(
            entityType: 'Contact',
            metadataProvider: $metadataProvider,
            itemConverterFactory: $this->createMock(ItemConverterFactory::class),
            ordererFactory: $this->createMock(OrdererFactory::class),
            aclManager: $aclDenyFirstName,
            user: $user,
            systemRestriction: $restriction,
        );

        $paramsPersonName = $this->createMock(OrderParams::class);
        $paramsPersonName->method('forceDefault')->willReturn(false);
        $paramsPersonName->method('getOrderBy')->willReturn('name');
        $paramsPersonName->method('getOrder')->willReturn(SearchParams::ORDER_ASC);
        $paramsPersonName->method('applyPermissionCheck')->willReturn(true);

        $threwPerson = false;
        try {
            $contactApplier->apply($this->createMock(QueryBuilder::class), $paramsPersonName);
        } catch (\Espo\Core\Exceptions\Forbidden) {
            $threwPerson = true;
        }
        $this->assertTrue($threwPerson, 'PERSON_NAME orderBy=name must throw Forbidden when firstName is forbidden.');

        // Default orderBy (getOrderBy() === null) on Contact when firstName is forbidden falls back to Attribute::ID.
        $qbFallback = $this->createMock(QueryBuilder::class);
        $capturedOrder = null;
        $qbFallback->expects($this->once())->method('order')->willReturnCallback(
            static function (mixed $arg) use (&$capturedOrder, $qbFallback): QueryBuilder {
                $capturedOrder = $arg;

                return $qbFallback;
            }
        );

        $paramsNullOrder = $this->createMock(OrderParams::class);
        $paramsNullOrder->method('forceDefault')->willReturn(false);
        $paramsNullOrder->method('getOrderBy')->willReturn(null);
        $paramsNullOrder->method('getOrder')->willReturn(SearchParams::ORDER_ASC);
        $paramsNullOrder->method('applyPermissionCheck')->willReturn(true);

        $contactApplier->apply($qbFallback, $paramsNullOrder);
        $this->assertSame([['id', 'ASC']], $capturedOrder, 'Forbidden default collection.orderBy must safely fall back to id.');

        // 4. ADDRESS orderBy='billingAddress' must enforce billingAddressCountry/City/Street READ ACL.
        $aclDenyCity = $this->createMock(AclManager::class);
        $aclDenyCity->method('checkField')->willReturn(true);
        $aclDenyCity->method('checkLink')->willReturn(true);
        $aclDenyCity->method('checkScope')->willReturn(true);
        $aclDenyCity->method('getScopeForbiddenFieldList')->willReturn([]);
        $aclDenyCity->method('getScopeForbiddenAttributeList')->willReturn(['billingAddressCity']);
        $aclDenyCity->method('getScopeForbiddenLinkList')->willReturn([]);

        $addrConvFactory = $this->createMock(ItemConverterFactory::class);
        $addrConvFactory->method('has')->willReturn(true);
        $addrConvFactory->method('create')->willReturn(new \Espo\Core\Select\Order\ItemConverters\AddressType());

        $caseApplierAddr = new OrderApplier(
            entityType: 'Case',
            metadataProvider: $metadataProvider,
            itemConverterFactory: $addrConvFactory,
            ordererFactory: $this->createMock(OrdererFactory::class),
            aclManager: $aclDenyCity,
            user: $user,
            systemRestriction: $restriction,
        );

        $paramsAddr = $this->createMock(OrderParams::class);
        $paramsAddr->method('forceDefault')->willReturn(false);
        $paramsAddr->method('getOrderBy')->willReturn('billingAddress');
        $paramsAddr->method('getOrder')->willReturn(SearchParams::ORDER_ASC);
        $paramsAddr->method('applyPermissionCheck')->willReturn(true);

        $threwAddr = false;
        try {
            $caseApplierAddr->apply($this->createMock(QueryBuilder::class), $paramsAddr);
        } catch (\Espo\Core\Exceptions\Forbidden) {
            $threwAddr = true;
        }
        $this->assertTrue($threwAddr, 'ADDRESS orderBy=billingAddress must throw Forbidden when billingAddressCity is forbidden.');

        // 5. Custom Orderer (Task.dateUpcoming) must enforce ACL on dateEnd / dateStart.
        $taskMeta = $this->createMock(\Espo\Core\Utils\Metadata::class);
        $taskEm = $this->createMock(\Espo\ORM\EntityManager::class);
        $taskOrmMeta = new \Espo\ORM\Metadata(
            new class implements \Espo\ORM\MetadataDataProvider {
                /** @return array<string, mixed> */
                public function get(): array
                {
                    return [
                        'Task' => [
                            'fields' => ['dateEnd' => ['type' => 'datetime'], 'dateStart' => ['type' => 'datetime']],
                            'attributes' => ['id' => ['type' => 'id'], 'dateEnd' => ['type' => 'datetime'], 'dateStart' => ['type' => 'datetime']],
                            'relations' => [],
                        ],
                        'User' => [
                            'fields' => ['userName' => ['type' => 'varchar']],
                            'attributes' => ['id' => ['type' => 'id'], 'userName' => ['type' => 'varchar']],
                            'relations' => [],
                        ],
                        'PipelineStage' => [
                            'fields' => ['pipeline' => ['type' => 'link'], 'order' => ['type' => 'int']],
                            'attributes' => ['id' => ['type' => 'id'], 'pipelineId' => ['type' => 'foreignId'], 'order' => ['type' => 'int']],
                            'relations' => ['pipeline' => ['type' => 'belongsTo', 'entity' => 'Pipeline', 'key' => 'pipelineId']],
                        ],
                        'Pipeline' => [
                            'fields' => ['order' => ['type' => 'int']],
                            'attributes' => ['id' => ['type' => 'id'], 'order' => ['type' => 'int']],
                            'relations' => [],
                        ],
                    ];
                }
            }
        );
        $taskEm->method('getMetadata')->willReturn($taskOrmMeta);
        $taskMeta->method('get')->willReturnCallback(static function (string|array $path): mixed {
            $key = is_array($path) ? implode('.', $path) : $path;

            return match ($key) {
                'entityDefs.PipelineStage.collection.orderBy' => 'listOrder',
                'entityDefs.PipelineStage.collection.order' => 'asc',
                default => null,
            };
        });
        $customMetaProvider = new MetadataProvider($taskMeta, $taskEm);

        $aclDenyDateEnd = $this->createMock(AclManager::class);
        $aclDenyDateEnd->method('checkField')->willReturnCallback(
            static fn (User $u, string $s, string $f): bool => !($s === 'Task' && $f === 'dateEnd')
        );
        $aclDenyDateEnd->method('checkLink')->willReturn(true);
        $aclDenyDateEnd->method('checkScope')->willReturn(true);
        $aclDenyDateEnd->method('getScopeForbiddenFieldList')->willReturn([]);
        $aclDenyDateEnd->method('getScopeForbiddenAttributeList')->willReturn(['dateEnd']);
        $aclDenyDateEnd->method('getScopeForbiddenLinkList')->willReturn([]);

        $taskOrdererFactory = $this->createMock(OrdererFactory::class);
        $taskOrdererFactory->method('has')->with('Task', 'dateUpcoming')->willReturn(true);
        $taskOrdererFactory->method('create')->with('Task', 'dateUpcoming')->willReturn(
            new \Espo\Modules\Crm\Classes\Select\Task\Orderers\DateUpcoming()
        );

        $taskApplier = new OrderApplier(
            entityType: 'Task',
            metadataProvider: $customMetaProvider,
            itemConverterFactory: $this->createMock(ItemConverterFactory::class),
            ordererFactory: $taskOrdererFactory,
            aclManager: $aclDenyDateEnd,
            user: $user,
            systemRestriction: $restriction,
        );
        $paramsDateUpcoming = $this->createMock(OrderParams::class);
        $paramsDateUpcoming->method('forceDefault')->willReturn(false);
        $paramsDateUpcoming->method('getOrderBy')->willReturn('dateUpcoming');
        $paramsDateUpcoming->method('getOrder')->willReturn(SearchParams::ORDER_ASC);
        $paramsDateUpcoming->method('applyPermissionCheck')->willReturn(true);

        $threwDateUpcoming = false;
        try {
            $taskApplier->apply(QueryBuilder::create()->from('Task'), $paramsDateUpcoming);
        } catch (\Espo\Core\Exceptions\Forbidden) {
            $threwDateUpcoming = true;
        }
        $this->assertTrue($threwDateUpcoming, 'Custom Orderer Task.dateUpcoming must enforce Task.dateEnd READ ACL.');

        // 6. Custom ItemConverter (User.userNameOwnFirst) must enforce ACL on User.userName.
        $aclDenyUserName = $this->createMock(AclManager::class);
        $aclDenyUserName->method('checkField')->willReturnCallback(
            static fn (User $u, string $s, string $f): bool => !($s === 'User' && $f === 'userName')
        );
        $aclDenyUserName->method('checkLink')->willReturn(true);
        $aclDenyUserName->method('checkScope')->willReturn(true);
        $aclDenyUserName->method('getScopeForbiddenFieldList')->willReturn([]);
        $aclDenyUserName->method('getScopeForbiddenAttributeList')->willReturn(['userName']);
        $aclDenyUserName->method('getScopeForbiddenLinkList')->willReturn([]);

        $userMock = $this->createMock(User::class);
        $userMock->method('getId')->willReturn('u-1');
        $userConvFactory = $this->createMock(ItemConverterFactory::class);
        $userConvFactory->method('has')->with('User', 'userNameOwnFirst')->willReturn(true);
        $userConvFactory->method('create')->with('User', 'userNameOwnFirst')->willReturn(
            new \Espo\Classes\Select\User\OrderItemConverters\UserNameOwnFirst($userMock)
        );

        $userApplier = new OrderApplier(
            entityType: 'User',
            metadataProvider: $customMetaProvider,
            itemConverterFactory: $userConvFactory,
            ordererFactory: $this->createMock(OrdererFactory::class),
            aclManager: $aclDenyUserName,
            user: $userMock,
            systemRestriction: $restriction,
        );
        $paramsOwnFirst = $this->createMock(OrderParams::class);
        $paramsOwnFirst->method('forceDefault')->willReturn(false);
        $paramsOwnFirst->method('getOrderBy')->willReturn('userNameOwnFirst');
        $paramsOwnFirst->method('getOrder')->willReturn(SearchParams::ORDER_ASC);
        $paramsOwnFirst->method('applyPermissionCheck')->willReturn(true);

        $threwOwnFirst = false;
        try {
            $userApplier->apply(QueryBuilder::create()->from('User'), $paramsOwnFirst);
        } catch (\Espo\Core\Exceptions\Forbidden) {
            $threwOwnFirst = true;
        }
        $this->assertTrue($threwOwnFirst, 'Custom ItemConverter User.userNameOwnFirst must enforce User.userName READ ACL.');

        // 7. Custom Orderer as default collection.orderBy (PipelineStage.listOrder):
        //    when Pipeline scope READ is denied, default order falls back cleanly to id with zero leftJoins.
        $aclDenyPipeline = $this->createMock(AclManager::class);
        $aclDenyPipeline->method('checkField')->willReturn(true);
        $aclDenyPipeline->method('checkLink')->willReturn(true);
        $aclDenyPipeline->method('checkScope')->willReturnCallback(
            static fn (User $u, string $s): bool => $s !== 'Pipeline'
        );
        $aclDenyPipeline->method('getScopeForbiddenFieldList')->willReturn([]);
        $aclDenyPipeline->method('getScopeForbiddenAttributeList')->willReturn([]);
        $aclDenyPipeline->method('getScopeForbiddenLinkList')->willReturn([]);

        $psOrdererFactory = $this->createMock(OrdererFactory::class);
        $psOrdererFactory->method('has')->willReturnCallback(
            static fn (string $e, string $f): bool => $e === 'PipelineStage' && $f === 'listOrder'
        );
        $psOrdererFactory->method('create')->with('PipelineStage', 'listOrder')->willReturn(
            new \Espo\Classes\Select\PipelineStage\ListOrderOrderer()
        );

        $psApplier = new OrderApplier(
            entityType: 'PipelineStage',
            metadataProvider: $customMetaProvider,
            itemConverterFactory: $this->createMock(ItemConverterFactory::class),
            ordererFactory: $psOrdererFactory,
            aclManager: $aclDenyPipeline,
            user: $user,
            systemRestriction: $restriction,
        );
        $paramsPsDefault = $this->createMock(OrderParams::class);
        $paramsPsDefault->method('forceDefault')->willReturn(false);
        $paramsPsDefault->method('getOrderBy')->willReturn(null);
        $paramsPsDefault->method('getOrder')->willReturn(SearchParams::ORDER_ASC);
        $paramsPsDefault->method('applyPermissionCheck')->willReturn(true);

        $psQb = QueryBuilder::create()->from('PipelineStage');
        $psApplier->apply($psQb, $paramsPsDefault);
        $builtPs = $psQb->build();
        $this->assertSame([], $builtPs->getLeftJoins(), 'Fallback from forbidden default Orderer must leave query without pipeline leftJoin.');
        $this->assertCount(1, $builtPs->getOrder());
        $this->assertSame('id', $builtPs->getOrder()[0]->getExpression()->getValue());
    }
}
