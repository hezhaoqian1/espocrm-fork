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

namespace tests\unit\Espo\Modules\Crm\Tools\MassEmail;

use Closure;
use Espo\Core\AclManager;
use Espo\Core\Exceptions\Error;
use Espo\Core\InjectableFactory;
use Espo\Core\ORM\Repository\Option\SaveOption;
use Espo\Core\Select\SelectBuilder;
use Espo\Core\Select\SelectBuilderFactory;
use Espo\Core\Utils\Acl\UserAclManagerProvider;
use Espo\Core\Utils\Id\RecordIdGenerator;
use Espo\Core\Utils\Log;
use Espo\Core\Utils\Metadata;
use Espo\Entities\EmailAddress;
use Espo\Entities\EmailTemplate;
use Espo\Entities\User;
use Espo\Modules\Crm\Entities\Campaign;
use Espo\Modules\Crm\Entities\EmailQueueItem;
use Espo\Modules\Crm\Entities\MassEmail;
use Espo\Modules\Crm\Entities\TargetList;
use Espo\Modules\Crm\Tools\MassEmail\QueueCreator;
use Espo\ORM\BaseEntity;
use Espo\ORM\Collection;
use Espo\ORM\CollectionFactory;
use Espo\ORM\Entity;
use Espo\ORM\EntityCollection;
use Espo\ORM\EntityFactory;
use Espo\ORM\EntityManager;
use Espo\ORM\Executor\QueryExecutor;
use Espo\ORM\Mapper\BaseMapper;
use Espo\ORM\Metadata as OrmMetadata;
use Espo\ORM\MetadataDataProvider;
use Espo\ORM\Query\Delete;
use Espo\ORM\Query\Insert;
use Espo\ORM\Query\Query;
use Espo\ORM\Query\Select;
use Espo\ORM\QueryBuilder;
use Espo\ORM\QueryComposer\MysqlQueryComposer;
use Espo\ORM\QueryComposer\PostgresqlQueryComposer;
use Espo\ORM\Repository\RDBRelation;
use Espo\ORM\Repository\RDBRelationSelectBuilder;
use Espo\ORM\Repository\RDBRepository;
use Espo\ORM\Repository\RDBSelectBuilder;
use Espo\ORM\SthCollection;
use Espo\ORM\TransactionManager;
use Espo\ORM\Type\AttributeType;
use Espo\Repositories\EmailAddress as EmailAddressRepository;
use PDO;
use PDOStatement;
use PHPUnit\Framework\TestCase;

class QueueCreatorTest extends TestCase
{
    private OrmMetadata $ormMetadata;

    /** @var array<string, MassEmail> */
    private array $massEmailsById = [];

    protected function setUp(): void
    {
        $this->massEmailsById = [];

        $rawDefsMap = [
            EmailAddress::ENTITY_TYPE => [
                'attributes' => [
                    'id' => ['type' => AttributeType::ID],
                    'name' => ['type' => AttributeType::VARCHAR],
                    'lower' => ['type' => AttributeType::VARCHAR],
                    'invalid' => ['type' => AttributeType::BOOL, 'default' => false],
                    'optOut' => ['type' => AttributeType::BOOL, 'default' => false],
                    'deleted' => ['type' => AttributeType::BOOL, 'default' => false],
                ],
                'relations' => [],
            ],
            EmailQueueItem::ENTITY_TYPE => [
                'attributes' => [
                    'id' => ['type' => AttributeType::ID],
                    'name' => ['type' => AttributeType::VARCHAR, 'notStorable' => true],
                    'deleted' => ['type' => AttributeType::BOOL, 'default' => false],
                    'massEmailId' => ['type' => AttributeType::FOREIGN_ID],
                    'massEmailName' => ['type' => AttributeType::FOREIGN, 'relation' => 'massEmail', 'foreign' => 'name'],
                    'status' => ['type' => AttributeType::VARCHAR],
                    'attemptCount' => ['type' => AttributeType::INT, 'default' => 0],
                    'targetId' => ['type' => AttributeType::FOREIGN_ID],
                    'targetType' => ['type' => AttributeType::VARCHAR],
                    'targetName' => ['type' => AttributeType::VARCHAR, 'notStorable' => true],
                    'createdAt' => ['type' => AttributeType::DATETIME],
                    'sentAt' => ['type' => AttributeType::DATETIME],
                    'emailAddress' => ['type' => AttributeType::VARCHAR],
                    'isTest' => ['type' => AttributeType::BOOL, 'default' => false],
                ],
                'relations' => [],
            ],
            MassEmail::ENTITY_TYPE => [
                'attributes' => [
                    'id' => ['type' => AttributeType::ID],
                    'status' => ['type' => AttributeType::VARCHAR],
                    'createdById' => ['type' => AttributeType::FOREIGN_ID],
                    'modifiedById' => ['type' => AttributeType::FOREIGN_ID],
                    'deleted' => ['type' => AttributeType::BOOL, 'default' => false],
                ],
                'relations' => [],
            ],
            Campaign::ENTITY_TYPE => [
                'attributes' => [
                    'id' => ['type' => AttributeType::ID],
                    'type' => ['type' => AttributeType::VARCHAR],
                    'status' => ['type' => AttributeType::VARCHAR],
                    'deleted' => ['type' => AttributeType::BOOL, 'default' => false],
                ],
                'relations' => [],
            ],
            TargetList::ENTITY_TYPE => [
                'attributes' => [
                    'id' => ['type' => AttributeType::ID],
                    'deleted' => ['type' => AttributeType::BOOL, 'default' => false],
                ],
                'relations' => [
                    'accounts' => ['type' => Entity::MANY_MANY, 'entity' => 'Account'],
                    'contacts' => ['type' => Entity::MANY_MANY, 'entity' => 'Contact'],
                    'leads' => ['type' => Entity::MANY_MANY, 'entity' => 'Lead'],
                    'users' => ['type' => Entity::MANY_MANY, 'entity' => 'User'],
                ],
            ],
            User::ENTITY_TYPE => [
                'attributes' => [
                    'id' => ['type' => AttributeType::ID],
                    'type' => ['type' => AttributeType::VARCHAR],
                    'isActive' => ['type' => AttributeType::BOOL, 'default' => true],
                    'deleted' => ['type' => AttributeType::BOOL, 'default' => false],
                ],
                'relations' => [],
            ],
        ];

        $metadataDataProvider = $this->createMock(MetadataDataProvider::class);
        $metadataDataProvider->method('get')->willReturn($rawDefsMap);
        $this->ormMetadata = new OrmMetadata($metadataDataProvider);
    }

    public function testBatchesEmailAddressLookupAndQueueItemInsertForSmallBatch(): void
    {
        $targetList = $this->createTargetList('tl-1');
        $campaign = $this->createCampaign(Campaign::TYPE_EMAIL, Campaign::STATUS_ACTIVE);
        $massEmail = $this->createMassEmail('me-1', MassEmail::STATUS_PENDING, $campaign, [$targetList]);

        $targets = [
            $this->createTargetEntity('Contact', 'c-1', 'Alice@Example.com'),
            $this->createTargetEntity('Contact', 'c-2', 'bob@example.com'),
            $this->createTargetEntity('Contact', 'c-3', 'optedout@example.com'),
            $this->createTargetEntity('Contact', 'c-4', 'invalid@example.com'),
            $this->createTargetEntity('Contact', 'c-5', 'ERASED:abc123'),
            $this->createTargetEntity('Contact', 'c-6', ''),
            $this->createTargetEntity('Contact', 'c-7', null),
            $this->createTargetEntity('Contact', 'c-8', 'missing@example.com'),
        ];

        $emailAddressRows = [
            'alice@example.com' => ['lower' => 'alice@example.com', 'optOut' => 0, 'invalid' => 0],
            'bob@example.com' => ['lower' => 'bob@example.com', 'optOut' => '0', 'invalid' => '0'],
            'optedout@example.com' => ['lower' => 'optedout@example.com', 'optOut' => 1, 'invalid' => 0],
            'invalid@example.com' => ['lower' => 'invalid@example.com', 'optOut' => 0, 'invalid' => 1],
        ];

        $env = $this->createEnvironment(
            relationMap: ['tl-1:contacts' => $targets],
            emailAddressRows: $emailAddressRows,
            targetLinkList: ['contacts'],
        );

        $creator = new QueueCreator(
            $env['entityManager'],
            $env['metadata'],
            $env['log'],
            $env['userAclManagerProvider'],
            $env['selectBuilderFactory'],
            $env['idGenerator'],
        );
        $creator->create($massEmail);

        // Must NEVER call EmailAddressRepository::getByAddress() (N+1).
        $this->assertSame(0, $env['getByAddressCalls']);

        // Exactly 1 cleanup DELETE query + 1 batched EmailAddress SELECT query.
        $this->assertCount(1, $env['deleteQueries']);
        $this->assertCount(1, $env['selectQueries']);

        $selectRaw = $env['selectQueries'][0]->getRaw();
        $queriedLowers = $selectRaw['whereClause']['lower'] ?? null;
        $this->assertIsArray($queriedLowers);
        // Empty, null, and ERASED: addresses must be filtered BEFORE querying EmailAddress.
        $this->assertSame(
            [
                'alice@example.com',
                'bob@example.com',
                'optedout@example.com',
                'invalid@example.com',
                'missing@example.com',
            ],
            $queriedLowers
        );
        $this->assertSame(false, $selectRaw['whereClause']['deleted'] ?? null);

        // Must NOT call saveEntity for EmailQueueItem (only for MassEmail).
        $this->assertCount(1, $env['savedEntities']);
        $this->assertSame($massEmail, $env['savedEntities'][0]);
        $this->assertSame(MassEmail::STATUS_IN_PROCESS, $massEmail->getStatus());

        // Exactly 1 massInsert call with the 3 eligible items (c-1, c-2, c-8).
        $this->assertCount(1, $env['massInsertBatches']);
        $inserted = $env['massInsertBatches'][0];
        $this->assertCount(3, $inserted);

        $expectedTargets = [
            ['id' => 'gen-id-1', 'targetId' => 'c-1', 'targetType' => 'Contact'],
            ['id' => 'gen-id-2', 'targetId' => 'c-2', 'targetType' => 'Contact'],
            ['id' => 'gen-id-3', 'targetId' => 'c-8', 'targetType' => 'Contact'],
        ];

        foreach ($expectedTargets as $idx => $expected) {
            $item = $inserted[$idx];
            $this->assertInstanceOf(EmailQueueItem::class, $item);
            $this->assertSame($expected['id'], $item->getId());
            $this->assertSame('me-1', $item->getMassEmailId());
            $this->assertSame(EmailQueueItem::STATUS_PENDING, $item->getStatus());
            $this->assertSame($expected['targetId'], $item->getTargetId());
            $this->assertSame($expected['targetType'], $item->getTargetType());
            $this->assertFalse($item->isTest());
            $this->assertFalse((bool) $item->get('deleted'));
            $this->assertSame(0, $item->getAttemptCount());
            $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', (string) $item->get('createdAt'));
        }

        // Standard campaign must filter @relation.optedOut => false on targetList relations.
        $this->assertSame([['@relation.optedOut' => false]], $env['relationWheres']['tl-1:contacts']);
    }

    public function testChunksEmailAddressLookupAndMassInsertAt500Boundary(): void
    {
        $targetList = $this->createTargetList('tl-big');
        $campaign = $this->createCampaign(Campaign::TYPE_EMAIL, Campaign::STATUS_ACTIVE);
        $massEmail = $this->createMassEmail('me-big', MassEmail::STATUS_PENDING, $campaign, [$targetList]);

        $targets = [];
        $emailAddressRows = [];

        for ($i = 1; $i <= 505; $i++) {
            $email = "User{$i}@Example.com";
            $lower = strtolower($email);
            $targets[] = $this->createTargetEntity('Contact', "c-{$i}", $email);
            $emailAddressRows[$lower] = ['lower' => $lower, 'optOut' => 0, 'invalid' => 0];
        }

        $env = $this->createEnvironment(
            relationMap: ['tl-big:contacts' => $targets],
            emailAddressRows: $emailAddressRows,
            targetLinkList: ['contacts'],
        );

        $creator = new QueueCreator(
            $env['entityManager'],
            $env['metadata'],
            $env['log'],
            $env['userAclManagerProvider'],
            $env['selectBuilderFactory'],
            $env['idGenerator'],
        );
        $creator->create($massEmail);

        $this->assertSame(0, $env['getByAddressCalls']);

        // 505 unique addresses -> 2 EmailAddress SELECT chunks of sizes [500, 5].
        $this->assertCount(2, $env['selectQueries']);
        $chunkSizes = array_map(
            static function (Select $q): int {
                $val = $q->getRaw()['whereClause']['lower'] ?? [];

                return is_array($val) ? count($val) : 0;
            },
            $env['selectQueries']
        );
        $this->assertSame([500, 5], $chunkSizes);

        // 505 eligible queue items -> 2 massInsert chunks of sizes [500, 5].
        $this->assertCount(2, $env['massInsertBatches']);
        $this->assertSame([500, 5], array_map('count', $env['massInsertBatches']));

        // Verify all 505 unique IDs were assigned and zero EmailQueueItem saveEntity calls.
        $seenIds = [];

        foreach ($env['massInsertBatches'] as $batch) {
            foreach ($batch as $entity) {
                $seenIds[$entity->getId()] = true;
            }
        }

        $this->assertCount(505, $seenIds);
        $this->assertCount(1, $env['savedEntities']);
        $this->assertSame($massEmail, $env['savedEntities'][0]);
    }

    public function testInformationalEmailIncludesOptedOutButStillExcludesInvalid(): void
    {
        $targetList = $this->createTargetList('tl-info');
        $campaign = $this->createCampaign(Campaign::TYPE_INFORMATIONAL_EMAIL, Campaign::STATUS_ACTIVE);
        $massEmail = $this->createMassEmail('me-info', MassEmail::STATUS_PENDING, $campaign, [$targetList]);

        $targets = [
            $this->createTargetEntity('Contact', 'c-1', 'normal@example.com'),
            $this->createTargetEntity('Contact', 'c-2', 'OptedOut@Example.com'),
            $this->createTargetEntity('Contact', 'c-3', 'invalid@example.com'),
            $this->createTargetEntity('Contact', 'c-4', 'both@example.com'),
        ];

        $emailAddressRows = [
            'normal@example.com' => ['lower' => 'normal@example.com', 'optOut' => false, 'invalid' => false],
            'optedout@example.com' => ['lower' => 'optedout@example.com', 'optOut' => true, 'invalid' => false],
            'invalid@example.com' => ['lower' => 'invalid@example.com', 'optOut' => false, 'invalid' => true],
            'both@example.com' => ['lower' => 'both@example.com', 'optOut' => true, 'invalid' => true],
        ];

        $env = $this->createEnvironment(
            relationMap: ['tl-info:contacts' => $targets],
            emailAddressRows: $emailAddressRows,
            targetLinkList: ['contacts'],
        );

        $creator = new QueueCreator(
            $env['entityManager'],
            $env['metadata'],
            $env['log'],
            $env['userAclManagerProvider'],
            $env['selectBuilderFactory'],
            $env['idGenerator'],
        );
        $creator->create($massEmail);

        // Informational email passes empty where (does not filter @relation.optedOut => false).
        $this->assertSame([[]], $env['relationWheres']['tl-info:contacts']);

        $this->assertCount(1, $env['massInsertBatches']);
        $targetIds = array_map(
            static fn (Entity $e): string => (string) $e->get('targetId'),
            $env['massInsertBatches'][0]
        );
        // c-1 (normal) and c-2 (optOut) included; c-3 (invalid) and c-4 (optOut + invalid) excluded.
        $this->assertSame(['c-1', 'c-2'], $targetIds);
    }

    public function testNormalizesPostgresqlBooleanStringsCorrectly(): void
    {
        $targetList = $this->createTargetList('tl-pg');
        $campaign = $this->createCampaign(Campaign::TYPE_EMAIL, Campaign::STATUS_ACTIVE);
        $massEmail = $this->createMassEmail('me-pg', MassEmail::STATUS_PENDING, $campaign, [$targetList]);

        $targets = [
            $this->createTargetEntity('Contact', 'pg-ok-1', 'pgfalse@example.com'),
            $this->createTargetEntity('Contact', 'pg-ok-2', 'pgstrfalse@example.com'),
            $this->createTargetEntity('Contact', 'pg-ok-3', 'pgnull@example.com'),
            $this->createTargetEntity('Contact', 'pg-optout-t', 'pgoptout@example.com'),
            $this->createTargetEntity('Contact', 'pg-optout-true', 'pgoptout2@example.com'),
            $this->createTargetEntity('Contact', 'pg-invalid-t', 'pginvalid@example.com'),
        ];

        $emailAddressRows = [
            // Critical PG test: 'f' must evaluate to FALSE, NOT PHP truthy (bool) 'f' === true!
            'pgfalse@example.com' => ['lower' => 'pgfalse@example.com', 'optOut' => 'f', 'invalid' => 'f'],
            'pgstrfalse@example.com' => ['lower' => 'pgstrfalse@example.com', 'optOut' => 'false', 'invalid' => 'FALSE'],
            'pgnull@example.com' => ['lower' => 'pgnull@example.com', 'optOut' => null, 'invalid' => null],
            'pgoptout@example.com' => ['lower' => 'pgoptout@example.com', 'optOut' => 't', 'invalid' => 'f'],
            'pgoptout2@example.com' => ['lower' => 'pgoptout2@example.com', 'optOut' => 'TRUE', 'invalid' => 'f'],
            'pginvalid@example.com' => ['lower' => 'pginvalid@example.com', 'optOut' => 'f', 'invalid' => 'T'],
        ];

        $env = $this->createEnvironment(
            relationMap: ['tl-pg:contacts' => $targets],
            emailAddressRows: $emailAddressRows,
            targetLinkList: ['contacts'],
        );

        $creator = new QueueCreator(
            $env['entityManager'],
            $env['metadata'],
            $env['log'],
            $env['userAclManagerProvider'],
            $env['selectBuilderFactory'],
            $env['idGenerator'],
        );
        $creator->create($massEmail);

        $this->assertCount(1, $env['massInsertBatches']);
        $targetIds = array_map(
            static fn (Entity $e): string => (string) $e->get('targetId'),
            $env['massInsertBatches'][0]
        );
        $this->assertSame(['pg-ok-1', 'pg-ok-2', 'pg-ok-3'], $targetIds);
    }

    public function testTestModeBypassesStatusCleanupInactiveAndMassEmailSave(): void
    {
        $campaign = $this->createCampaign(Campaign::TYPE_EMAIL, Campaign::STATUS_INACTIVE);
        // Non-pending status + inactive campaign are BOTH allowed in test mode.
        $massEmail = $this->createMassEmail('me-test', MassEmail::STATUS_DRAFT, $campaign, [$this->createTargetList('tl-ignored')]);

        $additionalTargets = [
            $this->createTargetEntity('Lead', 'l-1', 'TestOne@Example.com'),
            $this->createTargetEntity('Lead', 'l-2', 'TestOne@Example.com'),
            $this->createTargetEntity('Lead', 'l-3', 'ERASED:xyz'),
            $this->createTargetEntity('Lead', 'l-4', 'optedout@example.com'),
        ];

        $emailAddressRows = [
            'testone@example.com' => ['lower' => 'testone@example.com', 'optOut' => 0, 'invalid' => 0],
            'optedout@example.com' => ['lower' => 'optedout@example.com', 'optOut' => 1, 'invalid' => 0],
        ];

        $env = $this->createEnvironment(
            relationMap: ['tl-ignored:contacts' => [$this->createTargetEntity('Contact', 'c-99', 'ignored@example.com')]],
            emailAddressRows: $emailAddressRows,
            targetLinkList: ['contacts'],
        );

        $creator = new QueueCreator(
            $env['entityManager'],
            $env['metadata'],
            $env['log'],
            $env['userAclManagerProvider'],
            $env['selectBuilderFactory'],
            $env['idGenerator'],
        );
        $creator->create($massEmail, true, $additionalTargets);

        // No cleanup DELETE in test mode.
        $this->assertCount(0, $env['deleteQueries']);
        // Duplicate email across additional targets is deduplicated in EmailAddress SELECT query.
        $this->assertCount(1, $env['selectQueries']);
        $this->assertSame(
            ['testone@example.com', 'optedout@example.com'],
            $env['selectQueries'][0]->getRaw()['whereClause']['lower']
        );

        // Both l-1 and l-2 queued with isTest=true; l-3 (ERASED) and l-4 (optedOut) skipped.
        $this->assertCount(1, $env['massInsertBatches']);
        $inserted = $env['massInsertBatches'][0];
        $this->assertCount(2, $inserted);

        $this->assertSame('l-1', $inserted[0]->get('targetId'));
        $this->assertSame('Lead', $inserted[0]->get('targetType'));
        $this->assertTrue((bool) $inserted[0]->get('isTest'));

        $this->assertSame('l-2', $inserted[1]->get('targetId'));
        $this->assertSame('Lead', $inserted[1]->get('targetType'));
        $this->assertTrue((bool) $inserted[1]->get('isTest'));

        // MassEmail status unchanged and not saved.
        $this->assertSame(MassEmail::STATUS_DRAFT, $massEmail->getStatus());
        $this->assertCount(0, $env['savedEntities']);
    }

    public function testThrowsErrorForNonPendingMassEmailWhenNotTest(): void
    {
        $massEmail = $this->createMassEmail('me-err', MassEmail::STATUS_IN_PROCESS);
        $env = $this->createEnvironment();
        $creator = new QueueCreator(
            $env['entityManager'],
            $env['metadata'],
            $env['log'],
            $env['userAclManagerProvider'],
            $env['selectBuilderFactory'],
            $env['idGenerator'],
        );

        $this->expectException(Error::class);
        $this->expectExceptionMessage("Mass Email me-err should has status 'Pending'.");

        $creator->create($massEmail);
    }

    public function testSkipsInactiveCampaignWithNoticeAndNoDbQueries(): void
    {
        $campaign = $this->createCampaign(Campaign::TYPE_EMAIL, Campaign::STATUS_INACTIVE);
        $massEmail = $this->createMassEmail('me-inactive', MassEmail::STATUS_PENDING, $campaign);

        $env = $this->createEnvironment();
        $env['log']->expects($this->once())
            ->method('notice')
            ->with(
                'Skipping mass email {id} queue creation for inactive campaign.',
                ['id' => 'me-inactive']
            );

        $creator = new QueueCreator(
            $env['entityManager'],
            $env['metadata'],
            $env['log'],
            $env['userAclManagerProvider'],
            $env['selectBuilderFactory'],
            $env['idGenerator'],
        );
        $creator->create($massEmail);

        $this->assertCount(0, $env['deleteQueries']);
        $this->assertCount(0, $env['selectQueries']);
        $this->assertCount(0, $env['massInsertBatches']);
        $this->assertCount(0, $env['savedEntities']);
        $this->assertSame(MassEmail::STATUS_PENDING, $massEmail->getStatus());
    }

    public function testSetsStatusCompleteWhenItemListIsEmptyAndSkipsEmailAddressQuery(): void
    {
        $targetList = $this->createTargetList('tl-empty');
        $massEmail = $this->createMassEmail('me-empty', MassEmail::STATUS_PENDING, null, [$targetList]);

        $env = $this->createEnvironment(
            relationMap: ['tl-empty:contacts' => []],
            targetLinkList: ['contacts'],
        );

        $creator = new QueueCreator(
            $env['entityManager'],
            $env['metadata'],
            $env['log'],
            $env['userAclManagerProvider'],
            $env['selectBuilderFactory'],
            $env['idGenerator'],
        );
        $creator->create($massEmail);

        $this->assertCount(1, $env['deleteQueries']);
        $this->assertCount(0, $env['selectQueries']);
        $this->assertCount(0, $env['massInsertBatches']);
        $this->assertCount(1, $env['savedEntities']);
        $this->assertSame(MassEmail::STATUS_COMPLETE, $massEmail->getStatus());
    }

    public function testSetsStatusCompleteWhenItemListNonEmptyButAllFilteredOut(): void
    {
        $targetList = $this->createTargetList('tl-erased');
        $massEmail = $this->createMassEmail('me-erased', MassEmail::STATUS_PENDING, null, [$targetList]);

        $env = $this->createEnvironment(
            relationMap: [
                'tl-erased:contacts' => [
                    $this->createTargetEntity('Contact', 'c-1', 'ERASED:123'),
                ],
            ],
            targetLinkList: ['contacts'],
        );

        $creator = new QueueCreator(
            $env['entityManager'],
            $env['metadata'],
            $env['log'],
            $env['userAclManagerProvider'],
            $env['selectBuilderFactory'],
            $env['idGenerator'],
        );
        $creator->create($massEmail);

        $this->assertCount(1, $env['deleteQueries']);
        // ERASED address skipped before EmailAddress query -> 0 SELECT queries, 0 massInserts.
        $this->assertCount(0, $env['selectQueries']);
        $this->assertCount(0, $env['massInsertBatches']);
        // Hardening semantics: $queuedIds === [] -> STATUS_COMPLETE.
        $this->assertSame(MassEmail::STATUS_COMPLETE, $massEmail->getStatus());
        $this->assertCount(1, $env['savedEntities']);
    }

    public function testGetItemListDeduplicatesExcludingAndTargetListsCaseInsensitivelyAndNumericSafe(): void
    {
        $excludingTl = $this->createTargetList('tl-excl');
        $tl1 = $this->createTargetList('tl-1');
        $tl2 = $this->createTargetList('tl-2');

        $massEmail = $this->createMassEmail(
            'me-dedup',
            MassEmail::STATUS_PENDING,
            null,
            [$tl1, $tl2],
            [$excludingTl],
        );

        $env = $this->createEnvironment(
            relationMap: [
                'tl-excl:contacts' => [
                    $this->createTargetEntity('Contact', 'c-excl-id', 'other@example.com'),
                    $this->createTargetEntity('Contact', 'c-excl-email', 'Excluded@Example.com'),
                ],
                'tl-1:contacts' => [
                    // Excluded by entityType+id
                    $this->createTargetEntity('Contact', 'c-excl-id', 'fresh@example.com'),
                    // Excluded by email (different casing!)
                    $this->createTargetEntity('Contact', 'c-2', 'excluded@example.com'),
                    // Included first occurrence
                    $this->createTargetEntity('Contact', '01', 'Alice@Example.com'),
                    // Numeric-string ID distinct from '01' (must NOT collide!)
                    $this->createTargetEntity('Contact', '1', 'bob@example.com'),
                ],
                'tl-2:contacts' => [
                    // Duplicate email (different casing!) -> skipped
                    $this->createTargetEntity('Contact', 'c-3', 'alice@example.com'),
                    // Duplicate target ID -> skipped
                    $this->createTargetEntity('Contact', '1', 'bob-alt@example.com'),
                    // Unique target -> included
                    $this->createTargetEntity('Contact', 'c-4', 'charlie@example.com'),
                ],
            ],
            emailAddressRows: [],
            targetLinkList: ['contacts'],
        );

        $creator = new QueueCreator(
            $env['entityManager'],
            $env['metadata'],
            $env['log'],
            $env['userAclManagerProvider'],
            $env['selectBuilderFactory'],
            $env['idGenerator'],
        );
        $creator->create($massEmail);

        $this->assertCount(1, $env['massInsertBatches']);
        $targetIds = array_map(
            static fn (Entity $e): string => (string) $e->get('targetId'),
            $env['massInsertBatches'][0]
        );
        $this->assertSame(['01', '1', 'c-4'], $targetIds);
    }

    public function testDuplicateEmailAddressRowsConservativelyOrMergeOptOutAndInvalid(): void
    {
        $targetList = $this->createTargetList('tl-dup-row');
        $massEmail = $this->createMassEmail('me-dup-row', MassEmail::STATUS_PENDING, null, [$targetList]);

        $env = $this->createEnvironment(
            relationMap: [
                'tl-dup-row:contacts' => [
                    $this->createTargetEntity('Contact', 'c-optout-second', 'dup-optout@example.com'),
                    $this->createTargetEntity('Contact', 'c-invalid-second', 'dup-invalid@example.com'),
                    $this->createTargetEntity('Contact', 'c-optout-first', 'dup-first@example.com'),
                    $this->createTargetEntity('Contact', 'c-clean', 'dup-clean@example.com'),
                ],
            ],
            rawEmailAddressRowsSequence: [
                [
                    ['lower' => 'dup-optout@example.com', 'optOut' => 0, 'invalid' => 0],
                    ['lower' => 'dup-optout@example.com', 'optOut' => 1, 'invalid' => 0],
                    ['lower' => 'dup-invalid@example.com', 'optOut' => 0, 'invalid' => 0],
                    ['lower' => 'dup-invalid@example.com', 'optOut' => 0, 'invalid' => 1],
                    ['lower' => 'dup-first@example.com', 'optOut' => 1, 'invalid' => 0],
                    ['lower' => 'dup-first@example.com', 'optOut' => 0, 'invalid' => 0],
                    ['lower' => 'dup-clean@example.com', 'optOut' => 0, 'invalid' => 0],
                    ['lower' => 'dup-clean@example.com', 'optOut' => 0, 'invalid' => 0],
                ],
            ],
            targetLinkList: ['contacts'],
        );

        $creator = new QueueCreator(
            $env['entityManager'],
            $env['metadata'],
            $env['log'],
            $env['userAclManagerProvider'],
            $env['selectBuilderFactory'],
            $env['idGenerator'],
        );
        $creator->create($massEmail);

        $this->assertCount(1, $env['massInsertBatches']);
        $targetIds = array_map(
            static fn (Entity $e): string => (string) $e->get('targetId'),
            $env['massInsertBatches'][0]
        );
        $this->assertSame(['c-clean'], $targetIds);
    }

    public function testUtf8EmailAddressesMatchLowercaseOptOutInvalidAndDeduplication(): void
    {
        $excludingTl = $this->createTargetList('tl-utf8-excl');
        $targetList = $this->createTargetList('tl-utf8');
        $campaign = $this->createCampaign(Campaign::TYPE_EMAIL, Campaign::STATUS_ACTIVE);
        $massEmail = $this->createMassEmail(
            'me-utf8',
            MassEmail::STATUS_PENDING,
            $campaign,
            [$targetList],
            [$excludingTl],
        );

        $env = $this->createEnvironment(
            relationMap: [
                'tl-utf8-excl:contacts' => [
                    $this->createTargetEntity('Contact', 'c-excl', 'EXKLUDIERTÜ@EXAMPLE.COM'),
                ],
                'tl-utf8:contacts' => [
                    $this->createTargetEntity('Contact', 'c-excluded-match', 'exkludiertü@example.com'),
                    $this->createTargetEntity('Contact', 'c-optout', 'MÜLLER@EXAMPLE.COM'),
                    $this->createTargetEntity('Contact', 'c-invalid', 'BJÖRN@EXAMPLE.COM'),
                    $this->createTargetEntity('Contact', 'c-ok', 'JÜRGEN@EXAMPLE.COM'),
                    $this->createTargetEntity('Contact', 'c-ok-dup', 'jürgen@example.com'),
                    $this->createTargetEntity('Contact', 'c-db-case-dup', 'ÅSA@EXAMPLE.COM'),
                ],
            ],
            rawEmailAddressRowsSequence: [
                [
                    ['lower' => 'müller@example.com', 'optOut' => 1, 'invalid' => 0],
                    ['lower' => 'björn@example.com', 'optOut' => 0, 'invalid' => 1],
                    ['lower' => 'jürgen@example.com', 'optOut' => 0, 'invalid' => 0],
                    ['lower' => 'ÅSA@EXAMPLE.COM', 'optOut' => 0, 'invalid' => 0],
                    ['lower' => 'åsa@example.com', 'optOut' => 1, 'invalid' => 0],
                ],
            ],
            targetLinkList: ['contacts'],
        );

        $creator = new QueueCreator(
            $env['entityManager'],
            $env['metadata'],
            $env['log'],
            $env['userAclManagerProvider'],
            $env['selectBuilderFactory'],
            $env['idGenerator'],
        );
        $creator->create($massEmail);

        $this->assertCount(1, $env['selectQueries']);
        $this->assertSame(
            [
                'müller@example.com',
                'mÜller@example.com',
                'björn@example.com',
                'bjÖrn@example.com',
                'jürgen@example.com',
                'jÜrgen@example.com',
                'åsa@example.com',
                'Åsa@example.com',
            ],
            $env['selectQueries'][0]->getRaw()['whereClause']['lower'] ?? null,
        );

        $this->assertCount(1, $env['massInsertBatches']);
        $targetIds = array_map(
            static fn (Entity $e): string => (string) $e->get('targetId'),
            $env['massInsertBatches'][0]
        );
        $this->assertSame(['c-ok'], $targetIds);
    }

    public function testNonAsciiEmailQueriesBothMbLowerAndAsciiLowerVariantsForPostgresqlParity(): void
    {
        $targetList = $this->createTargetList('tl-pg-utf8');
        $massEmail = $this->createMassEmail('me-pg-utf8', MassEmail::STATUS_PENDING, null, [$targetList]);

        $env = $this->createEnvironment(
            relationMap: [
                'tl-pg-utf8:contacts' => [
                    $this->createTargetEntity('Contact', 'c-pg-optout', 'ÜBER@example.com'),
                    $this->createTargetEntity('Contact', 'c-pg-invalid', 'ÖL@EXAMPLE.COM'),
                    $this->createTargetEntity('Contact', 'c-ascii-ok', 'Alice@Example.com'),
                ],
            ],
            rawEmailAddressRowsSequence: [
                [
                    // As persisted by Repositories\EmailAddress using ASCII strtolower() on PG 17:
                    ['lower' => 'Über@example.com', 'optOut' => 't', 'invalid' => 'f'],
                    ['lower' => 'Öl@example.com', 'optOut' => 'f', 'invalid' => 't'],
                    ['lower' => 'alice@example.com', 'optOut' => 'f', 'invalid' => 'f'],
                ],
            ],
            targetLinkList: ['contacts'],
        );

        $creator = new QueueCreator(
            $env['entityManager'],
            $env['metadata'],
            $env['log'],
            $env['userAclManagerProvider'],
            $env['selectBuilderFactory'],
            $env['idGenerator'],
        );
        $creator->create($massEmail);

        $this->assertCount(1, $env['selectQueries']);
        $this->assertSame(
            [
                'über@example.com',
                'Über@example.com',
                'öl@example.com',
                'Öl@example.com',
                'alice@example.com',
            ],
            $env['selectQueries'][0]->getRaw()['whereClause']['lower'] ?? null,
        );

        $this->assertCount(1, $env['massInsertBatches']);
        $targetIds = array_map(
            static fn (Entity $e): string => (string) $e->get('targetId'),
            $env['massInsertBatches'][0]
        );
        $this->assertSame(['c-ascii-ok'], $targetIds);
    }

    public function testThreeArgConstructorUsesDefaultRecordIdGeneratorWithHexAndUuid(): void
    {
        $targetList = $this->createTargetList('tl-bc');
        $massEmailHex = $this->createMassEmail('me-hex', MassEmail::STATUS_PENDING, null, [$targetList]);

        $envHex = $this->createEnvironment(
            relationMap: ['tl-bc:contacts' => [$this->createTargetEntity('Contact', 'c-1', 'a@example.com')]],
            targetLinkList: ['contacts'],
            recordIdType: null,
        );

        $creatorHex = new QueueCreator($envHex['entityManager'], $envHex['metadata'], $envHex['log']);
        $creatorHex->setInjectableFactory($envHex['injectableFactory']);
        $creatorHex->create($massEmailHex);

        $hexId = $envHex['massInsertBatches'][0][0]->getId();
        $this->assertMatchesRegularExpression('/^[0-9a-f]{17}$/i', $hexId);

        $massEmailUuid = $this->createMassEmail('me-uuid', MassEmail::STATUS_PENDING, null, [$targetList]);

        $envUuid = $this->createEnvironment(
            relationMap: ['tl-bc:contacts' => [$this->createTargetEntity('Contact', 'c-2', 'b@example.com')]],
            targetLinkList: ['contacts'],
            recordIdType: 'uuid4',
        );

        $creatorUuid = new QueueCreator($envUuid['entityManager'], $envUuid['metadata'], $envUuid['log']);
        $creatorUuid->setInjectableFactory($envUuid['injectableFactory']);
        $creatorUuid->create($massEmailUuid);

        $uuid = $envUuid['massInsertBatches'][0][0]->getId();
        $this->assertMatchesRegularExpression(
            '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i',
            $uuid
        );
    }

    public function testGeneratedQueriesComposeCleanlyOnMysqlAndPostgresql(): void
    {
        $targetList = $this->createTargetList('tl-sql');
        $campaign = $this->createCampaign(Campaign::TYPE_EMAIL, Campaign::STATUS_ACTIVE);
        $massEmail = $this->createMassEmail('me-sql', MassEmail::STATUS_PENDING, $campaign, [$targetList]);

        $targets = [
            $this->createTargetEntity('Contact', 'c-1', 'Alice@Example.com'),
            $this->createTargetEntity('Lead', 'l-2', 'Bob@Example.com'),
        ];

        $env = $this->createEnvironment(
            relationMap: ['tl-sql:contacts' => $targets],
            emailAddressRows: [
                'alice@example.com' => ['lower' => 'alice@example.com', 'optOut' => 'f', 'invalid' => 'f'],
                'bob@example.com' => ['lower' => 'bob@example.com', 'optOut' => 0, 'invalid' => 0],
            ],
            targetLinkList: ['contacts'],
        );

        $creator = new QueueCreator(
            $env['entityManager'],
            $env['metadata'],
            $env['log'],
            $env['userAclManagerProvider'],
            $env['selectBuilderFactory'],
            $env['idGenerator'],
        );
        $creator->create($massEmail);

        $mysqlComposer = $this->createMysqlComposer();
        $pgComposer = $this->createPostgresqlComposer();

        // 1. Verify batched EmailAddress SELECT SQL on both dialects.
        $this->assertCount(1, $env['selectQueries']);
        $selectQuery = $env['selectQueries'][0];

        $mysqlSelect = $mysqlComposer->compose($selectQuery);
        $this->assertStringContainsString('FROM `email_address`', $mysqlSelect);
        $this->assertStringContainsString('email_address.lower AS `lower`', $mysqlSelect);
        $this->assertStringContainsString('email_address.opt_out AS `optOut`', $mysqlSelect);
        $this->assertStringContainsString('email_address.invalid AS `invalid`', $mysqlSelect);
        $this->assertStringContainsString("email_address.lower IN ('alice@example.com','bob@example.com')", $mysqlSelect);
        $this->assertStringContainsString('email_address.deleted = 0', $mysqlSelect);

        $pgSelect = $pgComposer->compose($selectQuery);
        $this->assertStringContainsString('FROM "email_address"', $pgSelect);
        $this->assertStringContainsString('"email_address"."lower" AS "lower"', $pgSelect);
        $this->assertStringContainsString('"email_address"."opt_out" AS "optOut"', $pgSelect);
        $this->assertStringContainsString('"email_address"."invalid" AS "invalid"', $pgSelect);
        $this->assertStringContainsString("\"email_address\".\"lower\" IN ('alice@example.com','bob@example.com')", $pgSelect);
        $this->assertStringContainsString('"email_address"."deleted" = false', $pgSelect);

        // 2. Verify cleanup DELETE SQL on both dialects.
        $this->assertCount(1, $env['deleteQueries']);
        $deleteQuery = $env['deleteQueries'][0];

        $mysqlDelete = $mysqlComposer->compose($deleteQuery);
        $this->assertStringContainsString('DELETE FROM `email_queue_item`', $mysqlDelete);
        $this->assertStringContainsString("mass_email_id = 'me-sql'", $mysqlDelete);

        $pgDelete = $pgComposer->compose($deleteQuery);
        $this->assertStringContainsString('DELETE FROM "email_queue_item"', $pgDelete);
        $this->assertStringContainsString("\"email_queue_item\".\"mass_email_id\" = 'me-sql'", $pgDelete);

        // 3. Verify multi-row EmailQueueItem INSERT SQL via real BaseMapper::massInsert() on both dialects.
        $this->assertCount(1, $env['insertQueries']);
        $insertQuery = $env['insertQueries'][0];

        $mysqlInsert = $mysqlComposer->compose($insertQuery);
        $this->assertStringContainsString('INSERT INTO `email_queue_item`', $mysqlInsert);
        $this->assertStringContainsString('`id`', $mysqlInsert);
        $this->assertStringContainsString('`mass_email_id`', $mysqlInsert);
        $this->assertStringContainsString('`status`', $mysqlInsert);
        $this->assertStringContainsString('`attempt_count`', $mysqlInsert);
        $this->assertStringContainsString('`target_id`', $mysqlInsert);
        $this->assertStringContainsString('`target_type`', $mysqlInsert);
        $this->assertStringContainsString('`created_at`', $mysqlInsert);
        $this->assertStringContainsString('`is_test`', $mysqlInsert);
        $this->assertStringContainsString('`deleted`', $mysqlInsert);
        $this->assertStringContainsString("'gen-id-1'", $mysqlInsert);
        $this->assertStringContainsString("'gen-id-2'", $mysqlInsert);
        $this->assertStringContainsString("'c-1'", $mysqlInsert);
        $this->assertStringContainsString("'l-2'", $mysqlInsert);

        $pgInsert = $pgComposer->compose($insertQuery);
        $this->assertStringContainsString('INSERT INTO "email_queue_item"', $pgInsert);
        $this->assertStringContainsString('"id"', $pgInsert);
        $this->assertStringContainsString('"mass_email_id"', $pgInsert);
        $this->assertStringContainsString('"created_at"', $pgInsert);
        $this->assertStringContainsString('"is_test"', $pgInsert);
        $this->assertStringContainsString('"deleted"', $pgInsert);
        $this->assertStringContainsString('false', $pgInsert);
        $this->assertStringContainsString("'gen-id-1'", $pgInsert);
        $this->assertStringContainsString("'gen-id-2'", $pgInsert);
    }

    public function testExact500TargetsUsesSingleSelectAndSingleMassInsert(): void
    {
        $targetList = $this->createTargetList('tl-500');
        $campaign = $this->createCampaign(Campaign::TYPE_EMAIL, Campaign::STATUS_ACTIVE);
        $massEmail = $this->createMassEmail('me-500', MassEmail::STATUS_PENDING, $campaign, [$targetList]);

        $targets = [];

        for ($i = 1; $i <= 500; $i++) {
            $targets[] = $this->createTargetEntity('Contact', "c-{$i}", "exact{$i}@example.com");
        }

        $env = $this->createEnvironment(
            relationMap: ['tl-500:contacts' => $targets],
            targetLinkList: ['contacts'],
        );

        $creator = new QueueCreator(
            $env['entityManager'],
            $env['metadata'],
            $env['log'],
            $env['userAclManagerProvider'],
            $env['selectBuilderFactory'],
            $env['idGenerator'],
        );
        $creator->create($massEmail);

        $this->assertCount(1, $env['selectQueries']);
        $this->assertCount(1, $env['massInsertBatches']);
        $this->assertCount(500, $env['massInsertBatches'][0]);
        $this->assertCount(1, $env['insertQueries']);
    }

    public function testAllCandidatesFilteredByOptOutAndInvalidSkipsMassInsert(): void
    {
        $targetList = $this->createTargetList('tl-all-filtered');
        $campaign = $this->createCampaign(Campaign::TYPE_EMAIL, Campaign::STATUS_ACTIVE);
        $massEmail = $this->createMassEmail('me-filtered', MassEmail::STATUS_PENDING, $campaign, [$targetList]);

        $env = $this->createEnvironment(
            relationMap: [
                'tl-all-filtered:contacts' => [
                    $this->createTargetEntity('Contact', 'c-1', 'opted@example.com'),
                    $this->createTargetEntity('Contact', 'c-2', 'bad@example.com'),
                ],
            ],
            emailAddressRows: [
                'opted@example.com' => ['lower' => 'opted@example.com', 'optOut' => 1, 'invalid' => 0],
                'bad@example.com' => ['lower' => 'bad@example.com', 'optOut' => 0, 'invalid' => 1],
            ],
            targetLinkList: ['contacts'],
        );

        $creator = new QueueCreator(
            $env['entityManager'],
            $env['metadata'],
            $env['log'],
            $env['userAclManagerProvider'],
            $env['selectBuilderFactory'],
            $env['idGenerator'],
        );
        $creator->create($massEmail);

        $this->assertCount(1, $env['selectQueries']);
        $this->assertCount(0, $env['massInsertBatches']);
        $this->assertCount(0, $env['insertQueries']);
        $this->assertSame(MassEmail::STATUS_COMPLETE, $massEmail->getStatus());
        $this->assertCount(1, $env['savedEntities']);
    }

    public function testCreateForTestReturnsBatchGeneratedQueueItemIdsAndEnforcesTargetAcl(): void
    {
        $massEmail = $this->createMassEmail('me-test-acl', MassEmail::STATUS_DRAFT);

        $allowedTarget = $this->createTargetEntity('Contact', 'c-allowed', 'allowed@example.com');
        $deniedTarget = $this->createTargetEntity('Contact', 'c-denied', 'denied@example.com');

        $env = $this->createEnvironment(
            emailAddressRows: [
                'allowed@example.com' => ['lower' => 'allowed@example.com', 'optOut' => 0, 'invalid' => 0],
                'denied@example.com' => ['lower' => 'denied@example.com', 'optOut' => 0, 'invalid' => 0],
            ],
            canReadEntityCallback: static fn (Entity $entity): bool => $entity->getId() !== 'c-denied',
        );

        $creator = new QueueCreator(
            $env['entityManager'],
            $env['metadata'],
            $env['log'],
            $env['userAclManagerProvider'],
            $env['selectBuilderFactory'],
            $env['idGenerator'],
        );

        $ids = $creator->createForTest($massEmail, [$allowedTarget, $deniedTarget]);

        $this->assertSame(['gen-id-1'], $ids);
        $this->assertCount(1, $env['selectQueries']);
        $this->assertSame(['allowed@example.com'], $env['selectQueries'][0]->getRaw()['whereClause']['lower'] ?? null);
        $this->assertCount(1, $env['massInsertBatches']);
        $this->assertCount(1, $env['massInsertBatches'][0]);
        $this->assertSame('c-allowed', $env['massInsertBatches'][0][0]->get('targetId'));
        $this->assertCount(0, $env['savedEntities']);
    }

    public function testUnauthorizedActorMarksMassEmailFailedWithoutQueryingEmailAddressesOrMassInsert(): void
    {
        $targetList = $this->createTargetList('tl-unauth');
        $massEmail = $this->createMassEmail('me-unauth', MassEmail::STATUS_PENDING, null, [$targetList]);

        $env = $this->createEnvironment(
            relationMap: ['tl-unauth:contacts' => [$this->createTargetEntity('Contact', 'c-1', 'a@example.com')]],
            targetLinkList: ['contacts'],
            actingUserActive: false,
        );

        $creator = new QueueCreator(
            $env['entityManager'],
            $env['metadata'],
            $env['log'],
            $env['userAclManagerProvider'],
            $env['selectBuilderFactory'],
            $env['idGenerator'],
        );
        $creator->create($massEmail);

        $this->assertSame(MassEmail::STATUS_FAILED, $massEmail->getStatus());
        $this->assertCount(0, $env['deleteQueries']);
        $this->assertCount(0, $env['selectQueries']);
        $this->assertCount(0, $env['massInsertBatches']);
        $this->assertCount(1, $env['savedEntities']);
        $this->assertSame([SaveOption::SKIP_MODIFIED_BY => true], $env['saveOptions'][0] ?? null);
    }

    public function testAlreadyClaimedMassEmailSkipsCleanupQueriesAndMassInsert(): void
    {
        $targetList = $this->createTargetList('tl-claimed');
        $massEmail = $this->createMassEmail('me-claimed', MassEmail::STATUS_PENDING, null, [$targetList]);

        $env = $this->createEnvironment(
            relationMap: ['tl-claimed:contacts' => [$this->createTargetEntity('Contact', 'c-1', 'a@example.com')]],
            targetLinkList: ['contacts'],
            claimSucceeds: false,
        );

        $creator = new QueueCreator(
            $env['entityManager'],
            $env['metadata'],
            $env['log'],
            $env['userAclManagerProvider'],
            $env['selectBuilderFactory'],
            $env['idGenerator'],
        );
        $creator->create($massEmail);

        $this->assertSame(MassEmail::STATUS_PENDING, $massEmail->getStatus());
        $this->assertCount(0, $env['deleteQueries']);
        $this->assertCount(0, $env['selectQueries']);
        $this->assertCount(0, $env['massInsertBatches']);
        $this->assertCount(0, $env['savedEntities']);
    }

    public function testEnforcesOptOutAndInvalidUnderMariaDbAiPadSpaceCollationWithoutPgCsFalseBlocks(): void
    {
        $targetList = $this->createTargetList('tl-ai-pad');
        $campaign = $this->createCampaign(Campaign::TYPE_EMAIL, Campaign::STATUS_ACTIVE);
        $massEmail = $this->createMassEmail('me-ai-pad', MassEmail::STATUS_PENDING, $campaign, [$targetList]);

        $targets = [
            $this->createTargetEntity('Contact', 'c-accent', 'Müller@Example.com'),
            $this->createTargetEntity('Contact', 'c-pad', 'alice@example.com'),
            $this->createTargetEntity('Contact', 'c-clean', 'clean@example.com'),
        ];

        // Sequence 0: batch IN() query under MariaDB AI/PAD-SPACE returns 'muller@example.com' (optOut=1)
        // and 'alice@example.com ' (invalid=1) instead of exact keys 'müller@example.com' and 'alice@example.com'.
        // Subsequent single-address DB-native fallback queries:
        // - 'müller@example.com' -> matches optOut=1 row
        // - 'alice@example.com' -> matches invalid=1 row
        // - 'clean@example.com' -> returns [] (allowed!)
        $envMaria = $this->createEnvironment(
            relationMap: ['tl-ai-pad:contacts' => $targets],
            rawEmailAddressRowsSequence: [
                [
                    ['lower' => 'muller@example.com', 'optOut' => 1, 'invalid' => 0],
                    ['lower' => 'alice@example.com ', 'optOut' => 0, 'invalid' => 1],
                ],
                [
                    ['lower' => 'muller@example.com', 'optOut' => 1, 'invalid' => 0],
                ],
                [
                    ['lower' => 'alice@example.com ', 'optOut' => 0, 'invalid' => 1],
                ],
                [],
            ],
            targetLinkList: ['contacts'],
        );

        $creatorMaria = new QueueCreator(
            $envMaria['entityManager'],
            $envMaria['metadata'],
            $envMaria['log'],
            $envMaria['userAclManagerProvider'],
            $envMaria['selectBuilderFactory'],
            $envMaria['idGenerator'],
        );
        $creatorMaria->create($massEmail);

        $queuedMaria = [];
        foreach ($envMaria['massInsertBatches'] as $batch) {
            foreach ($batch as $item) {
                $queuedMaria[] = $item->get('targetId');
            }
        }

        // Neither AI-matched opted-out 'c-accent' nor PAD-SPACE-matched invalid 'c-pad' may be queued!
        $this->assertSame(['c-clean'], $queuedMaria);

        // PostgreSQL CS counterpart: batch returned an exact row for 'muller@example.com' (optOut=1),
        // while single-address DB-native fallback for 'müller@example.com' returns [] -> 'c-accent-pg' MUST NOT be falsely blocked!
        $massEmailPg = $this->createMassEmail('me-pg-cs', MassEmail::STATUS_PENDING, $campaign, [$targetList]);
        $envPg = $this->createEnvironment(
            relationMap: [
                'tl-ai-pad:contacts' => [
                    $this->createTargetEntity('Contact', 'c-ascii-optout', 'muller@example.com'),
                    $this->createTargetEntity('Contact', 'c-accent-pg', 'müller@example.com'),
                ],
            ],
            rawEmailAddressRowsSequence: [
                [
                    ['lower' => 'muller@example.com', 'optOut' => 1, 'invalid' => 0],
                ],
                [],
            ],
            targetLinkList: ['contacts'],
        );

        $creatorPg = new QueueCreator(
            $envPg['entityManager'],
            $envPg['metadata'],
            $envPg['log'],
            $envPg['userAclManagerProvider'],
            $envPg['selectBuilderFactory'],
            $envPg['idGenerator'],
        );
        $creatorPg->create($massEmailPg);

        $queuedPg = [];
        foreach ($envPg['massInsertBatches'] as $batch) {
            foreach ($batch as $item) {
                $queuedPg[] = $item->get('targetId');
            }
        }

        $this->assertSame(['c-accent-pg'], $queuedPg);

        // Case C (F1-A): CS + PAD-SPACE DB stores ASCII-lowercased 'Über@example.com ' (optOut=1).
        // Batch returns 'Über@example.com '; fallback for 'über@example.com' misses,
        // so fallback MUST still query raw 'Über@example.com' (NOT skip due to folded dedup)!
        $massEmailCsPad = $this->createMassEmail('me-cs-pad', MassEmail::STATUS_PENDING, $campaign, [$targetList]);
        $envCsPad = $this->createEnvironment(
            relationMap: [
                'tl-ai-pad:contacts' => [
                    $this->createTargetEntity('Contact', 'c-cs-pad-optout', 'ÜBER@example.com'),
                ],
            ],
            rawEmailAddressRowsSequence: [
                // 0: batch IN(['über@example.com', 'Über@example.com']) returns trailing-space row
                [['lower' => 'Über@example.com ', 'optOut' => 1, 'invalid' => 0]],
                // 1: fallback for 'über@example.com' misses on CS DB
                [],
                // 2: fallback for 'Über@example.com' hits 'Über@example.com ' (optOut=1)
                [['lower' => 'Über@example.com ', 'optOut' => 1, 'invalid' => 0]],
            ],
            targetLinkList: ['contacts'],
        );
        $creatorCsPad = new QueueCreator(
            $envCsPad['entityManager'],
            $envCsPad['metadata'],
            $envCsPad['log'],
            $envCsPad['userAclManagerProvider'],
            $envCsPad['selectBuilderFactory'],
            $envCsPad['idGenerator'],
        );
        $creatorCsPad->create($massEmailCsPad);
        $this->assertSame([], $envCsPad['massInsertBatches'], 'ASCII-lowercased fallback must not be skipped after mb_strtolower miss');

        // Case D (F1-B): Exact clean row ('alice@example.com', optOut=0) AND collation-equivalent
        // opted-out row ('alice@example.com ', optOut=1) coexist in DB -> MUST NOT bypass optOut!
        $massEmailDup = $this->createMassEmail('me-dup-pad', MassEmail::STATUS_PENDING, $campaign, [$targetList]);
        $envDup = $this->createEnvironment(
            relationMap: [
                'tl-ai-pad:contacts' => [
                    $this->createTargetEntity('Contact', 'c-alice-dup', 'alice@example.com'),
                ],
            ],
            rawEmailAddressRowsSequence: [
                // 0: batch returns exact clean row + unmatched trailing-space optOut=1 row
                [
                    ['lower' => 'alice@example.com', 'optOut' => 0, 'invalid' => 0],
                    ['lower' => 'alice@example.com ', 'optOut' => 1, 'invalid' => 0],
                ],
                // 1: fallback for 'alice@example.com' returns both rows under MariaDB PAD-SPACE
                [
                    ['lower' => 'alice@example.com', 'optOut' => 0, 'invalid' => 0],
                    ['lower' => 'alice@example.com ', 'optOut' => 1, 'invalid' => 0],
                ],
            ],
            targetLinkList: ['contacts'],
        );
        $creatorDup = new QueueCreator(
            $envDup['entityManager'],
            $envDup['metadata'],
            $envDup['log'],
            $envDup['userAclManagerProvider'],
            $envDup['selectBuilderFactory'],
            $envDup['idGenerator'],
        );
        $creatorDup->create($massEmailDup);
        $this->assertSame([], $envDup['massInsertBatches'], 'Exact clean row must not mask collation-equivalent optOut=1 duplicate row');
    }

    /**
     * @param array<string, list<Entity>> $relationMap Keyed by "{$targetListId}:{$link}".
     * @param array<string, array<string, mixed>> $emailAddressRows Keyed by lowercased email.
     * @param list<list<array<string, mixed>>>|null $rawEmailAddressRowsSequence Optional raw rows per SELECT call.
     * @param list<string> $targetLinkList
     * @param ?callable(Entity): bool $canReadEntityCallback
     * @return array{
     *     entityManager: EntityManager,
     *     metadata: Metadata,
     *     log: Log&\PHPUnit\Framework\MockObject\MockObject,
     *     userAclManagerProvider: UserAclManagerProvider,
     *     selectBuilderFactory: SelectBuilderFactory,
     *     injectableFactory: InjectableFactory,
     *     idGenerator: RecordIdGenerator,
     *     selectQueries: list<Select>,
     *     deleteQueries: list<Delete>,
     *     insertQueries: list<Insert>,
     *     massInsertBatches: list<list<Entity>>,
     *     savedEntities: list<Entity>,
     *     saveOptions: list<array<string, mixed>>,
     *     relationWheres: array<string, list<array<string, mixed>>>,
     *     getByAddressCalls: int,
     * }
     */
    private function createEnvironment(
        array $relationMap = [],
        array $emailAddressRows = [],
        ?array $rawEmailAddressRowsSequence = null,
        array $targetLinkList = ['accounts', 'contacts', 'leads', 'users'],
        ?string $recordIdType = null,
        bool $claimSucceeds = true,
        bool $actingUserActive = true,
        ?callable $canReadEntityCallback = null,
    ): array {
        $state = [
            'selectQueries' => [],
            'deleteQueries' => [],
            'insertQueries' => [],
            'massInsertBatches' => [],
            'savedEntities' => [],
            'saveOptions' => [],
            'relationWheres' => [],
            'getByAddressCalls' => 0,
            'selectCallIndex' => 0,
            'idCounter' => 0,
        ];

        $selectQueries = &$state['selectQueries'];
        $deleteQueries = &$state['deleteQueries'];
        $insertQueries = &$state['insertQueries'];
        $massInsertBatches = &$state['massInsertBatches'];
        $savedEntities = &$state['savedEntities'];
        $saveOptions = &$state['saveOptions'];
        $relationWheres = &$state['relationWheres'];
        $getByAddressCalls = &$state['getByAddressCalls'];

        $queryBuilder = new QueryBuilder();

        $queryExecutor = $this->createMock(QueryExecutor::class);
        $queryExecutor->method('execute')->willReturnCallback(
            function (Query $query) use (&$state, $emailAddressRows, $rawEmailAddressRowsSequence): PDOStatement {
                if ($query instanceof Delete) {
                    $state['deleteQueries'][] = $query;

                    return $this->createStatementFromRows([]);
                }

                if ($query instanceof Insert) {
                    $state['insertQueries'][] = $query;

                    return $this->createStatementFromRows([]);
                }

                if ($query instanceof Select) {
                    $state['selectQueries'][] = $query;
                    $callIdx = $state['selectCallIndex']++;

                    if ($rawEmailAddressRowsSequence !== null) {
                        $rows = $rawEmailAddressRowsSequence[$callIdx] ?? [];

                        return $this->createStatementFromRows($rows);
                    }

                    $lowerFilter = $query->getRaw()['whereClause']['lower'] ?? [];
                    $rows = [];

                    if (is_array($lowerFilter)) {
                        foreach ($lowerFilter as $lower) {
                            if (is_string($lower) && isset($emailAddressRows[$lower])) {
                                $rows[] = $emailAddressRows[$lower];
                            }
                        }
                    }

                    return $this->createStatementFromRows($rows);
                }

                return $this->createStatementFromRows([]);
            }
        );

        $entityFactory = $this->createTestEntityFactory();
        $collectionFactory = $this->createMock(CollectionFactory::class);

        $realBaseMapper = new BaseMapper(
            $this->createMockPdo(),
            $entityFactory,
            $collectionFactory,
            $this->ormMetadata,
            $queryExecutor,
        );

        $mapper = $this->createMock(BaseMapper::class);
        $mapper->method('massInsert')->willReturnCallback(
            static function (Collection $collection) use (&$state, $realBaseMapper): void {
                $batch = [];

                foreach ($collection as $entity) {
                    $batch[] = $entity;
                }

                $state['massInsertBatches'][] = $batch;

                // Execute real BaseMapper::massInsert to produce and capture the real Insert query.
                $realBaseMapper->massInsert($collection);
            }
        );

        $emailAddressRepository = $this->createMock(EmailAddressRepository::class);
        $emailAddressRepository->method('getByAddress')->willReturnCallback(
            static function () use (&$state): ?EmailAddress {
                $state['getByAddressCalls']++;

                return null;
            }
        );

        $actingUser = $this->createMock(User::class);
        $actingUser->method('getId')->willReturn('user-1');
        $actingUser->method('isActive')->willReturn($actingUserActive);
        $actingUser->method('isPortal')->willReturn(false);
        $actingUser->method('isSystem')->willReturn(false);
        $actingUser->method('get')->willReturnCallback(
            static fn (string $attribute): mixed => match ($attribute) {
                'deleted' => false,
                default => null,
            }
        );

        $userRepository = $this->createMock(RDBRepository::class);
        $userRepository->method('getById')->willReturn($actingUser);
        $userRepository->method('clone')->willReturnCallback(
            function () use ($actingUser): RDBSelectBuilder {
                $sb = $this->createMock(RDBSelectBuilder::class);
                $sb->method('findOne')->willReturn($actingUser);

                return $sb;
            }
        );

        $massEmailRepository = $this->createMock(RDBRepository::class);
        $massEmailRepository->method('forUpdate')->willReturnCallback(
            function () use ($claimSucceeds): RDBSelectBuilder {
                $capturedWhere = [];
                $sb = $this->createMock(RDBSelectBuilder::class);
                $sb->method('where')->willReturnCallback(
                    static function (array $where) use (&$capturedWhere, $sb): RDBSelectBuilder {
                        $capturedWhere = $where;

                        return $sb;
                    }
                );
                $sb->method('findOne')->willReturnCallback(
                    function () use (&$capturedWhere, $claimSucceeds): ?MassEmail {
                        if (!$claimSucceeds) {
                            return null;
                        }

                        $id = $capturedWhere['id'] ?? null;
                        $status = $capturedWhere['status'] ?? null;

                        if (!is_string($id) || !isset($this->massEmailsById[$id])) {
                            return null;
                        }

                        $entity = $this->massEmailsById[$id];

                        if (is_string($status) && $entity->getStatus() !== $status) {
                            return null;
                        }

                        return $entity;
                    }
                );

                return $sb;
            }
        );

        $buildRelation = function (Entity $entity, string $link) use (&$state, $relationMap): RDBRelation {
            $key = $entity->getId() . ':' . $link;
            $entities = $relationMap[$key] ?? [];

            $builder = $this->createMock(RDBRelationSelectBuilder::class);
            $builder->method('sth')->willReturnSelf();
            $builder->method('select')->willReturnSelf();
            $builder->method('where')->willReturnCallback(
                static function ($clause = []) use (&$state, $key, $builder): RDBRelationSelectBuilder {
                    if (is_array($clause)) {
                        $state['relationWheres'][$key][] = $clause;
                    }

                    return $builder;
                }
            );

            $sthCollection = $this->createMock(SthCollection::class);
            $sthCollection->method('getIterator')->willReturn(new \ArrayIterator($entities));
            $builder->method('find')->willReturn($sthCollection);

            $relation = $this->createMock(RDBRelation::class);
            $relation->method('sth')->willReturn($builder);
            $relation->method('select')->willReturn($builder);
            $relation->method('clone')->willReturn($builder);

            return $relation;
        };

        $targetListRepository = $this->createMock(RDBRepository::class);
        $targetListRepository->method('getRelation')->willReturnCallback($buildRelation);

        $transactionManager = $this->createMock(TransactionManager::class);
        $transactionManager->method('run')->willReturnCallback(
            static fn (Closure $callback): mixed => $callback()
        );

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getQueryBuilder')->willReturn($queryBuilder);
        $entityManager->method('getQueryExecutor')->willReturn($queryExecutor);
        $entityManager->method('getMapper')->willReturn($mapper);
        $entityManager->method('getDefs')->willReturn($this->ormMetadata->getDefs());
        $entityManager->method('getTransactionManager')->willReturn($transactionManager);
        $entityManager->method('getRDBRepositoryByClass')->willReturnCallback(
            static function (string $className) use ($massEmailRepository, $userRepository): RDBRepository {
                return match ($className) {
                    MassEmail::class => $massEmailRepository,
                    User::class => $userRepository,
                    default => throw new \RuntimeException("Unexpected getRDBRepositoryByClass({$className})"),
                };
            }
        );
        $entityManager->method('getRDBRepository')->willReturnCallback(
            static function (string $entityType) use ($targetListRepository): RDBRepository {
                if ($entityType === TargetList::ENTITY_TYPE) {
                    return $targetListRepository;
                }

                throw new \RuntimeException("Unexpected getRDBRepository({$entityType})");
            }
        );
        $entityManager->method('getRepository')->willReturnCallback(
            static function (string $entityType) use ($emailAddressRepository): EmailAddressRepository {
                if ($entityType === EmailAddress::ENTITY_TYPE) {
                    return $emailAddressRepository;
                }

                throw new \RuntimeException("Unexpected repository request: {$entityType}");
            }
        );

        $ormMetadata = $this->ormMetadata;
        $entityManager->method('getNewEntity')->willReturnCallback(
            static function (string $entityType) use ($ormMetadata): Entity {
                $defs = $ormMetadata->get($entityType) ?? ['attributes' => [], 'relations' => []];

                if ($entityType === EmailQueueItem::ENTITY_TYPE) {
                    $entity = new EmailQueueItem($entityType, $defs);
                    $entity->populateDefaults();

                    return $entity;
                }

                $entity = new BaseEntity($entityType, $defs);
                $entity->populateDefaults();

                return $entity;
            }
        );

        $entityManager->method('saveEntity')->willReturnCallback(
            static function (Entity $entity, array $options = []) use (&$state): void {
                $state['savedEntities'][] = $entity;
                $state['saveOptions'][] = $options;
            }
        );

        $entityManager->method('getRelation')->willReturnCallback($buildRelation);

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('checkEntityRead')->willReturnCallback(
            static function (User $user, Entity $entity) use ($canReadEntityCallback): bool {
                if ($canReadEntityCallback !== null) {
                    return $canReadEntityCallback($entity);
                }

                return true;
            }
        );
        $aclManager->method('checkScope')->willReturn(true);
        $aclManager->method('checkField')->willReturn(true);

        $userAclManagerProvider = $this->createMock(UserAclManagerProvider::class);
        $userAclManagerProvider->method('get')->willReturn($aclManager);

        $selectBuilderFactory = $this->createMock(SelectBuilderFactory::class);
        $selectBuilderFactory->method('create')->willReturnCallback(
            function () use ($queryBuilder): SelectBuilder {
                $fromEntityType = 'Contact';
                $sb = $this->createMock(SelectBuilder::class);
                $sb->method('from')->willReturnCallback(
                    static function (string $entityType) use (&$fromEntityType, $sb): SelectBuilder {
                        $fromEntityType = $entityType;

                        return $sb;
                    }
                );
                $sb->method('forUser')->willReturnSelf();
                $sb->method('withAccessControlFilter')->willReturnSelf();
                $sb->method('build')->willReturnCallback(
                    static function () use ($queryBuilder, &$fromEntityType): Select {
                        return $queryBuilder->select()->from($fromEntityType)->build();
                    }
                );

                return $sb;
            }
        );

        $injectableFactory = $this->createMock(InjectableFactory::class);
        $injectableFactory->method('create')->willReturnCallback(
            static function (string $className) use ($userAclManagerProvider, $selectBuilderFactory): object {
                return match ($className) {
                    UserAclManagerProvider::class => $userAclManagerProvider,
                    SelectBuilderFactory::class => $selectBuilderFactory,
                    default => throw new \RuntimeException("Unexpected InjectableFactory::create({$className})"),
                };
            }
        );

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')->willReturnCallback(
            static function (mixed $key) use ($targetLinkList, $recordIdType): mixed {
                if ($key === ['scopes', 'TargetList', 'targetLinkList']) {
                    return $targetLinkList;
                }

                if ($key === ['app', 'recordId', 'type']) {
                    return $recordIdType;
                }

                return null;
            }
        );

        $log = $this->createMock(Log::class);

        $idGenerator = $this->createMock(RecordIdGenerator::class);
        $idGenerator->method('generate')->willReturnCallback(
            static function () use (&$state): string {
                $state['idCounter']++;

                return 'gen-id-' . $state['idCounter'];
            }
        );

        return [
            'entityManager' => $entityManager,
            'metadata' => $metadata,
            'log' => $log,
            'userAclManagerProvider' => $userAclManagerProvider,
            'selectBuilderFactory' => $selectBuilderFactory,
            'injectableFactory' => $injectableFactory,
            'idGenerator' => $idGenerator,
            'selectQueries' => &$selectQueries,
            'deleteQueries' => &$deleteQueries,
            'insertQueries' => &$insertQueries,
            'massInsertBatches' => &$massInsertBatches,
            'savedEntities' => &$savedEntities,
            'saveOptions' => &$saveOptions,
            'relationWheres' => &$relationWheres,
            'getByAddressCalls' => &$getByAddressCalls,
        ];
    }

    /**
     * @param list<array<string, mixed>> $rows
     */
    private function createStatementFromRows(array $rows): PDOStatement
    {
        $index = 0;
        $statement = $this->createMock(PDOStatement::class);
        $statement->method('fetch')->willReturnCallback(
            static function () use ($rows, &$index): array|false {
                if (!isset($rows[$index])) {
                    return false;
                }

                return $rows[$index++];
            }
        );

        return $statement;
    }

    /**
     * @param list<TargetList> $targetLists
     * @param list<TargetList> $excludingTargetLists
     */
    private function createMassEmail(
        string $id,
        string $status,
        ?Campaign $campaign = null,
        array $targetLists = [],
        array $excludingTargetLists = [],
        ?EmailTemplate $emailTemplate = null,
        ?string $createdById = 'user-1',
        ?string $modifiedById = null,
    ): MassEmail {
        $defs = $this->ormMetadata->get(MassEmail::ENTITY_TYPE) ?? ['attributes' => [], 'relations' => []];

        $massEmail = $this->getMockBuilder(MassEmail::class)
            ->setConstructorArgs([MassEmail::ENTITY_TYPE, $defs])
            ->onlyMethods(['getCampaign', 'getEmailTemplate', 'getTargetLists', 'getExcludingTargetLists'])
            ->getMock();

        $massEmail->set('id', $id);
        $massEmail->setStatus($status);
        $massEmail->set('createdById', $createdById);
        $massEmail->set('modifiedById', $modifiedById);

        $massEmail->method('getCampaign')->willReturn($campaign);
        $massEmail->method('getEmailTemplate')->willReturn(
            $emailTemplate ?? $this->createMock(EmailTemplate::class)
        );
        $massEmail->method('getTargetLists')->willReturn(new EntityCollection($targetLists, TargetList::ENTITY_TYPE));
        $massEmail->method('getExcludingTargetLists')->willReturn(
            new EntityCollection($excludingTargetLists, TargetList::ENTITY_TYPE)
        );

        $this->massEmailsById[$id] = $massEmail;

        return $massEmail;
    }

    private function createCampaign(string $type, string $status): Campaign
    {
        $defs = $this->ormMetadata->get(Campaign::ENTITY_TYPE) ?? ['attributes' => [], 'relations' => []];
        $campaign = new Campaign(Campaign::ENTITY_TYPE, $defs);
        $campaign->set('type', $type);
        $campaign->set('status', $status);

        return $campaign;
    }

    private function createTargetList(string $id): TargetList
    {
        $defs = $this->ormMetadata->get(TargetList::ENTITY_TYPE) ?? ['attributes' => [], 'relations' => []];
        $targetList = new TargetList(TargetList::ENTITY_TYPE, $defs);
        $targetList->set('id', $id);

        return $targetList;
    }

    private function createTargetEntity(string $entityType, string $id, ?string $emailAddress): Entity
    {
        $entity = new BaseEntity($entityType, [
            'attributes' => [
                'id' => ['type' => AttributeType::ID],
                'emailAddress' => ['type' => AttributeType::VARCHAR],
            ],
            'relations' => [],
        ]);
        $entity->set('id', $id);
        $entity->set('emailAddress', $emailAddress);

        return $entity;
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

                if ($entityType === EmailQueueItem::ENTITY_TYPE) {
                    return new EmailQueueItem($entityType, $defs);
                }

                return new BaseEntity($entityType, $defs);
            }
        );

        return $entityFactory;
    }
}
