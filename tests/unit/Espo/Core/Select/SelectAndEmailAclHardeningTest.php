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
}
