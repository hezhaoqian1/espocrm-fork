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

use Espo\Core\AclManager;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Mail\Account\GroupAccount\AccountFactory;
use Espo\Core\Mail\ConfigDataProvider;
use Espo\Core\Mail\EmailSender;
use Espo\Core\Mail\Sender;
use Espo\Core\Name\Field;
use Espo\Core\ORM\EntityManager;
use Espo\Core\Utils\Acl\UserAclManagerProvider;
use Espo\Core\Utils\Config;
use Espo\Core\Utils\Config\ApplicationConfig;
use Espo\Core\Utils\Language;
use Espo\Core\Utils\Log;
use Espo\Entities\Attachment;
use Espo\Entities\Email;
use Espo\Entities\EmailAddress;
use Espo\Entities\EmailTemplate;
use Espo\Entities\User;
use Espo\Modules\Crm\Entities\Campaign;
use Espo\Modules\Crm\Entities\CampaignTrackingUrl;
use Espo\Modules\Crm\Entities\EmailQueueItem;
use Espo\Modules\Crm\Entities\MassEmail;
use Espo\Modules\Crm\Tools\Campaign\LogService as CampaignService;
use Espo\Modules\Crm\Tools\MassEmail\MessageHeadersPreparator;
use Espo\Modules\Crm\Tools\MassEmail\SendingProcessor;
use Espo\ORM\BaseEntity;
use Espo\ORM\Collection;
use Espo\ORM\Entity;
use Espo\ORM\EntityCollection;
use Espo\ORM\EntityFactory;
use Espo\ORM\Executor\QueryExecutor;
use Espo\ORM\Metadata as OrmMetadata;
use Espo\ORM\MetadataDataProvider;
use Espo\ORM\Name\Attribute;
use Espo\ORM\Query\Query;
use Espo\ORM\Query\Select;
use Espo\ORM\Query\Update;
use Espo\ORM\QueryBuilder;
use Espo\ORM\QueryComposer\MysqlQueryComposer;
use Espo\ORM\QueryComposer\PostgresqlQueryComposer;
use Espo\ORM\Repository\RDBRelation;
use Espo\ORM\Repository\RDBRepository;
use Espo\ORM\Repository\RDBSelectBuilder;
use Espo\ORM\Repository\Repository;
use Espo\ORM\SthCollection;
use Espo\ORM\Type\AttributeType;
use Espo\Repositories\EmailAddress as EmailAddressRepository;
use Espo\Tools\EmailTemplate\Data as TemplateData;
use Espo\Tools\EmailTemplate\Params as TemplateParams;
use Espo\Tools\EmailTemplate\Processor as TemplateProcessor;
use Espo\Tools\EmailTemplate\Result as TemplateResult;
use Generator;
use PDO;
use PDOStatement;
use PHPUnit\Framework\TestCase;

class SendingProcessorTest extends TestCase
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
                    'deleted' => ['type' => AttributeType::BOOL, 'default' => false],
                ],
                'relations' => [],
            ],
            EmailQueueItem::ENTITY_TYPE => [
                'attributes' => [
                    'id' => ['type' => AttributeType::ID],
                    'massEmailId' => ['type' => AttributeType::FOREIGN_ID],
                    'status' => ['type' => AttributeType::VARCHAR],
                    'attemptCount' => ['type' => AttributeType::INT, 'default' => 0],
                    'targetId' => ['type' => AttributeType::FOREIGN_ID],
                    'targetType' => ['type' => AttributeType::VARCHAR],
                    'createdAt' => ['type' => AttributeType::DATETIME],
                    'sentAt' => ['type' => AttributeType::DATETIME],
                    'emailAddress' => ['type' => AttributeType::VARCHAR],
                    'isTest' => ['type' => AttributeType::BOOL, 'default' => false],
                    'deleted' => ['type' => AttributeType::BOOL, 'default' => false],
                ],
                'relations' => [],
            ],
            Email::ENTITY_TYPE => [
                'attributes' => [
                    'id' => ['type' => AttributeType::ID],
                    'name' => ['type' => AttributeType::VARCHAR],
                    'body' => ['type' => AttributeType::TEXT],
                    'isHtml' => ['type' => AttributeType::BOOL, 'default' => true],
                    'to' => ['type' => AttributeType::VARCHAR],
                    'from' => ['type' => AttributeType::VARCHAR],
                    'replyTo' => ['type' => AttributeType::VARCHAR],
                    'replyToString' => ['type' => AttributeType::VARCHAR],
                    'attachmentsIds' => ['type' => AttributeType::JSON_ARRAY, 'notStorable' => true],
                    'teamsIds' => ['type' => AttributeType::JSON_ARRAY, 'notStorable' => true],
                ],
                'relations' => [],
            ],
            CampaignTrackingUrl::ENTITY_TYPE => [
                'attributes' => [
                    'id' => ['type' => AttributeType::ID],
                    'url' => ['type' => AttributeType::VARCHAR],
                    'campaignId' => ['type' => AttributeType::FOREIGN_ID],
                ],
                'relations' => [],
            ],
            MassEmail::ENTITY_TYPE => [
                'attributes' => [
                    'id' => ['type' => AttributeType::ID],
                    'status' => ['type' => AttributeType::VARCHAR],
                    'modifiedAt' => ['type' => AttributeType::DATETIME],
                    'deleted' => ['type' => AttributeType::BOOL, 'default' => false],
                ],
                'relations' => [],
            ],
        ];

        $metadataDataProvider = $this->createMock(MetadataDataProvider::class);
        $metadataDataProvider->method('get')->willReturn($rawDefsMap);
        $this->ormMetadata = new OrmMetadata($metadataDataProvider);
    }

    public function testHoistsCampaignTrackingUrlsTeamsAndBatchesTargetsAndEmailAddresses(): void
    {
        $campaignCalls = 0;
        $teamCalls = 0;

        $campaign = $this->createCampaign(
            id: 'camp-1',
            type: Campaign::TYPE_EMAIL,
            status: Campaign::STATUS_ACTIVE,
            teamIdList: ['team-1', 'team-2'],
            teamCallCounter: $teamCalls,
        );

        $template = $this->createEmailTemplate();

        $massEmail = $this->createMassEmail(
            id: 'me-1',
            campaign: $campaign,
            emailTemplate: $template,
            campaignCallCounter: $campaignCalls,
        );

        $queueItems = [
            $this->createQueueItem('qi-1', 'me-1', 'Contact', 'c-1'),
            $this->createQueueItem('qi-2', 'me-1', 'Contact', 'c-2'),
            $this->createQueueItem('qi-3', 'me-1', 'Contact', 'c-missing'),
            $this->createQueueItem('qi-4', 'me-1', 'Contact', '0'),
            $this->createQueueItem('qi-5', 'me-1', 'Lead', 'l-1'),
        ];

        $targetsByType = [
            'Contact' => [
                "\0c-1" => $this->createTarget('Contact', 'c-1', 'Alice@Example.com'),
                "\0c-2" => $this->createTarget('Contact', 'c-2', 'Opted@Example.com'),
                "\0" . '0' => $this->createTarget('Contact', '0', 'Bad@Example.com'),
            ],
            'Lead' => [
                "\0l-1" => $this->createTarget('Lead', 'l-1', 'NoRecord@Example.com'),
            ],
        ];

        $emailAddressRows = [
            'alice@example.com' => [['lower' => 'alice@example.com', 'invalid' => 0, 'optOut' => 0]],
            'opted@example.com' => [['lower' => 'opted@example.com', 'invalid' => 0, 'optOut' => 1]],
            'bad@example.com' => [['lower' => 'bad@example.com', 'invalid' => 1, 'optOut' => 0]],
            // norecord@example.com intentionally absent from email_address table
        ];

        $trackingUrls = [
            $this->createTrackingUrl('turl-1'),
            $this->createTrackingUrl('turl-2'),
        ];

        $state = [];
        $processor = $this->createProcessor(
            queueItems: $queueItems,
            targetsByType: $targetsByType,
            emailAddressRowsByLower: $emailAddressRows,
            trackingUrls: $trackingUrls,
            templateBody: 'Click {trackingUrl:turl-1} and {trackingUrl:turl-2}',
            openTracking: true,
            state: $state,
        );

        $processor->process($massEmail);

        // Hoisting assertions: 1 campaign lookup, 1 trackingUrls query, 1 teams lookup across ALL items.
        $this->assertSame(1, $campaignCalls);
        $this->assertSame(1, $state['trackingUrlFindCalls']);
        $this->assertSame(1, $teamCalls);

        // Zero N+1 target getEntityById calls (getEntityById only used for EmailQueueItem::isNotPending).
        $this->assertSame(0, $state['targetGetByIdCalls']);

        // Batch target queries: 1 for Contact (preserving '0'), 1 for Lead.
        $this->assertCount(1, $state['targetBatchQueries']['Contact'] ?? []);
        $this->assertSame(['c-1', 'c-2', 'c-missing', '0'], $state['targetBatchQueries']['Contact'][0]);
        $this->assertCount(1, $state['targetBatchQueries']['Lead'] ?? []);
        $this->assertSame(['l-1'], $state['targetBatchQueries']['Lead'][0]);

        // Zero per-item EmailAddressRepository::getByAddress() calls (even for missing NoRecord@Example.com!).
        $this->assertSame(0, $state['getByAddressCalls']);

        // Exactly 1 batched EmailAddress SELECT query.
        $this->assertCount(1, $state['selectQueries']);
        $selectRaw = $state['selectQueries'][0]->getRaw();
        $this->assertSame(
            ['alice@example.com', 'opted@example.com', 'bad@example.com', 'norecord@example.com'],
            $selectRaw['whereClause']['lower'] ?? null
        );
        $this->assertSame(false, $selectRaw['whereClause']['deleted'] ?? null);

        // Sent emails: ONLY c-1 (qi-1) and l-1 (qi-5).
        $this->assertCount(2, $state['sentEmails']);
        $this->assertSame('Alice@Example.com', $state['sentEmails'][0]->get('to'));
        $this->assertSame('NoRecord@Example.com', $state['sentEmails'][1]->get('to'));

        // Verify tracking URLs were replaced on BOTH sent emails (proves trackingUrlList is safely reusable!).
        $body1 = (string) $state['sentEmails'][0]->get('body');
        $body2 = (string) $state['sentEmails'][1]->get('body');

        $this->assertStringContainsString('https://crm.example.com?entryPoint=campaignUrl&id=turl-1&queueItemId=qi-1', $body1);
        $this->assertStringContainsString('https://crm.example.com?entryPoint=campaignUrl&id=turl-2&queueItemId=qi-1', $body1);
        $this->assertStringContainsString('?entryPoint=unsubscribe&id=qi-1', $body1);
        $this->assertStringContainsString('?entryPoint=campaignTrackOpened&id=qi-1', $body1);

        $this->assertStringContainsString('https://crm.example.com?entryPoint=campaignUrl&id=turl-1&queueItemId=qi-5', $body2);
        $this->assertStringContainsString('https://crm.example.com?entryPoint=campaignUrl&id=turl-2&queueItemId=qi-5', $body2);
        $this->assertStringContainsString('?entryPoint=unsubscribe&id=qi-5', $body2);
        $this->assertStringContainsString('?entryPoint=campaignTrackOpened&id=qi-5', $body2);

        // Teams copied onto both emails.
        $this->assertSame(['team-1', 'team-2'], $state['sentEmails'][0]->get('teamsIds'));
        $this->assertSame(['team-1', 'team-2'], $state['sentEmails'][1]->get('teamsIds'));

        // Statuses of queue items.
        $this->assertSame(EmailQueueItem::STATUS_SENT, $queueItems[0]->getStatus());
        $this->assertSame(EmailQueueItem::STATUS_FAILED, $queueItems[1]->getStatus());
        $this->assertSame(EmailQueueItem::STATUS_FAILED, $queueItems[2]->getStatus());
        $this->assertSame(EmailQueueItem::STATUS_FAILED, $queueItems[3]->getStatus());
        $this->assertSame(EmailQueueItem::STATUS_SENT, $queueItems[4]->getStatus());

        // Campaign logSent called twice with campaign ID.
        $this->assertSame([['camp-1', 'qi-1'], ['camp-1', 'qi-5']], $state['campaignLogSentCalls']);

        // Template rendering enforced acting user ACL.
        $this->assertCount(2, $state['templateProcessCalls']);
        foreach ($state['templateProcessCalls'] as $tplCall) {
            $this->assertTrue($tplCall['params']->applyAcl());
            $this->assertNotNull($tplCall['data']->getUser());
        }

        // MassEmail marked Complete when countLeft === 0 via atomic transitionMassEmailStatus.
        $this->assertCount(1, $state['massEmailStatusUpdateQueries']);
        $this->assertSame(MassEmail::STATUS_COMPLETE, $massEmail->getStatus());
    }

    public function testChunksQueueItemsAt200BoundaryWithStreamingCursorAndDuplicateTargets(): void
    {
        $campaignCalls = 0;
        $teamCalls = 0;

        $campaign = $this->createCampaign(
            id: 'camp-200',
            type: Campaign::TYPE_EMAIL,
            status: Campaign::STATUS_ACTIVE,
            teamIdList: ['t-1'],
            teamCallCounter: $teamCalls,
        );

        $massEmail = $this->createMassEmail(
            id: 'me-200',
            campaign: $campaign,
            emailTemplate: $this->createEmailTemplate(),
            campaignCallCounter: $campaignCalls,
        );

        $queueItems = [];
        $contacts = [];
        $emailAddressRows = [];

        for ($i = 1; $i <= 205; $i++) {
            // Make item 200 reuse contact c-1 to test duplicate target IDs within the same 200-item chunk.
            $targetId = $i === 200 ? 'c-1' : 'c-' . $i;
            $email = $i === 200 ? 'user1@example.com' : "user{$i}@example.com";

            $queueItems[] = $this->createQueueItem('qi-' . $i, 'me-200', 'Contact', $targetId);
            $contacts["\0" . $targetId] = $this->createTarget('Contact', $targetId, $email);
            $emailAddressRows[$email] = [['lower' => $email, 'invalid' => 0, 'optOut' => 0]];
        }

        $state = [];
        $processor = $this->createProcessor(
            queueItems: $queueItems,
            targetsByType: ['Contact' => $contacts],
            emailAddressRowsByLower: $emailAddressRows,
            trackingUrls: [$this->createTrackingUrl('turl-big')],
            useStreamingQueueCursor: true,
            state: $state,
        );

        $processor->process($massEmail);

        // Hoisted once across all 205 items.
        $this->assertSame(1, $campaignCalls);
        $this->assertSame(1, $state['trackingUrlFindCalls']);
        $this->assertSame(1, $teamCalls);

        // 205 queue items -> 2 chunks: chunk 1 has 199 unique Contact IDs (c-1..c-199), chunk 2 has 5 (c-201..c-205).
        $this->assertSame(0, $state['targetGetByIdCalls']);
        $this->assertSame(0, $state['getByAddressCalls']);
        $this->assertCount(2, $state['targetBatchQueries']['Contact'] ?? []);
        $this->assertSame([199, 5], array_map('count', $state['targetBatchQueries']['Contact']));

        $this->assertCount(2, $state['selectQueries']);
        $emailChunkSizes = array_map(
            static function (Select $q): int {
                $val = $q->getRaw()['whereClause']['lower'] ?? [];

                return is_array($val) ? count($val) : 0;
            },
            $state['selectQueries']
        );
        $this->assertSame([199, 5], $emailChunkSizes);

        // All 205 emails sent.
        $this->assertCount(205, $state['sentEmails']);
    }

    public function testPostgresqlBooleansConservativeOrMergeAndUnicodeLowercase(): void
    {
        $campaignCalls = 0;
        $teamCalls = 0;

        $campaign = $this->createCampaign(
            id: 'camp-pg',
            type: Campaign::TYPE_EMAIL,
            status: Campaign::STATUS_ACTIVE,
            teamIdList: [],
            teamCallCounter: $teamCalls,
        );

        $massEmail = $this->createMassEmail(
            id: 'me-pg',
            campaign: $campaign,
            emailTemplate: $this->createEmailTemplate(),
            campaignCallCounter: $campaignCalls,
        );

        $queueItems = [
            $this->createQueueItem('qi-ok-1', 'me-pg', 'Contact', 'c-ok-1'),
            $this->createQueueItem('qi-ok-2', 'me-pg', 'Contact', 'c-ok-2'),
            $this->createQueueItem('qi-dup-inv', 'me-pg', 'Contact', 'c-dup-inv'),
            $this->createQueueItem('qi-dup-opt', 'me-pg', 'Contact', 'c-dup-opt'),
            $this->createQueueItem('qi-unicode', 'me-pg', 'Contact', 'c-unicode'),
            $this->createQueueItem('qi-pg-ascii-lower', 'me-pg', 'Contact', 'c-pg-ascii-lower'),
        ];

        $targetsByType = [
            'Contact' => [
                "\0c-ok-1" => $this->createTarget('Contact', 'c-ok-1', 'pgfalse@example.com'),
                "\0c-ok-2" => $this->createTarget('Contact', 'c-ok-2', 'pgnull@example.com'),
                "\0c-dup-inv" => $this->createTarget('Contact', 'c-dup-inv', 'DupInv@Example.com'),
                "\0c-dup-opt" => $this->createTarget('Contact', 'c-dup-opt', 'DupOpt@Example.com'),
                "\0c-unicode" => $this->createTarget('Contact', 'c-unicode', 'Üser@Example.com'),
                "\0c-pg-ascii-lower" => $this->createTarget('Contact', 'c-pg-ascii-lower', 'ÜBER@Example.com'),
            ],
        ];

        $emailAddressRows = [
            // PG 'f' and 'false' must evaluate to FALSE, NOT PHP truthy!
            'pgfalse@example.com' => [
                ['lower' => 'pgfalse@example.com', 'invalid' => 'f', 'optOut' => 'false'],
            ],
            'pgnull@example.com' => [
                ['lower' => 'pgnull@example.com', 'invalid' => null, 'optOut' => '0'],
            ],
            // Duplicate lower rows: row 1 clean, row 2 invalid='t' -> conservative OR merge MUST fail!
            'dupinv@example.com' => [
                ['lower' => 'dupinv@example.com', 'invalid' => 'f', 'optOut' => 'f'],
                ['lower' => 'dupinv@example.com', 'invalid' => 't', 'optOut' => 'f'],
            ],
            // Duplicate lower rows: row 1 clean, row 2 optOut=' TRUE ' -> conservative OR merge MUST fail!
            'dupopt@example.com' => [
                ['lower' => 'dupopt@example.com', 'invalid' => '0', 'optOut' => '0'],
                ['lower' => 'dupopt@example.com', 'invalid' => '0', 'optOut' => ' TRUE '],
            ],
            // Unicode mb_strtolower match: Üser@Example.com -> üser@example.com marked invalid='T'.
            'üser@example.com' => [
                ['lower' => 'üser@example.com', 'invalid' => 'T', 'optOut' => 'f'],
            ],
            // PG 17 parity: Espo stores email_address.lower via ASCII strtolower() -> 'Über@example.com'!
            // Query must include BOTH 'über@example.com' AND 'Über@example.com' and OR-merge by mb_strtolower.
            'über@example.com' => [
                ['lower' => 'über@example.com', 'invalid' => 'f', 'optOut' => 'f'],
            ],
            'Über@example.com' => [
                ['lower' => 'Über@example.com', 'invalid' => 't', 'optOut' => 'f'],
            ],
        ];

        $state = [];
        $processor = $this->createProcessor(
            queueItems: $queueItems,
            targetsByType: $targetsByType,
            emailAddressRowsByLower: $emailAddressRows,
            state: $state,
        );

        $processor->process($massEmail);

        $this->assertSame(0, $state['getByAddressCalls']);
        $this->assertCount(1, $state['selectQueries']);

        // Verify both mb_strtolower and ASCII strtolower variants are queried for non-ASCII addresses.
        $queriedLowers = $state['selectQueries'][0]->getRaw()['whereClause']['lower'] ?? [];
        $this->assertContains('üser@example.com', $queriedLowers);
        $this->assertContains('Üser@example.com', $queriedLowers);
        $this->assertContains('über@example.com', $queriedLowers);
        $this->assertContains('Über@example.com', $queriedLowers);

        // Only pgfalse and pgnull sent; duplicate-OR-merged invalid/optOut and Unicode/PG-ASCII-lower invalid failed.
        $this->assertSame(EmailQueueItem::STATUS_SENT, $queueItems[0]->getStatus());
        $this->assertSame(EmailQueueItem::STATUS_SENT, $queueItems[1]->getStatus());
        $this->assertSame(EmailQueueItem::STATUS_FAILED, $queueItems[2]->getStatus());
        $this->assertSame(EmailQueueItem::STATUS_FAILED, $queueItems[3]->getStatus());
        $this->assertSame(EmailQueueItem::STATUS_FAILED, $queueItems[4]->getStatus());
        $this->assertSame(EmailQueueItem::STATUS_FAILED, $queueItems[5]->getStatus());
        $this->assertCount(2, $state['sentEmails']);
    }

    public function testInformationalEmailSendsToOptedOutButFailsInvalidAndSkipsTrackingUrls(): void
    {
        $campaignCalls = 0;
        $teamCalls = 0;

        $campaign = $this->createCampaign(
            id: 'camp-info',
            type: Campaign::TYPE_INFORMATIONAL_EMAIL,
            status: Campaign::STATUS_ACTIVE,
            teamIdList: ['team-info'],
            teamCallCounter: $teamCalls,
        );

        $massEmail = $this->createMassEmail(
            id: 'me-info',
            campaign: $campaign,
            emailTemplate: $this->createEmailTemplate(),
            campaignCallCounter: $campaignCalls,
        );

        $queueItems = [
            $this->createQueueItem('qi-opt', 'me-info', 'Contact', 'c-opt'),
            $this->createQueueItem('qi-inv', 'me-info', 'Contact', 'c-inv'),
        ];

        $targetsByType = [
            'Contact' => [
                "\0c-opt" => $this->createTarget('Contact', 'c-opt', 'opted@example.com'),
                "\0c-inv" => $this->createTarget('Contact', 'c-inv', 'invalid@example.com'),
            ],
        ];

        $emailAddressRows = [
            'opted@example.com' => [['lower' => 'opted@example.com', 'invalid' => 'f', 'optOut' => 't']],
            'invalid@example.com' => [['lower' => 'invalid@example.com', 'invalid' => 't', 'optOut' => 'f']],
        ];

        $state = [];
        $processor = $this->createProcessor(
            queueItems: $queueItems,
            targetsByType: $targetsByType,
            emailAddressRowsByLower: $emailAddressRows,
            openTracking: true,
            state: $state,
        );

        $processor->process($massEmail);

        $this->assertSame(1, $campaignCalls);
        $this->assertSame(0, $state['trackingUrlFindCalls']);
        $this->assertSame(1, $teamCalls);

        $this->assertSame(EmailQueueItem::STATUS_SENT, $queueItems[0]->getStatus());
        $this->assertSame(EmailQueueItem::STATUS_FAILED, $queueItems[1]->getStatus());
        $this->assertCount(1, $state['sentEmails']);

        // Informational email does NOT add unsubscribe link or open tracking pixel.
        $body = (string) $state['sentEmails'][0]->get('body');
        $this->assertStringNotContainsString('?entryPoint=unsubscribe&id', $body);
        $this->assertStringNotContainsString('campaignTrackOpened', $body);
    }

    public function testPreservesPerItemConcurrencyCheckIsNotPendingBeforeSending(): void
    {
        $campaignCalls = 0;
        $massEmail = $this->createMassEmail(
            id: 'me-conc',
            campaign: null,
            emailTemplate: $this->createEmailTemplate(),
            campaignCallCounter: $campaignCalls,
        );

        $q1 = $this->createQueueItem('qi-1', 'me-conc', 'Contact', 'c-1');
        $q2 = $this->createQueueItem('qi-2', 'me-conc', 'Contact', 'c-2');
        $q3 = $this->createQueueItem('qi-3', 'me-conc', 'Contact', 'c-3');

        // Fresh DB statuses returned during per-item isNotPending() re-fetch:
        // qi-1 still Pending, qi-2 already Sending by another worker, qi-3 deleted (null).
        $freshQueueItems = [
            'qi-1' => $this->createQueueItem('qi-1', 'me-conc', 'Contact', 'c-1', EmailQueueItem::STATUS_PENDING),
            'qi-2' => $this->createQueueItem('qi-2', 'me-conc', 'Contact', 'c-2', EmailQueueItem::STATUS_SENDING),
            'qi-3' => null,
        ];

        $state = [];
        $processor = $this->createProcessor(
            queueItems: [$q1, $q2, $q3],
            freshQueueItemsById: $freshQueueItems,
            targetsByType: [
                'Contact' => [
                    "\0c-1" => $this->createTarget('Contact', 'c-1', 'one@example.com'),
                    "\0c-2" => $this->createTarget('Contact', 'c-2', 'two@example.com'),
                    "\0c-3" => $this->createTarget('Contact', 'c-3', 'three@example.com'),
                ],
            ],
            emailAddressRowsByLower: [],
            state: $state,
        );

        $processor->process($massEmail);

        // Only qi-1 was claimed & sent; qi-2 and qi-3 failed atomic claim and were never mutated or saved!
        $this->assertCount(1, $state['sentEmails']);
        $this->assertSame('one@example.com', $state['sentEmails'][0]->get('to'));
        $this->assertSame(EmailQueueItem::STATUS_SENT, $q1->getStatus());
        $this->assertSame(EmailQueueItem::STATUS_PENDING, $q2->getStatus());
        $this->assertSame(EmailQueueItem::STATUS_PENDING, $q3->getStatus());
        $this->assertSame(['qi-1', 'qi-2', 'qi-3'], $state['claimedIds']);
        $this->assertCount(3, $state['claimQueries']);

        $mysqlClaim = $this->createMysqlComposer()->compose($state['claimQueries'][0]);
        $this->assertStringContainsString('UPDATE `email_queue_item`', $mysqlClaim);
        $this->assertStringContainsString("SET email_queue_item.status = 'Sending'", $mysqlClaim);
        $this->assertStringContainsString("email_queue_item.status = 'Pending'", $mysqlClaim);
        $this->assertStringContainsString('email_queue_item.deleted = 0', $mysqlClaim);

        $pgClaim = $this->createPostgresqlComposer()->compose($state['claimQueries'][0]);
        $this->assertStringContainsString('UPDATE "email_queue_item"', $pgClaim);
        $this->assertStringContainsString('SET "status" = \'Sending\'', $pgClaim);
        $this->assertStringContainsString('"email_queue_item"."status" = \'Pending\'', $pgClaim);
        $this->assertStringContainsString('"email_queue_item"."deleted" = false', $pgClaim);
    }

    public function testSetFailedUsesSingleBulkUpdateAndComposesOnMysqlAndPostgresql(): void
    {
        $campaignCalls = 0;
        $massEmail = $this->createMassEmail(
            id: 'me-fail',
            campaign: null,
            emailTemplate: null, // Missing template triggers setFailed()!
            campaignCallCounter: $campaignCalls,
        );

        $state = [];
        $processor = $this->createProcessor(
            queueItems: [],
            targetsByType: [],
            emailAddressRowsByLower: [],
            state: $state,
        );

        $processor->process($massEmail);

        // MassEmail transitioned to Failed atomically; ZERO EmailQueueItem find() or per-item saveEntity() calls!
        $this->assertSame(MassEmail::STATUS_FAILED, $massEmail->getStatus());
        $this->assertCount(1, $state['massEmailStatusUpdateQueries']);
        $this->assertSame(0, $state['queueItemFindCalls']);
        $this->assertSame(0, $state['queueItemSaveCalls']);

        // Exactly 1 bulk UPDATE query executed.
        $this->assertCount(1, $state['updateQueries']);
        $updateQuery = $state['updateQueries'][0];
        $raw = $updateQuery->getRaw();

        $this->assertSame(EmailQueueItem::ENTITY_TYPE, $raw['from'] ?? null);
        $this->assertSame(['status' => EmailQueueItem::STATUS_FAILED], $raw['set'] ?? null);
        $this->assertSame(
            [
                'status' => EmailQueueItem::STATUS_PENDING,
                'massEmailId' => 'me-fail',
                Attribute::DELETED => false,
            ],
            $raw['whereClause'] ?? null
        );

        // Compose UPDATE SQL on BOTH MySQL/MariaDB and PostgreSQL dialects.
        $mysqlComposer = $this->createMysqlComposer();
        $pgComposer = $this->createPostgresqlComposer();

        $mysqlUpdate = $mysqlComposer->compose($updateQuery);
        $this->assertStringContainsString('UPDATE `email_queue_item`', $mysqlUpdate);
        $this->assertStringContainsString("SET email_queue_item.status = 'Failed'", $mysqlUpdate);
        $this->assertStringContainsString("email_queue_item.status = 'Pending'", $mysqlUpdate);
        $this->assertStringContainsString("email_queue_item.mass_email_id = 'me-fail'", $mysqlUpdate);
        $this->assertStringContainsString('email_queue_item.deleted = 0', $mysqlUpdate);

        $pgUpdate = $pgComposer->compose($updateQuery);
        $this->assertStringContainsString('UPDATE "email_queue_item"', $pgUpdate);
        $this->assertStringContainsString('SET "status" = \'Failed\'', $pgUpdate);
        $this->assertStringContainsString('"email_queue_item"."status" = \'Pending\'', $pgUpdate);
        $this->assertStringContainsString('"email_queue_item"."mass_email_id" = \'me-fail\'', $pgUpdate);
        $this->assertStringContainsString('"email_queue_item"."deleted" = false', $pgUpdate);
    }

    public function testEmailAddressBatchSelectComposesOnMysqlAndPostgresql(): void
    {
        $campaignCalls = 0;
        $massEmail = $this->createMassEmail(
            id: 'me-sql',
            campaign: null,
            emailTemplate: $this->createEmailTemplate(),
            campaignCallCounter: $campaignCalls,
        );

        $state = [];
        $processor = $this->createProcessor(
            queueItems: [$this->createQueueItem('qi-1', 'me-sql', 'Contact', 'c-1')],
            targetsByType: [
                'Contact' => [
                    "\0c-1" => $this->createTarget('Contact', 'c-1', 'SqlTest@Example.com'),
                ],
            ],
            emailAddressRowsByLower: [
                'sqltest@example.com' => [['lower' => 'sqltest@example.com', 'invalid' => 'f', 'optOut' => 'f']],
            ],
            state: $state,
        );

        $processor->process($massEmail);

        $this->assertCount(1, $state['selectQueries']);
        $selectQuery = $state['selectQueries'][0];

        $mysqlSql = $this->createMysqlComposer()->compose($selectQuery);
        $this->assertStringContainsString('FROM `email_address`', $mysqlSql);
        $this->assertStringContainsString('email_address.lower AS `lower`', $mysqlSql);
        $this->assertStringContainsString('email_address.invalid AS `invalid`', $mysqlSql);
        $this->assertStringContainsString('email_address.opt_out AS `optOut`', $mysqlSql);
        $this->assertStringContainsString("email_address.lower IN ('sqltest@example.com')", $mysqlSql);
        $this->assertStringContainsString('email_address.deleted = 0', $mysqlSql);

        $pgSql = $this->createPostgresqlComposer()->compose($selectQuery);
        $this->assertStringContainsString('FROM "email_address"', $pgSql);
        $this->assertStringContainsString('"email_address"."lower" AS "lower"', $pgSql);
        $this->assertStringContainsString('"email_address"."invalid" AS "invalid"', $pgSql);
        $this->assertStringContainsString('"email_address"."opt_out" AS "optOut"', $pgSql);
        $this->assertStringContainsString("\"email_address\".\"lower\" IN ('sqltest@example.com')", $pgSql);
        $this->assertStringContainsString('"email_address"."deleted" = false', $pgSql);
    }

    public function testEmptyQueueSkipsTargetEmailTrackingAndTeamQueries(): void
    {
        $campaignCalls = 0;
        $teamCalls = 0;

        $campaign = $this->createCampaign(
            id: 'camp-empty',
            type: Campaign::TYPE_EMAIL,
            status: Campaign::STATUS_ACTIVE,
            teamIdList: ['t-1'],
            teamCallCounter: $teamCalls,
        );

        $massEmail = $this->createMassEmail(
            id: 'me-empty',
            campaign: $campaign,
            emailTemplate: $this->createEmailTemplate(),
            campaignCallCounter: $campaignCalls,
        );

        $state = [];
        $processor = $this->createProcessor(
            queueItems: [],
            targetsByType: [],
            emailAddressRowsByLower: [],
            state: $state,
        );

        $processor->process($massEmail);

        $this->assertSame(1, $campaignCalls);
        $this->assertSame(0, $state['trackingUrlFindCalls']);
        $this->assertSame(0, $teamCalls);
        $this->assertSame([], $state['targetBatchQueries']);
        $this->assertCount(0, $state['selectQueries']);
        $this->assertCount(0, $state['sentEmails']);
        $this->assertSame(MassEmail::STATUS_COMPLETE, $massEmail->getStatus());
    }

    public function testTestModeWithInactiveCampaignSendsHoistedAndSkipsSetComplete(): void
    {
        $campaignCalls = 0;
        $teamCalls = 0;

        $campaign = $this->createCampaign(
            id: 'camp-inactive',
            type: Campaign::TYPE_EMAIL,
            status: Campaign::STATUS_INACTIVE,
            teamIdList: ['t-test'],
            teamCallCounter: $teamCalls,
        );

        $massEmail = $this->createMassEmail(
            id: 'me-test',
            campaign: $campaign,
            emailTemplate: $this->createEmailTemplate(),
            campaignCallCounter: $campaignCalls,
            storeSentEmails: true,
        );

        $queueItems = [
            $this->createQueueItem('qi-t1', 'me-test', 'Contact', 'c-1', EmailQueueItem::STATUS_PENDING, true),
            $this->createQueueItem('qi-t2', 'me-test', 'Contact', 'c-2', EmailQueueItem::STATUS_PENDING, true),
        ];

        $state = [];
        $processor = $this->createProcessor(
            queueItems: $queueItems,
            targetsByType: [
                'Contact' => [
                    "\0c-1" => $this->createTarget('Contact', 'c-1', 't1@example.com'),
                    "\0c-2" => $this->createTarget('Contact', 'c-2', 't2@example.com'),
                ],
            ],
            emailAddressRowsByLower: [],
            state: $state,
        );

        $processor->process($massEmail, true);

        $this->assertSame(1, $campaignCalls);
        $this->assertSame(1, $teamCalls);
        $this->assertCount(2, $state['sentEmails']);
        $this->assertSame(0, $state['savedEmailCount']);
        // MassEmail status not changed to Complete in test mode.
        $this->assertSame(MassEmail::STATUS_IN_PROCESS, $massEmail->getStatus());
    }

    public function testUnknownTargetTypeIsSkippedDuringPreloadAndHandledSafelyPerItem(): void
    {
        $campaignCalls = 0;
        $massEmail = $this->createMassEmail(
            id: 'me-unknown',
            campaign: null,
            emailTemplate: $this->createEmailTemplate(),
            campaignCallCounter: $campaignCalls,
            storeSentEmails: true,
        );

        $qValid = $this->createQueueItem('qi-valid', 'me-unknown', 'Contact', 'c-1');
        $qUnknownNotPending = $this->createQueueItem('qi-unk-skip', 'me-unknown', 'NonExistentType', 'u-1');
        $qUnknownPending = $this->createQueueItem('qi-unk-pend', 'me-unknown', 'NonExistentType', 'u-2');

        $freshQueueItems = [
            'qi-valid' => $this->createQueueItem('qi-valid', 'me-unknown', 'Contact', 'c-1', EmailQueueItem::STATUS_PENDING),
            'qi-unk-skip' => $this->createQueueItem('qi-unk-skip', 'me-unknown', 'NonExistentType', 'u-1', EmailQueueItem::STATUS_SENT),
            'qi-unk-pend' => $this->createQueueItem('qi-unk-pend', 'me-unknown', 'NonExistentType', 'u-2', EmailQueueItem::STATUS_PENDING),
        ];

        $state = [];
        $processor = $this->createProcessor(
            queueItems: [$qValid, $qUnknownNotPending, $qUnknownPending],
            freshQueueItemsById: $freshQueueItems,
            targetsByType: [
                'Contact' => [
                    "\0c-1" => $this->createTarget('Contact', 'c-1', 'valid@example.com'),
                ],
            ],
            emailAddressRowsByLower: [
                'valid@example.com' => [['lower' => 'valid@example.com', 'invalid' => 0, 'optOut' => 0]],
            ],
            state: $state,
        );

        $processor->process($massEmail);

        // Contact was batch-fetched once; NonExistentType was NOT passed to getRDBRepository().
        $this->assertSame(['Contact'], array_keys($state['targetBatchQueries']));
        // qi-valid sent & stored; qi-unk-skip failed atomic claim; qi-unk-pend guarded by hasRepository() without calling getEntityById and marked Failed.
        $this->assertSame(0, $state['targetGetByIdCalls']);
        $this->assertCount(1, $state['sentEmails']);
        $this->assertSame(1, $state['savedEmailCount']);
        $this->assertSame(EmailQueueItem::STATUS_SENT, $qValid->getStatus());
        $this->assertSame(EmailQueueItem::STATUS_PENDING, $qUnknownNotPending->getStatus());
        $this->assertSame(EmailQueueItem::STATUS_FAILED, $qUnknownPending->getStatus());
    }

    public function testEmptyOrNullTargetTypeOrTargetIdMarksItemFailedWithoutAbortingBatch(): void
    {
        $campaignCalls = 0;
        $massEmail = $this->createMassEmail(
            id: 'me-empty-target',
            campaign: null,
            emailTemplate: $this->createEmailTemplate(),
            campaignCallCounter: $campaignCalls,
        );

        $qEmptyType = $this->createQueueItem('qi-empty-type', 'me-empty-target', '', 'c-1');
        $qEmptyId = $this->createQueueItem('qi-empty-id', 'me-empty-target', 'Contact', '');
        $qNullType = $this->createQueueItem('qi-null-type', 'me-empty-target', null, 'c-1');
        $qNullId = $this->createQueueItem('qi-null-id', 'me-empty-target', 'Contact', null);
        $qValid = $this->createQueueItem('qi-valid', 'me-empty-target', 'Contact', 'c-1');

        $state = [];
        $processor = $this->createProcessor(
            queueItems: [$qEmptyType, $qEmptyId, $qNullType, $qNullId, $qValid],
            targetsByType: [
                'Contact' => [
                    "\0c-1" => $this->createTarget('Contact', 'c-1', 'valid@example.com'),
                ],
            ],
            emailAddressRowsByLower: [
                'valid@example.com' => [['lower' => 'valid@example.com', 'invalid' => 0, 'optOut' => 0]],
            ],
            state: $state,
        );

        $processor->process($massEmail);

        // Zero invalid getEntityById('', ...) or getEntityById(..., '') calls.
        $this->assertSame(0, $state['targetGetByIdCalls']);

        // Malformed items marked Failed; valid item after them still sent cleanly!
        $this->assertSame(EmailQueueItem::STATUS_FAILED, $qEmptyType->getStatus());
        $this->assertSame(EmailQueueItem::STATUS_FAILED, $qEmptyId->getStatus());
        $this->assertSame(EmailQueueItem::STATUS_FAILED, $qNullType->getStatus());
        $this->assertSame(EmailQueueItem::STATUS_FAILED, $qNullId->getStatus());
        $this->assertSame(EmailQueueItem::STATUS_SENT, $qValid->getStatus());
        $this->assertCount(1, $state['sentEmails']);
        $this->assertSame('valid@example.com', $state['sentEmails'][0]->get('to'));
    }

    public function testNonRdbTargetRepositoryFallsBackToGetEntityByIdWithoutCrashingPreload(): void
    {
        $campaignCalls = 0;
        $massEmail = $this->createMassEmail(
            id: 'me-nonrdb',
            campaign: null,
            emailTemplate: $this->createEmailTemplate(),
            campaignCallCounter: $campaignCalls,
        );

        $qNonRdb = $this->createQueueItem('qi-nr', 'me-nonrdb', 'CustomNonRdb', 'nr-1');
        $qContact = $this->createQueueItem('qi-c', 'me-nonrdb', 'Contact', 'c-1');

        $state = [];
        $processor = $this->createProcessor(
            queueItems: [$qNonRdb, $qContact],
            targetsByType: [
                'Contact' => [
                    "\0c-1" => $this->createTarget('Contact', 'c-1', 'contact@example.com'),
                ],
            ],
            nonRdbTargetsByType: [
                'CustomNonRdb' => [
                    "\0nr-1" => $this->createTarget('CustomNonRdb', 'nr-1', 'nonrdb@example.com'),
                ],
            ],
            emailAddressRowsByLower: [
                'contact@example.com' => [['lower' => 'contact@example.com', 'invalid' => 0, 'optOut' => 0]],
                'nonrdb@example.com' => [['lower' => 'nonrdb@example.com', 'invalid' => 0, 'optOut' => 0]],
            ],
            state: $state,
        );

        $processor->process($massEmail);

        // Contact was batch-preloaded; CustomNonRdb skipped RDB preload and fell back to getEntityById + getByAddress.
        $this->assertSame(['Contact'], array_keys($state['targetBatchQueries']));
        $this->assertSame(1, $state['targetGetByIdCalls']);
        $this->assertSame(1, $state['getByAddressCalls']);
        $this->assertSame(EmailQueueItem::STATUS_SENT, $qNonRdb->getStatus());
        $this->assertSame(EmailQueueItem::STATUS_SENT, $qContact->getStatus());
        $this->assertCount(2, $state['sentEmails']);
    }

    public function testAlreadyClaimedChunkSkipsTargetAndEmailAddressPreloadsAndComposesPendingCheckSql(): void
    {
        $campaignCalls = 0;
        $massEmail = $this->createMassEmail(
            id: 'me-claimed',
            campaign: null,
            emailTemplate: $this->createEmailTemplate(),
            campaignCallCounter: $campaignCalls,
        );

        $q1 = $this->createQueueItem('qi-1', 'me-claimed', 'Contact', 'c-1');
        $q2 = $this->createQueueItem('qi-2', 'me-claimed', 'Contact', 'c-2');

        // All items in the chunk were already claimed by another worker BEFORE processChunk() runs.
        $state = [];
        $processor = $this->createProcessor(
            queueItems: [$q1, $q2],
            chunkPendingIds: [],
            freshQueueItemsById: [
                'qi-1' => $this->createQueueItem('qi-1', 'me-claimed', 'Contact', 'c-1', EmailQueueItem::STATUS_SENDING),
                'qi-2' => $this->createQueueItem('qi-2', 'me-claimed', 'Contact', 'c-2', EmailQueueItem::STATUS_SENT),
            ],
            targetsByType: [
                'Contact' => [
                    "\0c-1" => $this->createTarget('Contact', 'c-1', 'one@example.com'),
                    "\0c-2" => $this->createTarget('Contact', 'c-2', 'two@example.com'),
                ],
            ],
            emailAddressRowsByLower: [
                'one@example.com' => [['lower' => 'one@example.com', 'invalid' => 0, 'optOut' => 0]],
                'two@example.com' => [['lower' => 'two@example.com', 'invalid' => 0, 'optOut' => 0]],
            ],
            state: $state,
        );

        $processor->process($massEmail);

        // 1 batch pending check query, 0 target SELECTs, 0 EmailAddress SELECTs, 0 per-item claim UPDATEs!
        $this->assertCount(1, $state['pendingCheckQueries']);
        $this->assertSame([], $state['targetBatchQueries']);
        $this->assertCount(0, $state['selectQueries']);
        $this->assertSame([], $state['claimedIds']);
        $this->assertCount(0, $state['sentEmails']);

        // Verify MariaDB 11.4 and PostgreSQL 17 SQL parity for the batch pending check query.
        $pendingQuery = $state['pendingCheckQueries'][0];
        $mysqlSql = $this->createMysqlComposer()->compose($pendingQuery);
        $this->assertStringContainsString('FROM `email_queue_item`', $mysqlSql);
        $this->assertStringContainsString("email_queue_item.id IN ('qi-1','qi-2')", $mysqlSql);
        $this->assertStringContainsString("email_queue_item.status = 'Pending'", $mysqlSql);
        $this->assertStringContainsString('email_queue_item.deleted = 0', $mysqlSql);

        $pgSql = $this->createPostgresqlComposer()->compose($pendingQuery);
        $this->assertStringContainsString('FROM "email_queue_item"', $pgSql);
        $this->assertStringContainsString("\"email_queue_item\".\"id\" IN ('qi-1','qi-2')", $pgSql);
        $this->assertStringContainsString("\"email_queue_item\".\"status\" = 'Pending'", $pgSql);
        $this->assertStringContainsString('"email_queue_item"."deleted" = false', $pgSql);

        // Partial chunk claimed: ONLY still-pending qi-1 target & email address are preloaded.
        $qPartial1 = $this->createQueueItem('qi-p1', 'me-claimed', 'Contact', 'c-1');
        $qPartial2 = $this->createQueueItem('qi-p2', 'me-claimed', 'Contact', 'c-2');

        $statePartial = [];
        $processorPartial = $this->createProcessor(
            queueItems: [$qPartial1, $qPartial2],
            chunkPendingIds: ['qi-p1'],
            targetsByType: [
                'Contact' => [
                    "\0c-1" => $this->createTarget('Contact', 'c-1', 'one@example.com'),
                    "\0c-2" => $this->createTarget('Contact', 'c-2', 'two@example.com'),
                ],
            ],
            emailAddressRowsByLower: [
                'one@example.com' => [['lower' => 'one@example.com', 'invalid' => 0, 'optOut' => 0]],
                'two@example.com' => [['lower' => 'two@example.com', 'invalid' => 0, 'optOut' => 0]],
            ],
            state: $statePartial,
        );

        $processorPartial->process($massEmail);

        $this->assertCount(1, $statePartial['pendingCheckQueries']);
        $this->assertSame([['c-1']], $statePartial['targetBatchQueries']['Contact'] ?? []);
        $this->assertCount(1, $statePartial['selectQueries']);
        $this->assertSame(['one@example.com'], $statePartial['selectQueries'][0]->getRaw()['whereClause']['lower'] ?? null);
        $this->assertSame(['qi-p1'], $statePartial['claimedIds']);
        $this->assertCount(1, $statePartial['sentEmails']);
        $this->assertSame('one@example.com', $statePartial['sentEmails'][0]->get('to'));
    }

    public function testPreloadedTargetDeniedByAclIsMarkedFailedWithoutSending(): void
    {
        $campaignCalls = 0;
        $massEmail = $this->createMassEmail(
            id: 'me-acl',
            campaign: null,
            emailTemplate: $this->createEmailTemplate(),
            campaignCallCounter: $campaignCalls,
        );

        $qAllowed = $this->createQueueItem('qi-allow', 'me-acl', 'Contact', 'c-allow');
        $qDenied = $this->createQueueItem('qi-deny', 'me-acl', 'Contact', 'c-deny');

        $state = [];
        $processor = $this->createProcessor(
            queueItems: [$qAllowed, $qDenied],
            targetsByType: [
                'Contact' => [
                    "\0c-allow" => $this->createTarget('Contact', 'c-allow', 'allow@example.com'),
                    "\0c-deny" => $this->createTarget('Contact', 'c-deny', 'deny@example.com'),
                ],
            ],
            emailAddressRowsByLower: [
                'allow@example.com' => [['lower' => 'allow@example.com', 'invalid' => 0, 'optOut' => 0]],
                'deny@example.com' => [['lower' => 'deny@example.com', 'invalid' => 0, 'optOut' => 0]],
            ],
            state: $state,
            canReadEntityCallback: static fn (Entity $entity): bool => $entity->getId() !== 'c-deny',
        );

        $processor->process($massEmail);

        // Both preloaded in 1 batch query, but ACL check still blocks c-deny and marks its queue item Failed.
        $this->assertCount(1, $state['targetBatchQueries']['Contact'] ?? []);
        $this->assertSame(0, $state['targetGetByIdCalls']);
        $this->assertCount(1, $state['sentEmails']);
        $this->assertSame('allow@example.com', $state['sentEmails'][0]->get('to'));
        $this->assertSame(EmailQueueItem::STATUS_SENT, $qAllowed->getStatus());
        $this->assertSame(EmailQueueItem::STATUS_FAILED, $qDenied->getStatus());
    }

    public function testUnauthorizedActorFailsMassEmailInNormalModeAndThrowsForbiddenInTestMode(): void
    {
        $campaignCalls = 0;
        $massEmail = $this->createMassEmail(
            id: 'me-unauth',
            campaign: null,
            emailTemplate: $this->createEmailTemplate(),
            campaignCallCounter: $campaignCalls,
        );

        $state = [];
        $processor = $this->createProcessor(
            queueItems: [$this->createQueueItem('qi-1', 'me-unauth', 'Contact', 'c-1')],
            targetsByType: [],
            emailAddressRowsByLower: [],
            state: $state,
            actingUserActive: false,
        );

        $processor->process($massEmail, false);

        $this->assertSame(MassEmail::STATUS_FAILED, $massEmail->getStatus());
        $this->assertCount(1, $state['massEmailStatusUpdateQueries']);
        $this->assertCount(1, $state['updateQueries']);
        $this->assertCount(0, $state['sentEmails']);

        $this->expectException(Forbidden::class);
        $processor->process($massEmail, true);
    }

    public function testPreloadTargetsResolvesCaseAndPadSpaceMismatchedIdsViaDbNativeGetById(): void
    {
        $campaignCalls = 0;
        $massEmail = $this->createMassEmail(
            id: 'me-ci',
            campaign: null,
            emailTemplate: $this->createEmailTemplate(),
            campaignCallCounter: $campaignCalls,
        );

        $qCaseDiff = $this->createQueueItem('qi-ci', 'me-ci', 'Contact', 'CONTACT1');
        $qExactSameChunk = $this->createQueueItem('qi-exact', 'me-ci', 'Contact', 'contact1');
        $qPadSpace = $this->createQueueItem('qi-pad', 'me-ci', 'Contact', 'contact2   ');
        $qOptedOutCaseDiff = $this->createQueueItem('qi-optout', 'me-ci', 'Contact', 'CONTACT3');
        $qMissing = $this->createQueueItem('qi-missing', 'me-ci', 'Contact', 'c-missing');

        $state = [];
        $processor = $this->createProcessor(
            queueItems: [$qCaseDiff, $qExactSameChunk, $qPadSpace, $qOptedOutCaseDiff, $qMissing],
            targetsByType: [
                'Contact' => [
                    "\0contact1" => $this->createTarget('Contact', 'contact1', 'alice@example.com'),
                    "\0contact2" => $this->createTarget('Contact', 'contact2', 'bob@example.com'),
                    "\0contact3" => $this->createTarget('Contact', 'contact3', 'opted@example.com'),
                ],
            ],
            emailAddressRowsByLower: [
                'alice@example.com' => [['lower' => 'alice@example.com', 'invalid' => 0, 'optOut' => 0]],
                'bob@example.com' => [['lower' => 'bob@example.com', 'invalid' => 0, 'optOut' => 0]],
                'opted@example.com' => [['lower' => 'opted@example.com', 'invalid' => 0, 'optOut' => 1]],
            ],
            state: $state,
            caseInsensitivePadSpaceTargets: true,
        );

        $processor->process($massEmail);

        // MariaDB CI/PAD-SPACE mismatched IDs must resolve via DB-native getById() and send, not fail!
        $this->assertSame(EmailQueueItem::STATUS_SENT, $qCaseDiff->getStatus());
        $this->assertSame(EmailQueueItem::STATUS_SENT, $qExactSameChunk->getStatus());
        $this->assertSame(EmailQueueItem::STATUS_SENT, $qPadSpace->getStatus());
        // Opted-out target resolved via fallback must also be included in preloadEmailAddressStatusMap().
        $this->assertSame(EmailQueueItem::STATUS_FAILED, $qOptedOutCaseDiff->getStatus());
        $this->assertSame(EmailQueueItem::STATUS_FAILED, $qMissing->getStatus());

        $this->assertSame(0, $state['getByAddressCalls']);
        $this->assertCount(3, $state['sentEmails']);
        $this->assertSame(
            ['alice@example.com', 'alice@example.com', 'bob@example.com'],
            array_map(static fn (Email $e): mixed => $e->get('to'), $state['sentEmails']),
        );
        $this->assertContains(['Contact', 'CONTACT1'], $state['targetRepoGetByIdIds']);
        $this->assertContains(['Contact', 'contact2   '], $state['targetRepoGetByIdIds']);
        $this->assertContains(['Contact', 'CONTACT3'], $state['targetRepoGetByIdIds']);
        $this->assertNotContains(['Contact', 'contact1'], $state['targetRepoGetByIdIds']);
    }

    public function testPreloadTargetsPreservesPostgresqlCaseSensitiveSafetyWithoutCrossContamination(): void
    {
        $campaignCalls = 0;
        $massEmail = $this->createMassEmail(
            id: 'me-pg-cs',
            campaign: null,
            emailTemplate: $this->createEmailTemplate(),
            campaignCallCounter: $campaignCalls,
        );

        $qExact = $this->createQueueItem('qi-exact', 'me-pg-cs', 'Contact', 'contact1');
        $qUpper = $this->createQueueItem('qi-upper', 'me-pg-cs', 'Contact', 'CONTACT1');
        $qPadded = $this->createQueueItem('qi-pad', 'me-pg-cs', 'Contact', 'contact1 ');

        $state = [];
        $processor = $this->createProcessor(
            queueItems: [$qExact, $qUpper, $qPadded],
            targetsByType: [
                'Contact' => [
                    "\0contact1" => $this->createTarget('Contact', 'contact1', 'alice@example.com'),
                ],
            ],
            emailAddressRowsByLower: [
                'alice@example.com' => [['lower' => 'alice@example.com', 'invalid' => 'f', 'optOut' => 'f']],
            ],
            state: $state,
            caseInsensitivePadSpaceTargets: false,
        );

        $processor->process($massEmail);

        // Under PG CS, only exact 'contact1' sends; 'CONTACT1' and 'contact1 ' must consult DB getById()
        // and fail without cross-contaminating 'contact1'!
        $this->assertSame(EmailQueueItem::STATUS_SENT, $qExact->getStatus());
        $this->assertSame(EmailQueueItem::STATUS_FAILED, $qUpper->getStatus());
        $this->assertSame(EmailQueueItem::STATUS_FAILED, $qPadded->getStatus());
        $this->assertCount(1, $state['sentEmails']);
        $this->assertSame('alice@example.com', $state['sentEmails'][0]->get('to'));
        $this->assertSame(
            [['Contact', 'CONTACT1'], ['Contact', 'contact1 ']],
            $state['targetRepoGetByIdIds'],
        );
    }

    private function createCampaign(
        string $id,
        string $type,
        string $status,
        array $teamIdList,
        int &$teamCallCounter,
    ): Campaign {
        $campaign = $this->createMock(Campaign::class);
        $campaign->method('getId')->willReturn($id);
        $campaign->method('getType')->willReturn($type);
        $campaign->method('getStatus')->willReturn($status);
        $campaign->method('getLinkMultipleIdList')->willReturnCallback(
            static function (string $field) use ($teamIdList, &$teamCallCounter): array {
                if ($field === Field::TEAMS) {
                    $teamCallCounter++;

                    return $teamIdList;
                }

                return [];
            }
        );

        return $campaign;
    }

    private function createEmailTemplate(): EmailTemplate
    {
        $template = $this->createMock(EmailTemplate::class);
        $template->method('getAttachments')->willReturn(new EntityCollection([], Attachment::ENTITY_TYPE));

        return $template;
    }

    private function createMassEmail(
        string $id,
        ?Campaign $campaign,
        ?EmailTemplate $emailTemplate,
        int &$campaignCallCounter,
        bool $storeSentEmails = false,
        ?string $createdById = 'user-1',
        ?string $modifiedById = null,
    ): MassEmail {
        $status = MassEmail::STATUS_IN_PROCESS;

        $massEmail = $this->createMock(MassEmail::class);
        $massEmail->method('getId')->willReturn($id);
        $massEmail->method('get')->willReturnCallback(
            static fn (string $attribute): mixed => match ($attribute) {
                'createdById' => $createdById,
                'modifiedById' => $modifiedById,
                default => null,
            }
        );
        $massEmail->method('setFetched')->willReturnSelf();
        $massEmail->method('getCampaign')->willReturnCallback(
            static function () use ($campaign, &$campaignCallCounter): ?Campaign {
                $campaignCallCounter++;

                return $campaign;
            }
        );
        $massEmail->method('getEmailTemplate')->willReturn($emailTemplate);
        $massEmail->method('getInboundEmailId')->willReturn(null);
        $massEmail->method('getFromAddress')->willReturn('sender@example.com');
        $massEmail->method('getFromName')->willReturn('Sender');
        $massEmail->method('getReplyToAddress')->willReturn(null);
        $massEmail->method('getReplyToName')->willReturn(null);
        $massEmail->method('storeSentEmails')->willReturn($storeSentEmails);
        $massEmail->method('getStatus')->willReturnCallback(static function () use (&$status): string {
            return $status;
        });
        $massEmail->method('setStatus')->willReturnCallback(
            static function (string $newStatus) use (&$status, $massEmail): MassEmail {
                $status = $newStatus;

                return $massEmail;
            }
        );

        return $massEmail;
    }

    private function createQueueItem(
        string $id,
        string $massEmailId,
        ?string $targetType,
        ?string $targetId,
        string $status = EmailQueueItem::STATUS_PENDING,
        bool $isTest = false,
    ): EmailQueueItem {
        $defs = $this->ormMetadata->get(EmailQueueItem::ENTITY_TYPE) ?? ['attributes' => [], 'relations' => []];
        $item = new EmailQueueItem(EmailQueueItem::ENTITY_TYPE, $defs);
        $item->setMultiple([
            'id' => $id,
            'massEmailId' => $massEmailId,
            'targetType' => $targetType,
            'targetId' => $targetId,
            'status' => $status,
            'attemptCount' => 0,
            'isTest' => $isTest,
        ]);

        return $item;
    }

    private function createTarget(string $entityType, string $id, ?string $emailAddress): BaseEntity
    {
        $defs = [
            'attributes' => [
                'id' => ['type' => AttributeType::ID],
                'name' => ['type' => AttributeType::VARCHAR],
                'emailAddress' => ['type' => AttributeType::VARCHAR],
            ],
            'relations' => [],
        ];

        $entity = new BaseEntity($entityType, $defs);
        $entity->set('id', $id);
        $entity->set('name', $entityType . ' ' . $id);
        $entity->set('emailAddress', $emailAddress);

        return $entity;
    }

    private function createTrackingUrl(string $id): CampaignTrackingUrl
    {
        $defs = $this->ormMetadata->get(CampaignTrackingUrl::ENTITY_TYPE) ?? ['attributes' => [], 'relations' => []];
        $url = new CampaignTrackingUrl(CampaignTrackingUrl::ENTITY_TYPE, $defs);
        $url->set('id', $id);
        $url->set('url', 'https://target.example.com/' . $id);

        return $url;
    }

    /**
     * @param list<EmailQueueItem> $queueItems
     * @param array<string, ?EmailQueueItem>|null $freshQueueItemsById
     * @param array<string, array<string, Entity>> $targetsByType
     * @param array<string, array<string, Entity>> $nonRdbTargetsByType
     * @param array<string, list<array<string, mixed>>> $emailAddressRowsByLower
     * @param ?list<string> $chunkPendingIds
     * @param list<CampaignTrackingUrl> $trackingUrls
     * @param array<string, mixed> $state
     * @param ?callable(Entity): bool $canReadEntityCallback
     */
    private function createProcessor(
        array $queueItems,
        array $targetsByType,
        array $emailAddressRowsByLower,
        ?array $freshQueueItemsById = null,
        array $trackingUrls = [],
        string $templateBody = 'Hello!',
        bool $openTracking = false,
        bool $useStreamingQueueCursor = false,
        array &$state = [],
        array $nonRdbTargetsByType = [],
        ?array $chunkPendingIds = null,
        bool $actingUserActive = true,
        ?callable $canReadEntityCallback = null,
        bool $caseInsensitivePadSpaceTargets = false,
    ): SendingProcessor {
        $state = [
            'trackingUrlFindCalls' => 0,
            'targetGetByIdCalls' => 0,
            'targetRepoGetByIdIds' => [],
            'targetBatchQueries' => [],
            'getByAddressCalls' => 0,
            'pendingCheckQueries' => [],
            'selectQueries' => [],
            'updateQueries' => [],
            'claimQueries' => [],
            'claimedIds' => [],
            'massEmailStatusUpdateQueries' => [],
            'templateProcessCalls' => [],
            'sentEmails' => [],
            'savedEmailCount' => 0,
            'queueItemFindCalls' => 0,
            'queueItemSaveCalls' => 0,
            'isNotPendingCheckedIds' => [],
            'campaignLogSentCalls' => [],
        ];

        $queueItemsById = [];

        foreach ($queueItems as $item) {
            $queueItemsById["\0" . $item->getId()] = $item;
        }

        $chunkPendingIdSet = null;

        if ($chunkPendingIds !== null) {
            $chunkPendingIdSet = [];

            foreach ($chunkPendingIds as $pendingId) {
                $chunkPendingIdSet["\0" . $pendingId] = true;
            }
        }

        $freshMap = [];

        if ($freshQueueItemsById !== null) {
            $freshMap = $freshQueueItemsById;
        } else {
            foreach ($queueItems as $item) {
                $freshMap[$item->getId()] = $item;
            }
        }

        $config = $this->createMock(Config::class);
        $config->method('get')->willReturnCallback(
            static function (string $key, mixed $default = null) use ($openTracking): mixed {
                return match ($key) {
                    'massEmailMaxPerHourCount' => 10000,
                    'massEmailMaxPerBatchCount' => null,
                    'massEmailSiteUrl' => 'https://crm.example.com',
                    'massEmailOpenTracking' => $openTracking,
                    'massEmailDisableMandatoryOptOutLink' => false,
                    'massEmailVerp' => false,
                    'massEmailMaxAttemptCount' => 3,
                    default => $default,
                };
            }
        );

        $defaultLanguage = $this->createMock(Language::class);
        $defaultLanguage->method('translateLabel')->willReturnCallback(
            static fn (string $label): string => $label
        );

        $log = $this->createMock(Log::class);
        $accountFactory = $this->createMock(AccountFactory::class);

        $campaignService = $this->createMock(CampaignService::class);
        $campaignService->method('logSent')->willReturnCallback(
            static function (string $campaignId, EmailQueueItem $item) use (&$state): void {
                $state['campaignLogSentCalls'][] = [$campaignId, $item->getId()];
            }
        );

        $headersPreparator = $this->createMock(MessageHeadersPreparator::class);

        $templateProcessor = $this->createMock(TemplateProcessor::class);
        $templateProcessor->method('process')->willReturnCallback(
            static function (
                EmailTemplate $template,
                TemplateParams $params,
                TemplateData $data,
            ) use ($templateBody, &$state): TemplateResult {
                $state['templateProcessCalls'][] = [
                    'params' => $params,
                    'data' => $data,
                ];

                return new TemplateResult('Subject', $templateBody, true, []);
            }
        );

        $configDataProvider = $this->createMock(ConfigDataProvider::class);
        $configDataProvider->method('getSystemOutboundAddress')->willReturn('noreply@example.com');

        $applicationConfig = $this->createMock(ApplicationConfig::class);
        $applicationConfig->method('getSiteUrl')->willReturn('https://crm.example.com');

        $emailSender = $this->createMock(EmailSender::class);
        $emailSender->method('create')->willReturnCallback(
            function () use (&$state): Sender {
                $sender = $this->createMock(Sender::class);
                $sender->method('withSmtpParams')->willReturnSelf();
                $sender->method('withParams')->willReturnSelf();
                $sender->method('withAttachments')->willReturnSelf();
                $sender->method('withEnvelopeFromAddress')->willReturnSelf();
                $sender->method('send')->willReturnCallback(
                    static function (Email $email) use (&$state): void {
                        $state['sentEmails'][] = $email;
                    }
                );

                return $sender;
            }
        );

        $queryExecutor = $this->createMock(QueryExecutor::class);
        $queryExecutor->method('execute')->willReturnCallback(
            function (Query $query) use ($emailAddressRowsByLower, $queueItemsById, $chunkPendingIdSet, &$freshMap, &$state): PDOStatement {
                if ($query instanceof Update) {
                    $raw = $query->getRaw();
                    $from = $raw['from'] ?? null;
                    $setStatus = $raw['set']['status'] ?? null;

                    if ($from === MassEmail::ENTITY_TYPE) {
                        $state['massEmailStatusUpdateQueries'][] = $query;

                        $sth = $this->createMock(PDOStatement::class);
                        $sth->method('rowCount')->willReturn(1);

                        return $sth;
                    }

                    if ($from === EmailQueueItem::ENTITY_TYPE && $setStatus === EmailQueueItem::STATUS_SENDING) {
                        $state['claimQueries'][] = $query;
                        $id = $raw['whereClause'][Attribute::ID] ?? null;
                        $claimed = 0;

                        if (is_string($id)) {
                            $state['claimedIds'][] = $id;
                            $fresh = $freshMap[$id] ?? null;

                            if ($fresh !== null && $fresh->getStatus() === EmailQueueItem::STATUS_PENDING) {
                                $fresh->setStatus(EmailQueueItem::STATUS_SENDING);
                                $claimed = 1;
                            }
                        }

                        $sth = $this->createMock(PDOStatement::class);
                        $sth->method('rowCount')->willReturn($claimed);

                        return $sth;
                    }

                    $state['updateQueries'][] = $query;

                    $sth = $this->createMock(PDOStatement::class);
                    $sth->method('rowCount')->willReturn(1);

                    return $sth;
                }

                if ($query instanceof Select) {
                    if ($query->getFrom() === EmailQueueItem::ENTITY_TYPE) {
                        $state['pendingCheckQueries'][] = $query;
                        $raw = $query->getRaw();
                        $ids = $raw['whereClause'][Attribute::ID] ?? [];
                        $statusFilter = $raw['whereClause']['status'] ?? null;
                        $rows = [];

                        if (is_array($ids) && $statusFilter === EmailQueueItem::STATUS_PENDING) {
                            foreach ($ids as $id) {
                                if (!is_string($id)) {
                                    continue;
                                }

                                if ($chunkPendingIdSet !== null) {
                                    if (isset($chunkPendingIdSet["\0" . $id])) {
                                        $rows[] = [Attribute::ID => $id];
                                    }

                                    continue;
                                }

                                $item = $queueItemsById["\0" . $id] ?? null;

                                if ($item !== null && $item->getStatus() === EmailQueueItem::STATUS_PENDING) {
                                    $rows[] = [Attribute::ID => $id];
                                }
                            }
                        }

                        $idx = 0;
                        $sth = $this->createMock(PDOStatement::class);
                        $sth->method('fetch')->willReturnCallback(
                            static function () use ($rows, &$idx): array|false {
                                if (!array_key_exists($idx, $rows)) {
                                    return false;
                                }

                                return $rows[$idx++];
                            }
                        );

                        return $sth;
                    }

                    $state['selectQueries'][] = $query;
                    $raw = $query->getRaw();
                    $lowers = $raw['whereClause']['lower'] ?? [];
                    $rows = [];

                    if (is_array($lowers)) {
                        foreach ($lowers as $lower) {
                            if (is_string($lower) && isset($emailAddressRowsByLower[$lower])) {
                                foreach ($emailAddressRowsByLower[$lower] as $row) {
                                    $rows[] = $row;
                                }
                            }
                        }
                    }

                    $idx = 0;
                    $sth = $this->createMock(PDOStatement::class);
                    $sth->method('fetch')->willReturnCallback(
                        static function () use ($rows, &$idx): array|false {
                            if (!array_key_exists($idx, $rows)) {
                                return false;
                            }

                            return $rows[$idx++];
                        }
                    );

                    return $sth;
                }

                return $this->createMock(PDOStatement::class);
            }
        );

        $emailAddressRepo = $this->createMock(EmailAddressRepository::class);
        $emailAddressRepo->method('getByAddress')->willReturnCallback(
            function (string $address) use ($emailAddressRowsByLower, &$state): ?EmailAddress {
                $state['getByAddressCalls']++;
                $lower = mb_strtolower($address, 'UTF-8');
                $rows = $emailAddressRowsByLower[$lower] ?? [];

                if ($rows === []) {
                    return null;
                }

                $defs = $this->ormMetadata->get(EmailAddress::ENTITY_TYPE) ?? ['attributes' => [], 'relations' => []];
                $ea = new EmailAddress(EmailAddress::ENTITY_TYPE, $defs);
                $ea->set('lower', $lower);
                $ea->set('invalid', (bool) ($rows[0]['invalid'] ?? false));
                $ea->set('optOut', (bool) ($rows[0]['optOut'] ?? false));

                return $ea;
            }
        );

        $queueItemRepo = $this->createMock(RDBRepository::class);
        $queueItemRepo->method('sth')->willReturnCallback(
            function () use ($queueItems, $useStreamingQueueCursor, &$state): RDBSelectBuilder {
                $sb = $this->createMock(RDBSelectBuilder::class);
                $sb->method('where')->willReturnSelf();
                $sb->method('limit')->willReturnSelf();
                $sb->method('find')->willReturnCallback(
                    function () use ($queueItems, $useStreamingQueueCursor, &$state): Collection {
                        $state['queueItemFindCalls']++;

                        if ($useStreamingQueueCursor) {
                            return $this->createOneShotCollection($queueItems);
                        }

                        return new EntityCollection($queueItems, EmailQueueItem::ENTITY_TYPE);
                    }
                );

                return $sb;
            }
        );
        $queueItemRepo->method('where')->willReturnCallback(
            function () use ($queueItems, &$state): RDBSelectBuilder {
                $sb = $this->createMock(RDBSelectBuilder::class);
                $sb->method('count')->willReturn(0);
                $sb->method('find')->willReturnCallback(
                    static function () use ($queueItems, &$state): EntityCollection {
                        $state['queueItemFindCalls']++;

                        return new EntityCollection($queueItems, EmailQueueItem::ENTITY_TYPE);
                    }
                );

                return $sb;
            }
        );

        $emailDefs = $this->ormMetadata->get(Email::ENTITY_TYPE) ?? ['attributes' => [], 'relations' => []];
        $emailRepo = $this->createMock(RDBRepository::class);
        $emailRepo->method('getNew')->willReturnCallback(
            static fn (): Email => new Email(Email::ENTITY_TYPE, $emailDefs)
        );

        $createTargetRdbRepo = function (string $entityType) use ($targetsByType, $caseInsensitivePadSpaceTargets, &$state): RDBRepository {
            $findTargetById = static function (string $id) use ($entityType, $targetsByType, $caseInsensitivePadSpaceTargets): ?Entity {
                if (!$caseInsensitivePadSpaceTargets) {
                    return $targetsByType[$entityType]["\0" . $id] ?? null;
                }

                $needle = strtolower(rtrim($id, ' '));

                foreach ($targetsByType[$entityType] ?? [] as $entity) {
                    if (strtolower(rtrim($entity->getId(), ' ')) === $needle) {
                        return $entity;
                    }
                }

                return null;
            };

            $repo = $this->createMock(RDBRepository::class);
            $repo->method('where')->willReturnCallback(
                function (array $where) use ($entityType, $findTargetById, &$state): RDBSelectBuilder {
                    $ids = $where[Attribute::ID] ?? [];
                    $this->assertIsArray($ids);
                    $state['targetBatchQueries'][$entityType][] = $ids;

                    $foundByStoredId = [];

                    foreach ($ids as $id) {
                        if (!is_string($id)) {
                            continue;
                        }

                        $entity = $findTargetById($id);

                        if ($entity !== null) {
                            $foundByStoredId["\0" . $entity->getId()] = $entity;
                        }
                    }

                    $sb = $this->createMock(RDBSelectBuilder::class);
                    $sb->method('find')->willReturn(new EntityCollection(array_values($foundByStoredId), $entityType));

                    return $sb;
                }
            );
            $repo->method('getById')->willReturnCallback(
                static function (string $id) use ($entityType, $findTargetById, &$state): ?Entity {
                    $state['targetRepoGetByIdIds'][] = [$entityType, $id];

                    return $findTargetById($id);
                }
            );

            return $repo;
        };

        $nonRdbRepos = [];

        foreach (array_keys($nonRdbTargetsByType) as $nonRdbType) {
            $nonRdbRepos[$nonRdbType] = $this->createMock(Repository::class);
        }

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getQueryBuilder')->willReturnCallback(static fn (): QueryBuilder => new QueryBuilder());
        $entityManager->method('getQueryExecutor')->willReturn($queryExecutor);
        $entityManager->method('getRepository')->willReturnCallback(
            static function (string $entityType) use ($emailAddressRepo, $targetsByType, $nonRdbRepos, $createTargetRdbRepo): Repository {
                if ($entityType === EmailAddress::ENTITY_TYPE) {
                    return $emailAddressRepo;
                }

                if (isset($nonRdbRepos[$entityType])) {
                    return $nonRdbRepos[$entityType];
                }

                if (isset($targetsByType[$entityType])) {
                    return $createTargetRdbRepo($entityType);
                }

                throw new \RuntimeException("Unexpected getRepository($entityType)");
            }
        );
        $entityManager->method('hasRepository')->willReturnCallback(
            static fn (string $entityType): bool => isset($targetsByType[$entityType]) || isset($nonRdbRepos[$entityType])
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

        $userRepo = $this->createMock(RDBRepository::class);
        $userRepo->method('getById')->willReturn($actingUser);
        $userRepo->method('clone')->willReturnCallback(
            function () use ($actingUser): RDBSelectBuilder {
                $sb = $this->createMock(RDBSelectBuilder::class);
                $sb->method('findOne')->willReturn($actingUser);

                return $sb;
            }
        );

        $entityManager->method('getRDBRepositoryByClass')->willReturnCallback(
            static function (string $className) use ($queueItemRepo, $emailRepo, $userRepo): RDBRepository {
                return match ($className) {
                    EmailQueueItem::class => $queueItemRepo,
                    Email::class => $emailRepo,
                    User::class => $userRepo,
                    default => throw new \RuntimeException("Unexpected getRDBRepositoryByClass($className)"),
                };
            }
        );
        $entityManager->method('getRDBRepository')->willReturnCallback(
            static function (string $entityType) use ($targetsByType, $nonRdbRepos, $createTargetRdbRepo): RDBRepository {
                if (isset($nonRdbRepos[$entityType])) {
                    throw new \RuntimeException("Repository '{$entityType}' is not RDBRepository.");
                }

                if (isset($targetsByType[$entityType])) {
                    return $createTargetRdbRepo($entityType);
                }

                throw new \RuntimeException("Unexpected getRDBRepository($entityType)");
            }
        );
        $entityManager->method('getEntityById')->willReturnCallback(
            static function (string $entityType, string $id) use ($freshMap, $targetsByType, $nonRdbTargetsByType, &$state): ?Entity {
                if ($entityType === EmailQueueItem::ENTITY_TYPE) {
                    $state['isNotPendingCheckedIds'][] = $id;

                    return $freshMap[$id] ?? null;
                }

                if ($entityType === '' || $id === '') {
                    throw new \RuntimeException("Invalid entityType/id passed to getEntityById('{$entityType}', '{$id}').");
                }

                $state['targetGetByIdCalls']++;

                return $targetsByType[$entityType]["\0" . $id]
                    ?? $nonRdbTargetsByType[$entityType]["\0" . $id]
                    ?? null;
            }
        );
        $entityManager->method('getRelation')->willReturnCallback(
            function (Entity $entity, string $link) use ($trackingUrls, &$state): RDBRelation {
                $this->assertSame('trackingUrls', $link);

                $rel = $this->createMock(RDBRelation::class);
                $rel->method('find')->willReturnCallback(
                    function () use ($trackingUrls, &$state): Collection {
                        $state['trackingUrlFindCalls']++;

                        // Return a one-shot non-rewindable collection to prove SendingProcessor materializes it!
                        return $this->createOneShotCollection($trackingUrls);
                    }
                );

                return $rel;
            }
        );
        $entityManager->method('saveEntity')->willReturnCallback(
            static function (Entity $entity) use (&$state): void {
                if ($entity instanceof EmailQueueItem) {
                    $state['queueItemSaveCalls']++;
                } elseif ($entity instanceof Email) {
                    $state['savedEmailCount']++;
                }
            }
        );

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('checkEntityRead')->willReturnCallback(
            static function (User $user, Entity $entity) use ($canReadEntityCallback): bool {
                if ($canReadEntityCallback !== null) {
                    return $canReadEntityCallback($entity);
                }

                return true;
            }
        );
        $aclManager->method('checkField')->willReturn(true);

        $userAclManagerProvider = $this->createMock(UserAclManagerProvider::class);
        $userAclManagerProvider->method('get')->willReturn($aclManager);

        return new SendingProcessor(
            $config,
            $entityManager,
            $defaultLanguage,
            $emailSender,
            $log,
            $accountFactory,
            $campaignService,
            $headersPreparator,
            $templateProcessor,
            $configDataProvider,
            $applicationConfig,
            $userAclManagerProvider,
        );
    }

    /**
     * @template TEntity of Entity
     * @param list<TEntity> $items
     * @return SthCollection<TEntity>
     */
    private function createOneShotCollection(array $items): SthCollection
    {
        $consumed = false;

        /** @var SthCollection<TEntity>&\PHPUnit\Framework\MockObject\MockObject $collection */
        $collection = $this->createMock(SthCollection::class);
        $collection->method('getIterator')->willReturnCallback(
            static function () use ($items, &$consumed): Generator {
                if ($consumed) {
                    throw new \LogicException('One-shot streaming collection cannot be iterated twice.');
                }

                $consumed = true;

                foreach ($items as $item) {
                    yield $item;
                }
            }
        );

        return $collection;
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
}
