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

namespace tests\unit\Espo\Tools\Dashboard;

use Closure;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Exceptions\NotFound;
use Espo\Core\Name\Field;
use Espo\Core\ORM\Helper as OrmHelper;
use Espo\Core\Utils\Config;
use Espo\Core\Utils\Json;
use Espo\Core\Utils\Metadata;
use Espo\Entities\Autofollow;
use Espo\Entities\DashboardTemplate;
use Espo\Entities\Preferences;
use Espo\Entities\Team;
use Espo\Entities\User;
use Espo\ORM\Entity;
use Espo\ORM\EntityCollection;
use Espo\ORM\EntityFactory;
use Espo\ORM\EntityManager;
use Espo\ORM\Executor\QueryExecutor;
use Espo\ORM\Name\Attribute;
use Espo\ORM\Query\Insert;
use Espo\ORM\Query\Query;
use Espo\ORM\Query\Select;
use Espo\ORM\QueryBuilder;
use Espo\ORM\Repository\RDBRepository;
use Espo\ORM\Repository\RDBSelectBuilder;
use Espo\ORM\Repository\Repository;
use Espo\ORM\TransactionManager;
use Espo\ORM\Type\AttributeType;
use Espo\Repositories\Preferences as PreferencesRepository;
use Espo\Tools\Dashboard\Service;
use PDOStatement;
use PHPUnit\Framework\TestCase;
use stdClass;

class ServiceTest extends TestCase
{
    public function testDeployTemplateToUsersBatchesUserAndPreferencesLookups(): void
    {
        $template = $this->createTemplateEntity('tpl-1', [
            (object) ['id' => 'tab-1', 'name' => 'Sales', 'layout' => []],
        ], (object) [
            'd1' => (object) ['title' => 'Sales Pipeline'],
        ]);

        $users = [
            'u1' => $this->createUserEntity('u1', User::TYPE_REGULAR),
            'u2' => $this->createUserEntity('u2', User::TYPE_ADMIN),
            'u3' => $this->createUserEntity('u3', User::TYPE_REGULAR),
            '0' => $this->createUserEntity('0', User::TYPE_REGULAR),
        ];

        $preferencesById = [
            'u1' => $this->createPreferencesEntity('u1'),
            'u2' => $this->createPreferencesEntity('u2'),
            'u3' => $this->createPreferencesEntity('u3'),
            '0' => $this->createPreferencesEntity('0'),
        ];

        $userBatchQueries = [];
        $prefBatchCalls = [];
        $getEntityByIdCalls = [];
        $savedIds = [];

        $service = $this->createServiceHarness(
            templates: ['tpl-1' => $template],
            users: $users,
            preferencesById: $preferencesById,
            userBatchQueries: $userBatchQueries,
            prefBatchCalls: $prefBatchCalls,
            getEntityByIdCalls: $getEntityByIdCalls,
            savedIds: $savedIds,
        );

        $service->deployTemplateToUsers('tpl-1', ['u1', 'u2', 'u3', '0', 'u2'], false);

        // Zero per-user getEntityById(User) or getEntityById(Preferences) calls!
        $this->assertSame([['DashboardTemplate', 'tpl-1']], $getEntityByIdCalls);

        // Exactly 1 batch User SELECT with unique IDs (narrow ['id', 'type'] projection).
        $this->assertCount(1, $userBatchQueries);
        $this->assertSame([Attribute::ID, User::ATTR_TYPE], $userBatchQueries[0]['select']);
        $this->assertSame(['u1', 'u2', 'u3', '0'], $userBatchQueries[0]['ids']);

        // Deduplicated & sorted (SORT_STRING) transactional Preferences locking via clearCache + getByIdForUpdate.
        $this->assertSame(['0', 'u1', 'u2', 'u3'], $prefBatchCalls);
        $this->assertSame(['0', 'u1', 'u2', 'u3'], $savedIds);

        foreach ($preferencesById as $prefs) {
            $this->assertEquals($template->get('layout'), $prefs->get('dashboardLayout'));
            $this->assertEquals($template->get('dashletsOptions'), $prefs->get('dashletsOptions'));
        }
    }

    public function testDeployTemplateToUsersAppendModeMergesWithoutMutatingSharedDashletsOptions(): void
    {
        $template = $this->createTemplateEntity('tpl-append', [
            (object) ['id' => 'shared-tab', 'name' => 'Updated Tab', 'layout' => []],
            (object) ['id' => 'new-tab', 'name' => 'New Tab', 'layout' => []],
        ], (object) [
            'd-template' => (object) ['title' => 'From Template'],
        ]);

        // Intentionally share a single default stdClass object across u1 and u2 to verify clone protection!
        $sharedOptions = (object) [
            'd-existing' => (object) ['title' => 'Existing'],
        ];

        $u1Prefs = $this->createPreferencesEntity('u1', [
            'dashboardLayout' => [
                (object) ['id' => 'shared-tab', 'name' => 'Old Tab', 'layout' => []],
                (object) ['id' => 'u1-only', 'name' => 'U1 Custom', 'layout' => []],
            ],
            'dashletsOptions' => $sharedOptions,
        ]);
        $u2Prefs = $this->createPreferencesEntity('u2', [
            'dashboardLayout' => [
                (object) ['id' => 'u2-only', 'name' => 'U2 Custom', 'layout' => []],
            ],
            'dashletsOptions' => $sharedOptions,
        ]);

        $userBatchQueries = [];
        $prefBatchCalls = [];
        $getEntityByIdCalls = [];
        $savedIds = [];

        $service = $this->createServiceHarness(
            templates: ['tpl-append' => $template],
            users: [
                'u1' => $this->createUserEntity('u1', User::TYPE_REGULAR),
                'u2' => $this->createUserEntity('u2', User::TYPE_REGULAR),
            ],
            preferencesById: ['u1' => $u1Prefs, 'u2' => $u2Prefs],
            userBatchQueries: $userBatchQueries,
            prefBatchCalls: $prefBatchCalls,
            getEntityByIdCalls: $getEntityByIdCalls,
            savedIds: $savedIds,
        );

        $service->deployTemplateToUsers('tpl-append', ['u1', 'u2'], true);

        // Shared object must NOT have been mutated in-place.
        $this->assertFalse(property_exists($sharedOptions, 'd-template'));
        $this->assertNotSame($u1Prefs->get('dashletsOptions'), $u2Prefs->get('dashletsOptions'));

        // u1 had 'shared-tab' replaced in place and 'new-tab' appended.
        $u1Layout = $u1Prefs->get('dashboardLayout');
        $this->assertCount(3, $u1Layout);
        $this->assertSame('Updated Tab', $u1Layout[0]->name);
        $this->assertSame('U1 Custom', $u1Layout[1]->name);
        $this->assertSame('New Tab', $u1Layout[2]->name);
        $this->assertSame('Existing', $u1Prefs->get('dashletsOptions')->{'d-existing'}->title);
        $this->assertSame('From Template', $u1Prefs->get('dashletsOptions')->{'d-template'}->title);

        // u2 kept its own tab and appended both template tabs.
        $u2Layout = $u2Prefs->get('dashboardLayout');
        $this->assertCount(3, $u2Layout);
        $this->assertSame('U2 Custom', $u2Layout[0]->name);
        $this->assertSame('Updated Tab', $u2Layout[1]->name);
        $this->assertSame('New Tab', $u2Layout[2]->name);
    }

    public function testDeployTemplateToUsersAppendModeHandlesArrayDashletsOptionsAndNullTemplateFields(): void
    {
        $template = $this->createTemplateEntity('tpl-arr', [
            (object) ['id' => 'tpl-tab', 'name' => 'Template Tab', 'layout' => []],
        ], (object) [
            'd-template' => (object) ['title' => 'From Template'],
        ]);

        $nestedExistingObj = (object) ['title' => 'Nested Object'];
        // Preferences entity where get('dashletsOptions') returns a raw PHP associative array
        // (matching untyped/metadata array values like app.defaultDashboardOptions.Standard).
        $u1Prefs = new Preferences(Preferences::ENTITY_TYPE, [
            'attributes' => [
                'id' => ['type' => AttributeType::ID],
                'dashboardLayout' => [],
                'dashletsOptions' => [],
            ],
        ]);
        $u1Prefs->set(Attribute::ID, 'u1');
        $u1Prefs->set('dashboardLayout', [
            (object) ['id' => 'existing-tab', 'name' => 'Existing Tab', 'layout' => []],
        ]);
        $u1Prefs->set('dashletsOptions', [
            'd-existing-arr' => ['title' => 'Existing Array'],
            'd-existing-obj' => $nestedExistingObj,
        ]);
        $u1Prefs->setAsFetched();

        $userBatchQueries = [];
        $prefBatchCalls = [];
        $getEntityByIdCalls = [];
        $savedIds = [];

        $service = $this->createServiceHarness(
            templates: ['tpl-arr' => $template],
            users: ['u1' => $this->createUserEntity('u1', User::TYPE_REGULAR)],
            preferencesById: ['u1' => $u1Prefs],
            userBatchQueries: $userBatchQueries,
            prefBatchCalls: $prefBatchCalls,
            getEntityByIdCalls: $getEntityByIdCalls,
            savedIds: $savedIds,
        );

        $service->deployTemplateToUsers('tpl-arr', ['u1'], true);

        $options = $u1Prefs->get('dashletsOptions');
        $this->assertInstanceOf(stdClass::class, $options);
        $this->assertSame(['title' => 'Existing Array'], $options->{'d-existing-arr'});
        $this->assertInstanceOf(stdClass::class, $options->{'d-existing-obj'});
        $this->assertSame('Nested Object', $options->{'d-existing-obj'}->title);
        $this->assertNotSame($nestedExistingObj, $options->{'d-existing-obj'});
        $this->assertSame('From Template', $options->{'d-template'}->title);
        $this->assertCount(2, $u1Prefs->get('dashboardLayout'));

        // Template with null layout and null dashletsOptions must not crash or drop existing user options.
        $nullTemplate = $this->createTemplateEntity('tpl-null', null, null);
        $u2Prefs = new Preferences(Preferences::ENTITY_TYPE, [
            'attributes' => [
                'id' => ['type' => AttributeType::ID],
                'dashboardLayout' => [],
                'dashletsOptions' => [],
            ],
        ]);
        $u2Prefs->set(Attribute::ID, 'u2');
        $u2Prefs->set('dashboardLayout', [
            (object) ['id' => 'u2-tab', 'name' => 'U2 Tab', 'layout' => []],
        ]);
        $u2Prefs->set('dashletsOptions', [
            'd-keep' => ['title' => 'Keep Me'],
        ]);
        $u2Prefs->setAsFetched();

        $userBatchQueriesNull = [];
        $prefBatchCallsNull = [];
        $getEntityByIdCallsNull = [];
        $savedIdsNull = [];

        $serviceNull = $this->createServiceHarness(
            templates: ['tpl-null' => $nullTemplate],
            users: ['u2' => $this->createUserEntity('u2', User::TYPE_REGULAR)],
            preferencesById: ['u2' => $u2Prefs],
            userBatchQueries: $userBatchQueriesNull,
            prefBatchCalls: $prefBatchCallsNull,
            getEntityByIdCalls: $getEntityByIdCallsNull,
            savedIds: $savedIdsNull,
        );

        $serviceNull->deployTemplateToUsers('tpl-null', ['u2'], true);

        $u2Options = $u2Prefs->get('dashletsOptions');
        $this->assertInstanceOf(stdClass::class, $u2Options);
        $this->assertSame(['title' => 'Keep Me'], $u2Options->{'d-keep'});
        $this->assertCount(1, $u2Prefs->get('dashboardLayout'));
        $this->assertSame('U2 Tab', $u2Prefs->get('dashboardLayout')[0]->name);
    }

    public function testDeployTemplateToUsersPreservesExactExceptionPrecedenceAndEmptyShortCircuit(): void
    {
        $template = $this->createTemplateEntity('tpl-1', [], (object) []);
        $users = [
            'u-regular' => $this->createUserEntity('u-regular', User::TYPE_REGULAR),
            'u-portal' => $this->createUserEntity('u-portal', User::TYPE_PORTAL),
            'u-api' => $this->createUserEntity('u-api', User::TYPE_API),
        ];

        $userBatchQueries = [];
        $prefBatchCalls = [];
        $getEntityByIdCalls = [];
        $savedIds = [];

        $service = $this->createServiceHarness(
            templates: ['tpl-1' => $template],
            users: $users,
            preferencesById: [],
            userBatchQueries: $userBatchQueries,
            prefBatchCalls: $prefBatchCalls,
            getEntityByIdCalls: $getEntityByIdCalls,
            savedIds: $savedIds,
        );

        // 1) Missing template throws NotFound even with empty userIdList.
        try {
            $service->deployTemplateToUsers('missing-tpl', []);
            $this->fail('Expected NotFound for missing template.');
        } catch (NotFound) {
            $this->assertCount(0, $userBatchQueries);
        }

        // 2) Existing template + empty userIdList returns early with 0 User & 0 Preferences queries.
        $service->deployTemplateToUsers('tpl-1', []);
        $this->assertCount(0, $userBatchQueries);
        $this->assertCount(0, $prefBatchCalls);
        $this->assertCount(0, $savedIds);

        // 3) ['u-portal', 'u-missing'] -> Forbidden wins because portal user appears first.
        try {
            $service->deployTemplateToUsers('tpl-1', ['u-portal', 'u-missing']);
            $this->fail('Expected Forbidden for portal user first.');
        } catch (Forbidden $e) {
            $this->assertSame('Not allowed user type.', $e->getMessage());
        }
        $this->assertCount(0, $prefBatchCalls);
        $this->assertCount(0, $savedIds);

        // 4) ['u-missing', 'u-portal'] -> NotFound wins because missing user appears first.
        try {
            $service->deployTemplateToUsers('tpl-1', ['u-missing', 'u-portal']);
            $this->fail('Expected NotFound for missing user first.');
        } catch (NotFound $e) {
            $this->assertSame('User not found.', $e->getMessage());
        }

        // 5) API user -> Forbidden.
        try {
            $service->deployTemplateToUsers('tpl-1', ['u-regular', 'u-api']);
            $this->fail('Expected Forbidden for API user.');
        } catch (Forbidden $e) {
            $this->assertSame('Not allowed user type.', $e->getMessage());
        }

        // 6) Empty string user ID -> NotFound without querying DB.
        $beforeCount = count($userBatchQueries);

        try {
            $service->deployTemplateToUsers('tpl-1', ['']);
            $this->fail('Expected NotFound for empty user ID.');
        } catch (NotFound $e) {
            $this->assertSame('User not found.', $e->getMessage());
        }
        $this->assertCount($beforeCount, $userBatchQueries);

        // 7) Non-string IDs must not collide with '0', trigger deprecations/TypeError, or enter WHERE id IN (...).
        $usersWithZero = $users;
        $usersWithZero['0'] = $this->createUserEntity('0', User::TYPE_REGULAR);
        $userBatchQueriesNonString = [];
        $prefBatchCallsNonString = [];
        $getEntityByIdCallsNonString = [];
        $savedIdsNonString = [];

        $serviceWithZero = $this->createServiceHarness(
            templates: ['tpl-1' => $template],
            users: $usersWithZero,
            preferencesById: ['0' => $this->createPreferencesEntity('0')],
            userBatchQueries: $userBatchQueriesNonString,
            prefBatchCalls: $prefBatchCallsNonString,
            getEntityByIdCalls: $getEntityByIdCallsNonString,
            savedIds: $savedIdsNonString,
        );

        foreach ([false, 0, null, 1.5, [], (object) []] as $badId) {
            /** @var mixed $rawIds */
            $rawIds = [$badId, '0'];
            /** @var string[] $rawIds */
            try {
                $serviceWithZero->deployTemplateToUsers('tpl-1', $rawIds);
                $this->fail('Expected NotFound for non-string user ID.');
            } catch (NotFound $e) {
                $this->assertSame('User not found.', $e->getMessage());
            }
        }

        // Every single batch User query must have requested ONLY ['0'], never false/0/null/float/array/object.
        $this->assertCount(6, $userBatchQueriesNonString);

        foreach ($userBatchQueriesNonString as $query) {
            $this->assertSame(['0'], $query['ids']);
        }
    }

    public function testDeployTemplateToUsersChunksUsersAt500(): void
    {
        $template = $this->createTemplateEntity('tpl-1', [], (object) []);
        $users = [];
        $prefs = [];
        $ids = [];

        for ($i = 1; $i <= 505; $i++) {
            $id = "u{$i}";
            $ids[] = $id;
            $users[$id] = $this->createUserEntity($id, User::TYPE_REGULAR);
            $prefs[$id] = $this->createPreferencesEntity($id);
        }

        $userBatchQueries = [];
        $prefBatchCalls = [];
        $getEntityByIdCalls = [];
        $savedIds = [];

        $service = $this->createServiceHarness(
            templates: ['tpl-1' => $template],
            users: $users,
            preferencesById: $prefs,
            userBatchQueries: $userBatchQueries,
            prefBatchCalls: $prefBatchCalls,
            getEntityByIdCalls: $getEntityByIdCalls,
            savedIds: $savedIds,
        );

        $service->deployTemplateToUsers('tpl-1', $ids);

        $this->assertCount(2, $userBatchQueries);
        $this->assertCount(500, $userBatchQueries[0]['ids']);
        $this->assertCount(5, $userBatchQueries[1]['ids']);
        $expectedSorted = $ids;
        sort($expectedSorted, SORT_STRING);
        $this->assertSame($expectedSorted, $prefBatchCalls);
        $this->assertSame($expectedSorted, $savedIds);
    }

    public function testDeployTemplateToUsersFallsBackForCustomPreferencesRepository(): void
    {
        $template = $this->createTemplateEntity('tpl-1', [(object) ['id' => 't1']], (object) []);
        $users = [
            'u1' => $this->createUserEntity('u1', User::TYPE_REGULAR),
            'u2' => $this->createUserEntity('u2', User::TYPE_REGULAR),
        ];
        $prefs = [
            'u1' => $this->createPreferencesEntity('u1'),
            'u2' => $this->createPreferencesEntity('u2'),
        ];

        $userBatchQueries = [];
        $prefBatchCalls = [];
        $getEntityByIdCalls = [];
        $savedIds = [];

        $service = $this->createServiceHarness(
            templates: ['tpl-1' => $template],
            users: $users,
            preferencesById: $prefs,
            userBatchQueries: $userBatchQueries,
            prefBatchCalls: $prefBatchCalls,
            getEntityByIdCalls: $getEntityByIdCalls,
            savedIds: $savedIds,
            useCustomPreferencesRepository: true,
        );

        $service->deployTemplateToUsers('tpl-1', ['u1', 'u2']);

        $this->assertCount(0, $prefBatchCalls);
        $this->assertSame(
            [
                ['DashboardTemplate', 'tpl-1'],
                ['Preferences', 'u1'],
                ['Preferences', 'u2'],
            ],
            $getEntityByIdCalls,
        );
        $this->assertSame(['u1', 'u2'], $savedIds);
    }

    public function testDeployTemplateToTeamBatchesPreferencesAndSelectsOnlyUserIds(): void
    {
        $template = $this->createTemplateEntity('tpl-team', [
            (object) ['id' => 't1', 'name' => 'Team Tab', 'layout' => []],
        ], (object) [
            'd1' => (object) ['title' => 'Team Dashlet'],
        ]);

        $team = new Team(Team::ENTITY_TYPE, [
            'attributes' => ['id' => ['type' => AttributeType::ID]],
        ]);
        $team->set(Attribute::ID, 'team-1');

        $emptyTeam = new Team(Team::ENTITY_TYPE, [
            'attributes' => ['id' => ['type' => AttributeType::ID]],
        ]);
        $emptyTeam->set(Attribute::ID, 'team-empty');

        $teamUsers = [
            $this->createUserEntity('u1', User::TYPE_REGULAR),
            $this->createUserEntity('u2', User::TYPE_REGULAR),
            $this->createUserEntity('u3', User::TYPE_REGULAR),
            $this->createUserEntity('u4', User::TYPE_REGULAR),
        ];

        $preferencesById = [
            'u1' => $this->createPreferencesEntity('u1'),
            'u2' => $this->createPreferencesEntity('u2'),
            'u3' => $this->createPreferencesEntity('u3'),
            'u4' => $this->createPreferencesEntity('u4'),
        ];

        $userBatchQueries = [];
        $prefBatchCalls = [];
        $getEntityByIdCalls = [];
        $savedIds = [];

        $service = $this->createServiceHarness(
            templates: ['tpl-team' => $template],
            users: [],
            preferencesById: $preferencesById,
            userBatchQueries: $userBatchQueries,
            prefBatchCalls: $prefBatchCalls,
            getEntityByIdCalls: $getEntityByIdCalls,
            savedIds: $savedIds,
            teams: ['team-1' => $team, 'team-empty' => $emptyTeam],
            teamUsers: ['team-1' => $teamUsers, 'team-empty' => []],
        );

        // 1) Empty team -> 0 Preferences queries.
        $service->deployTemplateToTeam('tpl-team', 'team-empty');
        $this->assertCount(0, $prefBatchCalls);
        $this->assertCount(0, $savedIds);

        // 2) Team with 4 users -> selects ONLY ['id', 'type'] on User, locks Preferences in sorted order.
        $service->deployTemplateToTeam('tpl-team', 'team-1');

        $this->assertCount(2, $userBatchQueries);
        $this->assertSame([Attribute::ID, User::ATTR_TYPE], $userBatchQueries[1]['select']);
        $this->assertSame(Field::TEAMS, $userBatchQueries[1]['join']);
        $this->assertTrue($userBatchQueries[1]['distinct']);
        $this->assertSame([Field::TEAMS . '.id' => 'team-1'], $userBatchQueries[1]['where']);

        $this->assertSame(['u1', 'u2', 'u3', 'u4'], $prefBatchCalls);
        $this->assertSame(['u1', 'u2', 'u3', 'u4'], $savedIds);

        // Zero per-user getEntityById(Preferences) calls!
        foreach ($getEntityByIdCalls as [$type, $_id]) {
            $this->assertNotSame(Preferences::ENTITY_TYPE, $type);
        }

        // 3) Missing team -> NotFound.
        $this->expectException(NotFound::class);
        $service->deployTemplateToTeam('tpl-team', 'team-missing');
    }

    public function testDeployTemplateToUsersEndToEndWithRealPreferencesRepositoryEliminatesNPlusOne(): void
    {
        $template = $this->createTemplateEntity('tpl-e2e', [
            (object) ['id' => 't1', 'name' => 'Exec', 'layout' => []],
        ], (object) [
            'd1' => (object) ['title' => 'KPI'],
        ]);

        $users = [];
        $prefRows = [];
        $userIds = [];

        for ($i = 1; $i <= 10; $i++) {
            $id = "u{$i}";
            $userIds[] = $id;
            $users[$id] = $this->createUserEntity($id, User::TYPE_REGULAR);

            if ($i <= 5) {
                $prefRows[$id] = Json::encode((object) [
                    'dashboardLayout' => [(object) ['id' => "old-{$i}", 'name' => "Old {$i}"]],
                    'dashletsOptions' => (object) ["d-old-{$i}" => (object) ['title' => "Old {$i}"]],
                ]);
            }
        }

        $executedQueries = [];
        $userSelectCount = 0;
        $userGetByIdCount = 0;

        $queryBuilder = new QueryBuilder();
        $queryExecutor = $this->createMock(QueryExecutor::class);
        $queryExecutor->method('execute')->willReturnCallback(
            function (Query $query) use (&$executedQueries, $prefRows): PDOStatement {
                $executedQueries[] = $query;

                $rows = [];

                if ($query instanceof Select && $query->getFrom() === Preferences::ENTITY_TYPE) {
                    $rawIds = $query->getRaw()['whereClause'][Attribute::ID] ?? [];
                    $ids = is_array($rawIds) ? $rawIds : [$rawIds];

                    foreach ($ids as $id) {
                        if (is_string($id) && isset($prefRows[$id])) {
                            $rows[] = [Attribute::ID => $id, 'data' => $prefRows[$id]];
                        }
                    }
                }

                $idx = 0;
                $sth = $this->createMock(PDOStatement::class);
                $sth->method('fetch')->willReturnCallback(
                    static function () use (&$idx, $rows): array|false {
                        return $rows[$idx++] ?? false;
                    }
                );

                return $sth;
            }
        );

        $entityFactory = $this->createMock(EntityFactory::class);
        $entityFactory->method('create')->willReturnCallback(
            fn (): Preferences => $this->createPreferencesEntity('')
        );

        $userRepo = $this->createMock(RDBRepository::class);
        $createBuilder = function () use ($users, &$userSelectCount): RDBSelectBuilder {
            $where = [];
            $builder = $this->createMock(RDBSelectBuilder::class);
            $builder->method('select')->willReturn($builder);
            $builder->method('where')->willReturnCallback(
                static function (array $clause) use (&$where, $builder): RDBSelectBuilder {
                    $where = $clause;

                    return $builder;
                }
            );
            $builder->method('find')->willReturnCallback(
                static function () use (&$where, &$userSelectCount, $users): EntityCollection {
                    $userSelectCount++;
                    $found = [];

                    foreach (($where[Attribute::ID] ?? []) as $id) {
                        if (isset($users[$id])) {
                            $found[] = $users[$id];
                        }
                    }

                    return new EntityCollection($found);
                }
            );

            return $builder;
        };
        $userRepo->method('select')->willReturnCallback($createBuilder);
        $userRepo->method('where')->willReturnCallback(
            static function (array $clause) use ($createBuilder): RDBSelectBuilder {
                return $createBuilder()->where($clause);
            }
        );

        $autofollowRepo = $this->createMock(RDBRepository::class);
        $autofollowBuilder = $this->createMock(RDBSelectBuilder::class);
        $autofollowBuilder->method('select')->willReturnSelf();
        $autofollowBuilder->method('where')->willReturnSelf();
        $autofollowBuilder->method('find')->willReturn(new EntityCollection());
        $autofollowRepo->method('select')->willReturn($autofollowBuilder);
        $autofollowRepo->method('where')->willReturn($autofollowBuilder);

        $transactionCount = 0;
        $transactionManager = $this->createMock(TransactionManager::class);
        $transactionManager->method('run')->willReturnCallback(
            static function (Closure $fn) use (&$transactionCount): mixed {
                $transactionCount++;

                return $fn();
            }
        );

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getQueryBuilder')->willReturn($queryBuilder);
        $entityManager->method('getQueryExecutor')->willReturn($queryExecutor);
        $entityManager->method('getTransactionManager')->willReturn($transactionManager);
        $entityManager->method('getRDBRepository')->willReturnCallback(
            static fn (string $entityType): RDBRepository => match ($entityType) {
                User::ENTITY_TYPE => $userRepo,
                Autofollow::ENTITY_TYPE => $autofollowRepo,
                default => throw new \RuntimeException("Unexpected RDB repository: $entityType"),
            }
        );

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')->willReturnCallback(
            static function (string|array $key): mixed {
                if ($key === 'entityDefs.Preferences.fields') {
                    return [
                        'dashboardLayout' => ['type' => 'jsonArray'],
                        'dashletsOptions' => ['type' => 'jsonObject'],
                        'autoFollowEntityTypeList' => ['type' => 'multiEnum', 'notStorable' => true],
                    ];
                }

                if ($key === 'app.defaultDashboardLayouts.Standard') {
                    return [];
                }

                if ($key === 'app.defaultDashboardOptions.Standard') {
                    return (object) [];
                }

                return null;
            }
        );

        $config = $this->createMock(Config::class);
        $config->method('get')->willReturnCallback(
            static fn (string $k, mixed $d = null): mixed => $d
        );

        $preferencesRepo = new PreferencesRepository($entityManager, $entityFactory);
        $preferencesRepo->setMetadata($metadata);
        $preferencesRepo->setConfig($config);

        $entityManager->method('getRepository')->willReturn($preferencesRepo);
        $entityManager->method('getEntityById')->willReturnCallback(
            static function (string $entityType, string $id) use ($template, &$userGetByIdCount): ?Entity {
                if ($entityType === DashboardTemplate::ENTITY_TYPE && $id === 'tpl-e2e') {
                    return $template;
                }

                if ($entityType === User::ENTITY_TYPE) {
                    $userGetByIdCount++;
                }

                return null;
            }
        );
        $entityManager->method('saveEntity')->willReturnCallback(
            static function (Entity $entity) use ($preferencesRepo): void {
                $preferencesRepo->save($entity);
            }
        );

        $service = new Service($entityManager);
        $service->deployTemplateToUsers('tpl-e2e', $userIds, true);

        // 1 batch User SELECT + 0 getEntityById(User) (including inside Preferences::save!)
        $this->assertSame(1, $userSelectCount);
        $this->assertSame(0, $userGetByIdCount);
        // 1 outer deploy transaction + 10 nested PreferencesRepository::save transactions.
        $this->assertSame(11, $transactionCount);

        // Executed via QueryExecutor: 10 locking Preferences SELECT FOR UPDATE + 10 Preferences INSERT upserts = 20,
        // in canonical SORT_STRING order to prevent AB-BA deadlocks.
        $expectedSortedIds = $userIds;
        sort($expectedSortedIds, SORT_STRING);

        $this->assertCount(20, $executedQueries);

        for ($i = 0; $i < 10; $i++) {
            $select = $executedQueries[$i * 2];
            $insert = $executedQueries[$i * 2 + 1];

            $this->assertInstanceOf(Select::class, $select);
            $this->assertSame(Preferences::ENTITY_TYPE, $select->getFrom());
            $this->assertTrue($select->isForUpdate());
            $this->assertSame($expectedSortedIds[$i], $select->getRaw()['whereClause'][Attribute::ID]);

            $this->assertInstanceOf(Insert::class, $insert);
        }
    }

    /**
     * @param array<string, DashboardTemplate> $templates
     * @param array<string, User> $users
     * @param array<string, Preferences> $preferencesById
     * @param array<int, array<string, mixed>> $userBatchQueries
     * @param array<int, string> $prefBatchCalls
     * @param array<int, array{0: string, 1: string}> $getEntityByIdCalls
     * @param string[] $savedIds
     * @param array<string, Team> $teams
     * @param array<string, User[]> $teamUsers
     */
    private function createServiceHarness(
        array $templates,
        array $users,
        array $preferencesById,
        array &$userBatchQueries,
        array &$prefBatchCalls,
        array &$getEntityByIdCalls,
        array &$savedIds,
        array $teams = [],
        array $teamUsers = [],
        bool $useCustomPreferencesRepository = false,
    ): Service {
        $createUserBuilder = function () use ($users, $teamUsers, &$userBatchQueries): RDBSelectBuilder {
            $state = [
                'select' => null,
                'join' => null,
                'distinct' => false,
                'where' => [],
            ];

            $builder = $this->createMock(RDBSelectBuilder::class);
            $builder->method('select')->willReturnCallback(
                static function (mixed $select) use (&$state, $builder): RDBSelectBuilder {
                    $state['select'] = $select;

                    return $builder;
                }
            );
            $builder->method('join')->willReturnCallback(
                static function (mixed $target) use (&$state, $builder): RDBSelectBuilder {
                    $state['join'] = $target;

                    return $builder;
                }
            );
            $builder->method('distinct')->willReturnCallback(
                static function () use (&$state, $builder): RDBSelectBuilder {
                    $state['distinct'] = true;

                    return $builder;
                }
            );
            $builder->method('where')->willReturnCallback(
                static function (array $where) use (&$state, $builder): RDBSelectBuilder {
                    $state['where'] = $where;

                    return $builder;
                }
            );
            $builder->method('find')->willReturnCallback(
                static function () use (&$state, &$userBatchQueries, $users, $teamUsers): EntityCollection {
                    $record = $state;

                    if (isset($state['where'][Attribute::ID])) {
                        $ids = $state['where'][Attribute::ID];
                        $record['ids'] = $ids;
                        $userBatchQueries[] = $record;

                        $result = [];

                        foreach ($ids as $id) {
                            if (isset($users[$id])) {
                                $result[] = $users[$id];
                            }
                        }

                        return new EntityCollection($result);
                    }

                    $userBatchQueries[] = $record;
                    $teamId = $state['where'][Field::TEAMS . '.id'] ?? null;

                    return new EntityCollection($teamId !== null ? ($teamUsers[$teamId] ?? []) : []);
                }
            );

            return $builder;
        };

        $userRepo = $this->createMock(RDBRepository::class);
        $userRepo->method('select')->willReturnCallback(
            static function (mixed $select) use ($createUserBuilder): RDBSelectBuilder {
                return $createUserBuilder()->select($select);
            }
        );
        $userRepo->method('join')->willReturnCallback(
            static function (mixed $target) use ($createUserBuilder): RDBSelectBuilder {
                return $createUserBuilder()->join($target);
            }
        );
        $userRepo->method('where')->willReturnCallback(
            static function (array $where) use ($createUserBuilder): RDBSelectBuilder {
                return $createUserBuilder()->where($where);
            }
        );

        if ($useCustomPreferencesRepository) {
            $prefRepo = $this->createMock(Repository::class);
        } else {
            $clearedIds = [];
            $prefRepo = $this->getMockBuilder(PreferencesRepository::class)
                ->disableOriginalConstructor()
                ->onlyMethods(['clearCache', 'getByIdForUpdate'])
                ->getMock();
            $prefRepo->method('clearCache')->willReturnCallback(
                static function (string $id) use (&$clearedIds): void {
                    $clearedIds[$id] = true;
                }
            );
            $prefRepo->method('getByIdForUpdate')->willReturnCallback(
                static function (string $id) use (&$clearedIds, &$prefBatchCalls, $preferencesById): ?Preferences {
                    if (!isset($clearedIds[$id])) {
                        throw new \LogicException("clearCache($id) must be called before getByIdForUpdate($id).");
                    }

                    $prefBatchCalls[] = $id;

                    return $preferencesById[$id] ?? null;
                }
            );
        }

        $transactionManager = $this->createMock(TransactionManager::class);
        $transactionManager->method('run')->willReturnCallback(
            static fn (Closure $fn): mixed => $fn()
        );

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getTransactionManager')->willReturn($transactionManager);
        $entityManager->method('getRDBRepository')->willReturn($userRepo);
        $entityManager->method('getRepository')->willReturn($prefRepo);
        $entityManager->method('getEntityById')->willReturnCallback(
            static function (string $entityType, string $id) use (
                $templates,
                $users,
                $preferencesById,
                $teams,
                &$getEntityByIdCalls,
            ): ?Entity {
                $getEntityByIdCalls[] = [$entityType, $id];

                return match ($entityType) {
                    DashboardTemplate::ENTITY_TYPE => $templates[$id] ?? null,
                    User::ENTITY_TYPE => $users[$id] ?? null,
                    Preferences::ENTITY_TYPE => $preferencesById[$id] ?? null,
                    Team::ENTITY_TYPE => $teams[$id] ?? null,
                    default => null,
                };
            }
        );
        $entityManager->method('saveEntity')->willReturnCallback(
            static function (Entity $entity) use (&$savedIds): void {
                $savedIds[] = $entity->getId();
            }
        );

        return new Service($entityManager);
    }

    /**
     * @param ?array<int, stdClass> $layout
     */
    private function createTemplateEntity(string $id, ?array $layout, ?stdClass $dashletsOptions): DashboardTemplate
    {
        $template = new DashboardTemplate(DashboardTemplate::ENTITY_TYPE, [
            'attributes' => [
                'id' => ['type' => AttributeType::ID],
                'layout' => ['type' => AttributeType::JSON_ARRAY],
                'dashletsOptions' => ['type' => AttributeType::JSON_OBJECT],
            ],
        ]);
        $template->set(Attribute::ID, $id);
        $template->set('layout', $layout);
        $template->set('dashletsOptions', $dashletsOptions);
        $template->setAsFetched();

        return $template;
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

    /**
     * @param array<string, mixed> $values
     */
    private function createPreferencesEntity(string $id, array $values = []): Preferences
    {
        $prefs = new Preferences(Preferences::ENTITY_TYPE, [
            'attributes' => [
                'id' => ['type' => AttributeType::ID],
                'dashboardLayout' => ['type' => AttributeType::JSON_ARRAY],
                'dashletsOptions' => ['type' => AttributeType::JSON_OBJECT],
                'autoFollowEntityTypeList' => ['type' => AttributeType::JSON_ARRAY, 'notStorable' => true],
            ],
        ]);

        if ($id !== '') {
            $prefs->set(Attribute::ID, $id);
        }

        if ($values !== []) {
            $prefs->set($values);
        }

        $prefs->setAsFetched();

        return $prefs;
    }
}
