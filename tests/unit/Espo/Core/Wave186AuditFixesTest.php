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

use Espo\Core\Acl;
use Espo\Core\Acl\Exceptions\NotAvailable;
use Espo\Core\Acl\Table;
use Espo\Core\AclManager;
use Espo\Core\ApplicationState;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Exceptions\NotFound;
use Espo\Core\Name\Field;
use Espo\Core\Portal\AclManager as PortalAclManager;
use Espo\Core\Portal\AclManagerContainer as PortalAclManagerContainer;
use Espo\Core\Record\EntityProvider;
use Espo\Core\Api\Request;
use Espo\Core\Record\SearchParamsFetcher;
use Espo\Core\Select\SearchParams;
use Espo\Core\Select\SelectBuilderFactory;
use Espo\Core\Utils\Acl\UserAclManagerProvider;
use Espo\Core\Utils\Config;
use Espo\Core\Utils\Log;
use Espo\Core\Utils\Metadata;
use Espo\Core\Utils\SystemUser;
use Espo\Core\WebSocket\Submission;
use Espo\Entities\Email;
use Espo\Entities\Note;
use Espo\Entities\Notification;
use Espo\Entities\Portal;
use Espo\Entities\User;
use Espo\ORM\BaseEntity;
use Espo\ORM\EntityManager;
use Espo\ORM\Repository\RDBRelation;
use Espo\ORM\Repository\RDBRelationSelectBuilder;
use Espo\ORM\Repository\RDBRepository;
use Espo\ORM\Repository\RDBSelectBuilder;
use Espo\Tools\Email\GroupFolderApplier;
use Espo\Tools\Email\InboxService;
use Espo\Tools\Notification\AccessChecker as NotificationAccessChecker;
use Espo\Tools\Notification\NoteMentionHookProcessor;
use Espo\Tools\Notification\Service as NotificationService;
use Espo\Tools\Stream\Api\GetNoteReactors;
use Espo\Tools\Stream\FollowerRecordService;
use Espo\Tools\Stream\Service as StreamService;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use stdClass;

/**
 * Wave #186: Closure of Strict Auditor 82affb13 (#1-#5) and QA [07:03] Core183 (H1-H3, M1-M3).
 */
class Wave186AuditFixesTest extends TestCase
{
    public function testNotificationAccessCheckerEntityRemovedFailsClosedOnMissingIdAndMandatoryFilter(): void
    {
        $viewer = $this->createMock(User::class);
        $viewer->method('getId')->willReturn('u-1');
        $viewer->method('hasId')->willReturn(true);
        $viewer->method('isSuperAdmin')->willReturn(false);
        $viewer->method('isEffectiveAdmin')->willReturn(false);
        $viewer->method('isPortal')->willReturn(false);

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')->willReturnCallback(
            static function (mixed $key): mixed {
                if ($key === ['selectDefs', 'Case', 'accessControlFilterClassNameMap', 'mandatory']) {
                    return 'Espo\\Classes\\Select\\CaseObj\\AccessControlFilters\\Mandatory';
                }

                return null;
            }
        );

        $caseRepo = $this->createMock(RDBRepository::class);
        $caseSb = $this->createMock(RDBSelectBuilder::class);
        $caseSb->method('findOne')->willReturn(null);
        $caseRepo->method('clone')->willReturn($caseSb);

        $em = $this->createMock(EntityManager::class);
        $em->method('hasRepository')->with('Case')->willReturn(true);
        $em->method('getRepository')->with('Case')->willReturn($caseRepo);

        // 1a. Missing/empty entityId for non-read-all user MUST return false (NOT true!).
        $aclTeam = $this->createMock(AclManager::class);
        $aclTeam->method('tryCheck')->with($viewer, 'Case', Table::ACTION_READ)->willReturn(true);
        $aclTeam->method('checkReadAll')->with($viewer, 'Case')->willReturn(false);

        $checker = new NotificationAccessChecker(
            $em,
            $metadata,
            $this->createMock(UserAclManagerProvider::class),
        );

        $notifMissingId = $this->createMock(Notification::class);
        $notifMissingId->method('getType')->willReturn(Notification::TYPE_ENTITY_REMOVED);
        $notifMissingId->method('getData')->willReturn((object) ['entityType' => 'Case', 'entityId' => '']);

        $this->assertFalse(
            $checker->check($viewer, $notifMissingId, $aclTeam),
            'Core183 H1 / Auditor #3: checkEntityRemoved() must NOT return true when entityId is empty for non-read-all user.'
        );

        // 1b. Hard-deleted Case with mandatory access control filter must fail closed even when checkReadAll() === true.
        $aclReadAll = $this->createMock(AclManager::class);
        $aclReadAll->method('tryCheck')->with($viewer, 'Case', Table::ACTION_READ)->willReturn(true);
        $aclReadAll->method('checkReadAll')->with($viewer, 'Case')->willReturn(true);

        $notifHardDeleted = $this->createMock(Notification::class);
        $notifHardDeleted->method('getType')->willReturn(Notification::TYPE_ENTITY_REMOVED);
        $notifHardDeleted->method('getData')->willReturn((object) ['entityType' => 'Case', 'entityId' => 'case-purged-1']);

        $this->assertFalse(
            $checker->check($viewer, $notifHardDeleted, $aclReadAll),
            'Core183 H1: Hard-deleted entity with mandatory accessControlFilter must fail closed even when checkReadAll() is true.'
        );
    }

    public function testNotificationAccessCheckerEnforcesPersonNameComponentFieldAclForActorAndEntityName(): void
    {
        $viewer = $this->createMock(User::class);
        $viewer->method('getId')->willReturn('u-viewer');
        $viewer->method('hasId')->willReturn(true);
        $viewer->method('isEffectiveAdmin')->willReturn(false);
        $viewer->method('isPortal')->willReturn(false);
        $viewer->method('isSystem')->willReturn(false);

        $actor = $this->createMock(User::class);
        $actor->method('getId')->willReturn('u-actor');
        $actor->method('getType')->willReturn(User::TYPE_REGULAR);

        $em = $this->createMock(EntityManager::class);
        $em->method('hasRepository')->willReturn(true);
        $em->method('getEntityById')->willReturnCallback(
            static fn (string $type, string $id): ?User => ($type === User::ENTITY_TYPE && $id === 'u-actor') ? $actor : null
        );

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')->willReturn(null);

        // User.name is allowed, but User.lastName is denied by checkField() (NOT only forbiddenAttributes)
        // AND another mock denies User.middleName via forbiddenAttributes.
        $aclLastNameFieldDenied = $this->createMock(AclManager::class);
        $aclLastNameFieldDenied->method('tryCheck')->willReturn(true);
        $aclLastNameFieldDenied->method('getLevel')->willReturn(Table::LEVEL_ALL);
        $aclLastNameFieldDenied->method('getScopeForbiddenAttributeList')->willReturn([]);
        $aclLastNameFieldDenied->method('checkField')->willReturnCallback(
            static fn (User $u, string $scope, string $field): bool => $field !== 'lastName'
        );

        $checker = new NotificationAccessChecker(
            $em,
            $metadata,
            $this->createMock(UserAclManagerProvider::class),
        );

        $this->assertFalse(
            $checker->checkActorUserNameRead($viewer, 'u-actor', $aclLastNameFieldDenied),
            'Core183 H2: checkActorUserNameRead() must deny when User.lastName checkField() is false.'
        );

        // Also test createdById === null branch in sanitizeNotificationOutput() when middleName is in forbiddenAttributes.
        $aclMiddleForbidden = $this->createMock(AclManager::class);
        $aclMiddleForbidden->method('tryCheck')->willReturn(true);
        $aclMiddleForbidden->method('getLevel')->willReturn(Table::LEVEL_ALL);
        $aclMiddleForbidden->method('checkField')->willReturn(true);
        $aclMiddleForbidden->method('getScopeForbiddenAttributeList')->willReturn(['middleName']);

        $notifData = (object) ['entityType' => 'Contact', 'entityName' => 'Alice M Secret'];
        $createdByNameVal = 'Actor Middle Secret';
        $notif = $this->createMock(Notification::class);
        $notif->method('getData')->willReturnCallback(static function () use (&$notifData): stdClass {
            return $notifData;
        });
        $notif->method('get')->willReturnCallback(static function (string $attr) use (&$createdByNameVal): mixed {
            return match ($attr) {
                'createdById' => null,
                'createdByName' => $createdByNameVal,
                default => null,
            };
        });
        $notif->method('set')->willReturnCallback(static function (string $attr, mixed $val) use (&$notifData, &$createdByNameVal, $notif): Notification {
            if ($attr === 'createdByName') {
                $createdByNameVal = $val;
            } elseif ($attr === 'data' && $val instanceof stdClass) {
                $notifData = $val;
            }

            return $notif;
        });

        $checker->sanitizeNotificationOutput($notif, $viewer, $aclMiddleForbidden);

        $this->assertNull(
            $createdByNameVal,
            'Core183 H2: createdById===null branch must strip createdByName when User.middleName is forbidden.'
        );
        $this->assertFalse(
            property_exists($notifData, 'entityName'),
            'Core183 H2: Contact entityName must be stripped when Contact.middleName is forbidden.'
        );
    }

    public function testGetNoteReactorsEnforcesNoteScopeReadAndHidesMissingNoteBehindForbiddenForNonAdmin(): void
    {
        $request = $this->createMock(Request::class);
        $request->method('getRouteParam')->willReturnCallback(
            static fn (string $k): ?string => match ($k) {
                'id' => 'missing-note-1',
                'type' => 'Like',
                default => null,
            }
        );

        // 3a. Note scope READ=false MUST reject before calling EntityProvider::getByClass().
        $epNever = $this->createMock(EntityProvider::class);
        $epNever->expects($this->never())->method('getByClass');

        $aclNoNoteScope = $this->createMock(Acl::class);
        $aclNoNoteScope->method('checkScope')->willReturnCallback(
            static fn (string $scope): bool => $scope === User::ENTITY_TYPE
        );
        $aclNoNoteScope->method('getScopeForbiddenAttributeList')->willReturn([]);
        $aclNoNoteScope->method('checkField')->willReturn(true);

        $actionNoScope = new GetNoteReactors(
            $epNever,
            $this->createMock(SearchParamsFetcher::class),
            $this->createMock(SelectBuilderFactory::class),
            $this->createMock(EntityManager::class),
            $aclNoNoteScope,
            $this->createMock(Metadata::class),
        );

        $threwNoScope = false;
        try {
            $actionNoScope->process($request);
        } catch (Forbidden) {
            $threwNoScope = true;
        }
        $this->assertTrue($threwNoScope, 'Core183 H3: GetNoteReactors must enforce Note scope READ before DB lookup.');

        // 3b. Non-admin requesting missing Note ID must receive Forbidden (NOT 404 NotFound oracle!).
        $epNotFound = $this->createMock(EntityProvider::class);
        $epNotFound->method('getByClass')->with(Note::class, 'missing-note-1')->willThrowException(new NotFound());

        $aclNonAdmin = $this->createMock(Acl::class);
        $aclNonAdmin->method('checkScope')->willReturn(true);
        $aclNonAdmin->method('checkAdmin')->willReturn(false);
        $aclNonAdmin->method('getScopeForbiddenAttributeList')->willReturn([]);
        $aclNonAdmin->method('checkField')->willReturn(true);

        $actionNonAdmin = new GetNoteReactors(
            $epNotFound,
            $this->createMock(SearchParamsFetcher::class),
            $this->createMock(SelectBuilderFactory::class),
            $this->createMock(EntityManager::class),
            $aclNonAdmin,
            $this->createMock(Metadata::class),
        );

        $exNonAdmin = null;
        try {
            $actionNonAdmin->process($request);
        } catch (Forbidden|NotFound $e) {
            $exNonAdmin = $e;
        }
        $this->assertInstanceOf(
            Forbidden::class,
            $exNonAdmin,
            'Core183 H3 / Auditor #2: Non-admin requesting missing Note in GetNoteReactors must receive Forbidden (closing 404-vs-403 oracle).'
        );
    }

    public function testUserAclManagerProviderKeysPortalRequestsByExplicitPortalIdAndDoesNotFallbackWhenExplicitPortalInactive(): void
    {
        $portalA = $this->createMock(Portal::class);
        $portalA->method('getId')->willReturn('portal-a');
        $portalA->method('isActive')->willReturn(true);

        $portalB = $this->createMock(Portal::class);
        $portalB->method('getId')->willReturn('portal-b');
        $portalB->method('isActive')->willReturn(true);

        $appState = $this->createMock(ApplicationState::class);
        $appState->method('isPortal')->willReturn(true);
        $appState->method('getPortal')->willReturn($portalA);
        $appState->method('hasUser')->willReturn(false);

        $portalRel = $this->createMock(RDBRelation::class);
        $portalRel->method('isRelated')->willReturn(true);
        $portalRel->method('where')->willReturnCallback(function (array $where) use ($portalB): RDBRelationSelectBuilder {
            $sb = $this->createMock(RDBRelationSelectBuilder::class);
            $sb->method('order')->willReturnSelf();
            $id = $where['id'] ?? null;
            if ($id === 'portal-inactive') {
                $sb->method('findOne')->willReturn(null);
            } else {
                $sb->method('findOne')->willReturn($portalB);
            }

            return $sb;
        });

        $userRepo = $this->createMock(RDBRepository::class);
        $userRepo->method('getRelation')->willReturn($portalRel);

        $em = $this->createMock(EntityManager::class);
        $em->method('getRDBRepository')->with(User::ENTITY_TYPE)->willReturn($userRepo);

        $aclPortalA = $this->createMock(PortalAclManager::class);
        $aclPortalB = $this->createMock(PortalAclManager::class);

        $container = $this->createMock(PortalAclManagerContainer::class);
        $container->method('get')->willReturnMap([
            [$portalA, $aclPortalA],
            [$portalB, $aclPortalB],
        ]);

        $config = $this->createMock(Config::class);
        $config->method('get')->with('defaultPortalId')->willReturn('portal-b');

        $provider = new UserAclManagerProvider($em, $aclPortalA, $container, $appState, $config);

        // 4a. Inside Portal A request, user pinned to explicit inactive portalId MUST fail closed (NOT fall back to portal-b!).
        $userInactiveExplicit = $this->createMock(User::class);
        $userInactiveExplicit->method('getId')->willReturn('pu-1');
        $userInactiveExplicit->method('hasId')->willReturn(true);
        $userInactiveExplicit->method('isPortal')->willReturn(true);
        $userInactiveExplicit->method('getPortalId')->willReturn('portal-inactive');

        $threwNotAvailable = false;
        try {
            $provider->get($userInactiveExplicit);
        } catch (NotAvailable) {
            $threwNotAvailable = true;
        }
        $this->assertTrue(
            $threwNotAvailable,
            'Core183 M1: Explicit inactive/unassigned $user->getPortalId() must fail closed with NotAvailable (no fallback to defaultPortalId).'
        );

        // 4b. Inside Portal A request, same user ID with portalId=portal-a vs portalId=portal-b MUST NOT collide in cache!
        $userOnA = $this->createMock(User::class);
        $userOnA->method('getId')->willReturn('pu-multi');
        $userOnA->method('hasId')->willReturn(true);
        $userOnA->method('isPortal')->willReturn(true);
        $userOnA->method('getPortalId')->willReturn('portal-a');

        $userOnB = $this->createMock(User::class);
        $userOnB->method('getId')->willReturn('pu-multi');
        $userOnB->method('hasId')->willReturn(true);
        $userOnB->method('isPortal')->willReturn(true);
        $userOnB->method('getPortalId')->willReturn('portal-b');

        $this->assertSame($aclPortalA, $provider->get($userOnA));
        $this->assertSame(
            $aclPortalB,
            $provider->get($userOnB),
            'Core183 M1: Cache key in Portal request must include explicit $user->getPortalId() to avoid multi-portal cache collision.'
        );
    }

    public function testNoteMentionHookProcessorUsesFetchedDataAndCaseInsensitiveDedup(): void
    {
        $editor = $this->createMock(User::class);
        $editor->method('getId')->willReturn('u-editor');

        $alice = $this->createMock(User::class);
        (new ReflectionProperty(BaseEntity::class, 'entityType'))->setValue($alice, User::ENTITY_TYPE);
        $alice->method('getId')->willReturn('u-alice');
        $alice->method('getUserName')->willReturn('alice');
        $alice->method('getName')->willReturn('Alice');
        $alice->method('isPortal')->willReturn(false);
        $alice->method('isSystem')->willReturn(false);
        $alice->method('isApi')->willReturn(false);

        $bob = $this->createMock(User::class);
        (new ReflectionProperty(BaseEntity::class, 'entityType'))->setValue($bob, User::ENTITY_TYPE);
        $bob->method('getId')->willReturn('u-bob');
        $bob->method('getUserName')->willReturn('bob');
        $bob->method('getName')->willReturn('Bob');
        $bob->method('isPortal')->willReturn(false);
        $bob->method('isSystem')->willReturn(false);
        $bob->method('isApi')->willReturn(false);

        $userRepo = $this->createMock(RDBRepository::class);
        $userRepo->method('where')->willReturnCallback(function (array $w) use ($alice, $bob): RDBSelectBuilder {
            $sb = $this->createMock(RDBSelectBuilder::class);
            $uname = strtolower((string) ($w['userName'] ?? ''));
            $sb->method('findOne')->willReturn(match ($uname) {
                'alice' => $alice,
                'bob' => $bob,
                default => null,
            });

            return $sb;
        });

        $em = $this->createMock(EntityManager::class);
        $em->method('getRDBRepositoryByClass')->with(User::class)->willReturn($userRepo);

        $acl = $this->createMock(Acl::class);
        $acl->method('getScopeForbiddenAttributeList')->willReturn([]);
        $acl->method('checkField')->willReturn(true);
        $acl->method('checkUserPermission')->willReturn(true);
        $acl->method('tryCheck')->willReturn(true);

        $accessChecker = $this->createMock(NotificationAccessChecker::class);
        $accessChecker->method('checkNote')->willReturn(true);

        // 5a. Auditor #5: Caller forging incoming $note->data->mentions = {'@bob': fake} on edit
        // when fetched DB data had NO @bob MUST NOT trust incoming mentions -> must look up real @bob and notify!
        $notifiedIds = [];
        $notifSvc = $this->createMock(NotificationService::class);
        $notifSvc->method('notifyAboutMentionInPost')->willReturnCallback(
            static function (string $userId) use (&$notifiedIds): void {
                $notifiedIds[] = $userId;
            }
        );

        $forgedIncomingData = (object) [
            'mentions' => (object) [
                '@bob' => (object) ['id' => 'forged', 'name' => 'Forged', 'userName' => 'bob', '_scope' => 'User'],
            ],
        ];
        $fetchedDbData = (object) [];

        $editedNote = $this->createMock(Note::class);
        $editedNote->method('getType')->willReturn(Note::TYPE_POST);
        $editedNote->method('isNew')->willReturn(false);
        $editedNote->method('getPost')->willReturn('Ping @bob and @alice and @Alice');
        $editedNote->method('getData')->willReturnCallback(static function () use (&$forgedIncomingData): stdClass {
            return $forgedIncomingData;
        });
        $editedNote->method('getFetched')->with('data')->willReturn($fetchedDbData);
        $editedNote->method('setData')->willReturnCallback(static function (stdClass $d) use (&$forgedIncomingData, $editedNote): Note {
            $forgedIncomingData = $d;

            return $editedNote;
        });

        $processor = new NoteMentionHookProcessor($notifSvc, $em, $editor, $acl, $accessChecker);
        $processor->beforeSave($editedNote);

        $this->assertSame(
            ['u-bob', 'u-alice'],
            $notifiedIds,
            'Auditor #5 & Core183 M2: Must ignore forged incoming data.mentions (notifying real @bob) and deduplicate @alice/@Alice case-insensitively.'
        );
        $this->assertSame('u-bob', $forgedIncomingData->mentions->{'@bob'}->id ?? null);
    }

    public function testFollowerRecordServiceEnforcesScopeAndCustomCheckerAntiOracleOnBooleanAclScopes(): void
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('u-1');
        $user->method('isPortal')->willReturn(false);
        $user->method('isEffectiveAdmin')->willReturn(false);

        $repo = $this->createMock(RDBRepository::class);
        $repo->method('getById')->with('missing-1')->willReturn(null);

        $em = $this->createMock(EntityManager::class);
        $em->method('hasRepository')->with('CustomBoolean')->willReturn(true);
        $em->method('getRepository')->with('CustomBoolean')->willReturn($repo);

        // Boolean-ACL scope WITH a custom AccessChecker -> missing record must throw Forbidden (not 404) for non-admin!
        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')->willReturnCallback(static function (mixed $key): mixed {
            if ($key === ['scopes', 'CustomBoolean', 'stream']) {
                return true;
            }
            if ($key === ['scopes', 'CustomBoolean', 'acl']) {
                return 'boolean';
            }
            if ($key === ['aclDefs', 'CustomBoolean', 'accessCheckerClassName']) {
                return 'Espo\\Classes\\Acl\\CustomBoolean\\AccessChecker';
            }

            return null;
        });

        $acl = $this->createMock(Acl::class);
        $acl->method('tryCheck')->willReturn(true);
        $acl->method('checkScope')->willReturn(true);
        $acl->method('getLevel')->willReturn(Table::LEVEL_NO);

        $svc = new FollowerRecordService(
            $em,
            $user,
            $acl,
            $metadata,
            $this->createMock(StreamService::class),
            $this->createMock(UserAclManagerProvider::class),
            $this->createMock(SystemUser::class),
        );

        $ex = null;
        try {
            $svc->find('CustomBoolean', 'missing-1', SearchParams::create());
        } catch (Forbidden|NotFound $e) {
            $ex = $e;
        }

        $this->assertInstanceOf(
            Forbidden::class,
            $ex,
            'Core183 M3 / Auditor #1: Boolean-ACL scope with custom AccessChecker must hide missing ID behind Forbidden for non-admin.'
        );
    }

    public function testInboxServiceMarkAsIdListPreValidatesAllIdsBeforeAnyDatabaseUpdate(): void
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('u-1');

        $readable = $this->createMock(Email::class);
        $unreadable = $this->createMock(Email::class);

        $emailRepo = $this->createMock(RDBRepository::class);
        $emailRepo->method('getById')->willReturnMap([
            ['em-ok', $readable],
            ['em-secret', $unreadable],
        ]);

        $em = $this->createMock(EntityManager::class);
        $em->method('getRDBRepositoryByClass')->with(Email::class)->willReturn($emailRepo);
        // CRITICAL: Must NEVER execute UPDATE for 'em-ok' when 'em-secret' is forbidden!
        $em->expects($this->never())->method('getQueryExecutor');

        $acl = $this->createMock(AclManager::class);
        $acl->method('checkScope')->with($user, Email::ENTITY_TYPE, Table::ACTION_READ)->willReturn(true);
        $acl->method('checkEntityRead')->willReturnMap([
            [$user, $readable, true],
            [$user, $unreadable, false],
        ]);

        $svc = new InboxService(
            $user,
            $em,
            $acl,
            $this->createMock(Log::class),
            $this->createMock(SelectBuilderFactory::class),
            $this->createMock(Submission::class),
            $this->createMock(GroupFolderApplier::class),
        );

        $threw = false;
        try {
            $svc->markAsReadIdList(['em-ok', 'em-secret']);
        } catch (Forbidden) {
            $threw = true;
        }

        $this->assertTrue(
            $threw,
            'Auditor #4: markAsReadIdList() must reject forbidden batch item BEFORE issuing any UPDATE for earlier readable items.'
        );
    }
}
