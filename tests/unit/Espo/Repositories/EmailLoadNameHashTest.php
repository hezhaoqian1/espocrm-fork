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

namespace tests\unit\Espo\Repositories;

use Espo\Core\ApplicationState;
use Espo\Core\HookManager;
use Espo\Core\Name\Field;
use Espo\Core\ORM\EntityFactory as CoreEntityFactory;
use Espo\Core\ORM\EntityManager as CoreEntityManager;
use Espo\Core\ORM\Helper as OrmHelper;
use Espo\Core\Utils\Config;
use Espo\Core\Utils\Id\RecordIdGenerator;
use Espo\Core\Utils\Metadata;
use Espo\Core\Utils\SystemUser;
use Espo\Entities\Email as EmailEntity;
use Espo\Entities\EmailAddress;
use Espo\Entities\InboundEmail;
use Espo\Entities\User as UserEntity;
use Espo\Modules\Crm\Entities\Account;
use Espo\Modules\Crm\Entities\Contact;
use Espo\Modules\Crm\Entities\Lead;
use Espo\ORM\BaseEntity;
use Espo\ORM\Entity;
use Espo\ORM\EntityCollection;
use Espo\ORM\EntityFactory;
use Espo\ORM\Executor\QueryExecutor;
use Espo\ORM\Metadata as OrmMetadata;
use Espo\ORM\MetadataDataProvider;
use Espo\ORM\Name\Attribute;
use Espo\ORM\Query\Query;
use Espo\ORM\Query\Select;
use Espo\ORM\QueryBuilder;
use Espo\ORM\QueryComposer\MysqlQueryComposer;
use Espo\ORM\QueryComposer\PostgresqlQueryComposer;
use Espo\ORM\Repository\RDBRepository;
use Espo\ORM\Repository\RDBSelectBuilder;
use Espo\ORM\Repository\Repository;
use Espo\ORM\TransactionManager;
use Espo\ORM\Type\AttributeType;
use Espo\Repositories\Email as EmailRepository;
use Espo\Repositories\EmailAddress as EmailAddressRepository;
use PDO;
use PDOStatement;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use stdClass;

class EmailLoadNameHashTest extends TestCase
{
    private OrmMetadata $ormMetadata;

    protected function setUp(): void
    {
        $rawDefsMap = [
            EmailAddress::ENTITY_TYPE => [
                'attributes' => [
                    'id' => ['type' => AttributeType::ID],
                    'name' => ['type' => AttributeType::VARCHAR],
                    'lower' => ['type' => AttributeType::VARCHAR],
                    'invalid' => ['type' => AttributeType::BOOL, 'default' => false],
                    'optOut' => ['type' => AttributeType::BOOL, 'default' => false],
                    'primary' => ['type' => AttributeType::BOOL, 'notStorable' => true],
                    'deleted' => ['type' => AttributeType::BOOL, 'default' => false],
                ],
                'relations' => [],
            ],
            EmailAddress::RELATION_ENTITY_EMAIL_ADDRESS => [
                'attributes' => [
                    'id' => ['type' => AttributeType::ID],
                    'entityId' => ['type' => AttributeType::FOREIGN_ID],
                    'emailAddressId' => ['type' => AttributeType::FOREIGN_ID],
                    'entityType' => ['type' => AttributeType::VARCHAR],
                    'primary' => ['type' => AttributeType::BOOL, 'default' => false],
                    'deleted' => ['type' => AttributeType::BOOL, 'default' => false],
                ],
                'relations' => [],
            ],
        ];

        $metadataDataProvider = $this->createMock(MetadataDataProvider::class);
        $metadataDataProvider->method('get')->willReturn($rawDefsMap);
        $this->ormMetadata = new OrmMetadata($metadataDataProvider);
    }

    public function testLoadNameHashBatchesMultiRecipientLookupWithExactParity(): void
    {
        $entitiesByType = [
            UserEntity::ENTITY_TYPE => [
                'u1' => $this->createUserEntity('u1', 'Alice User', true),
                'u2' => $this->createUserEntity('u2', 'Bob User', true),
                'u3' => $this->createUserEntity('u3', 'Carol User', true),
            ],
            Contact::ENTITY_TYPE => [
                'c1' => $this->createRecordEntity(Contact::ENTITY_TYPE, 'c1', 'Dan Contact'),
                'c2' => $this->createRecordEntity(Contact::ENTITY_TYPE, 'c2', 'Eve Contact'),
                'c3' => $this->createRecordEntity(Contact::ENTITY_TYPE, 'c3', 'Frank Contact'),
                'c4' => $this->createRecordEntity(Contact::ENTITY_TYPE, 'c4', 'Grace Contact'),
                'c5' => $this->createRecordEntity(Contact::ENTITY_TYPE, 'c5', 'Heidi Contact'),
                'c6' => $this->createRecordEntity(Contact::ENTITY_TYPE, 'c6', 'Ivan Contact'),
                'c7' => $this->createRecordEntity(Contact::ENTITY_TYPE, 'c7', 'Judy Contact'),
            ],
            Lead::ENTITY_TYPE => [
                'l1' => $this->createRecordEntity(Lead::ENTITY_TYPE, 'l1', 'Karl Lead'),
                'l2' => $this->createRecordEntity(Lead::ENTITY_TYPE, 'l2', 'Liam Lead'),
                'l3' => $this->createRecordEntity(Lead::ENTITY_TYPE, 'l3', 'Mia Lead'),
                'l4' => $this->createRecordEntity(Lead::ENTITY_TYPE, 'l4', 'Noah Lead'),
            ],
            Account::ENTITY_TYPE => [
                'a1' => $this->createRecordEntity(Account::ENTITY_TYPE, 'a1', 'Acme Corp'),
                'a2' => $this->createRecordEntity(Account::ENTITY_TYPE, 'a2', 'Beta LLC'),
                'a3' => $this->createRecordEntity(Account::ENTITY_TYPE, 'a3', 'Gamma Inc'),
            ],
        ];

        $eaRowsByLower = [
            'alice@example.com' => [['lower' => 'alice@example.com', 'entityType' => UserEntity::ENTITY_TYPE, 'entityId' => 'u1', 'primary' => 1]],
            'bob@example.com' => [['lower' => 'bob@example.com', 'entityType' => UserEntity::ENTITY_TYPE, 'entityId' => 'u2', 'primary' => 1]],
            'carol@example.com' => [['lower' => 'carol@example.com', 'entityType' => UserEntity::ENTITY_TYPE, 'entityId' => 'u3', 'primary' => 1]],
            'dan@example.com' => [['lower' => 'dan@example.com', 'entityType' => Contact::ENTITY_TYPE, 'entityId' => 'c1', 'primary' => 1]],
            'eve@example.com' => [['lower' => 'eve@example.com', 'entityType' => Contact::ENTITY_TYPE, 'entityId' => 'c2', 'primary' => 1]],
            'frank@example.com' => [['lower' => 'frank@example.com', 'entityType' => Contact::ENTITY_TYPE, 'entityId' => 'c3', 'primary' => 1]],
            'grace@example.com' => [['lower' => 'grace@example.com', 'entityType' => Contact::ENTITY_TYPE, 'entityId' => 'c4', 'primary' => 1]],
            'heidi@example.com' => [['lower' => 'heidi@example.com', 'entityType' => Contact::ENTITY_TYPE, 'entityId' => 'c5', 'primary' => 1]],
            'ivan@example.com' => [['lower' => 'ivan@example.com', 'entityType' => Contact::ENTITY_TYPE, 'entityId' => 'c6', 'primary' => 1]],
            'judy@example.com' => [['lower' => 'judy@example.com', 'entityType' => Contact::ENTITY_TYPE, 'entityId' => 'c7', 'primary' => 1]],
            'karl@example.com' => [['lower' => 'karl@example.com', 'entityType' => Lead::ENTITY_TYPE, 'entityId' => 'l1', 'primary' => 1]],
            'liam@example.com' => [['lower' => 'liam@example.com', 'entityType' => Lead::ENTITY_TYPE, 'entityId' => 'l2', 'primary' => 1]],
            'mia@example.com' => [['lower' => 'mia@example.com', 'entityType' => Lead::ENTITY_TYPE, 'entityId' => 'l3', 'primary' => 1]],
            'noah@example.com' => [['lower' => 'noah@example.com', 'entityType' => Lead::ENTITY_TYPE, 'entityId' => 'l4', 'primary' => 1]],
            'acme@example.com' => [['lower' => 'acme@example.com', 'entityType' => Account::ENTITY_TYPE, 'entityId' => 'a1', 'primary' => 1]],
            'beta@example.com' => [['lower' => 'beta@example.com', 'entityType' => Account::ENTITY_TYPE, 'entityId' => 'a2', 'primary' => 1]],
            'gamma@example.com' => [['lower' => 'gamma@example.com', 'entityType' => Account::ENTITY_TYPE, 'entityId' => 'a3', 'primary' => 1]],
        ];

        $inboundEntities = [
            $this->createInboundEmailEntity('ie1', 'Support Desk', 'support@example.com'),
            $this->createInboundEmailEntity('ie2', 'Sales Inbox', 'sales@example.com'),
        ];

        $eaQueries = [];
        $rdbQueries = [];
        $inboundQueries = [];

        $env = $this->createHarness(
            eaRowsByLower: $eaRowsByLower,
            entitiesByType: $entitiesByType,
            inboundEntities: $inboundEntities,
            eaQueries: $eaQueries,
            rdbQueries: $rdbQueries,
            inboundQueries: $inboundQueries,
        );

        $email = $this->createEmailEntity([
            'from' => 'Alice@Example.com',
            'to' => 'alice@example.com;bob@example.com;carol@example.com;dan@example.com;eve@example.com;frank@example.com;grace@example.com',
            'cc' => 'heidi@example.com;ivan@example.com;judy@example.com;karl@example.com;liam@example.com;mia@example.com',
            'bcc' => 'noah@example.com;acme@example.com;beta@example.com;gamma@example.com;support@example.com',
            'replyTo' => 'sales@example.com;external@example.com;Alice@Example.com',
            'addressNameMap' => (object) [
                'Alice@Example.com' => 'Header Should Not Override Entity',
                'external@example.com' => 'External Sender',
            ],
        ]);

        $env['emailRepository']->loadNameHash($email);

        // Constant query count for 20 unique recipients (21 casing variants):
        // 1 EntityEmailAddress join + 4 entity-type batch queries + 1 InboundEmail batch query = 6 total.
        $this->assertCount(1, $eaQueries);
        $this->assertCount(4, $rdbQueries);
        $this->assertCount(1, $inboundQueries);

        // InboundEmail query receives ONLY the 3 unmatched addresses (not the 17 matched via EmailAddress).
        $this->assertSame(
            ['support@example.com', 'sales@example.com', 'external@example.com'],
            $inboundQueries[0]['addresses'],
        );

        /** @var stdClass $nameHash */
        $nameHash = $email->get('nameHash');
        /** @var stdClass $typeHash */
        $typeHash = $email->get('typeHash');
        /** @var stdClass $idHash */
        $idHash = $email->get('idHash');

        // Exact original casing preserved for both Alice@Example.com and alice@example.com.
        $this->assertSame('Alice User', $nameHash->{'Alice@Example.com'});
        $this->assertSame(UserEntity::ENTITY_TYPE, $typeHash->{'Alice@Example.com'});
        $this->assertSame('u1', $idHash->{'Alice@Example.com'});

        $this->assertSame('Alice User', $nameHash->{'alice@example.com'});
        $this->assertSame(UserEntity::ENTITY_TYPE, $typeHash->{'alice@example.com'});
        $this->assertSame('u1', $idHash->{'alice@example.com'});

        // Spot check Contact, Lead, Account, InboundEmail, and addressNameMap fallback.
        $this->assertSame('Dan Contact', $nameHash->{'dan@example.com'});
        $this->assertSame(Contact::ENTITY_TYPE, $typeHash->{'dan@example.com'});
        $this->assertSame('c1', $idHash->{'dan@example.com'});

        $this->assertSame('Karl Lead', $nameHash->{'karl@example.com'});
        $this->assertSame(Lead::ENTITY_TYPE, $typeHash->{'karl@example.com'});
        $this->assertSame('l1', $idHash->{'karl@example.com'});

        $this->assertSame('Acme Corp', $nameHash->{'acme@example.com'});
        $this->assertSame(Account::ENTITY_TYPE, $typeHash->{'acme@example.com'});
        $this->assertSame('a1', $idHash->{'acme@example.com'});

        $this->assertSame('Support Desk', $nameHash->{'support@example.com'});
        $this->assertSame(InboundEmail::ENTITY_TYPE, $typeHash->{'support@example.com'});
        $this->assertSame('ie1', $idHash->{'support@example.com'});

        $this->assertSame('Sales Inbox', $nameHash->{'sales@example.com'});
        $this->assertSame(InboundEmail::ENTITY_TYPE, $typeHash->{'sales@example.com'});
        $this->assertSame('ie2', $idHash->{'sales@example.com'});

        // addressNameMap fallback sets nameHash only without typeHash/idHash.
        $this->assertSame('External Sender', $nameHash->{'external@example.com'});
        $this->assertFalse(property_exists($typeHash, 'external@example.com'));
        $this->assertFalse(property_exists($idHash, 'external@example.com'));

        // setFetched parity.
        $this->assertEquals($nameHash, $email->getFetched('nameHash'));
        $this->assertEquals($typeHash, $email->getFetched('typeHash'));
        $this->assertEquals($idHash, $email->getFetched('idHash'));
    }

    public function testLoadNameHashNeverCallsPerAddressGetEntityByAddress(): void
    {
        $alice = $this->createUserEntity('u1', 'Alice', true);
        $bob = $this->createRecordEntity(Contact::ENTITY_TYPE, 'c1', 'Bob');

        /** @var EmailAddressRepository&MockObject $emailAddressRepo */
        $emailAddressRepo = $this->getMockBuilder(EmailAddressRepository::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getEntityByAddress', 'getEntityMapByAddressList'])
            ->getMock();

        $emailAddressRepo
            ->expects($this->never())
            ->method('getEntityByAddress');

        $emailAddressRepo
            ->expects($this->once())
            ->method('getEntityMapByAddressList')
            ->with(['Alice@Example.com', 'bob@example.com'])
            ->willReturn([
                'alice@example.com' => $alice,
                'bob@example.com' => $bob,
            ]);

        $entityManager = $this->createMock(CoreEntityManager::class);
        $entityManager->method('getTransactionManager')->willReturn($this->createMock(TransactionManager::class));
        $entityManager->method('getRepository')->willReturnMap([
            [EmailAddress::ENTITY_TYPE, $emailAddressRepo],
        ]);
        $entityManager->expects($this->never())->method('getRDBRepositoryByClass');

        $emailRepo = $this->createEmailRepository($entityManager);

        $email = $this->createEmailEntity([
            'from' => 'Alice@Example.com',
            'to' => 'bob@example.com',
        ]);

        $emailRepo->loadNameHash($email);

        /** @var stdClass $nameHash */
        $nameHash = $email->get('nameHash');
        $this->assertSame('Alice', $nameHash->{'Alice@Example.com'});
        $this->assertSame('Bob', $nameHash->{'bob@example.com'});
    }

    public function testLoadNameHashSkipsInboundEmailQueryWhenAllAddressesMatch(): void
    {
        $eaQueries = [];
        $rdbQueries = [];
        $inboundQueries = [];

        $env = $this->createHarness(
            eaRowsByLower: [
                'a@example.com' => [['lower' => 'a@example.com', 'entityType' => Contact::ENTITY_TYPE, 'entityId' => 'c1', 'primary' => true]],
                'b@example.com' => [['lower' => 'b@example.com', 'entityType' => Contact::ENTITY_TYPE, 'entityId' => 'c2', 'primary' => true]],
            ],
            entitiesByType: [
                Contact::ENTITY_TYPE => [
                    'c1' => $this->createRecordEntity(Contact::ENTITY_TYPE, 'c1', 'Contact A'),
                    'c2' => $this->createRecordEntity(Contact::ENTITY_TYPE, 'c2', 'Contact B'),
                ],
            ],
            inboundEntities: [],
            eaQueries: $eaQueries,
            rdbQueries: $rdbQueries,
            inboundQueries: $inboundQueries,
        );

        $email = $this->createEmailEntity([
            'from' => 'a@example.com',
            'to' => 'b@example.com',
        ]);

        $env['emailRepository']->loadNameHash($email);

        $this->assertCount(1, $eaQueries);
        $this->assertCount(1, $rdbQueries);
        $this->assertCount(0, $inboundQueries);
    }

    public function testLoadNameHashEmptyAddressesIssuesZeroDbQueriesAndOverlaysAddressNameMap(): void
    {
        $eaQueries = [];
        $rdbQueries = [];
        $inboundQueries = [];

        $env = $this->createHarness(
            eaRowsByLower: [],
            entitiesByType: [],
            inboundEntities: [],
            eaQueries: $eaQueries,
            rdbQueries: $rdbQueries,
            inboundQueries: $inboundQueries,
        );

        $email = $this->createEmailEntity([
            'from' => '',
            'to' => '',
            'cc' => ';;',
            'bcc' => null,
            'replyTo' => '',
            'addressNameMap' => (object) [
                'fallback@example.com' => 'Fallback Name',
            ],
        ]);

        $env['emailRepository']->loadNameHash($email);

        $this->assertCount(0, $eaQueries);
        $this->assertCount(0, $rdbQueries);
        $this->assertCount(0, $inboundQueries);

        /** @var stdClass $nameHash */
        $nameHash = $email->get('nameHash');
        /** @var stdClass $typeHash */
        $typeHash = $email->get('typeHash');
        /** @var stdClass $idHash */
        $idHash = $email->get('idHash');

        // Hardening R34-F6: addressNameMap entries not matching any loaded address in $fieldList must not leak into nameHash.
        $this->assertSame([], get_object_vars($nameHash));
        $this->assertSame([], get_object_vars($typeHash));
        $this->assertSame([], get_object_vars($idHash));
        $this->assertEquals($nameHash, $email->getFetched('nameHash'));
        $this->assertEquals($typeHash, $email->getFetched('typeHash'));
        $this->assertEquals($idHash, $email->getFetched('idHash'));
    }

    public function testLoadNameHashRespectsFieldListFilter(): void
    {
        $eaQueries = [];
        $rdbQueries = [];
        $inboundQueries = [];

        $env = $this->createHarness(
            eaRowsByLower: [
                'from@example.com' => [['lower' => 'from@example.com', 'entityType' => Contact::ENTITY_TYPE, 'entityId' => 'c1', 'primary' => true]],
                'to@example.com' => [['lower' => 'to@example.com', 'entityType' => Contact::ENTITY_TYPE, 'entityId' => 'c2', 'primary' => true]],
                'cc@example.com' => [['lower' => 'cc@example.com', 'entityType' => Contact::ENTITY_TYPE, 'entityId' => 'c3', 'primary' => true]],
            ],
            entitiesByType: [
                Contact::ENTITY_TYPE => [
                    'c1' => $this->createRecordEntity(Contact::ENTITY_TYPE, 'c1', 'From Contact'),
                    'c2' => $this->createRecordEntity(Contact::ENTITY_TYPE, 'c2', 'To Contact'),
                    'c3' => $this->createRecordEntity(Contact::ENTITY_TYPE, 'c3', 'Cc Contact'),
                ],
            ],
            inboundEntities: [],
            eaQueries: $eaQueries,
            rdbQueries: $rdbQueries,
            inboundQueries: $inboundQueries,
        );

        $email = $this->createEmailEntity([
            'from' => 'from@example.com',
            'to' => 'to@example.com',
            'cc' => 'cc@example.com',
        ]);

        $env['emailRepository']->loadNameHash($email, [EmailEntity::ADDRESS_FROM, EmailEntity::ADDRESS_TO]);

        /** @var stdClass $nameHash */
        $nameHash = $email->get('nameHash');
        $this->assertSame(
            [
                'from@example.com' => 'From Contact',
                'to@example.com' => 'To Contact',
            ],
            get_object_vars($nameHash),
        );
    }

    public function testLoadNameHashInboundEmailCaseHandlingExactPreferenceAndChunking(): void
    {
        $eaQueries = [];
        $rdbQueries = [];
        $inboundQueries = [];

        $inboundEntities = [
            // Case-insensitive MariaDB-style row for Support@Example.com.
            $this->createInboundEmailEntity('ie-lower', 'Support Lower', 'support@example.com'),
            // Both exact and lowercase rows for Mixed@Example.com to verify exact wins.
            $this->createInboundEmailEntity('ie-mixed-lower', 'Mixed Lower', 'mixed@example.com'),
            $this->createInboundEmailEntity('ie-mixed-exact', 'Mixed Exact', 'Mixed@Example.com'),
        ];

        $toList = ['Support@Example.com', 'Mixed@Example.com'];

        for ($i = 0; $i < 503; $i++) {
            $toList[] = "unmatched{$i}@example.com";
        }

        $env = $this->createHarness(
            eaRowsByLower: [],
            entitiesByType: [],
            inboundEntities: $inboundEntities,
            eaQueries: $eaQueries,
            rdbQueries: $rdbQueries,
            inboundQueries: $inboundQueries,
            inboundCaseInsensitive: true,
        );

        $email = $this->createEmailEntity([
            'to' => implode(';', $toList),
        ]);

        $env['emailRepository']->loadNameHash($email);

        // 505 unmatched addresses -> 2 InboundEmail chunks (500 + 5).
        $this->assertCount(2, $inboundQueries);
        $this->assertCount(500, $inboundQueries[0]['addresses']);
        $this->assertCount(5, $inboundQueries[1]['addresses']);

        /** @var stdClass $nameHash */
        $nameHash = $email->get('nameHash');
        /** @var stdClass $idHash */
        $idHash = $email->get('idHash');

        $this->assertSame('Support Lower', $nameHash->{'Support@Example.com'});
        $this->assertSame('ie-lower', $idHash->{'Support@Example.com'});

        $this->assertSame('Mixed Exact', $nameHash->{'Mixed@Example.com'});
        $this->assertSame('ie-mixed-exact', $idHash->{'Mixed@Example.com'});
    }

    public function testGetEntityMapByAddressListPriorityOrderPrimaryDescAndUnlistedTypes(): void
    {
        $entitiesByType = [
            UserEntity::ENTITY_TYPE => [
                'u1' => $this->createUserEntity('u1', 'User One', true),
            ],
            Contact::ENTITY_TYPE => [
                'c1' => $this->createRecordEntity(Contact::ENTITY_TYPE, 'c1', 'Contact NonPrimary'),
                'c2' => $this->createRecordEntity(Contact::ENTITY_TYPE, 'c2', 'Contact Primary'),
            ],
            Lead::ENTITY_TYPE => [
                'l1' => $this->createRecordEntity(Lead::ENTITY_TYPE, 'l1', 'Lead One'),
            ],
            Account::ENTITY_TYPE => [
                'a1' => $this->createRecordEntity(Account::ENTITY_TYPE, 'a1', 'Account One'),
            ],
            'CustomEntity' => [
                'x1' => $this->createRecordEntity('CustomEntity', 'x1', 'Custom Primary'),
            ],
        ];

        $eaRowsByLower = [
            // User (primary=false) must beat Contact (primary=true) per default order.
            'user-wins@example.com' => [
                ['lower' => 'user-wins@example.com', 'entityType' => Contact::ENTITY_TYPE, 'entityId' => 'c2', 'primary' => 't'],
                ['lower' => 'user-wins@example.com', 'entityType' => UserEntity::ENTITY_TYPE, 'entityId' => 'u1', 'primary' => 'f'],
            ],
            // Same entityType: primary=true beats primary=false.
            'primary-wins@example.com' => [
                ['lower' => 'primary-wins@example.com', 'entityType' => Contact::ENTITY_TYPE, 'entityId' => 'c1', 'primary' => 0],
                ['lower' => 'primary-wins@example.com', 'entityType' => Contact::ENTITY_TYPE, 'entityId' => 'c2', 'primary' => 1],
            ],
            // Listed Account (primary=false) must beat unlisted CustomEntity (primary=true).
            'listed-beats-unlisted@example.com' => [
                ['lower' => 'listed-beats-unlisted@example.com', 'entityType' => 'CustomEntity', 'entityId' => 'x1', 'primary' => true],
                ['lower' => 'listed-beats-unlisted@example.com', 'entityType' => Account::ENTITY_TYPE, 'entityId' => 'a1', 'primary' => null],
            ],
            // Lead beats Account.
            'lead-beats-account@example.com' => [
                ['lower' => 'lead-beats-account@example.com', 'entityType' => Account::ENTITY_TYPE, 'entityId' => 'a1', 'primary' => true],
                ['lower' => 'lead-beats-account@example.com', 'entityType' => Lead::ENTITY_TYPE, 'entityId' => 'l1', 'primary' => false],
            ],
        ];

        $eaQueries = [];
        $rdbQueries = [];
        $inboundQueries = [];

        $env = $this->createHarness(
            eaRowsByLower: $eaRowsByLower,
            entitiesByType: $entitiesByType,
            inboundEntities: [],
            eaQueries: $eaQueries,
            rdbQueries: $rdbQueries,
            inboundQueries: $inboundQueries,
        );

        $map = $env['emailAddressRepository']->getEntityMapByAddressList([
            'User-Wins@Example.com',
            'primary-wins@example.com',
            'listed-beats-unlisted@example.com',
            'lead-beats-account@example.com',
        ]);

        $this->assertSame('u1', $map['user-wins@example.com']->getId());
        $this->assertSame('c2', $map['primary-wins@example.com']->getId());
        $this->assertSame('a1', $map['listed-beats-unlisted@example.com']->getId());
        $this->assertSame('l1', $map['lead-beats-account@example.com']->getId());

        // Custom order overrides config default.
        $customOrderMap = $env['emailAddressRepository']->getEntityMapByAddressList(
            ['lead-beats-account@example.com'],
            null,
            [Account::ENTITY_TYPE, Lead::ENTITY_TYPE],
        );
        $this->assertSame('a1', $customOrderMap['lead-beats-account@example.com']->getId());

        // Empty order ranks all entity types equally, sorting by primary DESC.
        $emptyOrderMap = $env['emailAddressRepository']->getEntityMapByAddressList(
            ['user-wins@example.com'],
            null,
            [],
        );
        $this->assertSame('c2', $emptyOrderMap['user-wins@example.com']->getId());
    }

    public function testGetEntityMapByAddressListSkipsInactiveUsersDeletedEntitiesAndUnknownRepos(): void
    {
        $entitiesByType = [
            UserEntity::ENTITY_TYPE => [
                'u-inactive' => $this->createUserEntity('u-inactive', 'Inactive User', false),
            ],
            Contact::ENTITY_TYPE => [
                'c-valid' => $this->createRecordEntity(Contact::ENTITY_TYPE, 'c-valid', 'Valid Contact'),
                // 'c-deleted' intentionally absent from hydrated results.
            ],
            Lead::ENTITY_TYPE => [
                'l-valid' => $this->createRecordEntity(Lead::ENTITY_TYPE, 'l-valid', 'Valid Lead'),
            ],
            Account::ENTITY_TYPE => [
                'a-valid' => $this->createRecordEntity(Account::ENTITY_TYPE, 'a-valid', 'Valid Account'),
            ],
        ];

        $eaRowsByLower = [
            // Inactive User skipped -> Contact wins.
            'inactive-user@example.com' => [
                ['lower' => 'inactive-user@example.com', 'entityType' => UserEntity::ENTITY_TYPE, 'entityId' => 'u-inactive', 'primary' => true],
                ['lower' => 'inactive-user@example.com', 'entityType' => Contact::ENTITY_TYPE, 'entityId' => 'c-valid', 'primary' => false],
            ],
            // Missing/deleted Contact skipped -> Lead wins.
            'deleted-contact@example.com' => [
                ['lower' => 'deleted-contact@example.com', 'entityType' => Contact::ENTITY_TYPE, 'entityId' => 'c-deleted', 'primary' => true],
                ['lower' => 'deleted-contact@example.com', 'entityType' => Lead::ENTITY_TYPE, 'entityId' => 'l-valid', 'primary' => false],
            ],
            // Unknown repository skipped -> Account wins.
            'unknown-repo@example.com' => [
                ['lower' => 'unknown-repo@example.com', 'entityType' => 'RemovedCustomEntity', 'entityId' => 'r1', 'primary' => true],
                ['lower' => 'unknown-repo@example.com', 'entityType' => Account::ENTITY_TYPE, 'entityId' => 'a-valid', 'primary' => false],
            ],
            // All candidates invalid -> omitted from result map.
            'all-invalid@example.com' => [
                ['lower' => 'all-invalid@example.com', 'entityType' => UserEntity::ENTITY_TYPE, 'entityId' => 'u-inactive', 'primary' => true],
                ['lower' => 'all-invalid@example.com', 'entityType' => Contact::ENTITY_TYPE, 'entityId' => 'c-deleted', 'primary' => true],
            ],
        ];

        $eaQueries = [];
        $rdbQueries = [];
        $inboundQueries = [];

        $env = $this->createHarness(
            eaRowsByLower: $eaRowsByLower,
            entitiesByType: $entitiesByType,
            inboundEntities: [],
            eaQueries: $eaQueries,
            rdbQueries: $rdbQueries,
            inboundQueries: $inboundQueries,
        );

        $map = $env['emailAddressRepository']->getEntityMapByAddressList([
            'inactive-user@example.com',
            'deleted-contact@example.com',
            'unknown-repo@example.com',
            'all-invalid@example.com',
        ]);

        $this->assertSame('c-valid', $map['inactive-user@example.com']->getId());
        $this->assertSame('l-valid', $map['deleted-contact@example.com']->getId());
        $this->assertSame('a-valid', $map['unknown-repo@example.com']->getId());
        $this->assertArrayNotHasKey('all-invalid@example.com', $map);

        // Explicitly rank RemovedCustomEntity AHEAD of Account to prove fallthrough past higher-priority unknown repo.
        $mapUnknownFirst = $env['emailAddressRepository']->getEntityMapByAddressList(
            ['unknown-repo@example.com'],
            null,
            ['RemovedCustomEntity', Account::ENTITY_TYPE],
        );
        $this->assertSame('a-valid', $mapUnknownFirst['unknown-repo@example.com']->getId());
    }

    public function testGetEntityMapByAddressListFallsBackToGetEntityByIdForNonRdbRepository(): void
    {
        $nonRdbEntity = $this->createRecordEntity('ExternalDirectory', 'ext-1', 'External Person');
        $nonRdbRepo = $this->createMock(Repository::class);

        $eaQueries = [];
        $rdbQueries = [];
        $inboundQueries = [];
        $getEntityByIdCalls = [];

        $env = $this->createHarness(
            eaRowsByLower: [
                'ext@example.com' => [
                    ['lower' => 'ext@example.com', 'entityType' => 'ExternalDirectory', 'entityId' => 'ext-1', 'primary' => true],
                ],
            ],
            entitiesByType: [
                'ExternalDirectory' => ['ext-1' => $nonRdbEntity],
            ],
            inboundEntities: [],
            eaQueries: $eaQueries,
            rdbQueries: $rdbQueries,
            inboundQueries: $inboundQueries,
            nonRdbRepositories: ['ExternalDirectory' => $nonRdbRepo],
            getEntityByIdCalls: $getEntityByIdCalls,
        );

        $map = $env['emailAddressRepository']->getEntityMapByAddressList(['ext@example.com']);

        $this->assertArrayHasKey('ext@example.com', $map);
        $this->assertSame($nonRdbEntity, $map['ext@example.com']);
        $this->assertSame([['ExternalDirectory', 'ext-1']], $getEntityByIdCalls);
    }

    public function testGetEntityMapByAddressListCapsCandidatesAtLookupMaxSizeAfterSorting(): void
    {
        // Address 1: 51 deleted Account rows followed by 1 active User row -> sorting MUST put User before slicing.
        $addr1Rows = [];

        for ($i = 1; $i <= 51; $i++) {
            $addr1Rows[] = [
                'lower' => 'sorted-first@example.com',
                'entityType' => Account::ENTITY_TYPE,
                'entityId' => "del-acc-{$i}",
                'primary' => true,
            ];
        }

        $addr1Rows[] = [
            'lower' => 'sorted-first@example.com',
            'entityType' => UserEntity::ENTITY_TYPE,
            'entityId' => 'u-top',
            'primary' => false,
        ];

        // Address 2: 51 Contact rows (primary=false); first 50 deleted, 51st exists -> capped at 50, so 51st excluded.
        $addr2Rows = [];

        for ($i = 1; $i <= 51; $i++) {
            $addr2Rows[] = [
                'lower' => 'capped-50@example.com',
                'entityType' => Contact::ENTITY_TYPE,
                'entityId' => "c-{$i}",
                'primary' => false,
            ];
        }

        $eaQueries = [];
        $rdbQueries = [];
        $inboundQueries = [];

        $env = $this->createHarness(
            eaRowsByLower: [
                'sorted-first@example.com' => $addr1Rows,
                'capped-50@example.com' => $addr2Rows,
            ],
            entitiesByType: [
                UserEntity::ENTITY_TYPE => [
                    'u-top' => $this->createUserEntity('u-top', 'Top Priority User', true),
                ],
                Account::ENTITY_TYPE => [],
                Contact::ENTITY_TYPE => [
                    'c-51' => $this->createRecordEntity(Contact::ENTITY_TYPE, 'c-51', 'Beyond Cap Contact'),
                ],
            ],
            inboundEntities: [],
            eaQueries: $eaQueries,
            rdbQueries: $rdbQueries,
            inboundQueries: $inboundQueries,
        );

        $map = $env['emailAddressRepository']->getEntityMapByAddressList([
            'sorted-first@example.com',
            'capped-50@example.com',
        ]);

        $this->assertArrayHasKey('sorted-first@example.com', $map);
        $this->assertSame('u-top', $map['sorted-first@example.com']->getId());
        $this->assertArrayNotHasKey('capped-50@example.com', $map);

        // Verify Contact batch query only requested 50 IDs (never c-51).
        $contactBatchIds = [];

        foreach ($rdbQueries as $query) {
            if ($query['entityType'] === Contact::ENTITY_TYPE) {
                $contactBatchIds = array_merge($contactBatchIds, $query['ids']);
            }
        }

        $this->assertCount(50, $contactBatchIds);
        $this->assertNotContains('c-51', $contactBatchIds);
    }

    public function testGetEntityMapByAddressListChunksAddressesAt500AndEntitiesAt200(): void
    {
        $addressList = [];
        $eaRowsByLower = [];
        $contacts = [];

        for ($i = 0; $i < 505; $i++) {
            $addr = "addr{$i}@example.com";
            $addressList[] = $addr;

            if ($i < 205) {
                $id = "c{$i}";
                $eaRowsByLower[$addr] = [
                    ['lower' => $addr, 'entityType' => Contact::ENTITY_TYPE, 'entityId' => $id, 'primary' => true],
                ];
                $contacts[$id] = $this->createRecordEntity(Contact::ENTITY_TYPE, $id, "Contact {$i}");
            }
        }

        $eaQueries = [];
        $rdbQueries = [];
        $inboundQueries = [];

        $env = $this->createHarness(
            eaRowsByLower: $eaRowsByLower,
            entitiesByType: [Contact::ENTITY_TYPE => $contacts],
            inboundEntities: [],
            eaQueries: $eaQueries,
            rdbQueries: $rdbQueries,
            inboundQueries: $inboundQueries,
        );

        $map = $env['emailAddressRepository']->getEntityMapByAddressList($addressList);

        // 505 unique addresses -> 2 EntityEmailAddress SQL queries (500 + 5).
        $this->assertCount(2, $eaQueries);
        // 205 Contact IDs -> 2 Contact RDB batch queries (200 + 5).
        $this->assertCount(2, $rdbQueries);
        $this->assertCount(200, $rdbQueries[0]['ids']);
        $this->assertCount(5, $rdbQueries[1]['ids']);

        $this->assertCount(205, $map);
        $this->assertSame('Contact 0', $map['addr0@example.com']->get(Field::NAME));
        $this->assertSame('Contact 204', $map['addr204@example.com']->get(Field::NAME));
    }

    public function testGetEntityMapByAddressListHandlesNumericStringIdsWithoutCollision(): void
    {
        $cZero = $this->createRecordEntity(Contact::ENTITY_TYPE, '0', 'Contact Zero');
        $c123 = $this->createRecordEntity(Contact::ENTITY_TYPE, '123', 'Contact 123');
        $c0123 = $this->createRecordEntity(Contact::ENTITY_TYPE, '0123', 'Contact 0123');

        $eaQueries = [];
        $rdbQueries = [];
        $inboundQueries = [];

        $env = $this->createHarness(
            eaRowsByLower: [
                'zero@example.com' => [['lower' => 'zero@example.com', 'entityType' => Contact::ENTITY_TYPE, 'entityId' => '0', 'primary' => true]],
                'num@example.com' => [['lower' => 'num@example.com', 'entityType' => Contact::ENTITY_TYPE, 'entityId' => '123', 'primary' => true]],
                'padded@example.com' => [['lower' => 'padded@example.com', 'entityType' => Contact::ENTITY_TYPE, 'entityId' => '0123', 'primary' => true]],
            ],
            entitiesByType: [
                Contact::ENTITY_TYPE => [
                    '0' => $cZero,
                    '123' => $c123,
                    '0123' => $c0123,
                ],
            ],
            inboundEntities: [],
            eaQueries: $eaQueries,
            rdbQueries: $rdbQueries,
            inboundQueries: $inboundQueries,
        );

        $map = $env['emailAddressRepository']->getEntityMapByAddressList([
            'zero@example.com',
            'num@example.com',
            'padded@example.com',
        ]);

        $this->assertCount(3, $map);
        $this->assertSame('0', $map['zero@example.com']->getId());
        $this->assertSame('Contact Zero', $map['zero@example.com']->get(Field::NAME));
        $this->assertSame('123', $map['num@example.com']->getId());
        $this->assertSame('Contact 123', $map['num@example.com']->get(Field::NAME));
        $this->assertSame('0123', $map['padded@example.com']->getId());
        $this->assertSame('Contact 0123', $map['padded@example.com']->get(Field::NAME));

        // Verify all 3 string IDs were passed strictly as strings in the RDB batch query.
        $this->assertCount(1, $rdbQueries);
        $this->assertSame(['0', '123', '0123'], $rdbQueries[0]['ids']);
    }

    public function testGetEntityMapByAddressListSqlCompositionForMysqlAndPostgresql(): void
    {
        $eaQueries = [];
        $rdbQueries = [];
        $inboundQueries = [];

        $env = $this->createHarness(
            eaRowsByLower: [],
            entitiesByType: [],
            inboundEntities: [],
            eaQueries: $eaQueries,
            rdbQueries: $rdbQueries,
            inboundQueries: $inboundQueries,
        );

        $env['emailAddressRepository']->getEntityMapByAddressList(['Alice@Example.com', 'bob@example.com']);
        $env['emailAddressRepository']->getEntityMapByAddressList(['alice@example.com'], Contact::ENTITY_TYPE);

        $this->assertCount(2, $eaQueries);

        $mysqlComposer = $this->createMysqlComposer();
        $pgComposer = $this->createPostgresqlComposer();

        // Query 1: unfiltered by entityType.
        $mysqlSql1 = $mysqlComposer->compose($eaQueries[0]);
        $pgSql1 = $pgComposer->compose($eaQueries[0]);

        $this->assertStringContainsString('FROM `entity_email_address`', $mysqlSql1);
        $this->assertStringContainsString('JOIN `email_address` AS `ea`', $mysqlSql1);
        $this->assertStringContainsString('ea.id = entity_email_address.email_address_id', $mysqlSql1);
        $this->assertStringContainsString('ea.deleted = 0', $mysqlSql1);
        $this->assertStringContainsString("ea.lower IN ('alice@example.com','bob@example.com')", $mysqlSql1);
        $this->assertStringContainsString('entity_email_address.deleted = 0', $mysqlSql1);
        $this->assertStringContainsString('ea.lower AS `lower`', $mysqlSql1);
        $this->assertStringContainsString('entity_email_address.entity_type AS `entityType`', $mysqlSql1);
        $this->assertStringContainsString('entity_email_address.entity_id AS `entityId`', $mysqlSql1);
        $this->assertStringContainsString('entity_email_address.primary AS `primary`', $mysqlSql1);

        $this->assertStringContainsString('FROM "entity_email_address"', $pgSql1);
        $this->assertStringContainsString('JOIN "email_address" AS "ea"', $pgSql1);
        $this->assertStringContainsString('"ea"."id" = "entity_email_address"."email_address_id"', $pgSql1);
        $this->assertStringContainsString('"ea"."deleted" = false', $pgSql1);
        $this->assertStringContainsString('"ea"."lower" IN (\'alice@example.com\',\'bob@example.com\')', $pgSql1);
        $this->assertStringContainsString('"entity_email_address"."deleted" = false', $pgSql1);
        $this->assertStringContainsString('"ea"."lower" AS "lower"', $pgSql1);
        $this->assertStringContainsString('"entity_email_address"."entity_type" AS "entityType"', $pgSql1);
        $this->assertStringContainsString('"entity_email_address"."entity_id" AS "entityId"', $pgSql1);
        $this->assertStringContainsString('"entity_email_address"."primary" AS "primary"', $pgSql1);

        // Query 2: filtered by entityType = Contact.
        $mysqlSql2 = $mysqlComposer->compose($eaQueries[1]);
        $pgSql2 = $pgComposer->compose($eaQueries[1]);

        $this->assertStringContainsString("entity_email_address.entity_type = 'Contact'", $mysqlSql2);
        $this->assertStringContainsString('"entity_email_address"."entity_type" = \'Contact\'', $pgSql2);

        // Prove LIST:entityType:User,Contact,Lead,Account ranks listed types ahead of unlisted on BOTH MySQL & PG 17.
        $listOrderQuery = (new QueryBuilder())
            ->select()
            ->from(EmailAddress::RELATION_ENTITY_EMAIL_ADDRESS)
            ->select(['entityType', 'entityId'])
            ->order([
                ['LIST:entityType:User,Contact,Lead,Account'],
                ['primary', 'DESC'],
            ])
            ->build();

        $listOrderMysql = $mysqlComposer->compose($listOrderQuery);
        $listOrderPg = $pgComposer->compose($listOrderQuery);

        $this->assertStringContainsString(
            "ORDER BY FIELD(entity_email_address.entity_type, 'Account', 'Lead', 'Contact', 'User') DESC, entity_email_address.primary DESC",
            $listOrderMysql,
        );
        $this->assertStringContainsString(
            'ORDER BY CASE WHEN "entity_email_address"."entity_type" = \'Account\' THEN 1 WHEN "entity_email_address"."entity_type" = \'Lead\' THEN 2 WHEN "entity_email_address"."entity_type" = \'Contact\' THEN 3 WHEN "entity_email_address"."entity_type" = \'User\' THEN 4 ELSE 0 END DESC, "entity_email_address"."primary" DESC',
            $listOrderPg,
        );

        // Verify InboundEmail LOWER:(emailAddress) SQL parity on MySQL & PG 17.
        $inboundSqlQuery = (new QueryBuilder())
            ->select()
            ->from(InboundEmail::ENTITY_TYPE)
            ->select([Attribute::ID, Field::NAME, 'emailAddress'])
            ->where(['LOWER:(emailAddress)' => ['support@example.com']])
            ->build();

        $this->assertStringContainsString(
            "LOWER(inbound_email.email_address) IN ('support@example.com')",
            $mysqlComposer->compose($inboundSqlQuery),
        );
        $this->assertStringContainsString(
            'LOWER("inbound_email"."email_address") IN (\'support@example.com\')',
            $pgComposer->compose($inboundSqlQuery),
        );
    }

    public function testGetEntityMapByAddressListTwoPassHydrationSkipsLowerPriorityAndNonRdbWhenFirstResolves(): void
    {
        $u1 = $this->createUserEntity('u1', 'Active User', true);
        $uInactive = $this->createUserEntity('u-off', 'Inactive User', false);
        $cFallback = $this->createRecordEntity(Contact::ENTITY_TYPE, 'c-ok', 'Fallback Contact');
        $lFallback = $this->createRecordEntity(Lead::ENTITY_TYPE, 'l-ok', 'Fallback Lead');
        $nonRdbEntity = $this->createRecordEntity('ExternalDirectory', 'ext-1', 'External Person');
        $nonRdbRepo = $this->createMock(Repository::class);

        $eaQueries = [];
        $rdbQueries = [];
        $inboundQueries = [];
        $getEntityByIdCalls = [];

        $env = $this->createHarness(
            eaRowsByLower: [
                // Address 1 resolves at candidate #0 (active User) -> lower-priority Account & non-RDB MUST NOT be queried!
                'winner@example.com' => [
                    ['lower' => 'winner@example.com', 'entityType' => UserEntity::ENTITY_TYPE, 'entityId' => 'u1', 'primary' => false],
                    ['lower' => 'winner@example.com', 'entityType' => Account::ENTITY_TYPE, 'entityId' => 'acc-unused-1', 'primary' => true],
                    ['lower' => 'winner@example.com', 'entityType' => Account::ENTITY_TYPE, 'entityId' => 'acc-unused-2', 'primary' => false],
                    ['lower' => 'winner@example.com', 'entityType' => 'ExternalDirectory', 'entityId' => 'ext-1', 'primary' => true],
                ],
                // Address 2 has inactive User at slot 0 -> Pass 2 hydrates Contact#c-ok.
                'inactive@example.com' => [
                    ['lower' => 'inactive@example.com', 'entityType' => UserEntity::ENTITY_TYPE, 'entityId' => 'u-off', 'primary' => true],
                    ['lower' => 'inactive@example.com', 'entityType' => Contact::ENTITY_TYPE, 'entityId' => 'c-ok', 'primary' => false],
                ],
                // Address 3 has deleted Contact at slot 0 -> Pass 2 hydrates Lead#l-ok without re-querying Contact#c-del.
                'deleted@example.com' => [
                    ['lower' => 'deleted@example.com', 'entityType' => Contact::ENTITY_TYPE, 'entityId' => 'c-del', 'primary' => true],
                    ['lower' => 'deleted@example.com', 'entityType' => Lead::ENTITY_TYPE, 'entityId' => 'l-ok', 'primary' => false],
                ],
            ],
            entitiesByType: [
                UserEntity::ENTITY_TYPE => ['u1' => $u1, 'u-off' => $uInactive],
                Contact::ENTITY_TYPE => ['c-ok' => $cFallback],
                Lead::ENTITY_TYPE => ['l-ok' => $lFallback],
                Account::ENTITY_TYPE => [],
                'ExternalDirectory' => ['ext-1' => $nonRdbEntity],
            ],
            inboundEntities: [],
            eaQueries: $eaQueries,
            rdbQueries: $rdbQueries,
            inboundQueries: $inboundQueries,
            nonRdbRepositories: ['ExternalDirectory' => $nonRdbRepo],
            getEntityByIdCalls: $getEntityByIdCalls,
        );

        $map = $env['emailAddressRepository']->getEntityMapByAddressList([
            'winner@example.com',
            'inactive@example.com',
            'deleted@example.com',
        ]);

        $this->assertSame('u1', $map['winner@example.com']->getId());
        $this->assertSame('c-ok', $map['inactive@example.com']->getId());
        $this->assertSame('l-ok', $map['deleted@example.com']->getId());

        // Account and non-RDB ExternalDirectory were ONLY behind resolved candidate #0 -> ZERO queries/calls!
        $queriedEntityTypes = array_column($rdbQueries, 'entityType');
        $this->assertNotContains(Account::ENTITY_TYPE, $queriedEntityTypes);
        $this->assertSame([], $getEntityByIdCalls);

        // Contact#c-del was attempted in Pass 1 and must NOT be re-queried in Pass 2.
        $contactIdsQueried = [];
        foreach ($rdbQueries as $q) {
            if ($q['entityType'] === Contact::ENTITY_TYPE) {
                array_push($contactIdsQueried, ...$q['ids']);
            }
        }
        $this->assertSame(['c-del', 'c-ok'], $contactIdsQueried);
    }

    public function testLoadNameHashInboundFallbackIsCaseInsensitiveAndConsistentOnPg17WithoutCrossRecipientLeak(): void
    {
        $eaQueries = [];
        $rdbQueries = [];
        $inboundQueries = [];

        $inboundEntities = [
            $this->createInboundEmailEntity('ie-support', 'Support Box', 'support@example.com'),
        ];

        // inboundCaseInsensitive: false simulates strict PostgreSQL 17 VARCHAR = / IN behavior.
        $env = $this->createHarness(
            eaRowsByLower: [],
            entitiesByType: [],
            inboundEntities: $inboundEntities,
            eaQueries: $eaQueries,
            rdbQueries: $rdbQueries,
            inboundQueries: $inboundQueries,
            inboundCaseInsensitive: false,
        );

        // Email 1: mixed-case header ONLY (no lowercase sibling).
        $email1 = $this->createEmailEntity([
            'from' => 'Support@Example.com',
            'to' => 'other@example.com',
        ]);
        $env['emailRepository']->loadNameHash($email1);

        // Email 2: both mixed-case and lowercase headers in the same email.
        $email2 = $this->createEmailEntity([
            'from' => 'Support@Example.com',
            'to' => 'support@example.com',
        ]);
        $env['emailRepository']->loadNameHash($email2);

        /** @var stdClass $nameHash1 */
        $nameHash1 = $email1->get('nameHash');
        /** @var stdClass $nameHash2 */
        $nameHash2 = $email2->get('nameHash');

        // Both emails resolve consistently via LOWER:(emailAddress) with deduplicated lowercased bindings.
        $this->assertSame('Support Box', $nameHash1->{'Support@Example.com'});
        $this->assertSame('Support Box', $nameHash2->{'Support@Example.com'});
        $this->assertSame('Support Box', $nameHash2->{'support@example.com'});

        // Email 2 deduplicated 'Support@Example.com' & 'support@example.com' to a single lowercased lookup value!
        $this->assertSame(['support@example.com'], $inboundQueries[1]['addresses']);
    }

    public function testGetEntityMapByAddressListBoundedStreamingRetainsTopKAndBreaksTiesDeterministically(): void
    {
        // Address 1: 500 low-priority Account rows followed by 1 high-priority User row -> User MUST win.
        $lateUserRows = [];

        for ($i = 1; $i <= 500; $i++) {
            $lateUserRows[] = [
                'lower' => 'fanout-late-user@example.com',
                'entityType' => Account::ENTITY_TYPE,
                'entityId' => "acc-{$i}",
                'primary' => false,
            ];
        }

        $lateUserRows[] = [
            'lower' => 'fanout-late-user@example.com',
            'entityType' => UserEntity::ENTITY_TYPE,
            'entityId' => 'u-late',
            'primary' => false,
        ];

        // Address 2: 120 deleted Accounts, then 60 Leads (l-1..l-49 deleted, l-50..l-60 exist), then 120 Accounts.
        // Streaming top-50 MUST keep l-1..l-50 in exact encounter order and drop l-51..l-60 -> l-50 wins!
        $multiTierRows = [];

        for ($i = 1; $i <= 120; $i++) {
            $multiTierRows[] = [
                'lower' => 'fanout-multitier-cap@example.com',
                'entityType' => Account::ENTITY_TYPE,
                'entityId' => "del-acc-a-{$i}",
                'primary' => true,
            ];
        }

        for ($i = 1; $i <= 60; $i++) {
            $multiTierRows[] = [
                'lower' => 'fanout-multitier-cap@example.com',
                'entityType' => Lead::ENTITY_TYPE,
                'entityId' => "l-{$i}",
                'primary' => false,
            ];
        }

        for ($i = 1; $i <= 120; $i++) {
            $multiTierRows[] = [
                'lower' => 'fanout-multitier-cap@example.com',
                'entityType' => Account::ENTITY_TYPE,
                'entityId' => "del-acc-b-{$i}",
                'primary' => true,
            ];
        }

        // Address 3: 120 Accounts, then 60 Leads where first 50 are deleted and 51st..60th exist -> capped out.
        $beyondCapRows = [];

        for ($i = 1; $i <= 120; $i++) {
            $beyondCapRows[] = [
                'lower' => 'fanout-beyond-cap@example.com',
                'entityType' => Account::ENTITY_TYPE,
                'entityId' => "del-acc-c-{$i}",
                'primary' => true,
            ];
        }

        for ($i = 1; $i <= 60; $i++) {
            $beyondCapRows[] = [
                'lower' => 'fanout-beyond-cap@example.com',
                'entityType' => Lead::ENTITY_TYPE,
                'entityId' => "lb-{$i}",
                'primary' => false,
            ];
        }

        // Address 4: 150 non-primary Contacts followed by 1 primary Contact -> primary Contact MUST win.
        $primaryLateRows = [];

        for ($i = 1; $i <= 150; $i++) {
            $primaryLateRows[] = [
                'lower' => 'fanout-primary-late@example.com',
                'entityType' => Contact::ENTITY_TYPE,
                'entityId' => "c-np-{$i}",
                'primary' => false,
            ];
        }

        $primaryLateRows[] = [
            'lower' => 'fanout-primary-late@example.com',
            'entityType' => Contact::ENTITY_TYPE,
            'entityId' => 'c-prim',
            'primary' => true,
        ];

        $leadEntities = [];

        for ($i = 50; $i <= 60; $i++) {
            $leadEntities["l-{$i}"] = $this->createRecordEntity(Lead::ENTITY_TYPE, "l-{$i}", "Lead {$i}");
        }

        for ($i = 51; $i <= 60; $i++) {
            $leadEntities["lb-{$i}"] = $this->createRecordEntity(Lead::ENTITY_TYPE, "lb-{$i}", "Beyond Lead {$i}");
        }

        $eaQueries = [];
        $rdbQueries = [];
        $inboundQueries = [];

        $env = $this->createHarness(
            eaRowsByLower: [
                'fanout-late-user@example.com' => $lateUserRows,
                'fanout-multitier-cap@example.com' => $multiTierRows,
                'fanout-beyond-cap@example.com' => $beyondCapRows,
                'fanout-primary-late@example.com' => $primaryLateRows,
            ],
            entitiesByType: [
                UserEntity::ENTITY_TYPE => [
                    'u-late' => $this->createUserEntity('u-late', 'Late High-Priority User', true),
                ],
                Contact::ENTITY_TYPE => [
                    'c-prim' => $this->createRecordEntity(Contact::ENTITY_TYPE, 'c-prim', 'Late Primary Contact'),
                ],
                Lead::ENTITY_TYPE => $leadEntities,
                Account::ENTITY_TYPE => [],
            ],
            inboundEntities: [],
            eaQueries: $eaQueries,
            rdbQueries: $rdbQueries,
            inboundQueries: $inboundQueries,
        );

        $map = $env['emailAddressRepository']->getEntityMapByAddressList([
            'fanout-late-user@example.com',
            'fanout-multitier-cap@example.com',
            'fanout-beyond-cap@example.com',
            'fanout-primary-late@example.com',
        ]);

        $this->assertSame('u-late', $map['fanout-late-user@example.com']->getId());
        $this->assertSame('l-50', $map['fanout-multitier-cap@example.com']->getId());
        $this->assertArrayNotHasKey('fanout-beyond-cap@example.com', $map);
        $this->assertSame('c-prim', $map['fanout-primary-late@example.com']->getId());

        // Verify Account was never hydrated (all 4 addresses had strictly better top-50 candidates)
        // and Lead IDs beyond LOOKUP_MAX_SIZE (l-51..l-60, lb-51..lb-60) were never hydrated.
        $queriedLeadIds = [];

        foreach ($rdbQueries as $query) {
            $this->assertNotSame(Account::ENTITY_TYPE, $query['entityType']);

            if ($query['entityType'] === Lead::ENTITY_TYPE) {
                array_push($queriedLeadIds, ...$query['ids']);
            }
        }

        $this->assertContains('l-50', $queriedLeadIds);
        $this->assertNotContains('l-51', $queriedLeadIds);
        $this->assertNotContains('lb-51', $queriedLeadIds);
    }

    public function testGetEntityMapByAddressListBoundsMemoryDuringHighFanoutStreaming(): void
    {
        $lowPriorityCount = 20000;
        $warmupRowIndex = 200;

        $streamingStatement = new class (
            $lowPriorityCount,
            $warmupRowIndex,
        ) extends PDOStatement {
            private int $cursor = 0;
            private int $memAfterWarmup = 0;
            private int $memAtStreamEnd = 0;

            public function __construct(
                private int $lowPriorityCount,
                private int $warmupRowIndex,
            ) {}

            public function fetch(
                int $mode = PDO::FETCH_DEFAULT,
                int $cursorOrientation = PDO::FETCH_ORI_NEXT,
                int $cursorOffset = 0
            ): mixed {
                if ($this->cursor === $this->warmupRowIndex) {
                    $this->memAfterWarmup = memory_get_usage(false);
                }

                if ($this->cursor < $this->lowPriorityCount) {
                    $i = $this->cursor++;

                    if ($this->cursor === $this->lowPriorityCount) {
                        $this->memAtStreamEnd = memory_get_usage(false);
                    }

                    return [
                        'lower' => 'shared-info@example.com',
                        'entityType' => Account::ENTITY_TYPE,
                        'entityId' => 'acc-' . $i,
                        'primary' => 0,
                    ];
                }

                if ($this->cursor === $this->lowPriorityCount) {
                    $this->cursor++;

                    return [
                        'lower' => 'shared-info@example.com',
                        'entityType' => UserEntity::ENTITY_TYPE,
                        'entityId' => 'u-late-winner',
                        'primary' => 0,
                    ];
                }

                return false;
            }

            public function getMemoryDeltaBytes(): int
            {
                return $this->memAtStreamEnd - $this->memAfterWarmup;
            }
        };

        $queryExecutor = $this->createMock(QueryExecutor::class);
        $queryExecutor->expects($this->once())->method('execute')->willReturn($streamingStatement);

        $rdbQueries = [];
        $userRepo = $this->createMockRdbRepository(
            UserEntity::ENTITY_TYPE,
            ['u-late-winner' => $this->createUserEntity('u-late-winner', 'Late Winner', true)],
            $rdbQueries,
        );
        $accountRepo = $this->createMockRdbRepository(Account::ENTITY_TYPE, [], $rdbQueries);

        $repositories = [
            UserEntity::ENTITY_TYPE => $userRepo,
            Account::ENTITY_TYPE => $accountRepo,
        ];

        $entityManager = $this->createMock(CoreEntityManager::class);
        $entityManager->method('getTransactionManager')->willReturn($this->createMock(TransactionManager::class));
        $entityManager->method('getQueryBuilder')->willReturn(new QueryBuilder());
        $entityManager->method('getQueryExecutor')->willReturn($queryExecutor);
        $entityManager->method('hasRepository')->willReturnCallback(
            static fn (string $type): bool => array_key_exists($type, $repositories)
        );
        $entityManager->method('getRepository')->willReturnCallback(
            static fn (string $type): Repository => $repositories[$type]
        );

        $config = $this->createMock(Config::class);
        $config->method('get')->willReturn([
            UserEntity::ENTITY_TYPE,
            Contact::ENTITY_TYPE,
            Lead::ENTITY_TYPE,
            Account::ENTITY_TYPE,
        ]);

        $emailAddressRepository = new EmailAddressRepository(
            EmailAddress::ENTITY_TYPE,
            $entityManager,
            $this->createMock(CoreEntityFactory::class),
            $this->createMock(Metadata::class),
            $this->createMock(HookManager::class),
            $this->createMock(ApplicationState::class),
            $this->createMock(RecordIdGenerator::class),
            $this->createMock(SystemUser::class),
            null,
        );
        $emailAddressRepository->setConfig($config);

        $map = $emailAddressRepository->getEntityMapByAddressList(['shared-info@example.com']);

        $this->assertArrayHasKey('shared-info@example.com', $map);
        $this->assertSame('u-late-winner', $map['shared-info@example.com']->getId());
        $this->assertCount(1, $rdbQueries);
        $this->assertSame(UserEntity::ENTITY_TYPE, $rdbQueries[0]['entityType']);

        // Memory retained between row 200 and row 20,000 MUST stay O(LOOKUP_MAX_SIZE) (< 512 KB),
        // NOT O(N) (~8-12 MB for 19,800 buffered candidate arrays).
        $memDeltaBytes = $streamingStatement->getMemoryDeltaBytes();
        $this->assertLessThan(
            512 * 1024,
            $memDeltaBytes,
            sprintf(
                'Expected bounded O(K) streaming memory delta (< 512 KB), got %d bytes.',
                $memDeltaBytes,
            ),
        );
    }

    /**
     * @param array<string, list<array<string, mixed>>> $eaRowsByLower
     * @param array<string, array<int|string, Entity>> $entitiesByType
     * @param list<InboundEmail> $inboundEntities
     * @param list<Select> $eaQueries
     * @param list<array{entityType: string, ids: list<string>}> $rdbQueries
     * @param list<array{addresses: list<string>}> $inboundQueries
     * @param array<string, Repository<Entity>> $nonRdbRepositories
     * @param list<array{0: string, 1: string}> $getEntityByIdCalls
     * @param list<string> $defaultOrder
     * @return array{
     *     emailAddressRepository: EmailAddressRepository,
     *     emailRepository: EmailRepository,
     * }
     */
    private function createHarness(
        array $eaRowsByLower,
        array $entitiesByType,
        array $inboundEntities,
        array &$eaQueries,
        array &$rdbQueries,
        array &$inboundQueries,
        array $nonRdbRepositories = [],
        array &$getEntityByIdCalls = [],
        array $defaultOrder = [UserEntity::ENTITY_TYPE, Contact::ENTITY_TYPE, Lead::ENTITY_TYPE, Account::ENTITY_TYPE],
        bool $inboundCaseInsensitive = false,
    ): array {
        $queryExecutor = $this->createMock(QueryExecutor::class);
        $queryExecutor->method('execute')->willReturnCallback(
            function (Query $query) use ($eaRowsByLower, &$eaQueries): PDOStatement {
                $this->assertInstanceOf(Select::class, $query);
                $eaQueries[] = $query;

                $where = $query->getWhere();
                $rawWhere = $where !== null ? $where->getRaw() : [];
                $lowerFilter = $this->extractWhereValue($rawWhere, 'ea.lower');
                $entityTypeFilter = $this->extractWhereValue($rawWhere, 'entityType');

                /** @var list<string> $lowers */
                $lowers = is_array($lowerFilter)
                    ? array_values(array_map('strval', $lowerFilter))
                    : (is_scalar($lowerFilter) ? [(string) $lowerFilter] : []);

                $rows = [];

                foreach ($lowers as $lower) {
                    foreach ($eaRowsByLower[$lower] ?? [] as $row) {
                        if (is_string($entityTypeFilter) && ($row['entityType'] ?? null) !== $entityTypeFilter) {
                            continue;
                        }

                        $rows[] = $row;
                    }
                }

                $index = 0;
                $sth = $this->createMock(PDOStatement::class);
                $sth->method('fetch')->willReturnCallback(
                    static function () use ($rows, &$index): array|false {
                        if (!array_key_exists($index, $rows)) {
                            return false;
                        }

                        return $rows[$index++];
                    }
                );

                return $sth;
            }
        );

        /** @var array<string, Repository<Entity>> $repositories */
        $repositories = $nonRdbRepositories;

        foreach ($entitiesByType as $entityType => $entityMap) {
            if (array_key_exists($entityType, $repositories)) {
                continue;
            }

            $repositories[$entityType] = $this->createMockRdbRepository($entityType, $entityMap, $rdbQueries);
        }

        $inboundRepo = $this->createMockInboundEmailRepository(
            $inboundEntities,
            $inboundQueries,
            $inboundCaseInsensitive,
        );

        $entityManager = $this->createMock(CoreEntityManager::class);
        $entityManager->method('getTransactionManager')->willReturn($this->createMock(TransactionManager::class));
        $entityManager->method('getQueryBuilder')->willReturn(new QueryBuilder());
        $entityManager->method('getQueryExecutor')->willReturn($queryExecutor);

        $config = $this->createMock(Config::class);
        $config->method('get')->willReturnCallback(
            static fn (string $key): mixed => $key === 'emailAddressEntityLookupDefaultOrder' ? $defaultOrder : null
        );

        $emailAddressRepository = new EmailAddressRepository(
            EmailAddress::ENTITY_TYPE,
            $entityManager,
            $this->createMock(CoreEntityFactory::class),
            $this->createMock(Metadata::class),
            $this->createMock(HookManager::class),
            $this->createMock(ApplicationState::class),
            $this->createMock(RecordIdGenerator::class),
            $this->createMock(SystemUser::class),
            null,
        );
        $emailAddressRepository->setConfig($config);

        $repositories[EmailAddress::ENTITY_TYPE] = $emailAddressRepository;

        $entityManager->method('hasRepository')->willReturnCallback(
            static fn (string $type): bool => array_key_exists($type, $repositories)
        );
        $entityManager->method('getRepository')->willReturnCallback(
            static fn (string $type): Repository => $repositories[$type]
        );
        $entityManager->method('getRDBRepositoryByClass')->willReturnCallback(
            static function (string $className) use ($inboundRepo): RDBRepository {
                if ($className === InboundEmail::class) {
                    return $inboundRepo;
                }

                throw new \RuntimeException("Unexpected repository class: {$className}");
            }
        );
        $entityManager->method('getEntityById')->willReturnCallback(
            static function (string $type, string $id) use ($entitiesByType, &$getEntityByIdCalls): ?Entity {
                $getEntityByIdCalls[] = [$type, $id];

                return $entitiesByType[$type][$id] ?? null;
            }
        );

        $emailRepository = $this->createEmailRepository($entityManager);

        return [
            'emailAddressRepository' => $emailAddressRepository,
            'emailRepository' => $emailRepository,
        ];
    }

    /**
     * @param array<int|string, Entity> $entityMap
     * @param list<array{entityType: string, ids: list<string>}> $rdbQueries
     * @return RDBRepository<Entity>
     */
    private function createMockRdbRepository(string $entityType, array $entityMap, array &$rdbQueries): RDBRepository
    {
        /** @var RDBRepository<Entity>&MockObject $repo */
        $repo = $this->createMock(RDBRepository::class);

        $repo->method('where')->willReturnCallback(
            function (mixed $clause) use ($entityType, $entityMap, &$rdbQueries): RDBSelectBuilder {
                /** @var RDBSelectBuilder<Entity>&MockObject $builder */
                $builder = $this->createMock(RDBSelectBuilder::class);
                $builder->method('sth')->willReturnSelf();
                $builder->method('select')->willReturnSelf();

                $builder->method('find')->willReturnCallback(
                    static function () use ($entityType, $clause, $entityMap, &$rdbQueries): EntityCollection {
                        /** @var list<string> $ids */
                        $ids = [];

                        if (is_array($clause) && array_key_exists(Attribute::ID, $clause)) {
                            $raw = $clause[Attribute::ID];
                            $ids = is_array($raw) ? array_values(array_map('strval', $raw)) : [(string) $raw];
                        }

                        $rdbQueries[] = [
                            'entityType' => $entityType,
                            'ids' => $ids,
                        ];

                        $found = [];

                        foreach ($ids as $id) {
                            foreach ($entityMap as $storedId => $entity) {
                                if ((string) $storedId === $id) {
                                    $found[] = $entity;

                                    break;
                                }
                            }
                        }

                        return new EntityCollection($found, $entityType);
                    }
                );

                return $builder;
            }
        );

        return $repo;
    }

    /**
     * @param list<InboundEmail> $inboundEntities
     * @param list<array{addresses: list<string>}> $inboundQueries
     * @return RDBRepository<InboundEmail>
     */
    private function createMockInboundEmailRepository(
        array $inboundEntities,
        array &$inboundQueries,
        bool $caseInsensitive = false,
    ): RDBRepository {
        /** @var RDBRepository<InboundEmail>&MockObject $repo */
        $repo = $this->createMock(RDBRepository::class);

        $makeBuilder = function () use ($inboundEntities, &$inboundQueries, $caseInsensitive): RDBSelectBuilder {
            /** @var list<string> $requestedAddresses */
            $requestedAddresses = [];
            $isLowerQuery = false;

            /** @var RDBSelectBuilder<InboundEmail>&MockObject $builder */
            $builder = $this->createMock(RDBSelectBuilder::class);
            $builder->method('select')->willReturnSelf();
            $builder->method('sth')->willReturnSelf();
            $builder->method('where')->willReturnCallback(
                static function (mixed $clause) use ($builder, &$requestedAddresses, &$isLowerQuery): RDBSelectBuilder {
                    if (is_array($clause)) {
                        if (array_key_exists('LOWER:(emailAddress)', $clause)) {
                            $isLowerQuery = true;
                            $raw = $clause['LOWER:(emailAddress)'];
                            $requestedAddresses = is_array($raw)
                                ? array_values(array_map('strval', $raw))
                                : [(string) $raw];
                        } elseif (array_key_exists('emailAddress', $clause)) {
                            $isLowerQuery = false;
                            $raw = $clause['emailAddress'];
                            $requestedAddresses = is_array($raw)
                                ? array_values(array_map('strval', $raw))
                                : [(string) $raw];
                        }
                    }

                    return $builder;
                }
            );
            $builder->method('find')->willReturnCallback(
                static function () use ($inboundEntities, &$inboundQueries, &$requestedAddresses, &$isLowerQuery, $caseInsensitive): EntityCollection {
                    $inboundQueries[] = ['addresses' => $requestedAddresses];

                    $matched = [];
                    $lowerRequested = array_map('strtolower', $requestedAddresses);

                    foreach ($inboundEntities as $ie) {
                        $addr = $ie->get('emailAddress');

                        if (!is_string($addr)) {
                            continue;
                        }

                        if ($isLowerQuery) {
                            $isMatch = in_array(strtolower($addr), $requestedAddresses, true);
                        } else {
                            $isMatch = $caseInsensitive
                                ? in_array(strtolower($addr), $lowerRequested, true)
                                : in_array($addr, $requestedAddresses, true);
                        }

                        if ($isMatch) {
                            $matched[] = $ie;
                        }
                    }

                    return new EntityCollection($matched, InboundEmail::ENTITY_TYPE);
                }
            );
            $builder->method('findOne')->willReturnCallback(
                static function () use ($inboundEntities, &$inboundQueries, &$requestedAddresses, $caseInsensitive): ?InboundEmail {
                    $inboundQueries[] = ['addresses' => $requestedAddresses];
                    $lowerRequested = array_map('strtolower', $requestedAddresses);

                    foreach ($inboundEntities as $ie) {
                        $addr = $ie->get('emailAddress');

                        if (!is_string($addr)) {
                            continue;
                        }

                        $isMatch = $caseInsensitive
                            ? in_array(strtolower($addr), $lowerRequested, true)
                            : in_array($addr, $requestedAddresses, true);

                        if ($isMatch) {
                            return $ie;
                        }
                    }

                    return null;
                }
            );

            return $builder;
        };

        $repo->method('select')->willReturnCallback($makeBuilder);
        $repo->method('where')->willReturnCallback(
            static function (mixed $clause) use ($makeBuilder): RDBSelectBuilder {
                return $makeBuilder()->where($clause);
            }
        );

        return $repo;
    }

    private function createEmailRepository(CoreEntityManager $entityManager): EmailRepository
    {
        return new EmailRepository(
            EmailEntity::ENTITY_TYPE,
            $entityManager,
            $this->createMock(CoreEntityFactory::class),
            $this->createMock(Metadata::class),
            $this->createMock(HookManager::class),
            $this->createMock(ApplicationState::class),
            $this->createMock(RecordIdGenerator::class),
            $this->createMock(SystemUser::class),
            null,
        );
    }

    /**
     * @param array<string, mixed> $values
     */
    private function createEmailEntity(array $values): EmailEntity
    {
        $defs = [
            'attributes' => [
                'id' => ['type' => AttributeType::ID],
                'from' => ['type' => AttributeType::VARCHAR, 'notStorable' => true],
                'to' => ['type' => AttributeType::VARCHAR, 'notStorable' => true],
                'cc' => ['type' => AttributeType::VARCHAR, 'notStorable' => true],
                'bcc' => ['type' => AttributeType::VARCHAR, 'notStorable' => true],
                'replyTo' => ['type' => AttributeType::VARCHAR, 'notStorable' => true],
                'addressNameMap' => ['type' => AttributeType::JSON_OBJECT, 'notStorable' => true],
                'nameHash' => ['type' => AttributeType::JSON_OBJECT, 'notStorable' => true],
                'typeHash' => ['type' => AttributeType::JSON_OBJECT, 'notStorable' => true],
                'idHash' => ['type' => AttributeType::JSON_OBJECT, 'notStorable' => true],
            ],
            'relations' => [],
        ];

        $entity = new EmailEntity(EmailEntity::ENTITY_TYPE, $defs);
        $entity->set($values);

        return $entity;
    }

    private function createUserEntity(string $id, string $name, bool $isActive): UserEntity
    {
        $defs = [
            'attributes' => [
                'id' => ['type' => AttributeType::ID],
                'name' => ['type' => AttributeType::VARCHAR],
                'isActive' => ['type' => AttributeType::BOOL],
            ],
            'relations' => [],
        ];

        $user = new UserEntity(
            UserEntity::ENTITY_TYPE,
            $defs,
            $this->createMock(CoreEntityManager::class),
            $this->createMock(OrmHelper::class),
        );
        $user->set([
            'id' => $id,
            'name' => $name,
            'isActive' => $isActive,
        ]);

        return $user;
    }

    private function createRecordEntity(string $entityType, string $id, string $name): BaseEntity
    {
        $defs = [
            'attributes' => [
                'id' => ['type' => AttributeType::ID],
                'name' => ['type' => AttributeType::VARCHAR],
            ],
            'relations' => [],
        ];

        $entity = new BaseEntity($entityType, $defs);
        $entity->set([
            'id' => $id,
            'name' => $name,
        ]);

        return $entity;
    }

    private function createInboundEmailEntity(string $id, string $name, string $emailAddress): InboundEmail
    {
        $defs = [
            'attributes' => [
                'id' => ['type' => AttributeType::ID],
                'name' => ['type' => AttributeType::VARCHAR],
                'emailAddress' => ['type' => AttributeType::VARCHAR],
            ],
            'relations' => [],
        ];

        $entity = new InboundEmail(InboundEmail::ENTITY_TYPE, $defs);
        $entity->set([
            'id' => $id,
            'name' => $name,
            'emailAddress' => $emailAddress,
        ]);

        return $entity;
    }

    /**
     * @param array<int|string, mixed> $where
     */
    private function extractWhereValue(array $where, string $key): mixed
    {
        if (array_key_exists($key, $where)) {
            return $where[$key];
        }

        if (array_key_exists($key . '=', $where)) {
            return $where[$key . '='];
        }

        foreach ($where as $subValue) {
            if (is_array($subValue)) {
                $found = $this->extractWhereValue($subValue, $key);

                if ($found !== null) {
                    return $found;
                }
            }
        }

        return null;
    }

    private function createMysqlComposer(): MysqlQueryComposer
    {
        return new MysqlQueryComposer(
            $this->createMockPdo(),
            $this->createTestEntityFactory(),
            $this->ormMetadata,
        );
    }

    private function createPostgresqlComposer(): PostgresqlQueryComposer
    {
        return new PostgresqlQueryComposer(
            $this->createMockPdo(),
            $this->createTestEntityFactory(),
            $this->ormMetadata,
        );
    }

    private function createMockPdo(): PDO
    {
        $pdo = $this->createMock(PDO::class);
        $pdo->method('quote')->willReturnCallback(
            static fn (string $v): string => "'" . str_replace("'", "''", $v) . "'"
        );

        return $pdo;
    }

    private function createTestEntityFactory(): EntityFactory
    {
        $ormMetadata = $this->ormMetadata;

        $entityFactory = $this->createMock(EntityFactory::class);
        $entityFactory->method('create')->willReturnCallback(
            static function (string $entityType) use ($ormMetadata): Entity {
                $defs = $ormMetadata->get($entityType) ?? ['attributes' => [], 'relations' => []];

                return new BaseEntity($entityType, $defs);
            }
        );

        return $entityFactory;
    }

    public function testLoadNameHashResolvesNonAsciiUtf8InboundEmailCaseInsensitively(): void
    {
        $eaQueries = [];
        $rdbQueries = [];
        $inboundQueries = [];

        $env = $this->createHarness(
            eaRowsByLower: [],
            entitiesByType: [],
            inboundEntities: [
                $this->createInboundEmailEntity('inb-utf8', 'Jürg Support', 'jürg@example.com'),
            ],
            eaQueries: $eaQueries,
            rdbQueries: $rdbQueries,
            inboundQueries: $inboundQueries,
        );

        $email = $this->createEmailEntity([
            'from' => 'JÜRG@example.com',
            'to' => 'other@example.com',
            'addressNameMap' => (object) [
                'JÜRG@EXAMPLE.COM' => 'Header Jürg',
                'ÖL@EXAMPLE.COM' => 'Header Öl',
            ],
        ]);
        $email->set('cc', 'öl@example.com');

        $env['emailRepository']->loadNameHash($email);

        /** @var stdClass $nameHash */
        $nameHash = $email->get('nameHash');
        /** @var stdClass $typeHash */
        $typeHash = $email->get('typeHash');
        /** @var stdClass $idHash */
        $idHash = $email->get('idHash');

        $this->assertSame('Jürg Support', $nameHash->{'JÜRG@example.com'} ?? null);
        $this->assertSame(InboundEmail::ENTITY_TYPE, $typeHash->{'JÜRG@example.com'} ?? null);
        $this->assertSame('inb-utf8', $idHash->{'JÜRG@example.com'} ?? null);
        $this->assertSame('Header Öl', $nameHash->{'öl@example.com'} ?? null);
    }
}
