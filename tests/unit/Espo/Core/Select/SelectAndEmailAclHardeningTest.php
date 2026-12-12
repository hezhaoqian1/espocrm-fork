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

namespace tests\unit\Espo\Core\Select;

use Espo\Classes\FieldProcessing\Email\AddressDataLoader;
use Espo\Classes\Select\Email\Helpers\EmailAddressHelper;
use Espo\Classes\Select\Email\Where\ItemConverters\CcEquals;
use Espo\Classes\Select\Email\Where\ItemConverters\FromEquals;
use Espo\Classes\Select\Email\Where\ItemConverters\ToEquals;
use Espo\Core\Acl;
use Espo\Core\Acl\FieldData;
use Espo\Core\Acl\Map\DataBuilder;
use Espo\Core\Acl\Map\MetadataProvider as AclMapMetadataProvider;
use Espo\Core\Acl\ScopeData;
use Espo\Core\Acl\SystemRestriction;
use Espo\Core\Acl\Table;
use Espo\Core\AclManager;
use Espo\Core\Utils\Acl\UserAclManagerProvider;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\FieldProcessing\Loader\Params as LoaderParams;
use Espo\Core\ORM\EntityManager;
use Espo\Core\Record\Service as RecordService;
use Espo\Core\Select\Applier\Factory as ApplierFactory;
use Espo\Core\Select\Order\Applier as OrderApplier;
use Espo\Core\Select\Order\Item as OrderItem;
use Espo\Core\Select\Order\ItemConverterFactory;
use Espo\Core\Select\Order\MetadataProvider as OrderMetadataProvider;
use Espo\Core\Select\Order\Orderer;
use Espo\Core\Select\Order\OrdererFactory;
use Espo\Core\Select\Order\Params as OrderParams;
use Espo\Core\Select\SearchParams;
use Espo\Core\Select\SelectBuilder;
use Espo\Core\Select\Where\Item as WhereItem;
use Espo\Core\Utils\FieldUtil;
use Espo\Core\Utils\Metadata;
use Espo\Entities\Email;
use Espo\Entities\User;
use Espo\ORM\Defs;
use Espo\ORM\Defs\DefsData;
use Espo\ORM\Entity;
use Espo\ORM\Metadata as OrmMetadata;
use Espo\ORM\MetadataDataProvider;
use Espo\ORM\Query\Select;
use Espo\ORM\Query\SelectBuilder as QueryBuilder;
use Espo\Repositories\Email as EmailRepository;
use Espo\Repositories\EmailAddress as EmailAddressRepository;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;

class SelectAndEmailAclHardeningTest extends TestCase
{
    public function testSelectBuilderApplyDefaultOrderPropagatesApplyPermissionCheck(): void
    {
        $capturedParams = null;

        $orderApplier = $this->createMock(OrderApplier::class);
        $orderApplier->expects($this->once())
            ->method('apply')
            ->willReturnCallback(static function (QueryBuilder $qb, OrderParams $params) use (&$capturedParams): void {
                $capturedParams = $params;
            });

        $applierFactory = $this->createMock(ApplierFactory::class);
        $applierFactory->method('createOrder')->willReturn($orderApplier);
        $applierFactory->method('createAccessControlFilter')->willReturn(
            $this->createMock(\Espo\Core\Select\AccessControl\Applier::class)
        );
        $applierFactory->method('createSelect')->willReturn(
            $this->createMock(\Espo\Core\Select\Select\Applier::class)
        );
        $applierFactory->method('createLimit')->willReturn(
            $this->createMock(\Espo\Core\Select\Applier\Appliers\Limit::class)
        );
        $applierFactory->method('createAdditional')->willReturn(
            $this->createMock(\Espo\Core\Select\Applier\Appliers\Additional::class)
        );

        $user = $this->createMock(User::class);
        $sb = new SelectBuilder($user, $applierFactory);

        $sb->from('Account')
            ->withStrictAccessControl()
            ->withDefaultOrder()
            ->build();

        $this->assertInstanceOf(OrderParams::class, $capturedParams);
        $this->assertTrue(
            $capturedParams->applyPermissionCheck(),
            'Round-28 C1: SelectBuilder::applyDefaultOrder() must pass applyPermissionCheck=true when withStrictAccessControl() is active.'
        );
    }

    public function testRecordServiceLinkReadAndEditChecksEnforceRoleFieldTableAcl(): void
    {
        $ref = new ReflectionClass(RecordService::class);
        /** @var RecordService<Entity> $service */
        $service = $ref->newInstanceWithoutConstructor();

        $entityTypeProp = $ref->getProperty('entityType');
        $entityTypeProp->setValue($service, Email::ENTITY_TYPE);

        $ormMeta = new OrmMetadata(new class implements MetadataDataProvider {
            /** @return array<string, mixed> */
            public function get(): array
            {
                return [
                    Email::ENTITY_TYPE => [
                        'attributes' => ['id' => ['type' => Entity::ID]],
                        'relations' => [
                            'bccEmailAddresses' => ['type' => Entity::MANY_MANY, 'entity' => 'EmailAddress'],
                            'users' => ['type' => Entity::MANY_MANY, 'entity' => 'User'],
                        ],
                    ],
                    'Account' => [
                        'fields' => [
                            'emailAddress' => ['type' => 'email'],
                            'phoneNumber' => ['type' => 'phone'],
                            'primary' => ['type' => 'varchar'],
                        ],
                        'attributes' => [
                            'id' => ['type' => 'id'],
                            'primary' => ['type' => 'varchar'],
                            'emailAddress' => [
                                'type' => 'varchar',
                                'notStorable' => true,
                                'order' => [
                                    'order' => [['emailAddresses.lower', '{direction}']],
                                    'leftJoins' => [['emailAddresses', 'emailAddresses', ['primary' => true]]],
                                    'additionalSelect' => ['emailAddresses.lower'],
                                ],
                            ],
                            'phoneNumber' => [
                                'type' => 'varchar',
                                'notStorable' => true,
                                'order' => [
                                    'order' => [['phoneNumbers.name', '{direction}']],
                                    'leftJoins' => [['phoneNumbers', 'phoneNumbers', ['primary' => true]]],
                                    'additionalSelect' => ['phoneNumbers.name'],
                                ],
                            ],
                        ],
                        'relations' => [
                            'emailAddresses' => ['type' => 'manyMany', 'entity' => 'EmailAddress'],
                            'phoneNumbers' => ['type' => 'manyMany', 'entity' => 'PhoneNumber'],
                        ],
                    ],
                ];
            }
        });

        $em = $this->createMock(EntityManager::class);
        $em->method('getDefs')->willReturn(new Defs(new DefsData($ormMeta)));
        $ref->getProperty('entityManager')->setValue($service, $em);

        // Role denies READ+EDIT on bccEmailAddresses, denies ONLY EDIT on accounts (read=yes, edit=no),
        // while getScopeForbiddenLinkList() is empty (only global aclDefs).
        $acl = $this->createMock(Acl::class);
        $acl->method('getScopeForbiddenLinkList')->willReturn([]);
        $acl->method('getScopeForbiddenFieldList')->willReturnCallback(
            static fn (string $s, string $a = Table::ACTION_READ): array => $a === Table::ACTION_READ
                ? ['bcc', 'bccEmailAddresses']
                : ['bcc', 'bccEmailAddresses', 'accounts', 'users']
        );
        $acl->method('getScopeRestrictedFieldList')->willReturn([]);
        $acl->method('checkAdmin')->willReturn(true);
        $acl->method('getMapData')->willReturn((object) [
            'fieldTable' => (object) [
                Email::ENTITY_TYPE => (object) [
                    'bccEmailAddresses' => (object) ['read' => Table::LEVEL_NO, 'edit' => Table::LEVEL_NO],
                    'accounts' => (object) ['read' => Table::LEVEL_YES, 'edit' => Table::LEVEL_NO],
                ],
            ],
        ]);
        $ref->getProperty('acl')->setValue($service, $acl);

        $readCheck = new ReflectionMethod($service, 'processForbiddenLinkReadCheck');
        $caughtRead = null;
        try {
            $readCheck->invoke($service, 'bccEmailAddresses');
        } catch (\Throwable $e) {
            $caughtRead = $e;
        }
        $this->assertInstanceOf(
            Forbidden::class,
            $caughtRead,
            'Round-28 C2: processForbiddenLinkReadCheck() must block Role-forbidden field links.'
        );

        $editCheck = new ReflectionMethod($service, 'processForbiddenLinkEditCheck');
        // Distinct read=yes, edit=no link exercises the Role fieldTable edit=no path (not short-circuited by ACTION_READ).
        $caughtRoleEditOnly = null;
        try {
            $editCheck->invoke($service, 'accounts');
        } catch (\Throwable $e) {
            $caughtRoleEditOnly = $e;
        }
        $this->assertInstanceOf(
            Forbidden::class,
            $caughtRoleEditOnly,
            'Round-28 C2: processForbiddenLinkEditCheck() must block Role fieldTable read=yes/edit=no links.'
        );

        // BC check: Admin linking Email.users (where entityAcl sets fields.users.readOnly=true, NOT Role fieldTable
        // and NOT links.users for Admin) must still be allowed.
        $editCheck->invoke($service, 'users');

        // Non-admin check: GlobalRestriction::TYPE_NON_ADMIN_READ_ONLY on fields.users must block non-admin edits.
        $nonAdminAcl = $this->createMock(Acl::class);
        $nonAdminAcl->method('getScopeForbiddenLinkList')->willReturn([]);
        $nonAdminAcl->method('getScopeForbiddenFieldList')->willReturn([]);
        $nonAdminAcl->method('checkAdmin')->willReturn(false);
        $nonAdminAcl->method('getScopeRestrictedFieldList')->willReturnCallback(
            static fn (string $s, array $types): array => in_array(\Espo\Core\Acl\GlobalRestriction::TYPE_NON_ADMIN_READ_ONLY, $types, true)
                ? ['users']
                : []
        );
        $nonAdminAcl->method('getMapData')->willReturn((object) ['fieldTable' => (object) []]);
        $ref->getProperty('acl')->setValue($service, $nonAdminAcl);

        $caughtNonAdmin = null;
        try {
            $editCheck->invoke($service, 'users');
        } catch (\Throwable $e) {
            $caughtNonAdmin = $e;
        }
        $this->assertInstanceOf(
            Forbidden::class,
            $caughtNonAdmin,
            'Round-28 C2: processForbiddenLinkEditCheck() must block non-admin GlobalRestriction::TYPE_NON_ADMIN_READ_ONLY links.'
        );
    }

    public function testEmailAddressNameMapSentByAndLoadNameHashEnforceAcl(): void
    {
        // 1. DataBuilder propagates Email.from read=no -> addressNameMap, sentBy; Email.bcc read=no -> addressNameMap;
        //    and Opportunity.amount / probability read=no -> amountWeightedConverted.
        $meta = $this->createMock(Metadata::class);
        $meta->method('get')->willReturnCallback(static function (string|array $path): mixed {
            $key = is_array($path) ? implode('.', $path) : $path;

            return match ($key) {
                'entityDefs.Email.fields.from.type',
                'entityDefs.Email.fields.bcc.type',
                'entityDefs.Email.fields.fromString.type',
                'entityDefs.Email.fields.fromName.type',
                'entityDefs.Email.fields.fromAddress.type' => 'varchar',
                'entityDefs.Email.fields.addressNameMap.type' => 'jsonObject',
                'entityDefs.Email.fields.sentBy.type',
                'entityDefs.Email.fields.fromEmailAddress.type' => 'link',
                'entityDefs.Email.fields.bccEmailAddresses.type' => 'linkMultiple',
                'entityDefs.Opportunity.fields.amount.type' => 'currency',
                'entityDefs.Opportunity.fields.amountConverted.type' => 'currencyConverted',
                'entityDefs.Opportunity.fields.probability.type' => 'int',
                'entityDefs.Opportunity.fields.amountWeightedConverted.type' => 'float',
                'fields.link' => ['actualFields' => ['id'], 'notActualFields' => ['name']],
                'fields.linkMultiple' => ['actualFields' => ['ids'], 'notActualFields' => ['names']],
                'fields.currency' => ['actualFields' => ['', 'currency'], 'notActualFields' => ['converted']],
                'fields.currencyConverted' => ['actualFields' => ['']],
                'fields.varchar', 'fields.jsonObject', 'fields.int', 'fields.float' => ['actualFields' => ['']],
                default => null,
            };
        });

        $aclMetaProvider = $this->createMock(AclMapMetadataProvider::class);
        $aclMetaProvider->method('getScopeList')->willReturn([Email::ENTITY_TYPE, 'Opportunity']);
        $aclMetaProvider->method('isScopeEntity')->willReturn(true);
        $aclMetaProvider->method('getScopeFieldList')->willReturnMap([
            [Email::ENTITY_TYPE, ['from', 'bcc', 'fromString', 'fromName', 'fromAddress', 'fromEmailAddress', 'bccEmailAddresses', 'addressNameMap', 'sentBy']],
            ['Opportunity', ['amount', 'amountConverted', 'probability', 'amountWeightedConverted']],
        ]);
        $aclMetaProvider->method('getPermissionList')->willReturn([]);

        $table = $this->createMock(Table::class);
        $table->method('getScopeData')->willReturn(ScopeData::fromRaw(true));
        $table->method('getFieldData')->willReturnCallback(
            static fn (string $scope, string $field): FieldData => in_array("$scope.$field", ['Email.from', 'Opportunity.amount'], true)
                ? FieldData::fromRaw((object) ['read' => Table::LEVEL_NO, 'edit' => Table::LEVEL_NO])
                : FieldData::fromRaw((object) ['read' => Table::LEVEL_YES, 'edit' => Table::LEVEL_YES])
        );

        $built = (new DataBuilder($aclMetaProvider, new FieldUtil($meta)))->build($table);
        $emailForbiddenFields = $built->fieldTableQuickAccess->Email->fields->read->no ?? [];
        $emailForbiddenAttrs = $built->fieldTableQuickAccess->Email->attributes->read->no ?? [];
        $oppForbiddenFields = $built->fieldTableQuickAccess->Opportunity->fields->read->no ?? [];

        $this->assertContains('addressNameMap', $emailForbiddenFields, 'Round-28 C3: Email.addressNameMap must inherit read=no from Email.from.');
        $this->assertContains('sentBy', $emailForbiddenFields, 'Round-28 C3: Email.sentBy must inherit read=no from Email.from.');
        $this->assertContains('sentById', $emailForbiddenAttrs);
        $this->assertContains('amountConverted', $oppForbiddenFields, 'Round-28 H6: Opportunity.amountConverted must inherit read=no from amount.');
        $this->assertContains('amountWeightedConverted', $oppForbiddenFields, 'Round-28 H6: Opportunity.amountWeightedConverted must inherit read=no from amount.');

        // 2. Repositories\Email::loadNameHash() must NOT copy forbidden addressNameMap entries into nameHash.
        $emailAddrRepo = $this->createMock(EmailAddressRepository::class);
        $emailAddrRepo->method('getEntityByAddress')->willReturn(null);

        $inboundRepo = $this->createMock(\Espo\ORM\Repository\RDBRepository::class);
        $inboundSb = $this->createMock(\Espo\ORM\Repository\RDBSelectBuilder::class);
        $inboundSb->method('findOne')->willReturn(null);
        $inboundRepo->method('where')->willReturn($inboundSb);

        $em = $this->createMock(EntityManager::class);
        $em->method('getRepository')->with('EmailAddress')->willReturn($emailAddrRepo);
        $em->method('getRDBRepositoryByClass')->willReturn($inboundRepo);

        $repoRef = new ReflectionClass(EmailRepository::class);
        /** @var EmailRepository $emailRepo */
        $emailRepo = $repoRef->newInstanceWithoutConstructor();
        $repoRef->getProperty('entityManager')->setValue($emailRepo, $em);

        $emailEntity = new Email(Email::ENTITY_TYPE, [
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'from' => ['type' => Entity::VARCHAR],
                'to' => ['type' => Entity::VARCHAR],
                'bcc' => ['type' => Entity::VARCHAR],
                'addressNameMap' => ['type' => Entity::JSON_OBJECT],
                'nameHash' => ['type' => Entity::JSON_OBJECT],
                'typeHash' => ['type' => Entity::JSON_OBJECT],
                'idHash' => ['type' => Entity::JSON_OBJECT],
            ],
        ]);
        $emailEntity->set([
            'id' => 'e-1',
            'from' => 'alice@example.com',
            'bcc' => 'secret-bcc@corp.com',
            'addressNameMap' => (object) [
                'alice@example.com' => 'Alice',
                'secret-bcc@corp.com' => 'Secret CEO',
            ],
        ]);

        // Only 'from' allowed (bcc excluded).
        $emailRepo->loadNameHash($emailEntity, ['from']);
        $nameHash = $emailEntity->get('nameHash');
        $this->assertIsObject($nameHash);
        $this->assertSame('Alice', $nameHash->{'alice@example.com'} ?? null);
        $this->assertObjectNotHasProperty(
            'secret-bcc@corp.com',
            $nameHash,
            'Round-28 C3: loadNameHash() must NOT copy forbidden bcc addressNameMap keys into nameHash.'
        );

        // 3. AddressDataLoader filters loadNameHash() fieldList by Acl::checkField().
        $capturedFields = null;
        $mockRepo = $this->createMock(EmailRepository::class);
        $mockRepo->expects($this->once())
            ->method('loadNameHash')
            ->willReturnCallback(static function (Email $e, array $fields) use (&$capturedFields): void {
                $capturedFields = $fields;
            });

        $emLoader = $this->createMock(EntityManager::class);
        $emLoader->method('getRepository')->with(Email::ENTITY_TYPE)->willReturn($mockRepo);

        $aclNoBcc = $this->createMock(Acl::class);
        $aclNoBcc->method('checkField')->willReturnCallback(
            static fn (string $s, string $f): bool => $f !== 'bcc'
        );
        $aclNoBcc->method('getScopeForbiddenFieldList')->willReturn([]);
        $aclNoBcc->method('getScopeForbiddenAttributeList')->willReturn([]);
        $aclNoBcc->method('getScopeForbiddenLinkList')->willReturn(['toEmailAddresses']);

        $loader = new AddressDataLoader($emLoader, $aclNoBcc);
        $loader->process($emailEntity, LoaderParams::create());

        $this->assertIsArray($capturedFields);
        $this->assertNotContains('bcc', $capturedFields, 'Round-28 C3: AddressDataLoader must omit ACL-forbidden address fields.');
        $this->assertNotContains('to', $capturedFields, 'AddressDataLoader must also omit address fields whose dependent link is forbidden.');
        $this->assertContains('from', $capturedFields);
    }

    public function testOrderApplierEnforcesPreExistingJoinAliasScopeAndMetadataOrderExpressions(): void
    {
        $ormMeta = new OrmMetadata(new class implements MetadataDataProvider {
            /** @return array<string, mixed> */
            public function get(): array
            {
                return [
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
                    'Opportunity' => [
                        'fields' => [
                            'amount' => ['type' => 'currency'],
                            'probability' => ['type' => 'int'],
                            'amountWeightedConverted' => ['type' => 'float'],
                        ],
                        'attributes' => [
                            'id' => ['type' => 'id'],
                            'amount' => ['type' => 'float'],
                            'amountCurrency' => ['type' => 'varchar'],
                            'probability' => ['type' => 'int'],
                            'amountWeightedConverted' => [
                                'type' => 'float',
                                'notStorable' => true,
                                'order' => [
                                    'order' => [
                                        ['DIV:(MUL:(amount, probability, amountCurrencyRate.rate), 100)', '{direction}'],
                                    ],
                                    'leftJoins' => [
                                        ['Currency', 'amountCurrencyRate', ['amountCurrencyRate.id:' => 'amountCurrency']],
                                    ],
                                ],
                            ],
                        ],
                        'relations' => [],
                    ],
                    'Account' => [
                        'fields' => [
                            'emailAddress' => ['type' => 'email'],
                            'phoneNumber' => ['type' => 'phone'],
                            'primary' => ['type' => 'varchar'],
                        ],
                        'attributes' => [
                            'id' => ['type' => 'id'],
                            'primary' => ['type' => 'varchar'],
                            'emailAddress' => [
                                'type' => 'varchar',
                                'notStorable' => true,
                                'order' => [
                                    'order' => [['emailAddresses.lower', '{direction}']],
                                    'leftJoins' => [['emailAddresses', 'emailAddresses', ['primary' => true]]],
                                    'additionalSelect' => ['emailAddresses.lower'],
                                ],
                            ],
                            'phoneNumber' => [
                                'type' => 'varchar',
                                'notStorable' => true,
                                'order' => [
                                    'order' => [['phoneNumbers.name', '{direction}']],
                                    'leftJoins' => [['phoneNumbers', 'phoneNumbers', ['primary' => true]]],
                                    'additionalSelect' => ['phoneNumbers.name'],
                                ],
                            ],
                        ],
                        'relations' => [
                            'emailAddresses' => ['type' => 'manyMany', 'entity' => 'EmailAddress'],
                            'phoneNumbers' => ['type' => 'manyMany', 'entity' => 'PhoneNumber'],
                        ],
                    ],
                ];
            }
        });

        $em = $this->createMock(EntityManager::class);
        $em->method('getMetadata')->willReturn($ormMeta);
        $meta = $this->createMock(Metadata::class);
        $metaProvider = new OrderMetadataProvider($meta, $em);

        $sys = $this->createMock(SystemRestriction::class);
        $sys->method('checkFieldRead')->willReturn(true);
        $sys->method('checkAttributeRead')->willReturn(true);
        $sys->method('checkLinkRead')->willReturn(true);

        $user = $this->createMock(User::class);

        // 1. Round-28 H4: Pre-existing leftJoin('pipeline') on $queryBuilder must NOT let custom Orderer bypass
        //    Pipeline scope READ / PipelineStage.pipeline link ACL when ordering by pipeline.order.
        $aclDenyPipeline = $this->createMock(AclManager::class);
        $aclDenyPipeline->method('checkField')->willReturn(true);
        $aclDenyPipeline->method('checkLink')->willReturn(true);
        $aclDenyPipeline->method('checkScope')->willReturnCallback(
            static fn (User $u, string $s): bool => $s !== 'Pipeline'
        );
        $aclDenyPipeline->method('getScopeForbiddenFieldList')->willReturn([]);
        $aclDenyPipeline->method('getScopeForbiddenAttributeList')->willReturn([]);
        $aclDenyPipeline->method('getScopeForbiddenLinkList')->willReturn([]);

        $ordererFactory = $this->createMock(OrdererFactory::class);
        $ordererFactory->method('has')->with('PipelineStage', 'listOrder')->willReturn(true);
        $ordererFactory->method('create')->with('PipelineStage', 'listOrder')->willReturn(
            new class implements Orderer {
                public function apply(QueryBuilder $qb, OrderItem $item): void
                {
                    // pipeline is ALREADY left-joined on $qb, so SelectBuilder deduplicates leftJoin!
                    $qb->leftJoin('pipeline')->order('pipeline.order', $item->getOrder());
                }
            }
        );

        $psApplier = new OrderApplier(
            entityType: 'PipelineStage',
            metadataProvider: $metaProvider,
            itemConverterFactory: $this->createMock(ItemConverterFactory::class),
            ordererFactory: $ordererFactory,
            aclManager: $aclDenyPipeline,
            user: $user,
            systemRestriction: $sys,
        );

        $preJoinedQb = QueryBuilder::create()->from('PipelineStage')->leftJoin('pipeline');
        $params = $this->createMock(OrderParams::class);
        $params->method('forceDefault')->willReturn(false);
        $params->method('getOrderBy')->willReturn('listOrder');
        $params->method('getOrder')->willReturn(SearchParams::ORDER_ASC);
        $params->method('applyPermissionCheck')->willReturn(true);

        $threwPreJoined = false;
        try {
            $psApplier->apply($preJoinedQb, $params);
        } catch (Forbidden) {
            $threwPreJoined = true;
        }
        $this->assertTrue($threwPreJoined, 'Round-28 H4: Pre-existing leftJoin alias must still enforce link and foreign scope READ ACL.');

        // 2. Round-28 H6 / QA 01:09 M2: Computed ORM order expression (amountWeightedConverted referencing amount)
        //    must be blocked when Opportunity.amount is forbidden, even if amountWeightedConverted itself is not listed.
        $aclDenyAmount = $this->createMock(AclManager::class);
        $aclDenyAmount->method('checkField')->willReturnCallback(
            static fn (User $u, string $s, string $f): bool => !($s === 'Opportunity' && $f === 'amount')
        );
        $aclDenyAmount->method('checkLink')->willReturn(true);
        $aclDenyAmount->method('checkScope')->willReturn(true);
        $aclDenyAmount->method('getScopeForbiddenFieldList')->willReturn(['amount']);
        $aclDenyAmount->method('getScopeForbiddenAttributeList')->willReturn(['amount', 'amountCurrency']);
        $aclDenyAmount->method('getScopeForbiddenLinkList')->willReturn([]);

        $oppApplier = new OrderApplier(
            entityType: 'Opportunity',
            metadataProvider: $metaProvider,
            itemConverterFactory: $this->createMock(ItemConverterFactory::class),
            ordererFactory: $this->createMock(OrdererFactory::class),
            aclManager: $aclDenyAmount,
            user: $user,
            systemRestriction: $sys,
        );

        $paramsOpp = $this->createMock(OrderParams::class);
        $paramsOpp->method('forceDefault')->willReturn(false);
        $paramsOpp->method('getOrderBy')->willReturn('amountWeightedConverted');
        $paramsOpp->method('getOrder')->willReturn(SearchParams::ORDER_DESC);
        $paramsOpp->method('applyPermissionCheck')->willReturn(true);

        $threwComputed = false;
        try {
            $oppApplier->apply(QueryBuilder::create()->from('Opportunity'), $paramsOpp);
        } catch (Forbidden) {
            $threwComputed = true;
        }
        $this->assertTrue($threwComputed, 'Round-28 H6: Order\\Applier must check underlying attributes in ORM order metadata expressions.');

        // 3. Positive BC regression: regular/Portal user WITHOUT Currency scope READ can still sort by
        //    Opportunity.amountWeightedConverted when Opportunity.amount/probability/amountCurrency are readable.
        $aclNoCurrencyScope = $this->createMock(AclManager::class);
        $aclNoCurrencyScope->method('checkField')->willReturn(true);
        $aclNoCurrencyScope->method('checkLink')->willReturn(true);
        $aclNoCurrencyScope->method('checkScope')->willReturnCallback(
            static fn (User $u, string $s): bool => $s !== 'Currency'
        );
        $aclNoCurrencyScope->method('getScopeForbiddenFieldList')->willReturn([]);
        $aclNoCurrencyScope->method('getScopeForbiddenAttributeList')->willReturn([]);
        $aclNoCurrencyScope->method('getScopeForbiddenLinkList')->willReturn([]);

        $oppApplierOk = new OrderApplier(
            entityType: 'Opportunity',
            metadataProvider: $metaProvider,
            itemConverterFactory: $this->createMock(ItemConverterFactory::class),
            ordererFactory: $this->createMock(OrdererFactory::class),
            aclManager: $aclNoCurrencyScope,
            user: $user,
            systemRestriction: $sys,
        );
        $oppQbOk = QueryBuilder::create()->from('Opportunity');
        $oppApplierOk->apply($oppQbOk, $paramsOpp);
        $this->assertNotEmpty($oppQbOk->build()->getOrder(), 'Legitimate Opportunity.amountWeightedConverted ordering must succeed without Currency scope.');

        // 4. Positive BC regression: Portal/scoped user WITHOUT EmailAddress/PhoneNumber scope READ and WITH
        //    a forbidden base field named 'primary' can still sort by Account.emailAddress & Account.phoneNumber.
        $aclAccountOk = $this->createMock(AclManager::class);
        $aclAccountOk->method('checkField')->willReturnCallback(
            static fn (User $u, string $s, string $f): bool => !($s === 'Account' && $f === 'primary')
        );
        $aclAccountOk->method('checkLink')->willReturn(true);
        $aclAccountOk->method('checkScope')->willReturnCallback(
            static fn (User $u, string $s): bool => !in_array($s, ['EmailAddress', 'PhoneNumber'], true)
        );
        $aclAccountOk->method('getScopeForbiddenFieldList')->willReturnCallback(
            static fn (User $u, string $s): array => $s === 'Account' ? ['primary'] : []
        );
        $aclAccountOk->method('getScopeForbiddenAttributeList')->willReturnCallback(
            static fn (User $u, string $s): array => $s === 'Account' ? ['primary'] : []
        );
        $aclAccountOk->method('getScopeForbiddenLinkList')->willReturn([]);

        $accApplier = new OrderApplier(
            entityType: 'Account',
            metadataProvider: $metaProvider,
            itemConverterFactory: $this->createMock(ItemConverterFactory::class),
            ordererFactory: $this->createMock(OrdererFactory::class),
            aclManager: $aclAccountOk,
            user: $user,
            systemRestriction: $sys,
        );

        foreach (['emailAddress', 'phoneNumber'] as $contactField) {
            $accParams = $this->createMock(OrderParams::class);
            $accParams->method('forceDefault')->willReturn(false);
            $accParams->method('getOrderBy')->willReturn($contactField);
            $accParams->method('getOrder')->willReturn(SearchParams::ORDER_ASC);
            $accParams->method('applyPermissionCheck')->willReturn(true);

            $accQb = QueryBuilder::create()->from('Account');
            $accApplier->apply($accQb, $accParams);
            $this->assertNotEmpty($accQb->build()->getOrder(), "Legitimate Account.$contactField ordering must succeed.");
        }

        // 5. Negative security regression: Orderer join condition with array-RHS IN clause or subquery (=s)
        //    must NOT bypass attribute ACL in assertRawConditionAttributesAllowed().
        $aclDenyOrderAttr = $this->createMock(AclManager::class);
        $aclDenyOrderAttr->method('checkField')->willReturnCallback(
            static fn (User $u, string $s, string $f): bool => !($s === 'Pipeline' && $f === 'order')
        );
        $aclDenyOrderAttr->method('checkLink')->willReturn(true);
        $aclDenyOrderAttr->method('checkScope')->willReturn(true);
        $aclDenyOrderAttr->method('getScopeForbiddenFieldList')->willReturnCallback(
            static fn (User $u, string $s): array => $s === 'Pipeline' ? ['order'] : []
        );
        $aclDenyOrderAttr->method('getScopeForbiddenAttributeList')->willReturnCallback(
            static fn (User $u, string $s): array => $s === 'Pipeline' ? ['order'] : []
        );
        $aclDenyOrderAttr->method('getScopeForbiddenLinkList')->willReturn([]);

        $inOrdererFactory = $this->createMock(OrdererFactory::class);
        $inOrdererFactory->method('has')->with('PipelineStage', 'listOrder')->willReturn(true);
        $inOrdererFactory->method('create')->with('PipelineStage', 'listOrder')->willReturn(
            new class implements Orderer {
                public function apply(QueryBuilder $qb, OrderItem $item): void
                {
                    $qb->leftJoin('pipeline', 'p', ['p.order' => [1, 2]])->order('id', $item->getOrder());
                }
            }
        );

        $inApplier = new OrderApplier(
            entityType: 'PipelineStage',
            metadataProvider: $metaProvider,
            itemConverterFactory: $this->createMock(ItemConverterFactory::class),
            ordererFactory: $inOrdererFactory,
            aclManager: $aclDenyOrderAttr,
            user: $user,
            systemRestriction: $sys,
        );

        $threwArrayRhs = false;
        try {
            $inApplier->apply(QueryBuilder::create()->from('PipelineStage'), $params);
        } catch (Forbidden) {
            $threwArrayRhs = true;
        }
        $this->assertTrue($threwArrayRhs, 'Order\\Applier must inspect LHS attributes of array-RHS IN join conditions.');
    }

    public function testEmailFromToCcEqualsUseDynamicOuterAliasGuardNonStringAndEnforceDependentAcl(): void
    {
        $user = $this->createMock(User::class);

        $makeProvider = function (
            array $forbiddenFields = [],
            array $forbiddenAttrs = [],
            array $forbiddenLinks = []
        ) use ($user): UserAclManagerProvider {
            $acl = $this->createMock(Acl::class);
            $acl->method('getScopeForbiddenFieldList')->with(Email::ENTITY_TYPE)->willReturn($forbiddenFields);
            $acl->method('getScopeForbiddenAttributeList')->with(Email::ENTITY_TYPE)->willReturn($forbiddenAttrs);
            $acl->method('getScopeForbiddenLinkList')->with(Email::ENTITY_TYPE)->willReturn($forbiddenLinks);

            $aclMgr = $this->createMock(AclManager::class);
            $aclMgr->method('createUserAcl')->with($user)->willReturn($acl);

            $provider = $this->createMock(UserAclManagerProvider::class);
            $provider->method('get')->with($user)->willReturn($aclMgr);

            return $provider;
        };

        // 1. Non-string array value must fail closed to [id => null] without PHP 8 TypeError (HTTP 500).
        $helperNever = $this->createMock(EmailAddressHelper::class);
        $helperNever->expects($this->never())->method('getEmailAddressIdByValue');

        $fromConv = new FromEquals($helperNever, $user, $makeProvider());
        $this->assertSame(
            ['id' => null],
            $fromConv->convert(QueryBuilder::create()->from(Email::ENTITY_TYPE), WhereItem::fromRaw(['type' => 'equals', 'attribute' => 'from', 'value' => ['a@b.com']]))->getRaw(),
            'Round-28 H5: FromEquals must reject non-string values cleanly without TypeError.'
        );

        $toConvNonStr = new ToEquals($helperNever, $user, $makeProvider());
        $this->assertSame(
            ['id' => null],
            $toConvNonStr->convert(QueryBuilder::create()->from(Email::ENTITY_TYPE), WhereItem::fromRaw(['type' => 'equals', 'attribute' => 'to', 'value' => ['a@b.com']]))->getRaw(),
            'Round-28 H5: ToEquals must reject non-string values cleanly without TypeError.'
        );

        // 2. Dynamic outer alias and 'sq' collision avoidance in ToEquals / CcEquals.
        $helperHit = $this->createMock(EmailAddressHelper::class);
        $helperHit->method('getEmailAddressIdByValue')->willReturn('ea-1');

        $toConvAlias = new ToEquals($helperHit, $user, $makeProvider());
        $clauseAlias = $toConvAlias->convert(
            QueryBuilder::create()->from(Email::ENTITY_TYPE, 'sq'),
            WhereItem::fromRaw(['type' => 'equals', 'attribute' => 'to', 'value' => 'a@b.com'])
        );
        $existsSub = $clauseAlias->getRaw()['EXISTS'] ?? null;
        $this->assertInstanceOf(Select::class, $existsSub);
        $this->assertSame('sqEea', $existsSub->getRaw()['fromAlias'] ?? null, 'ToEquals must avoid outer alias sq collision.');
        $this->assertSame('sq.id', $existsSub->getRaw()['whereClause']['sqEea.emailId=:'] ?? null, 'ToEquals must reference dynamic outer alias, not hardcoded email.id.');

        // 3. Reverse dependent-field ACL: denying fromString/fromEmailAddress blocks FromEquals;
        //    denying toEmailAddresses blocks ToEquals; denying ccEmailAddresses blocks CcEquals.
        $fromBlocked = new FromEquals($helperNever, $user, $makeProvider(forbiddenFields: ['fromString']));
        $this->assertSame(
            ['id' => null],
            $fromBlocked->convert(QueryBuilder::create()->from(Email::ENTITY_TYPE), WhereItem::fromRaw(['type' => 'equals', 'attribute' => 'from', 'value' => 'a@b.com']))->getRaw(),
            'Round-28 H5: FromEquals must fail closed when fromString is forbidden.'
        );

        $toBlocked = new ToEquals($helperNever, $user, $makeProvider(forbiddenFields: ['toEmailAddresses']));
        $this->assertSame(
            ['id' => null],
            $toBlocked->convert(QueryBuilder::create()->from(Email::ENTITY_TYPE), WhereItem::fromRaw(['type' => 'equals', 'attribute' => 'to', 'value' => 'a@b.com']))->getRaw(),
            'Round-28 H5: ToEquals must fail closed when toEmailAddresses is forbidden.'
        );

        $ccBlocked = new CcEquals($helperNever, $user, $makeProvider(forbiddenFields: ['ccEmailAddresses']));
        $this->assertSame(
            ['id' => null],
            $ccBlocked->convert(QueryBuilder::create()->from(Email::ENTITY_TYPE), WhereItem::fromRaw(['type' => 'equals', 'attribute' => 'cc', 'value' => 'a@b.com']))->getRaw(),
            'Round-28 H5: CcEquals must fail closed when ccEmailAddresses is forbidden.'
        );
    }

    public function testContactTitleAccountIsInactiveOrderingAndRecursiveOrRawMetadataOrder(): void
    {
        $ormMeta = new OrmMetadata(new class implements MetadataDataProvider {
            /** @return array<string, mixed> */
            public function get(): array
            {
                return [
                    'Contact' => [
                        'fields' => [
                            'account' => ['type' => 'link'],
                            'accounts' => ['type' => 'linkMultiple'],
                            'title' => ['type' => 'varchar'],
                            'accountIsInactive' => ['type' => 'bool'],
                            'legacyRaw' => ['type' => 'varchar'],
                            'legacySql' => ['type' => 'varchar'],
                            'legacyRawSelect' => ['type' => 'varchar'],
                        ],
                        'attributes' => [
                            'id' => ['type' => 'id'],
                            'accountId' => ['type' => 'foreignId'],
                            'title' => [
                                'type' => 'varchar',
                                'notStorable' => true,
                                'order' => [
                                    'order' => [['accountContactPrimary.role', '{direction}']],
                                    'leftJoins' => [[
                                        'AccountContact',
                                        'accountContactPrimary',
                                        [
                                            'contact.id:' => 'accountContactPrimary.contactId',
                                            'contact.accountId:' => 'accountContactPrimary.accountId',
                                            'accountContactPrimary.deleted' => false,
                                        ],
                                    ]],
                                ],
                            ],
                            'accountIsInactive' => [
                                'type' => 'bool',
                                'notStorable' => true,
                                'order' => [
                                    'order' => [['accountContactPrimary.isInactive', '{direction}']],
                                    'leftJoins' => [[
                                        'AccountContact',
                                        'accountContactPrimary',
                                        [
                                            'contact.id:' => 'accountContactPrimary.contactId',
                                            'contact.accountId:' => 'accountContactPrimary.accountId',
                                            'accountContactPrimary.deleted' => false,
                                        ],
                                    ]],
                                ],
                            ],
                            'legacyRaw' => [
                                'type' => 'varchar',
                                'notStorable' => true,
                                'order' => 'secret_col {direction}',
                            ],
                            'legacySql' => [
                                'type' => 'varchar',
                                'notStorable' => true,
                                'order' => ['sql' => 'secret_col {direction}'],
                            ],
                            'legacyRawSelect' => [
                                'type' => 'varchar',
                                'notStorable' => true,
                                'select' => 'secret_col',
                            ],
                        ],
                        'relations' => [
                            'account' => ['type' => 'belongsTo', 'entity' => 'Account', 'key' => 'accountId'],
                            'accounts' => ['type' => 'manyMany', 'entity' => 'Account'],
                        ],
                    ],
                    'Account' => [
                        'fields' => ['name' => ['type' => 'varchar']],
                        'attributes' => ['id' => ['type' => 'id'], 'name' => ['type' => 'varchar']],
                        'relations' => [],
                    ],
                    'Opportunity' => [
                        'fields' => [
                            'amount' => ['type' => 'currency'],
                            'probability' => ['type' => 'int'],
                            'amountWeightedConverted' => ['type' => 'float'],
                        ],
                        'attributes' => [
                            'id' => ['type' => 'id'],
                            'amount' => ['type' => 'float'],
                            'amountCurrency' => ['type' => 'varchar'],
                            'probability' => ['type' => 'int'],
                            'amountWeightedConverted' => [
                                'type' => 'float',
                                'notStorable' => true,
                                'order' => [
                                    'order' => [['DIV:(MUL:(amount, probability, amountCurrencyRate.rate), 100)', '{direction}']],
                                    'leftJoins' => [['Currency', 'amountCurrencyRate', ['amountCurrencyRate.id:' => 'amountCurrency']]],
                                ],
                            ],
                        ],
                        'relations' => [],
                    ],
                    'Case' => [
                        'fields' => ['opportunity' => ['type' => 'link']],
                        'attributes' => [
                            'id' => ['type' => 'id'],
                            'opportunityId' => ['type' => 'foreignId'],
                            'opportunityWeighted' => [
                                'type' => 'foreign',
                                'relation' => 'opportunity',
                                'foreign' => 'amountWeightedConverted',
                            ],
                        ],
                        'relations' => [
                            'opportunity' => ['type' => 'belongsTo', 'entity' => 'Opportunity', 'key' => 'opportunityId'],
                        ],
                    ],
                ];
            }
        });

        $em = $this->createMock(EntityManager::class);
        $em->method('getMetadata')->willReturn($ormMeta);
        $meta = $this->createMock(Metadata::class);
        $metaProvider = new OrderMetadataProvider($meta, $em);

        $sys = $this->createMock(SystemRestriction::class);
        $sys->method('checkFieldRead')->willReturn(true);
        $sys->method('checkAttributeRead')->willReturn(true);
        $sys->method('checkLinkRead')->willReturn(true);
        $user = $this->createMock(User::class);

        // 1. QA 04:55 HIGH Regression: Contact?orderBy=title & accountIsInactive must SUCCEED for Super-Admin /
        //    regular user WITH Account READ + Contact.account/accounts even though AccountContact has no scope ACL,
        //    AND must also succeed when applyPermissionCheck=false.
        $aclAdmin = $this->createMock(AclManager::class);
        $aclAdmin->method('checkField')->willReturn(true);
        $aclAdmin->method('checkLink')->willReturn(true);
        $aclAdmin->method('checkScope')->willReturnCallback(
            static fn (User $u, string $s): bool => $s !== 'AccountContact'
        );
        $aclAdmin->method('getScopeForbiddenFieldList')->willReturn([]);
        $aclAdmin->method('getScopeForbiddenAttributeList')->willReturn([]);
        $aclAdmin->method('getScopeForbiddenLinkList')->willReturn([]);

        $contactApplier = new OrderApplier(
            entityType: 'Contact',
            metadataProvider: $metaProvider,
            itemConverterFactory: $this->createMock(ItemConverterFactory::class),
            ordererFactory: $this->createMock(OrdererFactory::class),
            aclManager: $aclAdmin,
            user: $user,
            systemRestriction: $sys,
        );

        foreach (['title', 'accountIsInactive'] as $field) {
            foreach ([true, false] as $permCheck) {
                $params = $this->createMock(OrderParams::class);
                $params->method('forceDefault')->willReturn(false);
                $params->method('getOrderBy')->willReturn($field);
                $params->method('getOrder')->willReturn(SearchParams::ORDER_ASC);
                $params->method('applyPermissionCheck')->willReturn($permCheck);

                $qb = QueryBuilder::create()->from('Contact');
                $contactApplier->apply($qb, $params);
                $this->assertNotEmpty(
                    $qb->build()->getOrder(),
                    "QA 04:55 HIGH regression: Contact?orderBy=$field (permCheck=" . ($permCheck ? 'true' : 'false') . ') must succeed.'
                );
            }
        }

        // Still fails closed if Account scope READ is denied!
        $aclNoAccount = $this->createMock(AclManager::class);
        $aclNoAccount->method('checkField')->willReturn(true);
        $aclNoAccount->method('checkLink')->willReturn(true);
        $aclNoAccount->method('checkScope')->willReturnCallback(
            static fn (User $u, string $s): bool => !in_array($s, ['Account', 'AccountContact'], true)
        );
        $aclNoAccount->method('getScopeForbiddenFieldList')->willReturn([]);
        $aclNoAccount->method('getScopeForbiddenAttributeList')->willReturn([]);
        $aclNoAccount->method('getScopeForbiddenLinkList')->willReturn([]);

        $contactApplierDenied = new OrderApplier(
            entityType: 'Contact',
            metadataProvider: $metaProvider,
            itemConverterFactory: $this->createMock(ItemConverterFactory::class),
            ordererFactory: $this->createMock(OrdererFactory::class),
            aclManager: $aclNoAccount,
            user: $user,
            systemRestriction: $sys,
        );
        $paramsTitle = $this->createMock(OrderParams::class);
        $paramsTitle->method('forceDefault')->willReturn(false);
        $paramsTitle->method('getOrderBy')->willReturn('title');
        $paramsTitle->method('getOrder')->willReturn(SearchParams::ORDER_ASC);
        $paramsTitle->method('applyPermissionCheck')->willReturn(true);

        $threwNoAccount = false;
        try {
            $contactApplierDenied->apply(QueryBuilder::create()->from('Contact'), $paramsTitle);
        } catch (Forbidden) {
            $threwNoAccount = true;
        }
        $this->assertTrue($threwNoAccount, 'Contact?orderBy=title must still fail closed when Account scope READ is denied.');

        // Also fails closed when Account scope IS allowed, but Contact.account field or Contact.accounts link is forbidden!
        $aclDenyContactAccount = $this->createMock(AclManager::class);
        $aclDenyContactAccount->method('checkField')->willReturnCallback(
            static fn (User $u, string $s, string $f): bool => !($s === 'Contact' && $f === 'account')
        );
        $aclDenyContactAccount->method('checkLink')->willReturn(true);
        $aclDenyContactAccount->method('checkScope')->willReturnCallback(
            static fn (User $u, string $s): bool => $s !== 'AccountContact'
        );
        $aclDenyContactAccount->method('getScopeForbiddenFieldList')->willReturnCallback(
            static fn (User $u, string $s): array => $s === 'Contact' ? ['account'] : []
        );
        $aclDenyContactAccount->method('getScopeForbiddenAttributeList')->willReturn([]);
        $aclDenyContactAccount->method('getScopeForbiddenLinkList')->willReturn([]);

        $contactApplierNoAccField = new OrderApplier(
            entityType: 'Contact',
            metadataProvider: $metaProvider,
            itemConverterFactory: $this->createMock(ItemConverterFactory::class),
            ordererFactory: $this->createMock(OrdererFactory::class),
            aclManager: $aclDenyContactAccount,
            user: $user,
            systemRestriction: $sys,
        );
        $threwNoAccField = false;
        try {
            $contactApplierNoAccField->apply(QueryBuilder::create()->from('Contact'), $paramsTitle);
        } catch (Forbidden) {
            $threwNoAccField = true;
        }
        $this->assertTrue($threwNoAccField, 'Contact?orderBy=title must fail closed when Contact.account is forbidden.');

        // 2. QA 04:55 M2 + R1-4: Deprecated string order, raw sql order, and raw string select must all fail closed.
        foreach (['legacyRaw', 'legacySql', 'legacyRawSelect'] as $legacyField) {
            $paramsLegacy = $this->createMock(OrderParams::class);
            $paramsLegacy->method('forceDefault')->willReturn(false);
            $paramsLegacy->method('getOrderBy')->willReturn($legacyField);
            $paramsLegacy->method('getOrder')->willReturn(SearchParams::ORDER_ASC);
            $paramsLegacy->method('applyPermissionCheck')->willReturn(true);

            $threwLegacy = false;
            try {
                $contactApplier->apply(QueryBuilder::create()->from('Contact'), $paramsLegacy);
            } catch (Forbidden) {
                $threwLegacy = true;
            }
            $this->assertTrue($threwLegacy, "QA 04:55 M2: Deprecated $legacyField order metadata must fail closed.");
        }

        // 3. QA 04:55 M2: FOREIGN attribute targeting computed Opportunity.amountWeightedConverted must recursively
        //    validate Opportunity's metadata order expression and block when Opportunity.amount is read=no.
        $aclDenyOppAmount = $this->createMock(AclManager::class);
        $aclDenyOppAmount->method('checkField')->willReturnCallback(
            static fn (User $u, string $s, string $f): bool => !($s === 'Opportunity' && $f === 'amount')
        );
        $aclDenyOppAmount->method('checkLink')->willReturn(true);
        $aclDenyOppAmount->method('checkScope')->willReturn(true);
        $aclDenyOppAmount->method('getScopeForbiddenFieldList')->willReturnCallback(
            static fn (User $u, string $s): array => $s === 'Opportunity' ? ['amount'] : []
        );
        $aclDenyOppAmount->method('getScopeForbiddenAttributeList')->willReturnCallback(
            static fn (User $u, string $s): array => $s === 'Opportunity' ? ['amount', 'amountCurrency'] : []
        );
        $aclDenyOppAmount->method('getScopeForbiddenLinkList')->willReturn([]);

        $caseApplier = new OrderApplier(
            entityType: 'Case',
            metadataProvider: $metaProvider,
            itemConverterFactory: $this->createMock(ItemConverterFactory::class),
            ordererFactory: $this->createMock(OrdererFactory::class),
            aclManager: $aclDenyOppAmount,
            user: $user,
            systemRestriction: $sys,
        );
        $paramsCase = $this->createMock(OrderParams::class);
        $paramsCase->method('forceDefault')->willReturn(false);
        $paramsCase->method('getOrderBy')->willReturn('opportunityWeighted');
        $paramsCase->method('getOrder')->willReturn(SearchParams::ORDER_DESC);
        $paramsCase->method('applyPermissionCheck')->willReturn(true);

        $threwForeignComputed = false;
        try {
            $caseApplier->apply(QueryBuilder::create()->from('Case'), $paramsCase);
        } catch (Forbidden) {
            $threwForeignComputed = true;
        }
        $this->assertTrue($threwForeignComputed, 'QA 04:55 M2: FOREIGN attribute pointing to computed order attribute must recursively enforce underlying ACL.');
    }

    public function testDynamicCurrencyConvertedEmailPersonStringDataAndActivitiesEmailAcl(): void
    {
        // 1. QA 04:55 HIGH: DataBuilder dynamically propagates currency -> <field>Converted on Lead & custom entities,
        //    and propagates Email.from / Email.to -> Email.personStringData.
        $realCurrencyFieldDefs = json_decode(
            (string) file_get_contents('application/Espo/Resources/metadata/fields/currency.json'),
            true,
            512,
            JSON_THROW_ON_ERROR
        );
        $meta = $this->createMock(Metadata::class);
        $meta->method('get')->willReturnCallback(static function (string|array $path) use ($realCurrencyFieldDefs): mixed {
            $key = is_array($path) ? implode('.', $path) : $path;

            return match ($key) {
                'entityDefs.Lead.fields.opportunityAmount.type',
                'entityDefs.CustomInvoice.fields.total.type' => 'currency',
                'entityDefs.Lead.fields.opportunityAmountConverted.type',
                'entityDefs.CustomInvoice.fields.totalConverted.type' => 'currencyConverted',
                'entityDefs.Email.fields.from.type',
                'entityDefs.Email.fields.to.type',
                'entityDefs.Email.fields.personStringData.type' => 'varchar',
                'fields.currency' => $realCurrencyFieldDefs,
                'fields.currencyConverted', 'fields.varchar' => ['actualFields' => ['']],
                default => null,
            };
        });

        $aclMetaProvider = $this->createMock(AclMapMetadataProvider::class);
        $aclMetaProvider->method('getScopeList')->willReturn(['Lead', 'CustomInvoice', Email::ENTITY_TYPE]);
        $aclMetaProvider->method('isScopeEntity')->willReturn(true);
        $aclMetaProvider->method('getScopeFieldList')->willReturnMap([
            ['Lead', ['opportunityAmount', 'opportunityAmountConverted']],
            ['CustomInvoice', ['total', 'totalConverted']],
            [Email::ENTITY_TYPE, ['from', 'to', 'personStringData']],
        ]);
        $aclMetaProvider->method('getPermissionList')->willReturn([]);

        $table = $this->createMock(Table::class);
        $table->method('getScopeData')->willReturn(ScopeData::fromRaw(true));
        $table->method('getFieldData')->willReturnCallback(
            static fn (string $scope, string $field): FieldData => in_array("$scope.$field", ['Lead.opportunityAmount', 'CustomInvoice.total', 'Email.to'], true)
                ? FieldData::fromRaw((object) ['read' => Table::LEVEL_NO, 'edit' => Table::LEVEL_NO])
                : FieldData::fromRaw((object) ['read' => Table::LEVEL_YES, 'edit' => Table::LEVEL_YES])
        );

        $built = (new DataBuilder($aclMetaProvider, new FieldUtil($meta)))->build($table);
        $this->assertContains(
            'opportunityAmountConverted',
            $built->fieldTableQuickAccess->Lead->fields->read->no ?? [],
            'QA 04:55 HIGH: Lead.opportunityAmountConverted must dynamically inherit read=no from Lead.opportunityAmount.'
        );
        $this->assertContains(
            'totalConverted',
            $built->fieldTableQuickAccess->CustomInvoice->fields->read->no ?? [],
            'QA 04:55 HIGH: Custom entity <currency>Converted field must dynamically inherit read=no.'
        );
        $this->assertContains(
            'personStringData',
            $built->fieldTableQuickAccess->Email->fields->read->no ?? [],
            'QA 04:55 HIGH: Email.personStringData must inherit read=no from Email.to (and Email.from).'
        );

        // 2. QA 04:55 HIGH: StringDataLoader must skip personStringData when Email.from / Email.to is forbidden,
        //    and must NOT leak an unreadable Contact/Lead/User name when Email.from IS readable.
        $currentUser = $this->createMock(User::class);
        $currentUser->method('getId')->willReturn('u-1');

        $secretContact = new \Espo\ORM\BaseEntity('Contact', [
            'attributes' => ['id' => ['type' => Entity::ID], 'name' => ['type' => Entity::VARCHAR]],
        ]);
        $secretContact->set(['id' => 'c-secret', 'name' => 'Secret VIP Contact']);

        $emailAddrRepo = $this->createMock(EmailAddressRepository::class);
        $emailAddrRepo->method('getEntityByAddressId')->with('ea-from', null, false)->willReturn($secretContact);

        $userRelSelect = $this->createMock(\Espo\ORM\Repository\RDBRelationSelectBuilder::class);
        $userRelSelect->method('find')->willReturn(new \Espo\ORM\EntityCollection([], 'EmailAddress'));

        $userRel = $this->createMock(\Espo\ORM\Repository\RDBRelation::class);
        $userRel->method('select')->willReturn($userRelSelect);

        $emStringLoader = $this->createMock(EntityManager::class);
        $emStringLoader->method('getRelation')->willReturn($userRel);
        $emStringLoader->method('getRepository')->with('EmailAddress')->willReturn($emailAddrRepo);

        $emailDefs = [
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'status' => ['type' => Entity::VARCHAR],
                'createdById' => ['type' => Entity::FOREIGN_ID],
                'fromEmailAddressId' => ['type' => Entity::FOREIGN_ID],
                'fromName' => ['type' => Entity::VARCHAR],
                'fromEmailAddressName' => ['type' => Entity::VARCHAR],
                'personStringData' => ['type' => Entity::VARCHAR],
            ],
        ];

        // 2a: Email.from read=no -> personStringData must NOT be populated.
        $emailNoFrom = new Email(Email::ENTITY_TYPE, $emailDefs);
        $emailNoFrom->set([
            'id' => 'e-1',
            'fromEmailAddressId' => 'ea-from',
            'fromName' => 'Hidden Sender',
            'fromEmailAddressName' => 'hidden@corp.com',
        ]);

        $aclDenyFrom = $this->createMock(Acl::class);
        $aclDenyFrom->method('checkField')->willReturnCallback(
            static fn (string $s, string $f): bool => !($s === Email::ENTITY_TYPE && $f === 'from')
        );
        $aclDenyFrom->method('getScopeForbiddenFieldList')->willReturn(['from']);
        $aclDenyFrom->method('getScopeForbiddenAttributeList')->willReturn([]);
        $aclDenyFrom->method('getScopeForbiddenLinkList')->willReturn([]);

        $loaderDenyFrom = new \Espo\Classes\FieldProcessing\Email\StringDataLoader($emStringLoader, $currentUser, $aclDenyFrom);
        $loaderDenyFrom->process($emailNoFrom, LoaderParams::create());
        $this->assertNull(
            $emailNoFrom->get('personStringData'),
            'QA 04:55 HIGH: StringDataLoader must NOT populate personStringData when Email.from is forbidden.'
        );

        // 2b: Email.from readable, Contact entity unreadable -> must NOT leak 'Secret VIP Contact'.
        $emailReadFrom = new Email(Email::ENTITY_TYPE, $emailDefs);
        $emailReadFrom->set([
            'id' => 'e-2',
            'fromEmailAddressId' => 'ea-from',
            'fromName' => 'Header Name',
            'fromEmailAddressName' => 'vip@corp.com',
        ]);

        $aclDenyContact = $this->createMock(Acl::class);
        $aclDenyContact->method('checkField')->willReturn(true);
        $aclDenyContact->method('getScopeForbiddenFieldList')->willReturn([]);
        $aclDenyContact->method('getScopeForbiddenAttributeList')->willReturn([]);
        $aclDenyContact->method('getScopeForbiddenLinkList')->willReturn([]);
        $aclDenyContact->method('checkEntityRead')->with($secretContact)->willReturn(false);

        $loaderDenyContact = new \Espo\Classes\FieldProcessing\Email\StringDataLoader($emStringLoader, $currentUser, $aclDenyContact);
        $loaderDenyContact->process($emailReadFrom, LoaderParams::create());
        $this->assertSame(
            'vip@corp.com',
            $emailReadFrom->get('personStringData'),
            'QA 04:55 HIGH: StringDataLoader must NOT leak unreadable Contact/Lead/User name into personStringData.'
        );
        $this->assertNotSame('Secret VIP Contact', $emailReadFrom->get('personStringData'));

        // 2c: Email.to read=no on a Sent email created by current user -> personStringData must NOT be populated.
        $emailSentNoTo = new Email(Email::ENTITY_TYPE, array_merge_recursive($emailDefs, [
            'attributes' => [
                'toEmailAddressesIds' => ['type' => Entity::JSON_ARRAY],
                'toEmailAddressesNames' => ['type' => Entity::JSON_OBJECT],
            ],
        ]));
        $emailSentNoTo->set([
            'id' => 'e-3',
            'status' => Email::STATUS_SENT,
            'createdById' => 'u-1',
            'toEmailAddressesIds' => ['ea-to'],
            'toEmailAddressesNames' => (object) ['ea-to' => 'secret-to@corp.com'],
        ]);

        $aclDenyTo = $this->createMock(Acl::class);
        $aclDenyTo->method('checkField')->willReturnCallback(
            static fn (string $s, string $f): bool => !($s === Email::ENTITY_TYPE && $f === 'to')
        );
        $aclDenyTo->method('getScopeForbiddenFieldList')->willReturn(['to']);
        $aclDenyTo->method('getScopeForbiddenAttributeList')->willReturn([]);
        $aclDenyTo->method('getScopeForbiddenLinkList')->willReturn([]);

        $loaderDenyTo = new \Espo\Classes\FieldProcessing\Email\StringDataLoader($emStringLoader, $currentUser, $aclDenyTo);
        $loaderDenyTo->process($emailSentNoTo, LoaderParams::create());
        $this->assertNull(
            $emailSentNoTo->get('personStringData'),
            'QA 04:55 HIGH: StringDataLoader must NOT populate personStringData when Email.to is forbidden.'
        );

        // 2d: R1-2: Email.from=read:no + Email.to=read:yes + personStringData=read:no (propagated by DataBuilder)
        //     must NOT leak via fromEmailAddressId ownership check or populate personStringData.
        $emailFromNoToYes = new Email(Email::ENTITY_TYPE, array_merge_recursive($emailDefs, [
            'attributes' => [
                'toEmailAddressesIds' => ['type' => Entity::JSON_ARRAY],
                'toEmailAddressesNames' => ['type' => Entity::JSON_OBJECT],
            ],
        ]));
        $emailFromNoToYes->set([
            'id' => 'e-4',
            'status' => Email::STATUS_SENT,
            'createdById' => 'u-1',
            'fromEmailAddressId' => 'ea-from',
            'toEmailAddressesIds' => ['ea-to'],
            'toEmailAddressesNames' => (object) ['ea-to' => 'recipient@corp.com'],
        ]);

        $aclFromNoPersonNo = $this->createMock(Acl::class);
        $aclFromNoPersonNo->method('checkField')->willReturnCallback(
            static fn (string $s, string $f): bool => !($s === Email::ENTITY_TYPE && in_array($f, ['from', 'personStringData'], true))
        );
        $aclFromNoPersonNo->method('getScopeForbiddenFieldList')->willReturn(['from', 'personStringData']);
        $aclFromNoPersonNo->method('getScopeForbiddenAttributeList')->willReturn(['from', 'personStringData']);
        $aclFromNoPersonNo->method('getScopeForbiddenLinkList')->willReturn([]);

        $loaderFromNo = new \Espo\Classes\FieldProcessing\Email\StringDataLoader($emStringLoader, $currentUser, $aclFromNoPersonNo);
        $loaderFromNo->process($emailFromNoToYes, LoaderParams::create());
        $this->assertNull(
            $emailFromNoToYes->get('personStringData'),
            'R1-2: StringDataLoader must fail closed when personStringData is forbidden.'
        );

        // 3. QA 04:55 MEDIUM M1: Activities\Service::prepareEntity() must NOT load Email.from / loadNameHash
        //    when Email.from is read=no, and must clear forbidden Email attributes.
        $mockEmailRepo = $this->createMock(EmailRepository::class);
        $mockEmailRepo->expects($this->never())->method('loadFromField');
        $mockEmailRepo->expects($this->never())->method('loadNameHash');

        $emAct = $this->createMock(EntityManager::class);
        $emAct->method('getRepository')->with(Email::ENTITY_TYPE)->willReturn($mockEmailRepo);

        $aclActDenyFrom = $this->createMock(Acl::class);
        $aclActDenyFrom->method('checkField')->willReturnCallback(
            static fn (string $s, string $f): bool => !($s === Email::ENTITY_TYPE && $f === 'from')
        );
        $aclActDenyFrom->method('getScopeForbiddenFieldList')->willReturn(['from', 'fromString', 'addressNameMap']);
        $aclActDenyFrom->method('getScopeForbiddenAttributeList')->willReturn(['from', 'fromString', 'fromName', 'fromAddress', 'fromEmailAddressId', 'addressNameMap']);
        $aclActDenyFrom->method('getScopeForbiddenLinkList')->willReturn([]);

        $actRef = new ReflectionClass(\Espo\Modules\Crm\Tools\Activities\Service::class);
        /** @var \Espo\Modules\Crm\Tools\Activities\Service $actService */
        $actService = $actRef->newInstanceWithoutConstructor();
        $actRef->getProperty('entityManager')->setValue($actService, $emAct);
        $actRef->getProperty('acl')->setValue($actService, $aclActDenyFrom);

        $emailAct = new Email(Email::ENTITY_TYPE, [
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'from' => ['type' => Entity::VARCHAR],
                'fromName' => ['type' => Entity::VARCHAR],
                'fromString' => ['type' => Entity::VARCHAR],
                'fromEmailAddressId' => ['type' => Entity::FOREIGN_ID],
                'nameHash' => ['type' => Entity::JSON_OBJECT],
            ],
        ]);
        $emailAct->set([
            'id' => 'e-act-1',
            'from' => 'ceo@corp.com',
            'fromName' => 'CEO',
            'fromString' => 'CEO <ceo@corp.com>',
            'fromEmailAddressId' => 'ea-1',
        ]);

        $prepareMethod = new ReflectionMethod(\Espo\Modules\Crm\Tools\Activities\Service::class, 'prepareEntity');
        $prepareMethod->invoke($actService, $emailAct);

        $this->assertFalse($emailAct->has('from'), 'QA 04:55 M1: Activities\\Service must clear forbidden Email.from.');
        $this->assertFalse($emailAct->has('fromName'), 'QA 04:55 M1: Activities\\Service must clear forbidden Email.fromName.');
        $this->assertFalse($emailAct->has('fromEmailAddressId'));

        // 3b: R1-3: When Email.from IS readable, Activities\Service::prepareEntity() must strip unreadable Contact
        //     from typeHash/idHash/nameHash (falling back to header addressNameMap if allowed, never leaking VIP name).
        $mockEmailRepoAllow = $this->createMock(EmailRepository::class);
        $mockEmailRepoAllow->expects($this->once())->method('loadFromField');
        $mockEmailRepoAllow->expects($this->once())->method('loadNameHash')->willReturnCallback(
            static function (Email $e): void {
                $e->set('nameHash', (object) ['vip@corp.com' => 'Secret VIP Contact']);
                $e->set('typeHash', (object) ['vip@corp.com' => 'Contact']);
                $e->set('idHash', (object) ['vip@corp.com' => 'c-secret']);
            }
        );

        $emActAllow = $this->createMock(EntityManager::class);
        $emActAllow->method('getRepository')->with(Email::ENTITY_TYPE)->willReturn($mockEmailRepoAllow);
        $emActAllow->method('getEntityById')->with('Contact', 'c-secret')->willReturn($secretContact);

        $aclActDenyContact = $this->createMock(Acl::class);
        $aclActDenyContact->method('checkField')->willReturn(true);
        $aclActDenyContact->method('checkScope')->willReturn(true);
        $aclActDenyContact->method('checkEntityRead')->with($secretContact)->willReturn(false);
        $aclActDenyContact->method('getScopeForbiddenFieldList')->willReturn([]);
        $aclActDenyContact->method('getScopeForbiddenAttributeList')->willReturn([]);
        $aclActDenyContact->method('getScopeForbiddenLinkList')->willReturn([]);

        /** @var \Espo\Modules\Crm\Tools\Activities\Service $actServiceAllow */
        $actServiceAllow = $actRef->newInstanceWithoutConstructor();
        $actRef->getProperty('entityManager')->setValue($actServiceAllow, $emActAllow);
        $actRef->getProperty('acl')->setValue($actServiceAllow, $aclActDenyContact);

        $emailActAllow = new Email(Email::ENTITY_TYPE, [
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'from' => ['type' => Entity::VARCHAR],
                'addressNameMap' => ['type' => Entity::JSON_OBJECT],
                'nameHash' => ['type' => Entity::JSON_OBJECT],
                'typeHash' => ['type' => Entity::JSON_OBJECT],
                'idHash' => ['type' => Entity::JSON_OBJECT],
            ],
        ]);
        $emailActAllow->set([
            'id' => 'e-act-2',
            'from' => 'vip@corp.com',
            'addressNameMap' => (object) ['vip@corp.com' => 'Header Display'],
        ]);

        $prepareMethod->invoke($actServiceAllow, $emailActAllow);

        $this->assertObjectNotHasProperty('vip@corp.com', $emailActAllow->get('typeHash'), 'R1-3: Unreadable Contact must be stripped from Activities Email typeHash.');
        $this->assertObjectNotHasProperty('vip@corp.com', $emailActAllow->get('idHash'), 'R1-3: Unreadable Contact must be stripped from Activities Email idHash.');
        $this->assertSame('Header Display', $emailActAllow->get('nameHash')->{'vip@corp.com'} ?? null, 'R1-3: Activities Email nameHash must fall back to header name, not leak unreadable Contact name.');
    }

    public function testRound31AddressDataLoaderReadOnlyLinkEditAndActivitiesEmailQueryAcl(): void
    {
        // 1. Round-31 H2: AddressDataLoader must filter nameHash/typeHash/idHash by target scope/record/name ACL
        //    (blocking unreadable Contact, admin-only InboundEmail, and forbidden Contact.middleName/lastName),
        //    and must not retain addressNameMap entries when addressNameMap itself is forbidden.
        $secretContact = new \Espo\ORM\BaseEntity('Contact', [
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'name' => ['type' => Entity::VARCHAR],
                'firstName' => ['type' => Entity::VARCHAR],
                'lastName' => ['type' => Entity::VARCHAR],
            ],
        ]);
        $secretContact->set(['id' => 'c-secret', 'name' => 'Secret VIP Contact', 'firstName' => 'Secret', 'lastName' => 'VIP']);

        $maskedMiddleContact = new \Espo\ORM\BaseEntity('Contact', [
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'name' => ['type' => Entity::VARCHAR],
                'firstName' => ['type' => Entity::VARCHAR],
                'middleName' => ['type' => Entity::VARCHAR],
                'lastName' => ['type' => Entity::VARCHAR],
            ],
        ]);
        $maskedMiddleContact->set(['id' => 'c-mid', 'name' => 'Jane SecretMiddle Doe', 'firstName' => 'Jane', 'middleName' => 'SecretMiddle', 'lastName' => 'Doe']);

        $publicContact = new \Espo\ORM\BaseEntity('Contact', [
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'name' => ['type' => Entity::VARCHAR],
                'firstName' => ['type' => Entity::VARCHAR],
                'lastName' => ['type' => Entity::VARCHAR],
            ],
        ]);
        $publicContact->set(['id' => 'c-pub', 'name' => 'Public Alice', 'firstName' => 'Public', 'lastName' => 'Alice']);

        $adminInbox = new \Espo\ORM\BaseEntity('InboundEmail', [
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'name' => ['type' => Entity::VARCHAR],
            ],
        ]);
        $adminInbox->set(['id' => 'ib-1', 'name' => 'Secret Admin Inbox']);

        $mockEmailRepo = $this->createMock(EmailRepository::class);
        $mockEmailRepo->method('loadNameHash')->willReturnCallback(static function (Email $e): void {
            $e->set('nameHash', (object) [
                'vip@corp.com' => 'Secret VIP Contact',
                'mid@corp.com' => 'Jane SecretMiddle Doe',
                'inbox@corp.com' => 'Secret Admin Inbox',
                'public@corp.com' => 'Public Alice',
                'ext@outside.test' => 'External Header Name',
            ]);
            $e->set('typeHash', (object) [
                'vip@corp.com' => 'Contact',
                'mid@corp.com' => 'Contact',
                'inbox@corp.com' => 'InboundEmail',
                'public@corp.com' => 'Contact',
            ]);
            $e->set('idHash', (object) [
                'vip@corp.com' => 'c-secret',
                'mid@corp.com' => 'c-mid',
                'inbox@corp.com' => 'ib-1',
                'public@corp.com' => 'c-pub',
            ]);
        });

        $emAddr = $this->createMock(EntityManager::class);
        $emAddr->method('getRepository')->with(Email::ENTITY_TYPE)->willReturn($mockEmailRepo);
        $emAddr->method('getEntityById')->willReturnCallback(
            static fn (string $type, string $id): ?Entity => match ("$type:$id") {
                'Contact:c-secret' => $secretContact,
                'Contact:c-mid' => $maskedMiddleContact,
                'Contact:c-pub' => $publicContact,
                'InboundEmail:ib-1' => $adminInbox,
                default => null,
            }
        );

        $aclAddr = $this->createMock(Acl::class);
        $aclAddr->method('checkScope')->willReturnCallback(
            static fn (string $scope): bool => $scope !== 'InboundEmail'
        );
        $aclAddr->method('checkEntityRead')->willReturnCallback(
            static fn (Entity $e): bool => $e->getId() !== 'c-secret'
        );
        $aclAddr->method('checkField')->willReturnCallback(
            static fn (string $scope, string $field): bool => !($scope === 'Contact' && $field === 'middleName')
        );
        $aclAddr->method('getScopeForbiddenFieldList')->willReturnCallback(
            static fn (string $scope): array => $scope === 'Contact' ? ['middleName'] : []
        );
        $aclAddr->method('getScopeForbiddenAttributeList')->willReturnCallback(
            static fn (string $scope): array => $scope === 'Contact' ? ['middleName'] : []
        );
        $aclAddr->method('getScopeForbiddenLinkList')->willReturn([]);

        $emailDefs = [
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'addressNameMap' => ['type' => Entity::JSON_OBJECT],
                'nameHash' => ['type' => Entity::JSON_OBJECT],
                'typeHash' => ['type' => Entity::JSON_OBJECT],
                'idHash' => ['type' => Entity::JSON_OBJECT],
            ],
        ];
        $emailDetail = new Email(Email::ENTITY_TYPE, $emailDefs);
        $emailDetail->set([
            'id' => 'e-detail-1',
            'addressNameMap' => (object) [
                'vip@corp.com' => 'VIP Header Display',
                'ext@outside.test' => 'External Header Name',
            ],
        ]);

        (new AddressDataLoader($emAddr, $aclAddr))->process($emailDetail, LoaderParams::create());

        $this->assertObjectNotHasProperty('vip@corp.com', $emailDetail->get('typeHash'), 'R31-H2: Unreadable Contact must be stripped from AddressDataLoader typeHash.');
        $this->assertObjectNotHasProperty('vip@corp.com', $emailDetail->get('idHash'), 'R31-H2: Unreadable Contact must be stripped from AddressDataLoader idHash.');
        $this->assertSame('VIP Header Display', $emailDetail->get('nameHash')->{'vip@corp.com'} ?? null, 'R31-H2: Readable addressNameMap fallback is allowed instead of Contact record name.');
        $this->assertObjectNotHasProperty('mid@corp.com', $emailDetail->get('typeHash'), 'R31-H2: Contact with forbidden middleName must be stripped.');
        $this->assertObjectNotHasProperty('mid@corp.com', $emailDetail->get('nameHash'), 'R31-H2: Contact with forbidden middleName must not leak nameHash.');
        $this->assertObjectNotHasProperty('inbox@corp.com', $emailDetail->get('typeHash'), 'R31-H2: Admin-only InboundEmail must be stripped for non-admin.');
        $this->assertObjectNotHasProperty('inbox@corp.com', $emailDetail->get('nameHash'), 'R31-H2: Admin-only InboundEmail name must not leak.');
        $this->assertSame('Public Alice', $emailDetail->get('nameHash')->{'public@corp.com'} ?? null, 'R31-H2: Authorized Contact must remain intact.');
        $this->assertSame('Contact', $emailDetail->get('typeHash')->{'public@corp.com'} ?? null);
        $this->assertSame('External Header Name', $emailDetail->get('nameHash')->{'ext@outside.test'} ?? null);

        // 1b. When Email.addressNameMap itself is forbidden, header fallback & addressNameMap-only entries must also be stripped.
        $aclAddrNoMap = $this->createMock(Acl::class);
        $aclAddrNoMap->method('checkScope')->willReturnCallback(static fn (string $scope): bool => $scope !== 'InboundEmail');
        $aclAddrNoMap->method('checkEntityRead')->willReturnCallback(static fn (Entity $e): bool => $e->getId() !== 'c-secret');
        $aclAddrNoMap->method('checkField')->willReturnCallback(
            static fn (string $scope, string $field): bool => !($scope === Email::ENTITY_TYPE && $field === 'addressNameMap')
                && !($scope === 'Contact' && $field === 'middleName')
        );
        $aclAddrNoMap->method('getScopeForbiddenFieldList')->willReturnCallback(
            static fn (string $scope): array => match ($scope) {
                Email::ENTITY_TYPE => ['addressNameMap'],
                'Contact' => ['middleName'],
                default => [],
            }
        );
        $aclAddrNoMap->method('getScopeForbiddenAttributeList')->willReturnCallback(
            static fn (string $scope): array => match ($scope) {
                Email::ENTITY_TYPE => ['addressNameMap'],
                'Contact' => ['middleName'],
                default => [],
            }
        );
        $aclAddrNoMap->method('getScopeForbiddenLinkList')->willReturn([]);

        $emailDetailNoMap = new Email(Email::ENTITY_TYPE, $emailDefs);
        $emailDetailNoMap->set([
            'id' => 'e-detail-2',
            'addressNameMap' => (object) [
                'vip@corp.com' => 'VIP Header Display',
                'ext@outside.test' => 'External Header Name',
            ],
        ]);
        (new AddressDataLoader($emAddr, $aclAddrNoMap))->process($emailDetailNoMap, LoaderParams::create());
        $this->assertObjectNotHasProperty('vip@corp.com', $emailDetailNoMap->get('nameHash'), 'R31-H2: Forbidden addressNameMap must not leak fallback into nameHash.');
        $this->assertObjectNotHasProperty('ext@outside.test', $emailDetailNoMap->get('nameHash'), 'R31-H2: Forbidden addressNameMap-only entry must not leak into nameHash.');
        $this->assertSame('Public Alice', $emailDetailNoMap->get('nameHash')->{'public@corp.com'} ?? null);

        // 2. Round-31 H3: Record\Service::processForbiddenLinkEditCheck() must enforce GlobalRestriction::TYPE_READ_ONLY
        //    for non-admins AND admins (preserving only Admin links explicitly marked nonAdminReadOnly without link readOnly, e.g. Email.users).
        $recRef = new ReflectionClass(RecordService::class);
        /** @var RecordService<Entity> $recSvc */
        $recSvc = $recRef->newInstanceWithoutConstructor();
        $ormMetaRo = new OrmMetadata(new class implements MetadataDataProvider {
            /** @return array<string, mixed> */
            public function get(): array
            {
                return [
                    'Account' => [
                        'attributes' => ['id' => ['type' => Entity::ID]],
                        'relations' => ['contacts' => ['type' => Entity::MANY_MANY, 'entity' => 'Contact']],
                    ],
                    Email::ENTITY_TYPE => [
                        'attributes' => ['id' => ['type' => Entity::ID]],
                        'relations' => ['users' => ['type' => Entity::MANY_MANY, 'entity' => 'User']],
                    ],
                ];
            }
        });
        $emRo = $this->createMock(EntityManager::class);
        $emRo->method('getDefs')->willReturn(new Defs(new DefsData($ormMetaRo)));
        $recRef->getProperty('entityManager')->setValue($recSvc, $emRo);
        $editCheck = new ReflectionMethod($recSvc, 'processForbiddenLinkEditCheck');

        // 2a: Non-admin on readOnly Account.contacts -> Forbidden.
        $recRef->getProperty('entityType')->setValue($recSvc, 'Account');
        $aclRoNonAdmin = $this->createMock(Acl::class);
        $aclRoNonAdmin->method('checkAdmin')->willReturn(false);
        $aclRoNonAdmin->method('getScopeForbiddenLinkList')->willReturn([]);
        $aclRoNonAdmin->method('getScopeForbiddenFieldList')->willReturn([]);
        $aclRoNonAdmin->method('getScopeRestrictedLinkList')->willReturn([]);
        $aclRoNonAdmin->method('getScopeRestrictedFieldList')->willReturnCallback(
            static fn (string $s, array $types): array => in_array(\Espo\Core\Acl\GlobalRestriction::TYPE_READ_ONLY, $types, true) ? ['contacts'] : []
        );
        $aclRoNonAdmin->method('getMapData')->willReturn((object) ['fieldTable' => (object) []]);
        $recRef->getProperty('acl')->setValue($recSvc, $aclRoNonAdmin);

        $threwNonAdminRo = false;
        try {
            $editCheck->invoke($recSvc, 'contacts');
        } catch (Forbidden) {
            $threwNonAdminRo = true;
        }
        $this->assertTrue($threwNonAdminRo, 'R31-H3: Non-admin must be blocked from mutating TYPE_READ_ONLY linkMultiple Account.contacts.');

        // 2b: Admin on readOnly Account.contacts (no nonAdminReadOnly on link) -> Forbidden.
        $aclRoAdmin = $this->createMock(Acl::class);
        $aclRoAdmin->method('checkAdmin')->willReturn(true);
        $aclRoAdmin->method('getScopeForbiddenLinkList')->willReturn([]);
        $aclRoAdmin->method('getScopeForbiddenFieldList')->willReturn([]);
        $aclRoAdmin->method('getScopeRestrictedLinkList')->willReturn([]);
        $aclRoAdmin->method('getScopeRestrictedFieldList')->willReturnCallback(
            static fn (string $s, array $types): array => in_array(\Espo\Core\Acl\GlobalRestriction::TYPE_READ_ONLY, $types, true) ? ['contacts'] : []
        );
        $aclRoAdmin->method('getMapData')->willReturn((object) ['fieldTable' => (object) []]);
        $recRef->getProperty('acl')->setValue($recSvc, $aclRoAdmin);

        $threwAdminRo = false;
        try {
            $editCheck->invoke($recSvc, 'contacts');
        } catch (Forbidden) {
            $threwAdminRo = true;
        }
        $this->assertTrue($threwAdminRo, 'R31-H3: Admin must be blocked from mutating TYPE_READ_ONLY linkMultiple Account.contacts.');

        // 2c: Admin on Email.users (fields.users.readOnly=true + links.users.nonAdminReadOnly=true) -> ALLOWED (BC).
        $recRef->getProperty('entityType')->setValue($recSvc, Email::ENTITY_TYPE);
        $aclAdminEmailUsers = $this->createMock(Acl::class);
        $aclAdminEmailUsers->method('checkAdmin')->willReturn(true);
        $aclAdminEmailUsers->method('getScopeForbiddenLinkList')->willReturn([]);
        $aclAdminEmailUsers->method('getScopeForbiddenFieldList')->willReturn([]);
        $aclAdminEmailUsers->method('getScopeRestrictedFieldList')->willReturnCallback(
            static fn (string $s, array $types): array => in_array(\Espo\Core\Acl\GlobalRestriction::TYPE_READ_ONLY, $types, true) ? ['users'] : []
        );
        $aclAdminEmailUsers->method('getScopeRestrictedLinkList')->willReturnCallback(
            static fn (string $s, array $types): array => in_array(\Espo\Core\Acl\GlobalRestriction::TYPE_NON_ADMIN_READ_ONLY, $types, true) ? ['users'] : []
        );
        $aclAdminEmailUsers->method('getMapData')->willReturn((object) ['fieldTable' => (object) []]);
        $recRef->getProperty('acl')->setValue($recSvc, $aclAdminEmailUsers);
        $editCheck->invoke($recSvc, 'users');

        // 3. Round-31 H4: Activities\Service::getActivitiesEmailQuery() must gate fromEmailAddressId & EmailEmailAddress
        //    UNION queries behind Email.from / to / cc / bcc / replyTo READ ACLs.
        $actRef = new ReflectionClass(\Espo\Modules\Crm\Tools\Activities\Service::class);
        $getEmailQueryMethod = new ReflectionMethod(\Espo\Modules\Crm\Tools\Activities\Service::class, 'getActivitiesEmailQuery');

        $buildActService = function (Acl $acl): \Espo\Modules\Crm\Tools\Activities\Service {
            $ref = new ReflectionClass(\Espo\Modules\Crm\Tools\Activities\Service::class);
            /** @var \Espo\Modules\Crm\Tools\Activities\Service $svc */
            $svc = $ref->newInstanceWithoutConstructor();
            $sbf = $this->createMock(\Espo\Core\Select\SelectBuilderFactory::class);
            $sbf->method('create')->willReturnCallback(function (): SelectBuilder {
                $sb = $this->createMock(SelectBuilder::class);
                $sb->method('from')->willReturn($sb);
                $sb->method('withStrictAccessControl')->willReturn($sb);
                $sb->method('withSearchParams')->willReturn($sb);
                $sb->method('buildQueryBuilder')->willReturnCallback(static fn (): QueryBuilder => QueryBuilder::create()->from(Email::ENTITY_TYPE));

                return $sb;
            });
            $meta = $this->createMock(Metadata::class);
            $meta->method('get')->willReturnCallback(
                static fn (array $path): mixed => $path === ['scopes', 'Contact', 'type'] ? 'Person' : null
            );
            $ref->getProperty('selectBuilderFactory')->setValue($svc, $sbf);
            $ref->getProperty('metadata')->setValue($svc, $meta);
            $ref->getProperty('acl')->setValue($svc, $acl);

            return $svc;
        };

        $contact = new \Espo\ORM\BaseEntity('Contact', ['attributes' => ['id' => ['type' => Entity::ID]]]);
        $contact->set('id', 'c-1');

        // 3a: All Email header fields (from, to, cc, bcc, replyTo) forbidden -> only 1 query (parent), no person/address UNION.
        $aclNoHeaders = $this->createMock(Acl::class);
        $aclNoHeaders->method('checkField')->willReturn(false);
        $aclNoHeaders->method('getScopeForbiddenFieldList')->willReturn(['from', 'to', 'cc', 'bcc', 'replyTo']);
        $aclNoHeaders->method('getScopeForbiddenAttributeList')->willReturn([]);
        $aclNoHeaders->method('getScopeForbiddenLinkList')->willReturn([]);

        $queriesNone = $getEmailQueryMethod->invoke($buildActService($aclNoHeaders), $contact, ['Archived']);
        $this->assertIsArray($queriesNone);
        $this->assertCount(1, $queriesNone, 'R31-H4: Activities email query must omit both from and recipient UNION branches when all header fields are forbidden.');

        // 3b: Email.from=no, Email.to=yes, Email.cc/bcc/replyTo=no -> 2 queries (parent + address filtered strictly to addressType=['to']).
        $aclToOnly = $this->createMock(Acl::class);
        $aclToOnly->method('checkField')->willReturnCallback(
            static fn (string $s, string $f): bool => !in_array($f, ['from', 'cc', 'bcc', 'replyTo'], true)
        );
        $aclToOnly->method('getScopeForbiddenFieldList')->willReturn(['from', 'cc', 'bcc', 'replyTo']);
        $aclToOnly->method('getScopeForbiddenAttributeList')->willReturn([]);
        $aclToOnly->method('getScopeForbiddenLinkList')->willReturn([]);

        $queriesToOnly = $getEmailQueryMethod->invoke($buildActService($aclToOnly), $contact, ['Archived']);
        $this->assertIsArray($queriesToOnly);
        $this->assertCount(2, $queriesToOnly, 'R31-H4: Activities email query must omit fromEmailAddressId branch and keep only allowed recipient branch.');
        $rawAddressQuery = $queriesToOnly[1]->getRaw();
        $emJoin = null;
        foreach (($rawAddressQuery['joins'] ?? []) as $join) {
            if (($join[1] ?? null) === 'em') {
                $emJoin = $join;
            }
        }
        $this->assertNotNull($emJoin, 'R31-H4: Expected EmailEmailAddress (em) join in recipient query.');
        $this->assertSame(['to'], $emJoin[2]['em.addressType'] ?? null, 'R31-H4: Recipient UNION branch must restrict em.addressType strictly to readable recipient types.');
    }

    public function testRound32TargetAndParentEmailAddressAclAndInverseLinkEditEnforcement(): void
    {
        // 1. Round-32 H1a: Contact.name is readable, Contact.emailAddress is read=no ->
        //    AddressDataLoader, StringDataLoader, and Activities\Service::prepareEntity() must NOT disclose
        //    Contact's identity/name via reverse email-address lookup.
        $hiddenEmailContact = new \Espo\ORM\BaseEntity('Contact', [
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'name' => ['type' => Entity::VARCHAR],
                'firstName' => ['type' => Entity::VARCHAR],
                'lastName' => ['type' => Entity::VARCHAR],
                'emailAddress' => ['type' => Entity::VARCHAR],
            ],
        ]);
        $hiddenEmailContact->set([
            'id' => 'c-hidden-email',
            'name' => 'Jane CEO',
            'firstName' => 'Jane',
            'lastName' => 'CEO',
            'emailAddress' => 'jane-private@example.com',
        ]);

        $aclDenyContactEmail = $this->createMock(Acl::class);
        $aclDenyContactEmail->method('checkScope')->willReturn(true);
        $aclDenyContactEmail->method('checkEntityRead')->willReturn(true);
        $aclDenyContactEmail->method('checkField')->willReturnCallback(
            static fn (string $scope, string $field): bool => !($scope === 'Contact' && $field === 'emailAddress')
        );
        $aclDenyContactEmail->method('getScopeForbiddenFieldList')->willReturnCallback(
            static fn (string $scope): array => $scope === 'Contact' ? ['emailAddress'] : []
        );
        $aclDenyContactEmail->method('getScopeForbiddenAttributeList')->willReturnCallback(
            static fn (string $scope): array => $scope === 'Contact' ? ['emailAddress', 'emailAddressData'] : []
        );
        $aclDenyContactEmail->method('getScopeForbiddenLinkList')->willReturn([]);

        // 1a: AddressDataLoader (GET /Email/{id})
        $mockRepoAddr = $this->createMock(EmailRepository::class);
        $mockRepoAddr->method('loadNameHash')->willReturnCallback(static function (Email $e): void {
            $e->set('nameHash', (object) ['jane-private@example.com' => 'Jane CEO']);
            $e->set('typeHash', (object) ['jane-private@example.com' => 'Contact']);
            $e->set('idHash', (object) ['jane-private@example.com' => 'c-hidden-email']);
        });
        $emAddr = $this->createMock(EntityManager::class);
        $emAddr->method('getRepository')->with(Email::ENTITY_TYPE)->willReturn($mockRepoAddr);
        $emAddr->method('getEntityById')->with('Contact', 'c-hidden-email')->willReturn($hiddenEmailContact);

        $emailObj = new Email(Email::ENTITY_TYPE, [
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'addressNameMap' => ['type' => Entity::JSON_OBJECT],
                'nameHash' => ['type' => Entity::JSON_OBJECT],
                'typeHash' => ['type' => Entity::JSON_OBJECT],
                'idHash' => ['type' => Entity::JSON_OBJECT],
            ],
        ]);
        $emailObj->set(['id' => 'em-h1', 'addressNameMap' => (object) []]);
        (new AddressDataLoader($emAddr, $aclDenyContactEmail))->process($emailObj, LoaderParams::create());

        $this->assertObjectNotHasProperty(
            'jane-private@example.com',
            $emailObj->get('typeHash'),
            'R32-H1: AddressDataLoader must strip target Contact when Contact.emailAddress is forbidden.'
        );
        $this->assertObjectNotHasProperty(
            'jane-private@example.com',
            $emailObj->get('nameHash'),
            'R32-H1: AddressDataLoader must not leak Contact name when Contact.emailAddress is forbidden.'
        );

        // 1b: StringDataLoader (GET /Email list)
        $currentUser = $this->createMock(User::class);
        $currentUser->method('getId')->willReturn('u-1');
        $emailAddrRepo = $this->createMock(EmailAddressRepository::class);
        $emailAddrRepo->method('getEntityByAddressId')->with('ea-jane', null, false)->willReturn($hiddenEmailContact);
        $userRelSelect = $this->createMock(\Espo\ORM\Repository\RDBRelationSelectBuilder::class);
        $userRelSelect->method('find')->willReturn(new \Espo\ORM\EntityCollection([], 'EmailAddress'));
        $userRel = $this->createMock(\Espo\ORM\Repository\RDBRelation::class);
        $userRel->method('select')->willReturn($userRelSelect);
        $emStr = $this->createMock(EntityManager::class);
        $emStr->method('getRelation')->willReturn($userRel);
        $emStr->method('getRepository')->with('EmailAddress')->willReturn($emailAddrRepo);

        $emailListRow = new Email(Email::ENTITY_TYPE, [
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'status' => ['type' => Entity::VARCHAR],
                'createdById' => ['type' => Entity::FOREIGN_ID],
                'fromEmailAddressId' => ['type' => Entity::FOREIGN_ID],
                'fromName' => ['type' => Entity::VARCHAR],
                'fromEmailAddressName' => ['type' => Entity::VARCHAR],
                'personStringData' => ['type' => Entity::VARCHAR],
            ],
        ]);
        $emailListRow->set([
            'id' => 'em-h1-list',
            'fromEmailAddressId' => 'ea-jane',
            'fromEmailAddressName' => 'jane-private@example.com',
        ]);
        (new \Espo\Classes\FieldProcessing\Email\StringDataLoader($emStr, $currentUser, $aclDenyContactEmail))
            ->process($emailListRow, LoaderParams::create());
        $this->assertSame(
            'jane-private@example.com',
            $emailListRow->get('personStringData'),
            'R32-H1: StringDataLoader must not leak Contact name into personStringData when Contact.emailAddress is forbidden.'
        );

        // 1c: Activities\Service::getActivitiesEmailQuery() must omit BOTH personBuilder & addressBuilder
        //     when queried parent Contact.emailAddress is read=no (even if all Email header fields are readable).
        $actRef = new ReflectionClass(\Espo\Modules\Crm\Tools\Activities\Service::class);
        /** @var \Espo\Modules\Crm\Tools\Activities\Service $actSvc */
        $actSvc = $actRef->newInstanceWithoutConstructor();
        $sbf = $this->createMock(\Espo\Core\Select\SelectBuilderFactory::class);
        $sbf->method('create')->willReturnCallback(function (): SelectBuilder {
            $sb = $this->createMock(SelectBuilder::class);
            $sb->method('from')->willReturn($sb);
            $sb->method('withStrictAccessControl')->willReturn($sb);
            $sb->method('withSearchParams')->willReturn($sb);
            $sb->method('buildQueryBuilder')->willReturnCallback(static fn (): QueryBuilder => QueryBuilder::create()->from(Email::ENTITY_TYPE));

            return $sb;
        });
        $metaAct = $this->createMock(Metadata::class);
        $metaAct->method('get')->willReturnCallback(
            static fn (array $path): mixed => $path === ['scopes', 'Contact', 'type'] ? 'Person' : null
        );
        $actRef->getProperty('selectBuilderFactory')->setValue($actSvc, $sbf);
        $actRef->getProperty('metadata')->setValue($actSvc, $metaAct);
        $actRef->getProperty('acl')->setValue($actSvc, $aclDenyContactEmail);

        $getEmailQueryMethod = new ReflectionMethod(\Espo\Modules\Crm\Tools\Activities\Service::class, 'getActivitiesEmailQuery');
        $queriesContactNoEmail = $getEmailQueryMethod->invoke($actSvc, $hiddenEmailContact, ['Archived']);
        $this->assertIsArray($queriesContactNoEmail);
        $this->assertCount(
            1,
            $queriesContactNoEmail,
            'R32-H1: Activities email query must omit EntityEmailAddress UNION branches when parent Contact.emailAddress is forbidden.'
        );

        // 2. Round-32 H2: Record\Service::processForbiddenLinkEditCheck() must also enforce inverse-side
        //    (foreignEntityType.foreignRelationName) Role fieldTable edit=no and GlobalRestriction::TYPE_READ_ONLY/nonAdminReadOnly.
        $recRef = new ReflectionClass(RecordService::class);
        /** @var RecordService<Entity> $recSvc */
        $recSvc = $recRef->newInstanceWithoutConstructor();
        $ormMetaInv = new OrmMetadata(new class implements MetadataDataProvider {
            /** @return array<string, mixed> */
            public function get(): array
            {
                return [
                    'Contact' => [
                        'attributes' => ['id' => ['type' => Entity::ID]],
                        'relations' => [
                            'opportunities' => ['type' => Entity::MANY_MANY, 'entity' => 'Opportunity', 'foreign' => 'contacts'],
                        ],
                    ],
                    'Account' => [
                        'attributes' => ['id' => ['type' => Entity::ID]],
                        'relations' => [
                            'cases' => ['type' => Entity::HAS_MANY, 'entity' => 'Case', 'foreign' => 'account'],
                        ],
                    ],
                    'User' => [
                        'attributes' => ['id' => ['type' => Entity::ID]],
                        'relations' => [
                            'emails' => ['type' => Entity::MANY_MANY, 'entity' => Email::ENTITY_TYPE, 'foreign' => 'users'],
                        ],
                    ],
                ];
            }
        });
        $emInv = $this->createMock(EntityManager::class);
        $emInv->method('getDefs')->willReturn(new Defs(new DefsData($ormMetaInv)));
        $recRef->getProperty('entityManager')->setValue($recSvc, $emInv);
        $editCheck = new ReflectionMethod($recSvc, 'processForbiddenLinkEditCheck');

        // 2a: Contact.opportunities blocked when inverse Opportunity.contacts has Role edit=no.
        $recRef->getProperty('entityType')->setValue($recSvc, 'Contact');
        $aclInvOppRole = $this->createMock(Acl::class);
        $aclInvOppRole->method('checkAdmin')->willReturn(false);
        $aclInvOppRole->method('getScopeForbiddenLinkList')->willReturn([]);
        $aclInvOppRole->method('getScopeForbiddenFieldList')->willReturn([]);
        $aclInvOppRole->method('getScopeRestrictedFieldList')->willReturn([]);
        $aclInvOppRole->method('getScopeRestrictedLinkList')->willReturn([]);
        $aclInvOppRole->method('getMapData')->willReturn((object) [
            'fieldTable' => (object) [
                'Opportunity' => (object) [
                    'contacts' => (object) ['read' => Table::LEVEL_YES, 'edit' => Table::LEVEL_NO],
                ],
            ],
        ]);
        $recRef->getProperty('acl')->setValue($recSvc, $aclInvOppRole);
        $threwInvOpp = false;
        try {
            $editCheck->invoke($recSvc, 'opportunities');
        } catch (Forbidden) {
            $threwInvOpp = true;
        }
        $this->assertTrue($threwInvOpp, 'R32-H2: POST /Contact/:id/opportunities must be blocked when inverse Opportunity.contacts has Role edit=no.');

        // 2b: Account.cases blocked when inverse Case.account has GlobalRestriction::TYPE_READ_ONLY.
        $recRef->getProperty('entityType')->setValue($recSvc, 'Account');
        $aclInvCaseRo = $this->createMock(Acl::class);
        $aclInvCaseRo->method('checkAdmin')->willReturn(false);
        $aclInvCaseRo->method('getScopeForbiddenLinkList')->willReturn([]);
        $aclInvCaseRo->method('getScopeForbiddenFieldList')->willReturn([]);
        $aclInvCaseRo->method('getScopeRestrictedLinkList')->willReturn([]);
        $aclInvCaseRo->method('getScopeRestrictedFieldList')->willReturnCallback(
            static fn (string $scope, array $types): array =>
                ($scope === 'Case' && in_array(\Espo\Core\Acl\GlobalRestriction::TYPE_READ_ONLY, $types, true)) ? ['account'] : []
        );
        $aclInvCaseRo->method('getMapData')->willReturn((object) ['fieldTable' => (object) []]);
        $recRef->getProperty('acl')->setValue($recSvc, $aclInvCaseRo);
        $threwInvCase = false;
        try {
            $editCheck->invoke($recSvc, 'cases');
        } catch (Forbidden) {
            $threwInvCase = true;
        }
        $this->assertTrue($threwInvCase, 'R32-H2: POST /Account/:id/cases must be blocked when inverse Case.account is TYPE_READ_ONLY.');

        // 2c: User.emails -> inverse Email.users (fields.users.readOnly=true, links.users.nonAdminReadOnly=true):
        //     non-admin must be BLOCKED, while Admin remains ALLOWED (BC).
        $recRef->getProperty('entityType')->setValue($recSvc, 'User');
        $aclInvEmailUserNonAdmin = $this->createMock(Acl::class);
        $aclInvEmailUserNonAdmin->method('checkAdmin')->willReturn(false);
        $aclInvEmailUserNonAdmin->method('getScopeForbiddenLinkList')->willReturnCallback(
            static fn (string $scope, string $action = Table::ACTION_READ): array =>
                ($scope === Email::ENTITY_TYPE && $action === Table::ACTION_EDIT) ? ['users'] : []
        );
        $aclInvEmailUserNonAdmin->method('getScopeForbiddenFieldList')->willReturn([]);
        $aclInvEmailUserNonAdmin->method('getScopeRestrictedFieldList')->willReturnCallback(
            static fn (string $scope, array $types): array =>
                ($scope === Email::ENTITY_TYPE && in_array(\Espo\Core\Acl\GlobalRestriction::TYPE_READ_ONLY, $types, true)) ? ['users'] : []
        );
        $aclInvEmailUserNonAdmin->method('getScopeRestrictedLinkList')->willReturnCallback(
            static fn (string $scope, array $types): array =>
                ($scope === Email::ENTITY_TYPE && in_array(\Espo\Core\Acl\GlobalRestriction::TYPE_NON_ADMIN_READ_ONLY, $types, true)) ? ['users'] : []
        );
        $aclInvEmailUserNonAdmin->method('getMapData')->willReturn((object) ['fieldTable' => (object) []]);
        $recRef->getProperty('acl')->setValue($recSvc, $aclInvEmailUserNonAdmin);
        $threwInvEmailNonAdmin = false;
        try {
            $editCheck->invoke($recSvc, 'emails');
        } catch (Forbidden) {
            $threwInvEmailNonAdmin = true;
        }
        $this->assertTrue($threwInvEmailNonAdmin, 'R32-H2: Non-admin POST /User/:id/emails must be blocked by inverse Email.users restriction.');

        $aclInvEmailUserAdmin = $this->createMock(Acl::class);
        $aclInvEmailUserAdmin->method('checkAdmin')->willReturn(true);
        $aclInvEmailUserAdmin->method('getScopeForbiddenLinkList')->willReturn([]);
        $aclInvEmailUserAdmin->method('getScopeForbiddenFieldList')->willReturn([]);
        $aclInvEmailUserAdmin->method('getScopeRestrictedFieldList')->willReturnCallback(
            static fn (string $scope, array $types): array =>
                ($scope === Email::ENTITY_TYPE && in_array(\Espo\Core\Acl\GlobalRestriction::TYPE_READ_ONLY, $types, true)) ? ['users'] : []
        );
        $aclInvEmailUserAdmin->method('getScopeRestrictedLinkList')->willReturnCallback(
            static fn (string $scope, array $types): array =>
                ($scope === Email::ENTITY_TYPE && in_array(\Espo\Core\Acl\GlobalRestriction::TYPE_NON_ADMIN_READ_ONLY, $types, true)) ? ['users'] : []
        );
        $aclInvEmailUserAdmin->method('getMapData')->willReturn((object) ['fieldTable' => (object) []]);
        $recRef->getProperty('acl')->setValue($recSvc, $aclInvEmailUserAdmin);
        $editCheck->invoke($recSvc, 'emails');
    }

    public function testRound34EmailComputedClearSubjectBodyPlainCurrencySubfieldAndAddressNameMap(): void
    {
        // 1. Round-34 F2 / QA H3: Email::clear() on computed attributes (subject, fromName, fromAddress,
        //    replyToName, replyToAddress, bodyPlain) MUST make has()=false, get()=null, getBodyPlain()=null,
        //    and omit them from getValueMap(), while subsequent set() restores them.
        $email = new Email(Email::ENTITY_TYPE, [
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'name' => ['type' => Entity::VARCHAR],
                'subject' => ['type' => Entity::VARCHAR, 'notStorable' => true],
                'fromString' => ['type' => Entity::VARCHAR],
                'fromName' => ['type' => Entity::VARCHAR, 'notStorable' => true],
                'fromAddress' => ['type' => Entity::VARCHAR, 'notStorable' => true],
                'replyToString' => ['type' => Entity::VARCHAR],
                'replyToName' => ['type' => Entity::VARCHAR, 'notStorable' => true],
                'replyToAddress' => ['type' => Entity::VARCHAR, 'notStorable' => true],
                'body' => ['type' => Entity::TEXT],
                'bodyPlain' => ['type' => Entity::TEXT],
                'isHtml' => ['type' => Entity::BOOL],
            ],
        ]);
        $email->set([
            'id' => 'em-r34',
            'name' => 'Secret Subject',
            'fromString' => 'Boss <boss@corp.test>',
            'replyToString' => 'ReplyBoss <reply@corp.test>',
            'body' => '<p>Top Secret Body</p>',
            'bodyPlain' => 'Top Secret Body',
            'isHtml' => true,
        ]);

        foreach (['subject', 'fromName', 'fromAddress', 'replyToName', 'replyToAddress', 'bodyPlain'] as $attr) {
            $email->clear($attr);
            $this->assertFalse($email->has($attr), "R34-F2: Email::has('$attr') must be false after clear('$attr').");
            $this->assertNull($email->get($attr), "R34-F2: Email::get('$attr') must be null after clear('$attr').");
        }
        $this->assertNull($email->getBodyPlain(), 'R34-F2: Email::getBodyPlain() must return null after clear("bodyPlain").');
        $vmap = $email->getValueMap();
        foreach (['subject', 'fromName', 'fromAddress', 'replyToName', 'replyToAddress', 'bodyPlain'] as $attr) {
            $this->assertObjectNotHasProperty($attr, $vmap, "R34-F2: Email::getValueMap() must omit cleared '$attr'.");
        }
        // Re-setting subject un-clears it cleanly.
        $email->set('subject', 'Updated Subject');
        $this->assertTrue($email->has('subject'));
        $this->assertSame('Updated Subject', $email->get('subject'));

        // 2. Round-34 F2 + QA M1: DataBuilder propagates Email name->subject, body->bodyPlain,
        //    and Lead opportunityAmount -> BOTH opportunityAmountConverted AND opportunityAmountCurrency.
        $realCurrencyJson = json_decode(
            (string) file_get_contents('application/Espo/Resources/metadata/fields/currency.json'),
            true,
            512,
            JSON_THROW_ON_ERROR
        );
        $metaBuilder = $this->createMock(Metadata::class);
        $metaBuilder->method('get')->willReturnCallback(
            static function (array|string $path) use ($realCurrencyJson): mixed {
                $p = is_string($path) ? explode('.', $path) : $path;
                if ($p === ['fields', 'currency']) {
                    return $realCurrencyJson;
                }
                if ($p === ['fields', 'currencyConverted']) {
                    return ['actualFields' => ['']];
                }
                if ($p === ['fields', 'enum']) {
                    return ['actualFields' => ['']];
                }
                if ($p === ['entityDefs', 'Lead', 'fields', 'opportunityAmount', 'type']) {
                    return 'currency';
                }
                if ($p === ['entityDefs', 'Lead', 'fields', 'opportunityAmountConverted', 'type']) {
                    return 'currencyConverted';
                }
                if ($p === ['entityDefs', 'Lead', 'fields', 'opportunityAmountCurrency', 'type']) {
                    return 'enum';
                }
                if ($p === ['entityDefs', 'Email', 'fields', 'name', 'type'] || $p === ['entityDefs', 'Email', 'fields', 'subject', 'type']) {
                    return 'varchar';
                }
                if ($p === ['entityDefs', 'Email', 'fields', 'body', 'type'] || $p === ['entityDefs', 'Email', 'fields', 'bodyPlain', 'type']) {
                    return 'text';
                }

                return null;
            }
        );
        $fieldUtil = new \Espo\Core\Utils\FieldUtil($metaBuilder);
        $metaProvider = $this->createMock(\Espo\Core\Acl\Map\MetadataProvider::class);
        $metaProvider->method('getScopeList')->willReturn([Email::ENTITY_TYPE, 'Lead']);
        $metaProvider->method('getPermissionList')->willReturn([]);
        $metaProvider->method('isScopeEntity')->willReturn(true);
        $metaProvider->method('getScopeFieldList')->willReturnCallback(
            static fn (string $s): array => $s === Email::ENTITY_TYPE
                ? ['name', 'subject', 'body', 'bodyPlain']
                : ['opportunityAmount', 'opportunityAmountConverted', 'opportunityAmountCurrency']
        );

        $table = $this->createMock(Table::class);
        $table->method('getScopeData')->willReturn(ScopeData::fromRaw(true));
        $table->method('getFieldData')->willReturnCallback(
            static function (string $scope, string $field): FieldData {
                if ($scope === Email::ENTITY_TYPE && $field === 'name') {
                    return FieldData::fromRaw((object) ['read' => Table::LEVEL_YES, 'edit' => Table::LEVEL_NO]);
                }
                if ($scope === Email::ENTITY_TYPE && $field === 'body') {
                    return FieldData::fromRaw((object) ['read' => Table::LEVEL_NO, 'edit' => Table::LEVEL_NO]);
                }
                if ($scope === 'Lead' && $field === 'opportunityAmount') {
                    return FieldData::fromRaw((object) ['read' => Table::LEVEL_NO, 'edit' => Table::LEVEL_NO]);
                }

                return FieldData::fromRaw((object) ['read' => Table::LEVEL_YES, 'edit' => Table::LEVEL_YES]);
            }
        );

        $builtMap = (new \Espo\Core\Acl\Map\DataBuilder($metaProvider, $fieldUtil))->build($table);
        $this->assertSame(Table::LEVEL_NO, $builtMap->fieldTable->Email->subject->edit ?? null, 'R34-F2: Email.name edit=no must propagate to subject edit=no.');
        $this->assertSame(Table::LEVEL_NO, $builtMap->fieldTable->Email->bodyPlain->read ?? null, 'R34-F2: Email.body read=no must propagate to bodyPlain read=no.');
        $this->assertSame(Table::LEVEL_NO, $builtMap->fieldTable->Lead->opportunityAmountConverted->read ?? null);
        $this->assertSame(Table::LEVEL_NO, $builtMap->fieldTable->Lead->opportunityAmountCurrency->read ?? null, 'QA M1: Lead.opportunityAmount read=no must propagate to opportunityAmountCurrency read=no.');
        $this->assertSame(Table::LEVEL_NO, $builtMap->fieldTable->Lead->opportunityAmountCurrency->edit ?? null, 'QA M1: Lead.opportunityAmount edit=no must propagate to opportunityAmountCurrency edit=no.');

        // 3. QA H3: AddressDataLoader must omit Email::ADDRESS_FROM when Email.fromName is READ-forbidden.
        $capturedFieldList = null;
        $mockRepoFromName = $this->createMock(EmailRepository::class);
        $mockRepoFromName->method('loadNameHash')->willReturnCallback(
            static function (Email $e, array $fieldList) use (&$capturedFieldList): void {
                $capturedFieldList = $fieldList;
            }
        );
        $emFromName = $this->createMock(EntityManager::class);
        $emFromName->method('getRepository')->with(Email::ENTITY_TYPE)->willReturn($mockRepoFromName);

        $aclNoFromName = $this->createMock(Acl::class);
        $aclNoFromName->method('getScopeForbiddenFieldList')->willReturn(['fromName']);
        $aclNoFromName->method('getScopeForbiddenAttributeList')->willReturn(['fromName']);
        $aclNoFromName->method('getScopeForbiddenLinkList')->willReturn([]);
        $aclNoFromName->method('checkField')->willReturn(true);

        $emailForFromName = new Email(Email::ENTITY_TYPE, ['attributes' => ['id' => ['type' => Entity::ID]]]);
        $emailForFromName->set('id', 'em-fn');
        (new AddressDataLoader($emFromName, $aclNoFromName))->process($emailForFromName, LoaderParams::create());
        $this->assertIsArray($capturedFieldList);
        $this->assertNotContains(Email::ADDRESS_FROM, $capturedFieldList, 'QA H3: AddressDataLoader must omit from when fromName is READ-forbidden.');

        // 4. Round-34 F6 / QA M2: Case-insensitive addressNameMap handling in EmailRepository::loadNameHash()
        //    and AddressDataLoader::filterNameHashesByAcl().
        $aliceContact = new \Espo\ORM\BaseEntity('Contact', [
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'name' => ['type' => Entity::VARCHAR],
                'emailAddress' => ['type' => Entity::VARCHAR],
            ],
        ]);
        $aliceContact->set(['id' => 'c-alice', 'name' => 'Alice CRM', 'emailAddress' => 'alice@example.com']);

        $eaRepoCase = $this->createMock(EmailAddressRepository::class);
        $eaRepoCase->method('getEntityByAddress')->willReturnCallback(
            static fn (string $addr): ?Entity => $addr === 'alice@example.com' ? $aliceContact : null
        );
        $inboundRepoCase = $this->createMock(\Espo\ORM\Repository\RDBRepository::class);
        $inboundSbCase = $this->createMock(\Espo\ORM\Repository\RDBSelectBuilder::class);
        $inboundSbCase->method('findOne')->willReturn(null);
        $inboundRepoCase->method('where')->willReturn($inboundSbCase);

        $emCase = $this->createMock(EntityManager::class);
        $emCase->method('getRepository')->willReturnCallback(
            static fn (string $t) => $t === 'EmailAddress' ? $eaRepoCase : $inboundRepoCase
        );
        $emCase->method('getRDBRepositoryByClass')->willReturn($inboundRepoCase);

        $emailRepoRef = new ReflectionClass(EmailRepository::class);
        /** @var EmailRepository $realEmailRepo */
        $realEmailRepo = $emailRepoRef->newInstanceWithoutConstructor();
        $emailRepoRef->getProperty('entityManager')->setValue($realEmailRepo, $emCase);

        $emailCase = new Email(Email::ENTITY_TYPE, [
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'from' => ['type' => Entity::VARCHAR],
                'addressNameMap' => ['type' => Entity::JSON_OBJECT],
                'nameHash' => ['type' => Entity::JSON_OBJECT],
                'typeHash' => ['type' => Entity::JSON_OBJECT],
                'idHash' => ['type' => Entity::JSON_OBJECT],
            ],
        ]);
        $emailCase->set([
            'id' => 'em-case-1',
            'from' => 'alice@example.com',
            'addressNameMap' => (object) ['Alice@Example.com' => 'Alice Header'],
        ]);
        $realEmailRepo->loadNameHash($emailCase, [Email::ADDRESS_FROM]);

        $nh1 = $emailCase->get('nameHash');
        $this->assertSame('Alice CRM', $nh1->{'alice@example.com'} ?? null);
        $this->assertObjectNotHasProperty(
            'Alice@Example.com',
            $nh1,
            'R34-F6: EmailRepository::loadNameHash() must match addressNameMap case-insensitively and NEVER write duplicate mixed-case keys.'
        );

        // 4b: AddressDataLoader falls back to mixed-case addressNameMap under canonical lowercase address when Contact is unreadable.
        $emCaseLoader = $this->createMock(EntityManager::class);
        $emCaseLoader->method('getRepository')->with(Email::ENTITY_TYPE)->willReturn($realEmailRepo);
        $emCaseLoader->method('getEntityById')->with('Contact', 'c-alice')->willReturn($aliceContact);

        $aclDenyContact = $this->createMock(Acl::class);
        $aclDenyContact->method('checkScope')->willReturnCallback(static fn (string $s): bool => $s !== 'Contact');
        $aclDenyContact->method('checkField')->willReturn(true);
        $aclDenyContact->method('getScopeForbiddenFieldList')->willReturn([]);
        $aclDenyContact->method('getScopeForbiddenAttributeList')->willReturn([]);
        $aclDenyContact->method('getScopeForbiddenLinkList')->willReturn([]);

        (new AddressDataLoader($emCaseLoader, $aclDenyContact))->process($emailCase, LoaderParams::create());
        $this->assertSame(
            'Alice Header',
            $emailCase->get('nameHash')->{'alice@example.com'} ?? null,
            'R34-F6: AddressDataLoader must fall back case-insensitively to addressNameMap under canonical key.'
        );

        // 5. Round-34 F6 / QA M3 + #135 R1 Blockers #1 & #2: Activities\Service::getResultFromQueryParts()
        //    batch-hydrates addressNameMap using strictly string IDs (even for all-digit ID '12345'),
        //    preserves case-insensitive header fallback on ACL-denied sender, and clears temporary
        //    addressNameMap afterward so full recipient map is NOT exposed in Activities output.
        $actRef = new ReflectionClass(\Espo\Modules\Crm\Tools\Activities\Service::class);
        /** @var \Espo\Modules\Crm\Tools\Activities\Service $actSvc */
        $actSvc = $actRef->newInstanceWithoutConstructor();

        $emailHydratedFromDb = new Email(Email::ENTITY_TYPE, [
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'addressNameMap' => ['type' => Entity::JSON_OBJECT],
            ],
        ]);
        $emailHydratedFromDb->set([
            'id' => '12345',
            'addressNameMap' => (object) [
                'Alice@Example.com' => 'Alice Header',
                'bcc-secret@example.com' => 'Secret BCC Recipient',
            ],
        ]);

        $capturedBatchWhere = null;
        $emailRepoAct = $this->createMock(EmailRepository::class);
        $emailSelectAct = $this->createMock(\Espo\ORM\Repository\RDBSelectBuilder::class);
        $emailSelectAct->method('where')->willReturnCallback(
            static function (array $where) use ($emailSelectAct, &$capturedBatchWhere): \Espo\ORM\Repository\RDBSelectBuilder {
                $capturedBatchWhere = $where;

                return $emailSelectAct;
            }
        );
        $emailSelectAct->method('find')->willReturn(new \Espo\ORM\EntityCollection([$emailHydratedFromDb], Email::ENTITY_TYPE));
        $emailRepoAct->method('select')->willReturn($emailSelectAct);
        $emailRepoAct->method('loadFromField')->willReturnCallback(static function (Email $e): void {
            $e->set('from', 'alice@example.com');
        });
        $emailRepoAct->method('loadNameHash')->willReturnCallback(static function (Email $e): void {
            $e->set('nameHash', (object) ['alice@example.com' => 'Alice CRM']);
            $e->set('typeHash', (object) ['alice@example.com' => 'Contact']);
            $e->set('idHash', (object) ['alice@example.com' => 'c-alice']);
        });

        $unionStmt = $this->createMock(\PDOStatement::class);
        $unionStmt->method('fetch')->willReturn(['count' => 1]);
        $unionStmt->method('fetchAll')->willReturn([
            [
                'id' => '12345',
                'name' => 'Hello',
                'dateStart' => '2026-12-06 00:00:00',
                '_scope' => Email::ENTITY_TYPE,
                'fromEmailAddressName' => 'alice@example.com',
                'fromString' => 'Alice Header <alice@example.com>',
            ],
        ]);
        $qExecAct = $this->createMock(\Espo\ORM\Executor\QueryExecutor::class);
        $qExecAct->method('execute')->willReturn($unionStmt);

        $emAct = $this->createMock(EntityManager::class);
        $emAct->method('getQueryBuilder')->willReturn(new \Espo\ORM\QueryBuilder());
        $emAct->method('getQueryExecutor')->willReturn($qExecAct);
        $emAct->method('getRepository')->with(Email::ENTITY_TYPE)->willReturn($emailRepoAct);
        $emAct->method('getRDBRepository')->with(Email::ENTITY_TYPE)->willReturn($emailRepoAct);
        $emAct->method('getEntityById')->with('Contact', 'c-alice')->willReturn($aliceContact);
        $emAct->method('getNewEntity')->with(Email::ENTITY_TYPE)->willReturnCallback(static fn (): Email => new Email(Email::ENTITY_TYPE, [
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'name' => ['type' => Entity::VARCHAR],
                'dateSent' => ['type' => Entity::DATETIME],
                'from' => ['type' => Entity::VARCHAR],
                'fromString' => ['type' => Entity::VARCHAR],
                'fromEmailAddressName' => ['type' => Entity::VARCHAR],
                'addressNameMap' => ['type' => Entity::JSON_OBJECT],
                'nameHash' => ['type' => Entity::JSON_OBJECT],
                'typeHash' => ['type' => Entity::JSON_OBJECT],
                'idHash' => ['type' => Entity::JSON_OBJECT],
            ],
        ]));

        $actRef->getProperty('entityManager')->setValue($actSvc, $emAct);
        $actRef->getProperty('acl')->setValue($actSvc, $aclDenyContact);

        $partSelect = QueryBuilder::create()->from(Email::ENTITY_TYPE)->select(['id', 'name', ['dateSent', 'dateStart']])->build();
        $getResMethod = new ReflectionMethod(\Espo\Modules\Crm\Tools\Activities\Service::class, 'getResultFromQueryParts');
        /** @var \Espo\Core\Record\Collection<Entity> $actResult */
        $actResult = $getResMethod->invoke(
            $actSvc,
            [Email::ENTITY_TYPE => $partSelect],
            'Account',
            new \Espo\Modules\Crm\Tools\Activities\FetchParams(10, 0, null)
        );

        $this->assertSame(
            ['id' => ['12345']],
            $capturedBatchWhere,
            '#135 R1 Blocker #1: All-digit Email ID "12345" must remain strictly string in batch WHERE IN (preventing PG 42883 & MariaDB PK scan).'
        );
        $firstEmail = $actResult->getCollection()[0] ?? null;
        $this->assertInstanceOf(Email::class, $firstEmail);
        $this->assertSame(
            'Alice Header',
            $firstEmail->get('nameHash')->{'alice@example.com'} ?? null,
            'R34-F6 / QA M3: Activities\Service::getResultFromQueryParts() must batch-hydrate addressNameMap so case-insensitive header fallback works on ACL-denied senders.'
        );
        $this->assertFalse(
            $firstEmail->has('addressNameMap'),
            '#135 R1 Blocker #2: Temporary addressNameMap must be cleared after prepareEntity() to preserve 10.1.4 output shape and avoid leaking recipient headers.'
        );
    }

    public function testRound36F3EmailBackingAttributeWriteUnsetsClearedComputedAttributes(): void
    {
        $email = new Email(Email::ENTITY_TYPE, [
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'name' => ['type' => Entity::VARCHAR],
                'subject' => ['type' => Entity::VARCHAR, 'notStorable' => true],
                'fromString' => ['type' => Entity::VARCHAR],
                'fromName' => ['type' => Entity::VARCHAR, 'notStorable' => true],
                'fromAddress' => ['type' => Entity::VARCHAR, 'notStorable' => true],
                'replyToString' => ['type' => Entity::VARCHAR],
                'replyToName' => ['type' => Entity::VARCHAR, 'notStorable' => true],
                'replyToAddress' => ['type' => Entity::VARCHAR, 'notStorable' => true],
                'body' => ['type' => Entity::TEXT],
                'bodyPlain' => ['type' => Entity::TEXT],
                'isHtml' => ['type' => Entity::BOOL],
            ],
        ]);
        $email->set([
            'id' => 'em-r36',
            'name' => 'Initial Subject',
            'fromString' => 'Old Sender <old@example.com>',
            'replyToString' => 'Old Reply <old-reply@example.com>',
            'body' => '<p>Initial body</p>',
            'isHtml' => true,
        ]);

        // Simulate Services\Email::$getEntityBeforeUpdate -> prepareEntityForOutput() clearing read:no fields.
        $email->clear('name');
        $email->clear('subject');
        $email->clear('fromString');
        $email->clear('fromName');
        $email->clear('fromAddress');
        $email->clear('replyToString');
        $email->clear('replyToName');
        $email->clear('replyToAddress');
        $email->clear('body');
        $email->clear('bodyPlain');

        // Subsequent PUT /Email/{id} writes backing attributes via setMultiple().
        $email->setMultiple((object) [
            'name' => 'Updated Subject',
            'fromString' => 'Alice <alice@example.com>',
            'replyToString' => 'Bob <bob@example.com>',
            'body' => '<p>Fresh body</p>',
        ]);

        $this->assertTrue($email->has('subject'), 'R36-F3: Writing Email.name must unset cleared state on subject.');
        $this->assertSame('Updated Subject', $email->get('subject'));
        $this->assertTrue($email->has('fromName'), 'R36-F3: Writing Email.fromString must unset cleared state on fromName.');
        $this->assertSame('Alice', $email->get('fromName'));
        $this->assertTrue($email->has('fromAddress'), 'R36-F3: Writing Email.fromString must unset cleared state on fromAddress.');
        $this->assertSame('alice@example.com', $email->get('fromAddress'));
        $this->assertTrue($email->has('replyToName'), 'R36-F3: Writing Email.replyToString must unset cleared state on replyToName.');
        $this->assertSame('Bob', $email->get('replyToName'));
        $this->assertTrue($email->has('replyToAddress'), 'R36-F3: Writing Email.replyToString must unset cleared state on replyToAddress.');
        $this->assertSame('bob@example.com', $email->get('replyToAddress'));
        $this->assertSame('Fresh body', $email->get('bodyPlain'), 'R36-F3: Writing Email.body must unset cleared state on bodyPlain.');
        $this->assertSame('Fresh body', $email->getBodyPlain());

        // Re-clearing before output (prepareEntityForOutput()) must still hide computed attributes.
        $email->clear('subject');
        $email->clear('fromName');
        $email->clear('bodyPlain');
        $this->assertFalse($email->has('subject'));
        $this->assertNull($email->get('subject'));
        $this->assertFalse($email->has('fromName'));
        $this->assertNull($email->getBodyPlain());

        // #138 R1 Blocker #1 — Partially loaded Email via real RDBLoader:
        $emailDefs = [
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'name' => ['type' => Entity::VARCHAR],
                'subject' => ['type' => Entity::VARCHAR, 'notStorable' => true],
                'fromString' => ['type' => Entity::VARCHAR],
                'fromName' => ['type' => Entity::VARCHAR, 'notStorable' => true],
                'fromAddress' => ['type' => Entity::VARCHAR, 'notStorable' => true],
                'replyToString' => ['type' => Entity::VARCHAR],
                'replyToName' => ['type' => Entity::VARCHAR, 'notStorable' => true],
                'replyToAddress' => ['type' => Entity::VARCHAR, 'notStorable' => true],
                'body' => ['type' => Entity::TEXT],
                'bodyPlain' => ['type' => Entity::TEXT],
                'isHtml' => ['type' => Entity::BOOL],
            ],
        ];
        $dbEmail = new Email(Email::ENTITY_TYPE, $emailDefs);
        $dbEmail->set([
            'id' => 'em-partial',
            'name' => 'DB Subject',
            'fromString' => 'DB Sender <db@example.com>',
            'replyToString' => 'DB Reply <reply@example.com>',
            'body' => '<p>DB HTML Body</p>',
            'bodyPlain' => 'OLD SECRET DB PLAIN',
            'isHtml' => true,
        ]);
        $dbEmail->setAsFetched();

        $emPartial = $this->createMock(EntityManager::class);
        $emPartial->method('getEntityById')->with(Email::ENTITY_TYPE, 'em-partial')->willReturn($dbEmail);
        $rdbLoader = new \Espo\ORM\DataLoader\RDBLoader($emPartial);

        // Mode A: Dependent computed attributes cleared (e.g. bodyPlain/fromName/subject read=no while backing attr read=yes),
        // then lazy partial load hydrates allowed backing attributes -> cleared dependent attributes MUST STAY CLEARED!
        $partialA = new Email(Email::ENTITY_TYPE, $emailDefs, $emPartial, null, null, $rdbLoader);
        $partialA->set(['id' => 'em-partial']);
        $partialA->setAsFetched();
        $partialA->setAsPartiallyLoaded();
        $partialA->clear('subject');
        $partialA->clear('fromName');
        $partialA->clear('replyToName');
        $partialA->clear('bodyPlain');

        // Trigger lazy load via allowed backing attribute access.
        $this->assertSame('<p>DB HTML Body</p>', $partialA->get('body'));
        $this->assertSame('DB Subject', $partialA->get('name'));
        $this->assertSame('DB Sender <db@example.com>', $partialA->get('fromString'));
        $this->assertFalse($partialA->has('subject'), '#138 R1 Mode A: Lazy-loading Email.name must NOT un-clear cleared subject.');
        $this->assertNull($partialA->get('subject'));
        $this->assertFalse($partialA->has('fromName'), '#138 R1 Mode A: Lazy-loading Email.fromString must NOT un-clear cleared fromName.');
        $this->assertNull($partialA->get('fromName'));
        $this->assertFalse($partialA->has('replyToName'), '#138 R1 Mode A: Lazy-loading Email.replyToString must NOT un-clear cleared replyToName.');
        $this->assertNull($partialA->get('replyToName'));
        $this->assertNull($partialA->get('bodyPlain'), '#138 R1 Mode A: Lazy-loading Email.body must NOT un-clear cleared bodyPlain.');
        $this->assertNull($partialA->getBodyPlain());
        $this->assertObjectNotHasProperty('bodyPlain', $partialA->getValueMap());

        // Mode B: Both body and bodyPlain cleared on partially loaded Email, then caller writes fresh body ->
        // subsequent getBodyPlain() / has('bodyPlain') / ensureFullyLoaded() must derive 'Fresh' and NEVER resurrect OLD SECRET DB PLAIN.
        $partialB = new Email(Email::ENTITY_TYPE, $emailDefs, $emPartial, null, null, $rdbLoader);
        $partialB->set(['id' => 'em-partial', 'name' => 'DB Subject']);
        $partialB->setAsFetched();
        $partialB->setAsPartiallyLoaded();
        $partialB->clear('body');
        $partialB->clear('bodyPlain');
        $partialB->set('body', '<p>Fresh</p>');

        $this->assertFalse($partialB->has('bodyPlain'), '#138 R1 Mode B: has(bodyPlain) after writing body must not trigger stale DB bodyPlain load.');
        $this->assertSame('Fresh', $partialB->getBodyPlain(), '#138 R1 Mode B: getBodyPlain() must derive Fresh from new body instead of resurrecting OLD SECRET DB PLAIN.');
        $partialB->ensureFullyLoaded();
        $this->assertSame('Fresh', $partialB->get('bodyPlain'));
        $this->assertObjectNotHasProperty('bodyPlain', $partialB->getValueMap());

        // Positive control: normal partially loaded Email where body was NOT written still lazy-loads DB bodyPlain normally.
        $partialNormal = new Email(Email::ENTITY_TYPE, $emailDefs, $emPartial, null, null, $rdbLoader);
        $partialNormal->set(['id' => 'em-partial']);
        $partialNormal->setAsFetched();
        $partialNormal->setAsPartiallyLoaded();
        $this->assertSame('OLD SECRET DB PLAIN', $partialNormal->get('bodyPlain'));
    }

    public function testRound38F4AndQa2136EmailPartialLoadEdgeCases(): void
    {
        // Real Email.json attribute order: subject after name, fromName/fromAddress after fromString, bodyPlain after body.
        $realOrderDefs = [
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'name' => ['type' => Entity::VARCHAR],
                'subject' => ['type' => Entity::VARCHAR, 'notStorable' => true],
                'fromString' => ['type' => Entity::VARCHAR],
                'fromName' => ['type' => Entity::VARCHAR, 'notStorable' => true],
                'fromAddress' => ['type' => Entity::VARCHAR, 'notStorable' => true],
                'replyToString' => ['type' => Entity::VARCHAR],
                'replyToName' => ['type' => Entity::VARCHAR, 'notStorable' => true],
                'replyToAddress' => ['type' => Entity::VARCHAR, 'notStorable' => true],
                'body' => ['type' => Entity::TEXT],
                'bodyPlain' => ['type' => Entity::TEXT],
                'isHtml' => ['type' => Entity::BOOL],
                'dateSent' => ['type' => Entity::DATETIME],
            ],
        ];

        $dbEmail = new Email(Email::ENTITY_TYPE, $realOrderDefs);
        $dbEmail->set([
            'id' => 'em-r38',
            'name' => 'Confidential Subject',
            'fromString' => 'Alice <alice@secret.example>',
            'replyToString' => 'Bob <bob@secret.example>',
            'body' => '<p>Confidential HTML</p>',
            'bodyPlain' => 'OLD SECRET DB PLAIN',
            'isHtml' => true,
            'dateSent' => '2026-12-06 12:00:00',
        ]);
        $dbEmail->setAsFetched();

        $em = $this->createMock(EntityManager::class);
        $em->method('getEntityById')->with(Email::ENTITY_TYPE, 'em-r38')->willReturn($dbEmail);
        $loader = new \Espo\ORM\DataLoader\RDBLoader($em);

        // 1. QA 21:36 #2 (HIGH): updateFetchedValues() clears writtenMap while isPartiallyLoaded stays true ->
        //    subsequent lazy load must NOT resurrect OLD SECRET DB PLAIN!
        $afterUpdateFetched = new Email(Email::ENTITY_TYPE, $realOrderDefs, $em, null, null, $loader);
        $afterUpdateFetched->set(['id' => 'em-r38', 'isHtml' => true]);
        $afterUpdateFetched->setAsFetched();
        $afterUpdateFetched->setAsPartiallyLoaded();
        $afterUpdateFetched->clear('body');
        $afterUpdateFetched->clear('bodyPlain');
        $afterUpdateFetched->set('body', '<p>Fresh Safe</p>');
        $afterUpdateFetched->updateFetchedValues();
        $this->assertTrue($afterUpdateFetched->isPartiallyLoaded());
        $this->assertSame('2026-12-06 12:00:00', $afterUpdateFetched->get('dateSent'));
        $this->assertSame('Fresh Safe', $afterUpdateFetched->getBodyPlain(), 'QA 21:36 #2: updateFetchedValues() must not resurrect ACL-cleared DB bodyPlain.');
        $this->assertObjectNotHasProperty('bodyPlain', $afterUpdateFetched->getValueMap());

        // 2. QA 21:36 #3 (MEDIUM): normal (un-cleared) partially loaded Email writing body must NOT drop custom DB bodyPlain.
        $normalWriteBody = new Email(Email::ENTITY_TYPE, $realOrderDefs, $em, null, null, $loader);
        $normalWriteBody->set(['id' => 'em-r38', 'isHtml' => true]);
        $normalWriteBody->setAsFetched();
        $normalWriteBody->setAsPartiallyLoaded();
        $normalWriteBody->set('body', '<p>Edited HTML</p>');
        $normalWriteBody->ensureFullyLoaded();
        $this->assertTrue($normalWriteBody->has('bodyPlain'), 'QA 21:36 #3: Normal partially loaded Email must retain custom DB bodyPlain.');
        $this->assertSame('OLD SECRET DB PLAIN', $normalWriteBody->get('bodyPlain'));

        // 3. R38-F4 (HIGH) + QA 21:36 #4: direct clear('name') without clear('subject') must NOT resurrect name via _setSubject().
        $clearNameOnly = new Email(Email::ENTITY_TYPE, $realOrderDefs, $em, null, null, $loader);
        $clearNameOnly->set(['id' => 'em-r38']);
        $clearNameOnly->setAsFetched();
        $clearNameOnly->setAsPartiallyLoaded();
        $clearNameOnly->clear('name');
        $clearNameOnly->clear('fromString');
        $clearNameOnly->clear('replyToString');
        $this->assertSame('2026-12-06 12:00:00', $clearNameOnly->get('dateSent'));
        $this->assertFalse($clearNameOnly->has('name'), 'R38-F4: clear(name) must not be resurrected by RDBLoader calling _setSubject().');
        $this->assertNull($clearNameOnly->get('name'));
        $this->assertNull($clearNameOnly->get('subject'));
        $this->assertFalse($clearNameOnly->has('fromName'));
        $this->assertFalse($clearNameOnly->has('fromAddress'));
        $this->assertFalse($clearNameOnly->has('replyToName'));
        $this->assertFalse($clearNameOnly->has('replyToAddress'));

        // 4. R38-F4 (HIGH): direct clear('body') without clear('bodyPlain') when DB bodyPlain is null must NOT populate stripped DB body.
        $dbNullPlain = new Email(Email::ENTITY_TYPE, $realOrderDefs);
        $dbNullPlain->set([
            'id' => 'em-null-plain',
            'name' => 'S',
            'body' => '<p>Top Secret HTML</p>',
            'bodyPlain' => null,
            'isHtml' => true,
            'dateSent' => '2026-12-06 12:00:00',
        ]);
        $dbNullPlain->setAsFetched();
        $emNull = $this->createMock(EntityManager::class);
        $emNull->method('getEntityById')->with(Email::ENTITY_TYPE, 'em-null-plain')->willReturn($dbNullPlain);
        $loaderNull = new \Espo\ORM\DataLoader\RDBLoader($emNull);

        $clearBodyOnly = new Email(Email::ENTITY_TYPE, $realOrderDefs, $emNull, null, null, $loaderNull);
        $clearBodyOnly->set(['id' => 'em-null-plain']);
        $clearBodyOnly->setAsFetched();
        $clearBodyOnly->setAsPartiallyLoaded();
        $clearBodyOnly->clear('body');
        $this->assertSame('2026-12-06 12:00:00', $clearBodyOnly->get('dateSent'));
        $this->assertFalse($clearBodyOnly->has('bodyPlain'), 'R38-F4: clear(body) must not populate bodyPlain from stripped DB body.');
        $this->assertNull($clearBodyOnly->getBodyPlain());

        // 4b. #141 R1 Blocker #2: clear('body') only (without clear('bodyPlain')) followed by set('body', fresh)
        //     must suppress DB bodyPlain on subsequent partial load (both null DB bodyPlain stripping secret HTML and non-null DB bodyPlain, even after updateFetchedValues()).
        $clearBodyThenSetNull = new Email(Email::ENTITY_TYPE, $realOrderDefs, $emNull, null, null, $loaderNull);
        $clearBodyThenSetNull->set(['id' => 'em-null-plain', 'isHtml' => true]);
        $clearBodyThenSetNull->setAsFetched();
        $clearBodyThenSetNull->setAsPartiallyLoaded();
        $clearBodyThenSetNull->clear('body');
        $clearBodyThenSetNull->set('body', '<p>Fresh Safe</p>');
        $clearBodyThenSetNull->updateFetchedValues();
        $this->assertSame('2026-12-06 12:00:00', $clearBodyThenSetNull->get('dateSent'));
        $this->assertSame('Fresh Safe', $clearBodyThenSetNull->getBodyPlain(), '#141 R1 Blocker #2: clear(body) + set(body) must not resurrect stripped secret DB body into bodyPlain.');
        $this->assertObjectNotHasProperty('bodyPlain', $clearBodyThenSetNull->getValueMap());

        $clearBodyThenSetNonNull = new Email(Email::ENTITY_TYPE, $realOrderDefs, $em, null, null, $loader);
        $clearBodyThenSetNonNull->set(['id' => 'em-r38', 'isHtml' => true]);
        $clearBodyThenSetNonNull->setAsFetched();
        $clearBodyThenSetNonNull->setAsPartiallyLoaded();
        $clearBodyThenSetNonNull->clear('body');
        $clearBodyThenSetNonNull->set('body', '<p>Fresh Safe</p>');
        $clearBodyThenSetNonNull->updateFetchedValues();
        $this->assertSame('2026-12-06 12:00:00', $clearBodyThenSetNonNull->get('dateSent'));
        $this->assertSame('Fresh Safe', $clearBodyThenSetNonNull->getBodyPlain(), '#141 R1 Blocker #2: clear(body) + set(body) must not resurrect secret DB bodyPlain.');
        $this->assertObjectNotHasProperty('bodyPlain', $clearBodyThenSetNonNull->getValueMap());

        // 5. Rollback restoration (captureSaveState / restoreSaveState) preserves bodyPlain suppression flag.
        $rollbackEmail = new Email(Email::ENTITY_TYPE, $realOrderDefs, $em, null, null, $loader);
        $rollbackEmail->set(['id' => 'em-r38', 'isHtml' => true]);
        $rollbackEmail->setAsFetched();
        $rollbackEmail->setAsPartiallyLoaded();
        $rollbackEmail->clear('bodyPlain');
        $rollbackEmail->set('body', '<p>Safe</p>');
        $savedState = $rollbackEmail->captureSaveState();
        $rollbackEmail->set('bodyPlain', 'temp-override');
        $rollbackEmail->restoreSaveState($savedState);
        $rollbackEmail->updateFetchedValues();
        $this->assertSame('2026-12-06 12:00:00', $rollbackEmail->get('dateSent'));
        $this->assertSame('Safe', $rollbackEmail->getBodyPlain(), 'restoreSaveState() must restore bodyPlain partial-load suppression.');
    }
}
