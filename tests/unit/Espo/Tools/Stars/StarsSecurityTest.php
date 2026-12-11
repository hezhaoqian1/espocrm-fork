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

namespace tests\unit\Espo\Tools\Stars;

use Closure;
use Espo\Core\Acl;
use Espo\Core\Acl\Exceptions\NotImplemented;
use Espo\Core\Acl\Table;
use Espo\Core\Api\Request;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Utils\Config;
use Espo\Core\Utils\Metadata;
use Espo\Entities\StarSubscription;
use Espo\Entities\User;
use Espo\ORM\Entity;
use Espo\ORM\EntityManager;
use Espo\ORM\Executor\QueryExecutor;
use Espo\ORM\Name\Attribute;
use Espo\ORM\Query\Delete;
use Espo\ORM\QueryBuilder;
use Espo\ORM\Repository\RDBRepository;
use Espo\ORM\Repository\RDBSelectBuilder;
use Espo\ORM\Repository\Repository;
use Espo\ORM\TransactionManager;
use Espo\Tools\Stars\Api\DeleteUnstar;
use Espo\Tools\Stars\Api\PutStar;
use Espo\Tools\Stars\StarService;
use PDOException;
use PDOStatement;
use PHPUnit\Framework\TestCase;

class StarsSecurityTest extends TestCase
{
    /**
     * @param array<string, mixed> $metaMap
     */
    private function createMetadataFromMap(array $metaMap): Metadata
    {
        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')->willReturnCallback(
            static function (array|string $path) use ($metaMap): mixed {
                $key = is_array($path) ? implode('.', $path) : $path;

                return $metaMap[$key] ?? null;
            }
        );

        return $metadata;
    }

    private function createUserMock(
        string $id = 'u1',
        bool $isRegular = true,
        bool $isAdmin = false,
        bool $isPortal = false,
        bool $isSystem = false,
        bool $hasId = true,
    ): User {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn($id);
        $user->method('hasId')->willReturn($hasId);
        $user->method('get')->willReturnCallback(
            static fn (string $k): mixed => $k === Attribute::ID ? ($hasId ? $id : null) : null
        );
        $user->method('isRegular')->willReturn($isRegular);
        // Real User::isAdmin() returns true for TYPE_SYSTEM too.
        $user->method('isAdmin')->willReturn($isAdmin || $isSystem);
        $user->method('isPortal')->willReturn($isPortal);
        $user->method('isSystem')->willReturn($isSystem);

        return $user;
    }

    private function createRequest(mixed $entityType, mixed $id): Request
    {
        $request = $this->createMock(Request::class);
        $request->method('getRouteParam')->willReturnCallback(
            static fn (string $k): mixed => match ($k) {
                'entityType' => $entityType,
                'id' => $id,
                default => null,
            }
        );

        return $request;
    }

    // -------------------------------------------------------------------------
    // 1. PutStar & DeleteUnstar: validation, API+System blocking, pre-DB guards
    // -------------------------------------------------------------------------

    public function testPutStarAndDeleteUnstarRejectEmptyUntrimmedRouteParams(): void
    {
        $em = $this->createMock(EntityManager::class);
        $em->expects($this->never())->method('getRDBRepository');
        $acl = $this->createMock(Acl::class);
        $user = $this->createUserMock();
        $service = $this->createMock(StarService::class);
        $service->expects($this->never())->method('star');
        $service->expects($this->never())->method('unstar');

        $put = new PutStar($em, $acl, $user, $service);
        $del = new DeleteUnstar($em, $acl, $user, $service);

        foreach ([
            ['', 'id1'],
            [' Account ', 'id1'],
            ['Account', ''],
            ['Account', ' id1 '],
            [null, 'id1'],
            ['Account', null],
        ] as [$et, $id]) {
            $req = $this->createRequest($et, $id);

            $caughtPut = false;
            try {
                $put->process($req);
            } catch (BadRequest) {
                $caughtPut = true;
            }
            $this->assertTrue($caughtPut, 'PutStar must reject empty/untrimmed route params with BadRequest.');

            $caughtDel = false;
            try {
                $del->process($req);
            } catch (BadRequest) {
                $caughtDel = true;
            }
            $this->assertTrue($caughtDel, 'DeleteUnstar must reject empty/untrimmed route params with BadRequest.');
        }
    }

    public function testPutStarAndDeleteUnstarBlockApiAndSystemUsersAndCheckPreDbGuards(): void
    {
        $emNoDb = $this->createMock(EntityManager::class);
        $emNoDb->expects($this->never())->method('getRDBRepository');

        $aclAll = $this->createMock(Acl::class);
        $aclAll->method('tryCheck')->willReturn(true);

        $serviceEnabled = $this->createMock(StarService::class);
        $serviceEnabled->method('isEnabled')->willReturn(true);

        // Case A: API user AND realistic System user (where isAdmin() === true!) blocked BEFORE DB lookup.
        $apiUser = $this->createUserMock('api-1', isRegular: false, isAdmin: false, isPortal: false, isSystem: false);
        $systemUser = $this->createUserMock('system', isRegular: false, isAdmin: true, isPortal: false, isSystem: true);

        foreach (['api' => $apiUser, 'system' => $systemUser] as $uLabel => $u) {
            foreach ([
                'PutStar' => new PutStar($emNoDb, $aclAll, $u, $serviceEnabled),
                'DeleteUnstar' => new DeleteUnstar($emNoDb, $aclAll, $u, $serviceEnabled),
            ] as $aLabel => $action) {
                $caught = false;
                try {
                    $action->process($this->createRequest('Account', 'acc-1'));
                } catch (Forbidden) {
                    $caught = true;
                }
                $this->assertTrue($caught, "{$aLabel} must block {$uLabel} user BEFORE DB lookup.");
            }
        }

        // Case B: Stars disabled -> Forbidden BEFORE DB fetch.
        $serviceDisabled = $this->createMock(StarService::class);
        $serviceDisabled->method('isEnabled')->with('Contact')->willReturn(false);
        $regularUser = $this->createUserMock();

        foreach ([
            'PutStar' => new PutStar($emNoDb, $aclAll, $regularUser, $serviceDisabled),
            'DeleteUnstar' => new DeleteUnstar($emNoDb, $aclAll, $regularUser, $serviceDisabled),
        ] as $label => $action) {
            $caught = false;
            try {
                $action->process($this->createRequest('Contact', 'missing-id'));
            } catch (Forbidden) {
                $caught = true;
            }
            $this->assertTrue($caught, "{$label} must reject non-starrable entity BEFORE DB lookup.");
        }

        // Case C: Scope READ denied -> Forbidden BEFORE DB fetch.
        $aclNoScopeRead = $this->createMock(Acl::class);
        $aclNoScopeRead->method('tryCheck')->with('Account', Table::ACTION_READ)->willReturn(false);

        foreach ([
            'PutStar' => new PutStar($emNoDb, $aclNoScopeRead, $regularUser, $serviceEnabled),
            'DeleteUnstar' => new DeleteUnstar($emNoDb, $aclNoScopeRead, $regularUser, $serviceEnabled),
        ] as $label => $action) {
            $caught = false;
            try {
                $action->process($this->createRequest('Account', 'non-existent-id'));
            } catch (Forbidden) {
                $caught = true;
            }
            $this->assertTrue($caught, "{$label} must check scope READ BEFORE DB fetch.");
        }

        // Case D: Non-RDB repository AND missing repository (hasRepository === false) -> Forbidden BEFORE getRDBRepository.
        $emNonRdb = $this->createMock(EntityManager::class);
        $emNonRdb->method('hasRepository')->with('Preferences')->willReturn(true);
        $emNonRdb->method('getRepository')->with('Preferences')->willReturn($this->createMock(Repository::class));
        $emNonRdb->expects($this->never())->method('getRDBRepository');

        $emMissingRepo = $this->createMock(EntityManager::class);
        $emMissingRepo->method('hasRepository')->with('NoRepoEntity')->willReturn(false);
        $emMissingRepo->expects($this->never())->method('getRDBRepository');

        foreach ([
            ['Preferences', $emNonRdb],
            ['NoRepoEntity', $emMissingRepo],
        ] as [$et, $emCase]) {
            foreach ([
                'PutStar' => new PutStar($emCase, $aclAll, $regularUser, $serviceEnabled),
                'DeleteUnstar' => new DeleteUnstar($emCase, $aclAll, $regularUser, $serviceEnabled),
            ] as $label => $action) {
                $caught = false;
                try {
                    $action->process($this->createRequest($et, 'u1'));
                } catch (Forbidden) {
                    $caught = true;
                }
                $this->assertTrue($caught, "{$label} must reject {$et} with Forbidden instead of 500.");
            }
        }
    }

    public function testPutStarAndDeleteUnstarUseTryCheckForEntityReadPreventingNotImplementedCrash(): void
    {
        $entity = $this->createMock(Entity::class);
        $entity->method('getId')->willReturn('acc-1');
        $entity->method('getEntityType')->willReturn('Account');

        $repo = $this->createMock(RDBRepository::class);
        $repo->method('getById')->with('acc-1')->willReturn($entity);

        $em = $this->createMock(EntityManager::class);
        $em->method('hasRepository')->with('Account')->willReturn(true);
        $em->method('getRepository')->with('Account')->willReturn($repo);
        $em->method('getRDBRepository')->with('Account')->willReturn($repo);

        $acl = $this->createMock(Acl::class);
        $acl->method('checkEntityRead')->willThrowException(new NotImplemented('Must use tryCheck'));
        $acl->method('tryCheck')->willReturnCallback(
            static fn (string|Entity $subject, ?string $action): bool => $subject === 'Account' && $action === Table::ACTION_READ
        );

        $service = $this->createMock(StarService::class);
        $service->method('isEnabled')->with('Account')->willReturn(true);
        $service->expects($this->never())->method('star');
        $service->expects($this->never())->method('unstar');

        $user = $this->createUserMock();

        foreach ([
            'PutStar' => new PutStar($em, $acl, $user, $service),
            'DeleteUnstar' => new DeleteUnstar($em, $acl, $user, $service),
        ] as $label => $action) {
            $caught = false;
            try {
                $action->process($this->createRequest('Account', 'acc-1'));
            } catch (Forbidden) {
                $caught = true;
            }
            $this->assertTrue($caught, "{$label} must use tryCheck on entity READ instead of checkEntityRead.");
        }
    }

    // -------------------------------------------------------------------------
    // 2. StarService: isEnabled, User FOR UPDATE lock before limit check,
    //    PostgreSQL 23505 & MySQL 23000/1062 vs 23000/1048, string limit, unstar & empty IDs
    // -------------------------------------------------------------------------

    public function testStarServiceIsEnabledRequiresEntityNotDisabledAndNotSkipRebuild(): void
    {
        $em = $this->createMock(EntityManager::class);
        $config = $this->createMock(Config::class);

        $metadata = $this->createMetadataFromMap([
            'scopes.Account.stars' => true,
            'scopes.Account.entity' => true,
            'scopes.DisabledEnt.stars' => true,
            'scopes.DisabledEnt.entity' => true,
            'scopes.DisabledEnt.disabled' => true,
            'scopes.NonEntity.stars' => true,
            'scopes.NonEntity.entity' => false,
            'scopes.SkipRebuildEnt.stars' => true,
            'scopes.SkipRebuildEnt.entity' => true,
            'entityDefs.SkipRebuildEnt.skipRebuild' => true,
        ]);

        $service = new StarService($em, $metadata, $config);

        $this->assertTrue($service->isEnabled('Account'));
        $this->assertFalse($service->isEnabled('DisabledEnt'));
        $this->assertFalse($service->isEnabled('NonEntity'));
        $this->assertFalse($service->isEnabled('SkipRebuildEnt'));
        $this->assertFalse($service->isEnabled(''));
    }

    public function testStarServiceLocksUserRowBeforeLimitCheckHandlesDuplicateKeysAndRejectsNonDuplicate23000(): void
    {
        $entity = $this->createMock(Entity::class);
        $entity->method('getId')->willReturn('acc-1');
        $entity->method('hasId')->willReturn(true);
        $entity->method('get')->willReturnCallback(static fn (string $k): mixed => $k === Attribute::ID ? 'acc-1' : null);
        $entity->method('getEntityType')->willReturn('Account');
        $user = $this->createUserMock('u1');

        $metadata = $this->createMetadataFromMap([
            'scopes.Account.stars' => true,
            'scopes.Account.entity' => true,
        ]);

        // Numeric string '50' MUST still be enforced (not silently ignored).
        $configStrLimit = $this->createMock(Config::class);
        $configStrLimit->method('get')->with('starsLimit')->willReturn('50');

        $makeScenarioEm = function (
            int $countResult,
            ?\Throwable $createException,
            array &$events,
        ): EntityManager {
            $userSelect = $this->createMock(RDBSelectBuilder::class);
            $userSelect->method('where')->with([Attribute::ID => 'u1'])->willReturnSelf();
            $userSelect->expects($this->once())->method('forUpdate')->willReturnCallback(
                static function () use ($userSelect, &$events): RDBSelectBuilder {
                    $events[] = 'lock:User';

                    return $userSelect;
                }
            );
            $userSelect->expects($this->once())->method('findOne')->willReturn(null);

            $userRepo = $this->createMock(RDBRepository::class);
            $userRepo->expects($this->once())->method('select')->with([Attribute::ID])->willReturn($userSelect);

            $starSelect = $this->createMock(RDBSelectBuilder::class);
            $starSelect->method('where')->willReturnSelf();
            $starSelect->method('findOne')->willReturnCallback(
                static function () use (&$events): ?Entity {
                    $events[] = 'check:isStarred';

                    return null;
                }
            );
            $starSelect->method('count')->willReturnCallback(
                static function () use ($countResult, &$events): int {
                    $events[] = 'check:limit';

                    return $countResult;
                }
            );

            $starRepo = $this->createMock(RDBRepository::class);
            $starRepo->method('select')->willReturn($starSelect);
            $starRepo->method('where')->willReturn($starSelect);

            $tx = $this->createMock(TransactionManager::class);
            $tx->expects($this->once())->method('run')->willReturnCallback(
                static function (Closure $fn) use (&$events): mixed {
                    $events[] = 'tx:start';

                    try {
                        $res = $fn();
                        $events[] = 'tx:commit';

                        return $res;
                    } catch (\Throwable $e) {
                        $events[] = 'tx:rollback';

                        throw $e;
                    }
                }
            );

            $em = $this->createMock(EntityManager::class);
            $em->method('getTransactionManager')->willReturn($tx);
            $em->method('getRDBRepository')->with(StarSubscription::ENTITY_TYPE)->willReturn($starRepo);
            $em->method('getRDBRepositoryByClass')->willReturnCallback(
                static fn (string $class): RDBRepository => $class === User::class ? $userRepo : $starRepo
            );

            if ($createException !== null) {
                $em->expects($this->once())->method('createEntity')->willThrowException($createException);
            } elseif ($countResult >= 50) {
                $em->expects($this->never())->method('createEntity');
            } else {
                $em->expects($this->once())->method('createEntity')->willReturnCallback(
                    function () use (&$events): Entity {
                        $events[] = 'create:Star';

                        return $this->createMock(Entity::class);
                    }
                );
            }

            return $em;
        };

        // 1. PostgreSQL 23505 -> locks User BEFORE isStarred/limit, rolls back cleanly, returns idempotently.
        $eventsPg = [];
        $pgDup = new PDOException('SQLSTATE[23505]: Unique violation', 23505);
        $pgDup->errorInfo = ['23505', 7, 'duplicate key'];
        $servicePg = new StarService($makeScenarioEm(10, $pgDup, $eventsPg), $metadata, $configStrLimit);
        $servicePg->star($entity, $user);
        $this->assertSame(['tx:start', 'lock:User', 'check:isStarred', 'check:limit', 'tx:rollback'], $eventsPg);

        // 2. MySQL 23000 + driver code 1062 (ER_DUP_ENTRY) -> treated as idempotent duplicate.
        $eventsMyDup = [];
        $myDup = new PDOException('SQLSTATE[23000]: Duplicate entry', 23000);
        $myDup->errorInfo = ['23000', 1062, 'Duplicate entry'];
        $serviceMyDup = new StarService($makeScenarioEm(10, $myDup, $eventsMyDup), $metadata, $configStrLimit);
        $serviceMyDup->star($entity, $user);
        $this->assertSame(['tx:start', 'lock:User', 'check:isStarred', 'check:limit', 'tx:rollback'], $eventsMyDup);

        // 3. MySQL 23000 + driver code 1048 (ER_BAD_NULL_ERROR — NOT a duplicate!) -> MUST rethrow!
        $eventsMyNull = [];
        $myNull = new PDOException('SQLSTATE[23000]: Column cannot be null', 23000);
        $myNull->errorInfo = ['23000', 1048, 'Column cannot be null'];
        $serviceMyNull = new StarService($makeScenarioEm(10, $myNull, $eventsMyNull), $metadata, $configStrLimit);
        $caught1048 = false;
        try {
            $serviceMyNull->star($entity, $user);
        } catch (\Throwable $e) {
            $caught1048 = $e instanceof PDOException;
        }
        $this->assertTrue($caught1048, 'MySQL 23000/1048 non-duplicate integrity error must rethrow.');

        // 4. Numeric-string starsLimit '50' enforced at count=50 -> Forbidden!
        $eventsLim = [];
        $serviceLim = new StarService($makeScenarioEm(50, null, $eventsLim), $metadata, $configStrLimit);
        $caughtLim = false;
        try {
            $serviceLim->star($entity, $user);
        } catch (Forbidden) {
            $caughtLim = true;
        }
        $this->assertTrue($caughtLim, "Numeric-string starsLimit='50' must enforce limit and block starring.");
        $this->assertSame(['tx:start', 'lock:User', 'check:isStarred', 'check:limit', 'tx:rollback'], $eventsLim);
    }

    public function testStarServiceRejectsMissingOrEmptyIdsAndSystemUserAndSupportsUnstar(): void
    {
        $metadata = $this->createMetadataFromMap([
            'scopes.Account.stars' => true,
            'scopes.Account.entity' => true,
        ]);
        $config = $this->createMock(Config::class);

        $emNoOp = $this->createMock(EntityManager::class);
        $emNoOp->expects($this->never())->method('getTransactionManager');
        $emNoOp->expects($this->never())->method('getQueryExecutor');
        $serviceNoOp = new StarService($emNoOp, $metadata, $config);

        $validEntity = $this->createMock(Entity::class);
        $validEntity->method('hasId')->willReturn(true);
        $validEntity->method('getId')->willReturn('acc-1');
        $validEntity->method('get')->willReturnCallback(static fn (string $k): mixed => $k === Attribute::ID ? 'acc-1' : null);
        $validEntity->method('getEntityType')->willReturn('Account');

        $noIdEntity = $this->createMock(Entity::class);
        $noIdEntity->method('hasId')->willReturn(false);
        $noIdEntity->method('getEntityType')->willReturn('Account');

        $emptyIdEntity = $this->createMock(Entity::class);
        $emptyIdEntity->method('hasId')->willReturn(true);
        $emptyIdEntity->method('get')->willReturnCallback(static fn (string $k): mixed => $k === Attribute::ID ? '' : null);
        $emptyIdEntity->method('getEntityType')->willReturn('Account');

        $validUser = $this->createUserMock('u1');
        $emptyIdUser = $this->createUserMock('', hasId: true);
        $systemUser = $this->createUserMock('system', isRegular: false, isAdmin: true, isSystem: true);

        foreach ([
            [$noIdEntity, $validUser],
            [$emptyIdEntity, $validUser],
            [$validEntity, $emptyIdUser],
            [$validEntity, $systemUser],
        ] as [$ent, $usr]) {
            $caughtStar = false;
            try {
                $serviceNoOp->star($ent, $usr);
            } catch (Forbidden) {
                $caughtStar = true;
            }
            $this->assertTrue($caughtStar);

            $caughtUnstar = false;
            try {
                $serviceNoOp->unstar($ent, $usr);
            } catch (Forbidden) {
                $caughtUnstar = true;
            }
            $this->assertTrue($caughtUnstar);
        }

        // Valid unstar executes Delete query cleanly.
        $capturedDelete = null;
        $executor = $this->createMock(QueryExecutor::class);
        $executor->expects($this->once())->method('execute')->willReturnCallback(
            function (object $q) use (&$capturedDelete): PDOStatement {
                $capturedDelete = $q;

                return $this->createMock(PDOStatement::class);
            }
        );

        $emUnstar = $this->createMock(EntityManager::class);
        $emUnstar->method('getQueryBuilder')->willReturn(new QueryBuilder());
        $emUnstar->method('getQueryExecutor')->willReturn($executor);

        $serviceUnstar = new StarService($emUnstar, $metadata, $config);
        $serviceUnstar->unstar($validEntity, $validUser);

        $this->assertInstanceOf(Delete::class, $capturedDelete);
        $this->assertSame(StarSubscription::ENTITY_TYPE, $capturedDelete->getRaw()['from'] ?? null);
        $this->assertSame(
            ['userId' => 'u1', 'entityId' => 'acc-1', 'entityType' => 'Account'],
            $capturedDelete->getRaw()['whereClause'] ?? null
        );
    }

    public function testPutStarAndDeleteUnstarHappyPathsDelegateWhenAuthorized(): void
    {
        $entity = $this->createMock(Entity::class);
        $entity->method('getId')->willReturn('acc-1');
        $entity->method('hasId')->willReturn(true);
        $entity->method('getEntityType')->willReturn('Account');

        $repo = $this->createMock(RDBRepository::class);
        $repo->method('getById')->with('acc-1')->willReturn($entity);

        $em = $this->createMock(EntityManager::class);
        $em->method('hasRepository')->with('Account')->willReturn(true);
        $em->method('getRepository')->with('Account')->willReturn($repo);
        $em->method('getRDBRepository')->with('Account')->willReturn($repo);

        $acl = $this->createMock(Acl::class);
        $acl->method('tryCheck')->willReturn(true);

        $user = $this->createUserMock('u1', isPortal: true, isRegular: false);

        $service = $this->createMock(StarService::class);
        $service->method('isEnabled')->with('Account')->willReturn(true);
        $service->expects($this->once())->method('star')->with($entity, $user);
        $service->expects($this->once())->method('unstar')->with($entity, $user);

        $put = new PutStar($em, $acl, $user, $service);
        $del = new DeleteUnstar($em, $acl, $user, $service);

        $respPut = $put->process($this->createRequest('Account', 'acc-1'));
        $respDel = $del->process($this->createRequest('Account', 'acc-1'));

        $this->assertSame('true', (string) $respPut->getBody());
        $this->assertSame('true', (string) $respDel->getBody());
    }
}
