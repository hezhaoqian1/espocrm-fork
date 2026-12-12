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

use Espo\Core\ORM\Helper as OrmHelper;
use Espo\Core\Utils\Config;
use Espo\Core\Utils\Json;
use Espo\Core\Utils\Metadata;
use Espo\Entities\Autofollow;
use Espo\Entities\Preferences as PreferencesEntity;
use Espo\Entities\User;
use Espo\ORM\Entity;
use Espo\ORM\EntityCollection;
use Espo\ORM\EntityFactory;
use Espo\ORM\EntityManager;
use Espo\ORM\Executor\QueryExecutor;
use Espo\ORM\Metadata as OrmMetadata;
use Espo\ORM\MetadataDataProvider;
use Espo\ORM\Name\Attribute;
use Espo\ORM\Query\Delete;
use Espo\ORM\Query\Insert;
use Espo\ORM\Query\Query;
use Espo\ORM\Query\Select;
use Espo\ORM\QueryBuilder;
use Espo\ORM\TransactionManager;
use Espo\ORM\QueryComposer\MysqlQueryComposer;
use Espo\ORM\QueryComposer\PostgresqlQueryComposer;
use Espo\ORM\Repository\RDBRepository;
use Espo\ORM\Repository\RDBSelectBuilder;
use Espo\ORM\Type\AttributeType;
use Espo\Repositories\Preferences as PreferencesRepository;
use PDO;
use PDOStatement;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use stdClass;

class PreferencesTest extends TestCase
{
    public function testSaveSkipsUserLookupWhenAutoFollowNotChanged(): void
    {
        $executedQueries = [];

        $env = $this->createHarness(
            preferencesRows: [],
            autofollowRows: [],
            executedQueries: $executedQueries,
        );

        $env['entityManager']
            ->expects($this->never())
            ->method('getEntityById');

        $entity = $this->createPreferencesEntity('u1', [
            'dashboardLayout' => [(object) ['name' => 'My Espo', 'layout' => []]],
            'dashletsOptions' => (object) ['d1' => (object) ['title' => 'Old']],
            'autoFollowEntityTypeList' => ['Account'],
        ]);
        $entity->setAsFetched();

        $entity->set('dashletsOptions', (object) ['d1' => (object) ['title' => 'New']]);

        $env['repository']->save($entity);

        $this->assertCount(1, $executedQueries);
        $this->assertInstanceOf(Insert::class, $executedQueries[0]);
    }

    public function testSaveUpdatesAutofollowOnlyForNonPortalUserWhenChanged(): void
    {
        $executedQueries = [];
        $createdAutofollows = [];

        $regularUser = $this->createUserEntity('u1', User::TYPE_REGULAR);
        $portalUser = $this->createUserEntity('p1', User::TYPE_PORTAL);

        $env = $this->createHarness(
            preferencesRows: [],
            autofollowRows: [],
            executedQueries: $executedQueries,
            usersById: [
                'u1' => $regularUser,
                'p1' => $portalUser,
            ],
            createdAutofollows: $createdAutofollows,
        );

        // 1) Regular user with changed autoFollowEntityTypeList -> deletes old + creates stream-enabled types only.
        $regularPrefs = $this->createPreferencesEntity('u1', [
            'autoFollowEntityTypeList' => ['Account'],
        ]);
        $regularPrefs->setAsFetched();
        $regularPrefs->set('autoFollowEntityTypeList', ['Account', 'Contact', 'NonStreamScope']);

        $env['repository']->save($regularPrefs);

        $this->assertCount(2, $executedQueries);
        $this->assertInstanceOf(Insert::class, $executedQueries[0]);
        $this->assertInstanceOf(Delete::class, $executedQueries[1]);
        $this->assertSame(
            [
                ['userId' => 'u1', 'entityType' => 'Account'],
                ['userId' => 'u1', 'entityType' => 'Contact'],
            ],
            $createdAutofollows,
        );

        // 2) Portal user with changed autoFollowEntityTypeList -> skips Autofollow delete & insert.
        $portalPrefs = $this->createPreferencesEntity('p1', [
            'autoFollowEntityTypeList' => [],
        ]);
        $portalPrefs->setAsFetched();
        $portalPrefs->set('autoFollowEntityTypeList', ['Account']);

        $env['repository']->save($portalPrefs);

        $this->assertCount(3, $executedQueries);
        $this->assertInstanceOf(Insert::class, $executedQueries[2]);
        $this->assertCount(2, $createdAutofollows);

        // 3) Missing user with changed autoFollowEntityTypeList -> skips Autofollow delete & insert.
        $missingPrefs = $this->createPreferencesEntity('u-missing', [
            'autoFollowEntityTypeList' => [],
        ]);
        $missingPrefs->setAsFetched();
        $missingPrefs->set('autoFollowEntityTypeList', ['Account']);

        $env['repository']->save($missingPrefs);

        $this->assertCount(4, $executedQueries);
        $this->assertInstanceOf(Insert::class, $executedQueries[3]);
        $this->assertCount(2, $createdAutofollows);
    }

    public function testGetByIdListBatchesQueriesWithExactParityAndIsolatesDefaultObjects(): void
    {
        $executedQueries = [];

        $configDashletsOptions = (object) [
            'd-default' => (object) ['title' => 'Default Dashlet'],
        ];
        $configDashboardLayout = [
            (object) ['name' => 'Default Tab', 'layout' => [(object) ['id' => 'd-default', 'name' => 'Stream']]],
        ];

        $env = $this->createHarness(
            preferencesRows: [
                'u1' => Json::encode((object) [
                    'timeZone' => 'America/New_York',
                    'dashboardLayout' => [(object) ['name' => 'U1 Tab', 'layout' => []]],
                    'dashletsOptions' => (object) ['d1' => (object) ['title' => 'U1']],
                ]),
                'u2' => Json::encode((object) [
                    'timeZone' => 'Europe/Berlin',
                    'dashboardLayout' => [],
                    'dashletsOptions' => (object) [],
                ]),
                '0' => Json::encode((object) [
                    'timeZone' => 'UTC',
                    'dashboardLayout' => [(object) ['name' => 'Zero Tab', 'layout' => []]],
                    'dashletsOptions' => (object) ['d0' => (object) ['title' => 'Zero']],
                ]),
            ],
            autofollowRows: [
                ['userId' => 'u1', 'entityType' => 'Account'],
                ['userId' => 'u1', 'entityType' => 'Case'],
                ['userId' => '0', 'entityType' => 'Lead'],
            ],
            executedQueries: $executedQueries,
            configValues: [
                'dashboardLayout' => $configDashboardLayout,
                'dashletsOptions' => $configDashletsOptions,
                'decimalMark' => '.',
                'thousandSeparator' => ',',
                'exportDelimiter' => ';',
                'followCreatedEntities' => true,
            ],
        );

        $map = $env['repository']->getByIdList(['u1', 'u2', 'u1', '', 'u3', '0', 'u-missing']);

        // Exactly 1 Preferences SELECT + 1 Autofollow SELECT for 5 unique valid IDs.
        $this->assertCount(2, $executedQueries);
        $this->assertInstanceOf(Select::class, $executedQueries[0]);
        $this->assertInstanceOf(Select::class, $executedQueries[1]);
        $this->assertSame(PreferencesEntity::ENTITY_TYPE, $executedQueries[0]->getFrom());
        $this->assertSame(Autofollow::ENTITY_TYPE, $executedQueries[1]->getFrom());

        $this->assertCount(5, $map);
        $this->assertSame(['u1', 'u2', 'u3', 0, 'u-missing'], array_keys($map));

        // Stored user u1.
        $this->assertSame('u1', $map['u1']->getId());
        $this->assertFalse($map['u1']->isNew());
        $this->assertSame('America/New_York', $map['u1']->get('timeZone'));
        $this->assertSame(['Account', 'Case'], $map['u1']->get('autoFollowEntityTypeList'));
        $this->assertFalse($map['u1']->isAttributeChanged('autoFollowEntityTypeList'));

        // Numeric-string '0' ID handled without empty() drop.
        $this->assertSame('0', $map['0']->getId());
        $this->assertSame('UTC', $map['0']->get('timeZone'));
        $this->assertSame(['Lead'], $map['0']->get('autoFollowEntityTypeList'));

        // Missing rows u3 and u-missing get exact defaults matching getById().
        $this->assertEquals($configDashboardLayout, $map['u3']->get('dashboardLayout'));
        $this->assertEquals($configDashletsOptions, $map['u3']->get('dashletsOptions'));
        $this->assertSame(-1, $map['u3']->get('weekStart'));
        $this->assertSame(';', $map['u3']->get('exportDelimiter'));
        $this->assertTrue($map['u3']->get('followCreatedEntities'));
        $this->assertSame([], $map['u3']->get('autoFollowEntityTypeList'));

        // Default stdClass objects MUST NOT be shared between users or with Config!
        $u3Options = $map['u3']->get('dashletsOptions');
        $missingOptions = $map['u-missing']->get('dashletsOptions');
        $this->assertInstanceOf(stdClass::class, $u3Options);
        $this->assertInstanceOf(stdClass::class, $missingOptions);
        $this->assertNotSame($u3Options, $missingOptions);
        $this->assertNotSame($configDashletsOptions, $u3Options);

        $u3Options->addedDashlet = (object) ['title' => 'Only U3'];
        $u3Options->{'d-default'}->title = 'Mutated U3';

        $this->assertFalse(property_exists($missingOptions, 'addedDashlet'));
        $this->assertSame('Default Dashlet', $missingOptions->{'d-default'}->title);
        $this->assertFalse(property_exists($configDashletsOptions, 'addedDashlet'));
        $this->assertSame('Default Dashlet', $configDashletsOptions->{'d-default'}->title);
    }

    public function testGetByIdListUsesInMemoryCacheAndOnlyFetchesUncachedPreferences(): void
    {
        $executedQueries = [];

        $env = $this->createHarness(
            preferencesRows: [
                'u1' => Json::encode((object) ['timeZone' => 'UTC']),
                'u2' => Json::encode((object) ['timeZone' => 'Asia/Tokyo']),
            ],
            autofollowRows: [
                ['userId' => 'u1', 'entityType' => 'Account'],
                ['userId' => 'u2', 'entityType' => 'Opportunity'],
            ],
            executedQueries: $executedQueries,
        );

        // Warm cache for u1 via getByIdList(['u1']).
        $first = $env['repository']->getByIdList(['u1']);
        $this->assertSame('UTC', $first['u1']->get('timeZone'));
        $this->assertCount(2, $executedQueries);

        // Second call asks for ['u1', 'u2']: Preferences SELECT must only request ['u2'].
        $second = $env['repository']->getByIdList(['u1', 'u2']);
        $this->assertSame('UTC', $second['u1']->get('timeZone'));
        $this->assertSame('Asia/Tokyo', $second['u2']->get('timeZone'));
        $this->assertSame(['Account'], $second['u1']->get('autoFollowEntityTypeList'));
        $this->assertSame(['Opportunity'], $second['u2']->get('autoFollowEntityTypeList'));

        $this->assertCount(4, $executedQueries);
        /** @var Select $prefSelect */
        $prefSelect = $executedQueries[2];
        $this->assertSame(PreferencesEntity::ENTITY_TYPE, $prefSelect->getFrom());
        $this->assertSame([Attribute::ID => ['u2']], $prefSelect->getRaw()['whereClause']);

        /** @var Select $autofollowSelect */
        $autofollowSelect = $executedQueries[3];
        $this->assertSame(Autofollow::ENTITY_TYPE, $autofollowSelect->getFrom());
        $this->assertSame(
            ['userId' => ['u1', 'u2'], Attribute::DELETED => false],
            $autofollowSelect->getRaw()['whereClause'],
        );

        // Third call with all cached IDs: 0 Preferences SELECTs, 1 Autofollow SELECT.
        $env['repository']->getByIdList(['u1', 'u2']);
        $this->assertCount(5, $executedQueries);
        /** @var Select $thirdSelect */
        $thirdSelect = $executedQueries[4];
        $this->assertSame(Autofollow::ENTITY_TYPE, $thirdSelect->getFrom());
    }

    public function testGetByIdListHandlesEmptyInputAndChunksAt500(): void
    {
        $executedQueries = [];

        $env = $this->createHarness(
            preferencesRows: [],
            autofollowRows: [],
            executedQueries: $executedQueries,
        );

        $this->assertSame([], $env['repository']->getByIdList([]));
        $this->assertSame([], $env['repository']->getByIdList(['']));
        $this->assertCount(0, $executedQueries);
    }

    public function testGetByIdListIgnoresNonStringIdsWithoutCollidingWithZeroId(): void
    {
        $executedQueries = [];

        $env = $this->createHarness(
            preferencesRows: [
                '0' => Json::encode((object) ['timeZone' => 'UTC']),
                'u1' => Json::encode((object) ['timeZone' => 'Europe/Berlin']),
            ],
            autofollowRows: [
                ['userId' => '0', 'entityType' => 'Lead'],
                ['userId' => 'u1', 'entityType' => 'Account'],
            ],
            executedQueries: $executedQueries,
        );

        /** @var mixed $malformedIds */
        $malformedIds = [null, 0, false, 123, 1.5, [], (object) [], '', '0', 'u1'];
        /** @var string[] $malformedIds */
        $result = $env['repository']->getByIdList($malformedIds);

        $this->assertSame(['0', 'u1'], array_map('strval', array_keys($result)));
        $this->assertSame('UTC', $result['0']->get('timeZone'));
        $this->assertSame(['Lead'], $result['0']->get('autoFollowEntityTypeList'));
        $this->assertSame('Europe/Berlin', $result['u1']->get('timeZone'));

        $this->assertCount(2, $executedQueries);
        /** @var Select $prefSelect */
        $prefSelect = $executedQueries[0];
        $this->assertSame(['0', 'u1'], $prefSelect->getRaw()['whereClause'][Attribute::ID]);
        /** @var Select $autofollowSelect */
        $autofollowSelect = $executedQueries[1];
        $this->assertSame(['0', 'u1'], $autofollowSelect->getRaw()['whereClause']['userId']);
    }

    public function testGetByIdListChunksAt500(): void
    {
        $executedQueries = [];

        $env = $this->createHarness(
            preferencesRows: [],
            autofollowRows: [],
            executedQueries: $executedQueries,
        );

        $ids = [];

        for ($i = 1; $i <= 505; $i++) {
            $ids[] = "u{$i}";
        }

        $result = $env['repository']->getByIdList($ids);

        $this->assertCount(505, $result);

        // 2 Preferences SELECT chunks (500 + 5) + 2 Autofollow SELECT chunks (500 + 5) = 4 queries.
        $this->assertCount(4, $executedQueries);

        $prefChunks = [];
        $autofollowChunks = [];

        foreach ($executedQueries as $query) {
            $this->assertInstanceOf(Select::class, $query);

            if ($query->getFrom() === PreferencesEntity::ENTITY_TYPE) {
                $prefChunks[] = $query->getRaw()['whereClause'][Attribute::ID];
            }

            if ($query->getFrom() === Autofollow::ENTITY_TYPE) {
                $autofollowChunks[] = $query->getRaw()['whereClause']['userId'];
            }
        }

        $this->assertCount(2, $prefChunks);
        $this->assertCount(500, $prefChunks[0]);
        $this->assertCount(5, $prefChunks[1]);

        $this->assertCount(2, $autofollowChunks);
        $this->assertCount(500, $autofollowChunks[0]);
        $this->assertCount(5, $autofollowChunks[1]);
    }

    public function testGetByIdListSqlCompilesCleanlyOnMariadbAndPostgresql(): void
    {
        $executedQueries = [];

        $env = $this->createHarness(
            preferencesRows: [
                'u1' => Json::encode((object) ['timeZone' => 'UTC']),
            ],
            autofollowRows: [
                ['userId' => 'u1', 'entityType' => 'Account'],
            ],
            executedQueries: $executedQueries,
        );

        $env['repository']->getByIdList(['u1', 'u2']);

        $this->assertCount(2, $executedQueries);

        $rawDefs = [
            PreferencesEntity::ENTITY_TYPE => [
                'attributes' => [
                    'id' => ['type' => AttributeType::ID],
                    'data' => ['type' => AttributeType::JSON_OBJECT],
                ],
                'relations' => [],
            ],
            Autofollow::ENTITY_TYPE => [
                'attributes' => [
                    'id' => ['type' => AttributeType::ID],
                    'userId' => ['type' => AttributeType::FOREIGN_ID],
                    'entityType' => ['type' => AttributeType::VARCHAR],
                    'deleted' => ['type' => AttributeType::BOOL, 'default' => false],
                ],
                'relations' => [],
            ],
        ];

        $provider = $this->createMock(MetadataDataProvider::class);
        $provider->method('get')->willReturn($rawDefs);
        $ormMetadata = new OrmMetadata($provider);

        $pdo = $this->createMock(PDO::class);
        $pdo->method('quote')->willReturnCallback(static fn (string $v): string => "'" . addslashes($v) . "'");

        $entityFactory = $this->createMock(EntityFactory::class);
        $entityFactory->method('create')->willReturnCallback(
            static function (string $entityType) use ($rawDefs): Entity {
                return new PreferencesEntity($entityType, $rawDefs[$entityType]);
            }
        );

        $mysqlComposer = new MysqlQueryComposer($pdo, $entityFactory, $ormMetadata);
        $pgComposer = new PostgresqlQueryComposer($pdo, $entityFactory, $ormMetadata);

        foreach ($executedQueries as $query) {
            $mysqlSql = $mysqlComposer->compose($query);
            $pgSql = $pgComposer->compose($query);

            $this->assertStringContainsString('IN (', $mysqlSql);
            $this->assertStringContainsString('IN (', $pgSql);
        }

        $autofollowMysql = $mysqlComposer->compose($executedQueries[1]);
        $autofollowPg = $pgComposer->compose($executedQueries[1]);

        $this->assertStringContainsString('AS `userId`', $autofollowMysql);
        $this->assertStringContainsString('AS `entityType`', $autofollowMysql);
        $this->assertStringContainsString('autofollow.deleted = 0', $autofollowMysql);
        $this->assertSame(1, substr_count($autofollowMysql, 'autofollow.deleted = 0'));
        $this->assertStringContainsString('AS "userId"', $autofollowPg);
        $this->assertStringContainsString('AS "entityType"', $autofollowPg);
        $this->assertStringContainsString('"autofollow"."deleted" = false', $autofollowPg);
        $this->assertSame(1, substr_count($autofollowPg, '"autofollow"."deleted" = false'));

        /** @var Select $autofollowSelect */
        $autofollowSelect = $executedQueries[1];
        $this->assertSame(
            ['userId' => ['u1', 'u2'], Attribute::DELETED => false],
            $autofollowSelect->getRaw()['whereClause'],
        );
    }

    public function testGetByIdListHandlesMariadbCaseInsensitiveCollationMismatch(): void
    {
        $executedQueries = [];

        $env = $this->createHarness(
            preferencesRows: [
                'user1' => Json::encode((object) [
                    'timeZone' => 'Asia/Tokyo',
                    'dashletsOptions' => (object) ['d1' => (object) ['title' => 'User1 Custom']],
                ]),
            ],
            autofollowRows: [
                ['userId' => 'user1', 'entityType' => 'Account'],
                ['userId' => 'user1', 'entityType' => 'Case'],
            ],
            executedQueries: $executedQueries,
            configValues: [
                'exportDelimiter' => ';',
            ],
            caseInsensitiveDb: true,
        );

        // MariaDB CI collation returns id='user1' when queried with ['User1'].
        $map = $env['repository']->getByIdList(['User1']);

        $this->assertArrayHasKey('User1', $map);
        $this->assertSame('User1', $map['User1']->getId());
        $this->assertSame('Asia/Tokyo', $map['User1']->get('timeZone'));
        $this->assertSame('User1 Custom', $map['User1']->get('dashletsOptions')->d1->title);
        $this->assertSame(['Account', 'Case'], $map['User1']->get('autoFollowEntityTypeList'));

        // Multiple case-variants requested when DB row is 'user1' -> both receive cloned stored data.
        $executedQueriesMulti = [];
        $envMulti = $this->createHarness(
            preferencesRows: [
                'user1' => Json::encode((object) [
                    'timeZone' => 'Europe/London',
                    'dashletsOptions' => (object) ['d1' => (object) ['title' => 'Shared Source']],
                ]),
            ],
            autofollowRows: [
                ['userId' => 'user1', 'entityType' => 'Lead'],
            ],
            executedQueries: $executedQueriesMulti,
            caseInsensitiveDb: true,
        );

        $multiMap = $envMulti['repository']->getByIdList(['User1', 'USER1']);
        $this->assertSame('Europe/London', $multiMap['User1']->get('timeZone'));
        $this->assertSame('Europe/London', $multiMap['USER1']->get('timeZone'));
        $this->assertSame(['Lead'], $multiMap['User1']->get('autoFollowEntityTypeList'));
        $this->assertSame(['Lead'], $multiMap['USER1']->get('autoFollowEntityTypeList'));
        $this->assertNotSame($multiMap['User1']->get('dashletsOptions'), $multiMap['USER1']->get('dashletsOptions'));

        // Case-sensitive DB (PostgreSQL): exact matches stay isolated with zero cross-contamination.
        $executedQueriesCs = [];
        $envCs = $this->createHarness(
            preferencesRows: [
                'User1' => Json::encode((object) ['timeZone' => 'America/New_York']),
                'user1' => Json::encode((object) ['timeZone' => 'UTC']),
            ],
            autofollowRows: [
                ['userId' => 'User1', 'entityType' => 'Account'],
                ['userId' => 'user1', 'entityType' => 'Lead'],
            ],
            executedQueries: $executedQueriesCs,
            caseInsensitiveDb: false,
        );

        $csMap = $envCs['repository']->getByIdList(['User1', 'user1']);
        $this->assertSame('America/New_York', $csMap['User1']->get('timeZone'));
        $this->assertSame('UTC', $csMap['user1']->get('timeZone'));
        $this->assertSame(['Account'], $csMap['User1']->get('autoFollowEntityTypeList'));
        $this->assertSame(['Lead'], $csMap['user1']->get('autoFollowEntityTypeList'));

        // Mixed exact + case-variant batch ['user1', 'USER1'] under MariaDB CI: BOTH must get stored prefs/autofollows!
        $executedMixedCi = [];
        $envMixedCi = $this->createHarness(
            preferencesRows: [
                'user1' => Json::encode((object) [
                    'timeZone' => 'Asia/Seoul',
                    'dashletsOptions' => (object) ['d1' => (object) ['title' => 'Real Pref']],
                ]),
            ],
            autofollowRows: [
                ['userId' => 'user1', 'entityType' => 'Opportunity'],
            ],
            executedQueries: $executedMixedCi,
            caseInsensitiveDb: true,
        );
        $mixedCiMap = $envMixedCi['repository']->getByIdList(['user1', 'USER1', 'user1 ', 'üser1']);
        $this->assertSame('Asia/Seoul', $mixedCiMap['user1']->get('timeZone'));
        $this->assertSame('Asia/Seoul', $mixedCiMap['USER1']->get('timeZone'));
        $this->assertSame('Asia/Seoul', $mixedCiMap['user1 ']->get('timeZone'));
        $this->assertSame('Asia/Seoul', $mixedCiMap['üser1']->get('timeZone'));
        $this->assertSame(['Opportunity'], $mixedCiMap['user1']->get('autoFollowEntityTypeList'));
        $this->assertSame(['Opportunity'], $mixedCiMap['USER1']->get('autoFollowEntityTypeList'));
        $this->assertSame(['Opportunity'], $mixedCiMap['user1 ']->get('autoFollowEntityTypeList'));
        $this->assertSame(['Opportunity'], $mixedCiMap['üser1']->get('autoFollowEntityTypeList'));
        $this->assertNotSame($mixedCiMap['user1']->get('dashletsOptions'), $mixedCiMap['USER1']->get('dashletsOptions'));

        // Mixed exact + missing case-variant batch ['user1', 'USER1'] under PostgreSQL CS:
        // 'USER1' MUST receive defaults, NEVER 'user1''s private preferences!
        $executedMixedPg = [];
        $envMixedPg = $this->createHarness(
            preferencesRows: [
                'user1' => Json::encode((object) ['timeZone' => 'Asia/Seoul']),
            ],
            autofollowRows: [
                ['userId' => 'user1', 'entityType' => 'Opportunity'],
            ],
            executedQueries: $executedMixedPg,
            configValues: [
                'timeZone' => 'UTC',
            ],
            caseInsensitiveDb: false,
        );
        $mixedPgMap = $envMixedPg['repository']->getByIdList(['user1', 'USER1']);
        $this->assertSame('Asia/Seoul', $mixedPgMap['user1']->get('timeZone'));
        $this->assertNull($mixedPgMap['USER1']->get('timeZone'));
        $this->assertSame(['Opportunity'], $mixedPgMap['user1']->get('autoFollowEntityTypeList'));
        $this->assertSame([], $mixedPgMap['USER1']->get('autoFollowEntityTypeList'));

        // F3-A: Mixed-casing Autofollow rows ('user1' -> Account, 'USER1' -> Case) under MariaDB CI:
        // getByIdList(['user1']) AND getByIdList(['user1', 'USER1']) must BOTH return ['Account', 'Case'] (no truncation/duplicates)!
        $executedAfMixed = [];
        $envAfMixed = $this->createHarness(
            preferencesRows: [
                'user1' => Json::encode((object) ['timeZone' => 'UTC']),
            ],
            autofollowRows: [
                ['userId' => 'user1', 'entityType' => 'Account'],
                ['userId' => 'USER1', 'entityType' => 'Case'],
            ],
            executedQueries: $executedAfMixed,
            caseInsensitiveDb: true,
        );
        $afSingleMap = $envAfMixed['repository']->getByIdList(['user1']);
        $this->assertSame(['Account', 'Case'], $afSingleMap['user1']->get('autoFollowEntityTypeList'));

        $executedAfBoth = [];
        $envAfBoth = $this->createHarness(
            preferencesRows: [
                'user1' => Json::encode((object) ['timeZone' => 'UTC']),
            ],
            autofollowRows: [
                ['userId' => 'user1', 'entityType' => 'Account'],
                ['userId' => 'USER1', 'entityType' => 'Case'],
            ],
            executedQueries: $executedAfBoth,
            caseInsensitiveDb: true,
        );
        $afBothMap = $envAfBoth['repository']->getByIdList(['user1', 'USER1']);
        $this->assertSame(['Account', 'Case'], $afBothMap['user1']->get('autoFollowEntityTypeList'));
        $this->assertSame(['Account', 'Case'], $afBothMap['USER1']->get('autoFollowEntityTypeList'));

        // F3-B: Exact-matched Preferences rows with empty/corrupt data MUST NOT trigger N+1 loadDataInternal() fallback queries!
        $executedEmptyData = [];
        $envEmptyData = $this->createHarness(
            preferencesRows: [
                'u-empty' => '',
                'u-bad-json' => '{not-json',
            ],
            autofollowRows: [],
            executedQueries: $executedEmptyData,
            caseInsensitiveDb: false,
        );
        $emptyDataMap = $envEmptyData['repository']->getByIdList(['u-empty', 'u-bad-json']);
        $this->assertArrayHasKey('u-empty', $emptyDataMap);
        $this->assertArrayHasKey('u-bad-json', $emptyDataMap);
        $prefSelects = array_values(array_filter(
            $executedEmptyData,
            static fn (Query $q): bool => $q instanceof Select && $q->getFrom() === PreferencesEntity::ENTITY_TYPE,
        ));
        $this->assertCount(1, $prefSelects, 'Exact-matched empty/corrupt Preferences rows must not fire N+1 fallback SELECTs');
    }

    /**
     * @param array<string, string> $preferencesRows
     * @param array<int, array{userId: string, entityType: string}> $autofollowRows
     * @param Query[] $executedQueries
     * @param array<string, User> $usersById
     * @param array<int, array<string, mixed>> $createdAutofollows
     * @param array<string, mixed> $configValues
     * @return array{
     *   repository: PreferencesRepository,
     *   entityManager: EntityManager&MockObject,
     * }
     */
    private function createHarness(
        array $preferencesRows,
        array $autofollowRows,
        array &$executedQueries,
        array $usersById = [],
        array &$createdAutofollows = [],
        array $configValues = [],
        bool $caseInsensitiveDb = false,
    ): array {
        $queryBuilder = new QueryBuilder();

        $queryExecutor = $this->createMock(QueryExecutor::class);
        $queryExecutor->method('execute')->willReturnCallback(
            function (Query $query) use (&$executedQueries, $preferencesRows, $autofollowRows, $caseInsensitiveDb): PDOStatement {
                $executedQueries[] = $query;

                $rows = [];

                if ($query instanceof Select) {
                    $from = $query->getFrom();
                    $where = $query->getRaw()['whereClause'] ?? [];

                    if ($from === PreferencesEntity::ENTITY_TYPE) {
                        $idFilter = $where[Attribute::ID] ?? [];
                        $ids = is_array($idFilter) ? $idFilter : [$idFilter];

                        if ($caseInsensitiveDb) {
                            $normalizeAiPad = static fn (string $v): string => str_replace(
                                ['ü', 'ä', 'ö'],
                                ['u', 'a', 'o'],
                                mb_strtolower(rtrim($v, ' '), 'UTF-8')
                            );
                            $requestedLower = [];

                            foreach ($ids as $id) {
                                $requestedLower[$normalizeAiPad((string) $id)] = true;
                            }

                            foreach ($preferencesRows as $storedKey => $storedData) {
                                $storedId = (string) $storedKey;

                                if (isset($requestedLower[$normalizeAiPad($storedId)])) {
                                    $rows[] = [
                                        Attribute::ID => $storedId,
                                        'data' => $storedData,
                                    ];
                                }
                            }
                        } else {
                            foreach ($ids as $id) {
                                $key = (string) $id;

                                if (array_key_exists($key, $preferencesRows)) {
                                    $rows[] = [
                                        Attribute::ID => $key,
                                        'data' => $preferencesRows[$key],
                                    ];
                                }
                            }
                        }
                    } elseif ($from === Autofollow::ENTITY_TYPE) {
                        $userIdFilter = $where['userId'] ?? [];
                        $userIds = is_array($userIdFilter) ? $userIdFilter : [$userIdFilter];

                        if ($caseInsensitiveDb) {
                            $normalizeAiPad = static fn (string $v): string => str_replace(
                                ['ü', 'ä', 'ö'],
                                ['u', 'a', 'o'],
                                mb_strtolower(rtrim($v, ' '), 'UTF-8')
                            );
                            $allowedLower = [];

                            foreach ($userIds as $userId) {
                                $allowedLower[$normalizeAiPad((string) $userId)] = true;
                            }

                            foreach ($autofollowRows as $row) {
                                if (isset($allowedLower[$normalizeAiPad($row['userId'])])) {
                                    $rows[] = $row;
                                }
                            }
                        } else {
                            $allowed = array_fill_keys(array_map('strval', $userIds), true);

                            foreach ($autofollowRows as $row) {
                                if (isset($allowed[$row['userId']])) {
                                    $rows[] = $row;
                                }
                            }
                        }
                    }
                }

                $index = 0;
                $sth = $this->createMock(PDOStatement::class);
                $sth->method('fetch')->willReturnCallback(
                    static function () use (&$index, $rows): array|false {
                        if (!isset($rows[$index])) {
                            return false;
                        }

                        return $rows[$index++];
                    }
                );

                return $sth;
            }
        );

        $entityFactory = $this->createMock(EntityFactory::class);
        $entityFactory->method('create')->willReturnCallback(
            fn (string $entityType): PreferencesEntity => $this->createPreferencesEntity('')
        );

        $autofollowRepo = $this->createMock(RDBRepository::class);
        $autofollowRepo->method('select')->willReturnCallback(
            function () use ($autofollowRows): RDBSelectBuilder {
                $whereUserId = null;

                $builder = $this->createMock(RDBSelectBuilder::class);
                $builder->method('where')->willReturnCallback(
                    function (array $where) use (&$whereUserId, $builder): RDBSelectBuilder {
                        $whereUserId = $where['userId'] ?? null;

                        return $builder;
                    }
                );
                $builder->method('find')->willReturnCallback(
                    function () use (&$whereUserId, $autofollowRows): EntityCollection {
                        $items = [];

                        foreach ($autofollowRows as $row) {
                            if ($row['userId'] === $whereUserId) {
                                $item = new Autofollow(Autofollow::ENTITY_TYPE, [
                                    'attributes' => [
                                        'id' => ['type' => AttributeType::ID],
                                        'userId' => ['type' => AttributeType::FOREIGN_ID],
                                        'entityType' => ['type' => AttributeType::VARCHAR],
                                    ],
                                ]);
                                $item->set('userId', $row['userId']);
                                $item->set('entityType', $row['entityType']);
                                $items[] = $item;
                            }
                        }

                        return new EntityCollection($items);
                    }
                );

                return $builder;
            }
        );

        $transactionManager = $this->createMock(TransactionManager::class);
        $transactionManager->method('run')->willReturnCallback(
            static function (callable $callback): mixed {
                return $callback();
            }
        );

        /** @var EntityManager&MockObject $entityManager */
        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getTransactionManager')->willReturn($transactionManager);
        $entityManager->method('getQueryBuilder')->willReturn($queryBuilder);
        $entityManager->method('getQueryExecutor')->willReturn($queryExecutor);
        $entityManager->method('getRDBRepository')->willReturn($autofollowRepo);
        $entityManager->method('getEntityById')->willReturnCallback(
            static function (string $entityType, string $id) use ($usersById): ?Entity {
                if ($entityType === User::ENTITY_TYPE) {
                    return $usersById[$id] ?? null;
                }

                return null;
            }
        );
        $entityManager->method('createEntity')->willReturnCallback(
            function (string $entityType, array $data) use (&$createdAutofollows): Entity {
                if ($entityType === Autofollow::ENTITY_TYPE) {
                    $createdAutofollows[] = $data;
                }

                return new Autofollow(Autofollow::ENTITY_TYPE, [
                    'attributes' => [
                        'id' => ['type' => AttributeType::ID],
                        'userId' => ['type' => AttributeType::FOREIGN_ID],
                        'entityType' => ['type' => AttributeType::VARCHAR],
                    ],
                ]);
            }
        );

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')->willReturnCallback(
            static function (string|array $key): mixed {
                if ($key === 'entityDefs.Preferences.fields') {
                    return [
                        'timeZone' => ['type' => 'enum'],
                        'weekStart' => ['type' => 'enumInt', 'default' => -1],
                        'dashboardLayout' => ['type' => 'jsonArray'],
                        'dashletsOptions' => ['type' => 'jsonObject'],
                        'decimalMark' => ['type' => 'varchar', 'default' => '.'],
                        'thousandSeparator' => ['type' => 'varchar', 'default' => ','],
                        'exportDelimiter' => ['type' => 'varchar', 'default' => ','],
                        'followCreatedEntities' => ['type' => 'bool'],
                        'autoFollowEntityTypeList' => ['type' => 'multiEnum', 'notStorable' => true],
                    ];
                }

                if ($key === 'app.defaultDashboardLayouts.Standard') {
                    return [(object) ['name' => 'My Espo', 'layout' => []]];
                }

                if ($key === 'app.defaultDashboardOptions.Standard') {
                    return (object) [];
                }

                if (is_array($key) && ($key[0] ?? null) === 'scopes' && ($key[2] ?? null) === 'stream') {
                    return in_array($key[1], ['Account', 'Contact', 'Case', 'Lead'], true);
                }

                return null;
            }
        );

        $config = $this->createMock(Config::class);
        $config->method('get')->willReturnCallback(
            static function (string $key, mixed $default = null) use ($configValues): mixed {
                return array_key_exists($key, $configValues) ? $configValues[$key] : $default;
            }
        );

        $repository = new PreferencesRepository($entityManager, $entityFactory);
        $repository->setMetadata($metadata);
        $repository->setConfig($config);

        return [
            'repository' => $repository,
            'entityManager' => $entityManager,
        ];
    }

    /**
     * @param array<string, mixed> $values
     */
    private function createPreferencesEntity(string $id, array $values = []): PreferencesEntity
    {
        $entity = new PreferencesEntity(PreferencesEntity::ENTITY_TYPE, [
            'attributes' => [
                'id' => ['type' => AttributeType::ID],
                'timeZone' => ['type' => AttributeType::VARCHAR],
                'weekStart' => ['type' => AttributeType::INT],
                'dashboardLayout' => ['type' => AttributeType::JSON_ARRAY],
                'dashletsOptions' => ['type' => AttributeType::JSON_OBJECT],
                'decimalMark' => ['type' => AttributeType::VARCHAR],
                'thousandSeparator' => ['type' => AttributeType::VARCHAR],
                'exportDelimiter' => ['type' => AttributeType::VARCHAR],
                'followCreatedEntities' => ['type' => AttributeType::BOOL],
                'autoFollowEntityTypeList' => ['type' => AttributeType::JSON_ARRAY, 'notStorable' => true],
            ],
        ]);

        if ($id !== '') {
            $entity->set(Attribute::ID, $id);
        }

        if ($values !== []) {
            $entity->set($values);
        }

        return $entity;
    }

    private function createUserEntity(string $id, string $type): User
    {
        $user = new User(
            User::ENTITY_TYPE,
            [
                'attributes' => [
                    'id' => ['type' => AttributeType::ID],
                    'type' => ['type' => AttributeType::VARCHAR],
                ],
            ],
            $this->createMock(EntityManager::class),
            $this->createMock(OrmHelper::class),
        );
        $user->set(Attribute::ID, $id);
        $user->set(User::ATTR_TYPE, $type);
        $user->setAsFetched();

        return $user;
    }
}
