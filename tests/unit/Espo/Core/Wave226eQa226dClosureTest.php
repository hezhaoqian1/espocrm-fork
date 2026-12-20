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

namespace tests\unit\Espo\Core;

use Espo\Core\FileStorage\Attachment as StorageAttachment;
use Espo\Core\FileStorage\Manager as FileStorageManager;
use Espo\Core\FileStorage\Storages\EspoUploadDir;
use Espo\Core\ORM\Entity as CoreEntity;
use Espo\Core\ORM\EntityManager;
use Espo\Core\Record\Deleted\DefaultRestorer;
use Espo\Core\Record\Deleted\RestorerFactory;
use Espo\Core\Utils\File\Manager as FileManager;
use Espo\Core\Utils\Metadata;
use Espo\Entities\Attachment;
use Espo\Hooks\Attachment\RemoveFile;
use Espo\Modules\Crm\Tools\Opportunity\Report\Util as ReportUtil;
use Espo\ORM\Defs;
use Espo\ORM\Defs\EntityDefs;
use Espo\ORM\Entity;
use Espo\ORM\EntityFactory;
use Espo\ORM\Metadata as OrmMetadata;
use Espo\ORM\MetadataDataProvider;
use Espo\ORM\Name\Attribute;
use Espo\ORM\Query\Select;
use Espo\ORM\Query\SelectBuilder;
use Espo\ORM\Query\UnionBuilder;
use Espo\ORM\QueryBuilder;
use Espo\ORM\QueryComposer\MysqlQueryComposer;
use Espo\ORM\QueryComposer\PostgresqlQueryComposer;
use Espo\ORM\Repository\Option\RemoveOptions;
use Espo\ORM\Repository\RDBRepository;
use Espo\ORM\Repository\RDBSelectBuilder;
use Espo\ORM\TransactionManager;
use Espo\ORM\Type\AttributeType;
use Espo\Repositories\Attachment as AttachmentRepository;
use GuzzleHttp\Psr7\Utils;
use PDO;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;

/**
 * Wave #226e: Closes remaining QA [02:16] red-team findings on Wave #226d
 * (W226D-02b/c, W226D-03a/b, W226D-04) + Opportunity\Report\Util R2 polish.
 */
class Wave226eQa226dClosureTest extends TestCase
{
    public function testDefaultRestorerRejectsDisabledOrLowercasePlatformFnIncompleteManyManyAndComposesValidDualDialectSql(): void
    {
        $salesOrderItemRaw = [
            'attributes' => [
                'id' => ['type' => AttributeType::ID],
                'name' => ['type' => AttributeType::VARCHAR],
                'accountId' => ['type' => AttributeType::FOREIGN_ID],
                'accountName' => ['type' => AttributeType::FOREIGN, 'relation' => 'account', 'foreign' => 'name'],
                'deleted' => ['type' => AttributeType::BOOL],
            ],
            'relations' => [
                'account' => [
                    'type' => Entity::BELONGS_TO,
                    'entity' => 'Account',
                    'key' => 'accountId',
                    'foreignKey' => 'id',
                ],
                'badNoRelName' => [
                    'type' => Entity::MANY_MANY,
                    'entity' => 'EmailAddress',
                    'midKeys' => ['entityId', 'emailAddressId'],
                ],
                'badShortMidKeys' => [
                    'type' => Entity::MANY_MANY,
                    'entity' => 'EmailAddress',
                    'relationName' => 'entityEmailAddress',
                    'midKeys' => ['entityId'],
                ],
                'goodEmails' => [
                    'type' => Entity::MANY_MANY,
                    'entity' => 'EmailAddress',
                    'relationName' => 'entityEmailAddress',
                    'midKeys' => ['entityId', 'emailAddressId'],
                    'additionalColumns' => ['primary' => ['type' => AttributeType::BOOL]],
                ],
            ],
        ];
        $accountRaw = [
            'attributes' => [
                'id' => ['type' => AttributeType::ID],
                'name' => ['type' => AttributeType::VARCHAR],
                'deleted' => ['type' => AttributeType::BOOL],
            ],
        ];
        $emailAddrRaw = [
            'attributes' => [
                'id' => ['type' => AttributeType::ID],
                'lower' => ['type' => AttributeType::VARCHAR],
                'deleted' => ['type' => AttributeType::BOOL],
            ],
        ];

        $salesOrderItemDefs = EntityDefs::fromRaw($salesOrderItemRaw, 'SalesOrderItem');
        $accountDefs = EntityDefs::fromRaw($accountRaw, 'Account');
        $emailAddrDefs = EntityDefs::fromRaw($emailAddrRaw, 'EmailAddress');

        $entityMap = [
            'SalesOrderItem' => $salesOrderItemDefs,
            'Account' => $accountDefs,
            'EmailAddress' => $emailAddrDefs,
        ];
        $defs = $this->createMock(Defs::class);
        $defs->method('tryGetEntity')->willReturnCallback(
            static fn (string $n): ?EntityDefs => $entityMap[$n] ?? null
        );

        $pdoMysql = $this->createMock(PDO::class);
        $pdoMysql->method('getAttribute')->with(PDO::ATTR_DRIVER_NAME)->willReturn('mysql');
        $pdoMysql->method('quote')->willReturnCallback(
            static fn (string $v): string => "'" . str_replace("'", "\\'", $v) . "'"
        );

        $em = $this->createMock(EntityManager::class);
        $em->method('getDefs')->willReturn($defs);
        $em->method('getPDO')->willReturn($pdoMysql);

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')->willReturnCallback(
            static function (array|string $path): mixed {
                $k = is_array($path) ? implode('.', $path) : $path;

                return match ($k) {
                    'app.orm.platforms.Mysql.functionConverterClassNameMap' => [
                        'DISABLED_NULL_FN' => null,
                        'DISABLED_EMPTY_FN' => '',
                        'lowerCaseFn' => 'Espo\\Custom\\Fn',
                        'VALID_UPPER_FN' => 'Espo\\Custom\\ValidFn',
                    ],
                    default => null,
                };
            }
        );

        $restorer = new DefaultRestorer($em, $metadata, $this->createMock(RestorerFactory::class));
        $hasValid = new ReflectionMethod(DefaultRestorer::class, 'hasValidCustomOrder');

        // W226D-02b: Disabled (null / '') and lowercase platform custom functions MUST be rejected!
        $this->assertFalse(
            $hasValid->invoke($restorer, ['order' => [['DISABLED_NULL_FN:(name)', '{direction}']]], $salesOrderItemDefs),
            'W226D-02b: Disabled null functionConverterClassNameMap entry must be rejected.'
        );
        $this->assertFalse(
            $hasValid->invoke($restorer, ['order' => [['DISABLED_EMPTY_FN:(name)', '{direction}']]], $salesOrderItemDefs),
            'W226D-02b: Disabled empty-string functionConverterClassNameMap entry must be rejected.'
        );
        $this->assertFalse(
            $hasValid->invoke($restorer, ['order' => [['lowerCaseFn:(name)', '{direction}']]], $salesOrderItemDefs),
            'W226D-02b: Lowercase functionConverterClassNameMap key must be rejected (BaseQueryComposer uppercases names).'
        );
        $this->assertTrue(
            $hasValid->invoke($restorer, ['order' => [['VALID_UPPER_FN:(name)', '{direction}']]], $salesOrderItemDefs),
            'Positive control: Non-empty uppercase custom platform function must be accepted.'
        );

        // W226D-02c: MANY_MANY missing relationName or 2-element midKeys MUST be rejected (string & array join)!
        $this->assertFalse(
            $hasValid->invoke($restorer, [
                'order' => [['badNoRelName.lower', '{direction}']],
                'leftJoins' => ['badNoRelName'],
            ], $salesOrderItemDefs),
            'W226D-02c: MANY_MANY string join without relationName must be rejected.'
        );
        $this->assertFalse(
            $hasValid->invoke($restorer, [
                'order' => [['badShortMidKeys.lower', '{direction}']],
                'leftJoins' => [['badShortMidKeys', 'badShortMidKeys']],
            ], $salesOrderItemDefs),
            'W226D-02c: MANY_MANY array join with incomplete midKeys must be rejected.'
        );
        $this->assertTrue(
            $hasValid->invoke($restorer, [
                'order' => [['goodEmails.lower', '{direction}']],
                'leftJoins' => [['goodEmails', 'goodEmails', ['primary' => true]]],
            ], $salesOrderItemDefs),
            'Positive control: Complete MANY_MANY join metadata must be accepted.'
        );

        // W226D-04: Drive real MysqlQueryComposer & PostgresqlQueryComposer against validated snake_case fromAlias query!
        $ormData = [
            'SalesOrderItem' => $salesOrderItemRaw,
            'Account' => $accountRaw,
            'EmailAddress' => $emailAddrRaw,
        ];
        $provider = $this->createMock(MetadataDataProvider::class);
        $provider->method('get')->willReturn($ormData);
        $ormMeta = new OrmMetadata($provider);

        $entityFactory = $this->createMock(EntityFactory::class);
        $entityFactory->method('create')->willReturnCallback(
            static fn (string $et): Entity => new CoreEntity($et, $ormData[$et])
        );

        $select = SelectBuilder::create()
            ->from('SalesOrderItem', 'sales_order_item')
            ->withDeleted()
            ->leftJoin('Account', 'acc2', ['sales_order_item.accountId:' => 'acc2.id'])
            ->order('acc2.name', 'ASC')
            ->order('id', 'ASC')
            ->build();

        $mysqlComposer = new MysqlQueryComposer($pdoMysql, $entityFactory, $ormMeta);
        $mysqlSql = $mysqlComposer->composeSelect($select);
        $this->assertStringContainsString('FROM `sales_order_item` AS `sales_order_item`', $mysqlSql);
        $this->assertStringContainsString('LEFT JOIN `account` AS `acc2` ON sales_order_item.account_id = acc2.id', $mysqlSql);
        $this->assertStringContainsString('ORDER BY acc2.name ASC, sales_order_item.id ASC', $mysqlSql);

        $pgComposer = new PostgresqlQueryComposer($pdoMysql, $entityFactory, $ormMeta);
        $pgSql = $pgComposer->composeSelect($select);
        $this->assertStringContainsString('FROM "sales_order_item" AS "sales_order_item"', $pgSql);
        $this->assertStringContainsString('LEFT JOIN "account" AS "acc2" ON "sales_order_item"."account_id" = "acc2"."id"', $pgSql);
        $this->assertStringContainsString('ORDER BY "acc2"."name" ASC, "sales_order_item"."id" ASC', $pgSql);
    }

    public function testRemoveFileHandlesLegacyUnsafeUploadSourceIdWithout500AndScopesBasenameToEspoUploadDirOnly(): void
    {
        $attDefs = [
            'attributes' => [
                'id' => ['type' => AttributeType::ID],
                'sourceId' => ['type' => AttributeType::VARCHAR],
                'storage' => ['type' => AttributeType::VARCHAR],
                'storageFilePath' => ['type' => AttributeType::VARCHAR],
                'type' => ['type' => AttributeType::VARCHAR],
            ],
        ];

        // W226D-03a: Legacy EspoUploadDir row with '/' in sourceId and duplicateCount === 0 MUST NOT throw FileError 500!
        $legacySlashAtt = new Attachment(Attachment::ENTITY_TYPE, $attDefs);
        $legacySlashAtt->set([
            'id' => 'att-legacy-1',
            'sourceId' => 'legacy/unsafe-id',
            'storage' => EspoUploadDir::NAME,
            'type' => 'image/png',
        ]);

        $txMgr = $this->createMock(TransactionManager::class);
        $txMgr->method('isStarted')->willReturn(false);

        $sbZero = $this->createMock(RDBSelectBuilder::class);
        $sbZero->method('count')->willReturn(0);
        $sbZero->method('limit')->willReturnSelf();
        $sbZero->method('forShare')->willReturnSelf();
        $sbZero->method('findOne')->willReturn(null);

        $capturedWheres = [];
        $attRepo = $this->createMock(RDBRepository::class);
        $attRepo->method('where')->willReturnCallback(
            static function (array $w) use (&$capturedWheres, $sbZero): RDBSelectBuilder {
                $capturedWheres[] = $w;

                return $sbZero;
            }
        );
        $attRepo->method('clone')->willReturnCallback(
            static function (Select $q) use (&$capturedWheres, $sbZero): RDBSelectBuilder {
                $capturedWheres[] = $q->getRaw()['whereClause'] ?? [];

                return $sbZero;
            }
        );

        $em = $this->createMock(EntityManager::class);
        $em->method('getTransactionManager')->willReturn($txMgr);
        $em->method('getRDBRepositoryByClass')->with(Attachment::class)->willReturn($attRepo);

        // Real EspoUploadDir inside FileStorageManager would throw FileError on 'legacy/unsafe-id'!
        $realUploadDir = new EspoUploadDir(new FileManager());
        $fsFactory = $this->createMock(\Espo\Core\FileStorage\Factory::class);
        $fsFactory->method('create')->with(EspoUploadDir::NAME)->willReturn($realUploadDir);
        $realFs = new FileStorageManager($fsFactory);

        $removeHook = new RemoveFile(
            $this->createMock(Metadata::class),
            $em,
            new FileManager(),
            $realFs,
        );

        // MUST complete cleanly without throwing FileError!
        $removeHook->afterRemove($legacySlashAtt, RemoveOptions::fromAssoc([]));
        $this->assertNotEmpty($capturedWheres);
        $this->assertSame(
            ['legacy/unsafe-id', 'unsafe-id'],
            $capturedWheres[0]['OR']['sourceId'] ?? null,
            'W226D-03: EspoUploadDir refCount check must still include basename for legacy rows.'
        );

        // W226D-03b: Non-EspoUploadDir storage (e.g. AwsS3 with hierarchical sourceId '2026/01/doc1')
        // MUST NOT expand basename 'doc1' in Repositories\Attachment OR RemoveFile!
        $s3Att = new Attachment(Attachment::ENTITY_TYPE, $attDefs);
        $s3Att->set([
            'id' => 'att-s3-1',
            'sourceId' => '2026/01/doc1',
            'storage' => 'AwsS3',
        ]);

        $capturedWheres = [];
        $fsS3 = $this->createMock(FileStorageManager::class);
        $fsS3->method('exists')->willReturn(false);

        $refAttRepo = new ReflectionClass(AttachmentRepository::class);
        /** @var AttachmentRepository $repoInst */
        $repoInst = $refAttRepo->newInstanceWithoutConstructor();
        $refAttRepo->getProperty('entityManager')->setValue($repoInst, $em);
        $refAttRepo->getProperty('fileStorageManager')->setValue($repoInst, $fsS3);

        $mAssert = new ReflectionMethod(AttachmentRepository::class, 'assertNoExistingStoredFileConflict');
        $mAssert->invoke($repoInst, $s3Att);
        $this->assertSame(
            '2026/01/doc1',
            $capturedWheres[0]['OR']['sourceId'] ?? null,
            'W226D-03b: AwsS3 assertNoExistingStoredFileConflict() must NOT expand basename(sourceId).'
        );

        $capturedWheres = [];
        $mCleanup = new ReflectionMethod(AttachmentRepository::class, 'cleanupOrphanStoredFile');
        $mCleanup->invoke($repoInst, $s3Att);
        $this->assertSame(
            '2026/01/doc1',
            $capturedWheres[0]['OR']['sourceId'] ?? null,
            'W226D-03b: AwsS3 cleanupOrphanStoredFile() must NOT expand basename(sourceId).'
        );

        $capturedWheres = [];
        $removeHookS3 = new RemoveFile(
            $this->createMock(Metadata::class),
            $em,
            new FileManager(),
            $fsS3,
        );
        $removeHookS3->afterRemove($s3Att, RemoveOptions::fromAssoc([]));
        $this->assertSame(
            '2026/01/doc1',
            $capturedWheres[0]['OR']['sourceId'] ?? null,
            'W226D-03b: AwsS3 RemoveFile must NOT expand basename(sourceId).'
        );
    }

    public function testOpportunityReportUtilHandlesTrailingColonForeignHavingAndHoistsWithRecursiveOutOfSubquery(): void
    {
        $oppDefs = EntityDefs::fromRaw([
            'attributes' => [
                'id' => ['type' => AttributeType::ID],
                'accountId' => ['type' => AttributeType::FOREIGN_ID],
                'accountName' => ['type' => AttributeType::FOREIGN, 'relation' => 'account', 'foreign' => 'name'],
            ],
        ], 'Opportunity');
        $defs = $this->createMock(Defs::class);
        $defs->method('tryGetEntity')->with('Opportunity')->willReturn($oppDefs);

        $em = $this->createMock(EntityManager::class);
        $em->method('getQueryBuilder')->willReturn(new QueryBuilder());
        $em->method('getDefs')->willReturn($defs);

        $util = new ReportUtil($this->createMock(Metadata::class), $em);

        $cteUnion = UnionBuilder::create()
            ->query(SelectBuilder::create()->from('Account')->select(['id'])->build())
            ->build();

        $rawQuery = Select::fromRaw([
            'from' => 'Opportunity',
            'distinct' => true,
            'select' => [['SUM:amountConverted', 'amount']],
            'leftJoins' => [
                ['account', 'account'],
                ['Team', 'teamsFilter', ['teamsFilter.id' => 'team-1']],
            ],
            'havingClause' => ['accountName:' => 'name'],
            'withRecursive' => [[$cteUnion, 'cteName']],
        ]);

        $qb = SelectBuilder::create()->clone($rawQuery);
        $util->handleDistinctReportQueryBuilder($qb, ['stage' => ['Closed Won']]);

        $outerRaw = $qb->build()->getRaw();
        $subQuery = $outerRaw['whereClause']['id=s'] ?? null;
        $this->assertInstanceOf(Select::class, $subQuery);
        $subRaw = $subQuery->getRaw();

        $this->assertArrayNotHasKey(
            'withRecursive',
            $subRaw,
            'R2 polish: Hoisted withRecursive should be stripped from inner id=s subquery.'
        );
        $this->assertArrayHasKey(
            'withRecursive',
            $outerRaw,
            'Outer query must retain hoisted withRecursive.'
        );

        $outerLeftJoinAliases = array_map(
            static fn ($j): string => is_array($j) ? (string) ($j[1] ?? $j[0]) : (string) $j,
            is_array($outerRaw['leftJoins'] ?? null) ? $outerRaw['leftJoins'] : []
        );
        $this->assertContains(
            'account',
            $outerLeftJoinAliases,
            'R2 polish: Trailing-colon FOREIGN attribute `accountName:` in havingClause must retain `account` join.'
        );
        $this->assertNotContains('teamsFilter', $outerLeftJoinAliases);
    }

    public function testEspoUploadDirXbFallbackReturnsConflictOnExistingTargetWithoutOverwriting(): void
    {
        $tmpDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'w226e-xb-' . bin2hex(random_bytes(4));
        mkdir($tmpDir, 0777, true);
        $targetFile = $tmpDir . DIRECTORY_SEPARATOR . 'att-xb-2';

        try {
            file_put_contents($targetFile, 'original-live-bytes');

            $xbStorage = new class (new FileManager(), $targetFile) extends EspoUploadDir {
                public function __construct(FileManager $fm, private string $path)
                {
                    parent::__construct($fm);
                }

                protected function getFilePath(StorageAttachment $attachment): string
                {
                    return $this->path;
                }

                protected function createHardLink(string $tmpPath, string $filePath): bool
                {
                    return false;
                }
            };

            $storageAtt = $this->createMock(StorageAttachment::class);
            $storageAtt->method('getSourceId')->willReturn('att-xb-2');

            $caught = false;
            try {
                $xbStorage->putStreamExclusive($storageAtt, Utils::streamFor('overwrite-attempt'));
            } catch (\Espo\Core\Exceptions\Conflict) {
                $caught = true;
            }

            $this->assertTrue($caught, 'W226D-04: fopen(xb) fallback must throw Conflict on pre-existing target.');
            $this->assertSame('original-live-bytes', file_get_contents($targetFile));
        } finally {
            @unlink($targetFile);
            @rmdir($tmpDir);
        }
    }
}
