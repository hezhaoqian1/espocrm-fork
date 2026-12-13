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

use Espo\Classes\RecordHooks\Note\AssignmentCheck;
use Espo\Core\Acl;
use Espo\Core\Acl\Permission;
use Espo\Core\Acl\Table;
use Espo\Core\AclManager;
use Espo\Core\Api\Request;
use Espo\Core\ApplicationState;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Exceptions\NotFound;
use Espo\Core\Name\Field;
use Espo\Core\Portal\AclManager as PortalAclManager;
use Espo\Core\Portal\AclManagerContainer as PortalAclManagerContainer;
use Espo\Core\Record\EntityProvider;
use Espo\Core\Record\SearchParamsFetcher;
use Espo\Core\Select\SearchParams;
use Espo\Core\Select\SelectBuilderFactory;
use Espo\Core\Utils\Acl\UserAclManagerProvider;
use Espo\Core\Utils\Config;
use Espo\Core\Utils\Metadata;
use Espo\Core\Utils\SystemUser;
use Espo\Entities\Email;
use Espo\Entities\Note;
use Espo\Entities\Notification;
use Espo\Entities\Portal;
use Espo\Entities\User;
use Espo\ORM\BaseEntity;
use Espo\ORM\Entity;
use Espo\ORM\EntityCollection;
use Espo\ORM\EntityManager;
use Espo\ORM\Repository\RDBRelation;
use Espo\ORM\Repository\RDBRelationSelectBuilder;
use Espo\ORM\Repository\RDBRepository;
use Espo\ORM\Repository\RDBSelectBuilder;
use Espo\Repositories\User as UserRepository;
use Espo\Tools\Notification\AccessChecker as NotificationAccessChecker;
use Espo\Tools\Notification\NoteMentionHookProcessor;
use Espo\Tools\Notification\Service as NotificationService;
use Espo\Tools\Stream\Api\DeleteNotePin;
use Espo\Tools\Stream\Api\GetNoteReactors;
use Espo\Tools\Stream\Api\PostNotePin;
use Espo\Tools\Stream\FollowerRecordService;
use Espo\Tools\Stream\Service as StreamService;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use stdClass;

/**
 * Wave #183: Closure of QA [15:39] H3/H4/H5/M2 and Strict Auditor cbc031f7 #2/#3/#4/#6/#7.
 */
class Wave183AuditFixesTest extends TestCase
{
    private function makeTypedUserMock(
        string $id,
        string $userName = 'u',
        string $name = 'User',
        bool $isPortal = false,
        ?string $portalId = null,
    ): User {
        $u = $this->createMock(User::class);
        (new ReflectionProperty(BaseEntity::class, 'entityType'))->setValue($u, User::ENTITY_TYPE);
        $u->method('hasId')->willReturn(true);
        $u->method('getId')->willReturn($id);
        $u->method('getUserName')->willReturn($userName);
        $u->method('getName')->willReturn($name);
        $u->method('isPortal')->willReturn($isPortal);
        $u->method('isSystem')->willReturn(false);
        $u->method('isApi')->willReturn(false);
        $u->method('getPortalId')->willReturn($portalId);
        $u->method('getScopes')->willReturn(null);

        return $u;
    }

    /**
     * QA [15:39] H3 + M2:
     * Inside a Portal request (where container AclManager is PortalAclManager), UserAclManagerProvider::get($crmUser)
     * MUST return the unwrapped CRM InternalAclManager so Notification\AccessChecker does NOT drop Portal->CRM @mentions.
     * And for multi-portal users, get($portalUser) must cache per portalId and prefer $user->getPortalId().
     */
    public function testUserAclManagerProviderUnwrapsInternalAclManagerInPortalContextAndKeysMultiPortalCache(): void
    {
        $internalAclManager = $this->createMock(AclManager::class);
        $portalAclManager = $this->getMockBuilder(PortalAclManager::class)
            ->disableOriginalConstructor()
            ->onlyMethods([])
            ->getMock();
        (new ReflectionProperty(PortalAclManager::class, 'internalAclManager'))
            ->setValue($portalAclManager, $internalAclManager);

        $portal1 = $this->createMock(Portal::class);
        $portal1->method('getId')->willReturn('portal-1');
        $portal1->method('isActive')->willReturn(true);

        $portal2 = $this->createMock(Portal::class);
        $portal2->method('getId')->willReturn('portal-2');
        $portal2->method('isActive')->willReturn(true);

        $portal1Acl = $this->createMock(PortalAclManager::class);
        $portal2Acl = $this->createMock(PortalAclManager::class);

        $appState = $this->createMock(ApplicationState::class);
        $appState->method('isPortal')->willReturn(true);
        $appState->method('getPortal')->willReturn($portal1);
        $appState->method('hasUser')->willReturn(false);

        $portalContainer = $this->createMock(PortalAclManagerContainer::class);
        $portalContainer->method('get')->willReturnMap([
            [$portal1, $portal1Acl],
            [$portal2, $portal2Acl],
        ]);

        $provider = new UserAclManagerProvider(
            $this->createMock(EntityManager::class),
            $portalAclManager,
            $portalContainer,
            $appState,
            $this->createMock(Config::class),
        );

        $crmUser = $this->makeTypedUserMock('crm-staff-1', 'staff', 'CRM Staff', isPortal: false);
        $resolved = $provider->get($crmUser);

        $this->assertSame(
            $internalAclManager,
            $resolved,
            'QA H3: UserAclManagerProvider::get($crmUser) inside a Portal container must return CRM InternalAclManager (not PortalAclManager).'
        );
        $this->assertNotInstanceOf(PortalAclManager::class, $resolved);

        // QA M2: Multi-portal user switching explicit $user->getPortalId() outside Portal HTTP context
        $appStateCrm = $this->createMock(ApplicationState::class);
        $appStateCrm->method('isPortal')->willReturn(false);

        $rel = $this->createMock(RDBRelation::class);
        $rel->method('where')->willReturnCallback(function (array $where) use ($portal1, $portal2): RDBRelationSelectBuilder {
            $sb = $this->createMock(RDBRelationSelectBuilder::class);
            $id = $where['id'] ?? null;
            $sb->method('order')->willReturnSelf();
            $sb->method('findOne')->willReturn($id === 'portal-2' ? $portal2 : $portal1);

            return $sb;
        });
        $userRepo = $this->createMock(RDBRepository::class);
        $userRepo->method('getRelation')->willReturn($rel);
        $emCrm = $this->createMock(EntityManager::class);
        $emCrm->method('getRDBRepository')->with(User::ENTITY_TYPE)->willReturn($userRepo);

        $providerCrm = new UserAclManagerProvider(
            $emCrm,
            $internalAclManager,
            $portalContainer,
            $appStateCrm,
            $this->createMock(Config::class),
        );

        $uP1 = $this->makeTypedUserMock('multi-p-1', 'mp', 'Multi Portal', isPortal: true, portalId: 'portal-1');
        $uP2 = $this->makeTypedUserMock('multi-p-1', 'mp', 'Multi Portal', isPortal: true, portalId: 'portal-2');

        $this->assertSame($portal1Acl, $providerCrm->get($uP1), 'QA M2: Portal user with portalId=portal-1 must resolve portal-1 AclManager.');
        $this->assertSame($portal2Acl, $providerCrm->get($uP2), 'QA M2: Same user ID with portalId=portal-2 must NOT collide in cache and must resolve portal-2 AclManager.');
    }

    /**
     * QA [15:39] H4 & H5:
     * H4: Notification\AccessChecker::sanitizeNotificationOutput() must strip emailName & fromString when Email.read=no
     *     and strip entityName for personName scopes when firstName/lastName is in forbiddenAttributeList.
     * H5: checkEntityRemoved() must enforce entity-level READ ACL on soft-deleted records via withDeleted(),
     *     denying read=own/team users from reading removed notifications for reassigned soft-deleted records.
     */
    public function testNotificationAccessCheckerEnforcesEmailScopeAndPersonNameOnSanitizeAndEntityAclOnRemoved(): void
    {
        $user = $this->makeTypedUserMock('u-1', 'staff', 'Staff');

        // H4: Email.read = no (tryCheck(Email, READ) === false), even if checkField returns true
        $aclH4 = $this->createMock(AclManager::class);
        $aclH4->method('tryCheck')->willReturnCallback(
            static fn (User $u, mixed $subj, ?string $a = null): bool => $subj !== Email::ENTITY_TYPE
        );
        $aclH4->method('checkField')->willReturn(true);
        $aclH4->method('getScopeForbiddenAttributeList')->willReturnCallback(
            static fn (User $u, string $scope): array => $scope === 'Contact' ? ['lastName'] : []
        );

        $metaH4 = $this->createMock(Metadata::class);
        $metaH4->method('get')->willReturnCallback(
            static fn (array|string $p): mixed => $p === ['entityDefs', 'Contact', 'fields', Field::NAME, 'type'] ? 'personName' : null
        );

        $emH4 = $this->createMock(EntityManager::class);
        $checkerH4 = new NotificationAccessChecker($emH4, $metaH4, $this->createMock(UserAclManagerProvider::class));

        $data = (object) [
            'emailName' => 'Confidential Salary Subject',
            'fromString' => 'ceo@example.com',
            'entityType' => 'Contact',
            'entityId' => 'c-1',
            'entityName' => 'Alice SecretLastName',
        ];
        $notif = $this->createMock(Notification::class);
        $notif->method('getData')->willReturn($data);
        $notif->method('get')->willReturnCallback(static fn (string $k): mixed => match ($k) {
            'data' => $data,
            Notification::ATTR_RELATED_TYPE => 'Contact',
            Notification::ATTR_RELATED_ID => 'c-1',
            default => null,
        });
        $updatedData = null;
        $notif->method('set')->willReturnCallback(static function (string $k, mixed $v) use (&$updatedData, $notif): Notification {
            if ($k === 'data') {
                $updatedData = $v;
            }

            return $notif;
        });

        $checkerH4->sanitizeNotificationOutput($notif, $user, $aclH4);
        $finalData = $updatedData ?? $data;
        $this->assertObjectNotHasProperty('emailName', $finalData, 'QA H4: emailName must be stripped when Email scope READ is denied.');
        $this->assertObjectNotHasProperty('fromString', $finalData, 'QA H4: fromString must be stripped when Email scope READ is denied.');
        $this->assertObjectNotHasProperty('entityName', $finalData, 'QA H4: personName entityName must be stripped when lastName is in forbiddenAttributeList.');

        // H5: EntityRemoved notification for a soft-deleted Account reassigned away from user (scope read=own, entity read=false)
        $softDeletedAcc = $this->createMock(Entity::class);
        $aclH5 = $this->createMock(AclManager::class);
        $aclH5->method('tryCheck')->willReturnCallback(
            static function (User $u, mixed $subj, ?string $a = null) use ($softDeletedAcc): bool {
                if ($subj === $softDeletedAcc) {
                    return false;
                }

                return $subj === 'Account';
            }
        );
        $aclH5->method('checkReadAll')->willReturn(false);

        $sbDeleted = $this->createMock(RDBSelectBuilder::class);
        $sbDeleted->method('findOne')->willReturn($softDeletedAcc);
        $accRepo = $this->createMock(RDBRepository::class);
        $accRepo->method('clone')->willReturn($sbDeleted);
        $emH5 = $this->createMock(EntityManager::class);
        $emH5->method('hasRepository')->with('Account')->willReturn(true);
        $emH5->method('getRepository')->with('Account')->willReturn($accRepo);

        $removedNotif = $this->createMock(Notification::class);
        $removedNotif->method('getType')->willReturn(Notification::TYPE_ENTITY_REMOVED);
        $removedNotif->method('getData')->willReturn((object) [
            'entityType' => 'Account',
            'entityId' => 'acc-reassigned',
            'entityName' => 'Reassigned Secret Account',
        ]);
        $removedNotif->method('get')->willReturnCallback(static fn (string $k): mixed => match ($k) {
            Notification::ATTR_RELATED_TYPE => 'Account',
            Notification::ATTR_RELATED_ID => 'acc-reassigned',
            default => null,
        });

        $checkerH5 = new NotificationAccessChecker($emH5, $this->createMock(Metadata::class), $this->createMock(UserAclManagerProvider::class));
        $this->assertFalse(
            $checkerH5->check($user, $removedNotif, $aclH5),
            'QA H5: EntityRemoved notification must enforce entity-level READ ACL on soft-deleted record via withDeleted().'
        );
    }

    /**
     * Auditor cbc031f7 #2:
     * 1. Secondary restricted editor editing an existing Note's typo MUST preserve existing $note->data->mentions
     *    without stripping them or re-notifying previously mentioned users.
     * 2. Target user lacking access to $note MUST NOT be omitted from $mentionData (closing 1-bit target-ACL oracle),
     *    while still NOT receiving notifyAboutMentionInPost().
     */
    public function testNoteMentionHookProcessorPreservesExistingMentionsOnRestrictedEditAndAvoidsTargetAclOracle(): void
    {
        $editor = $this->makeTypedUserMock('u-editor', 'editor', 'Restricted Editor');
        $bob = $this->makeTypedUserMock('u-bob', 'bob', 'Bob Team2');
        $outsider = $this->makeTypedUserMock('u-out', 'outsider', 'Outsider');

        $existingBobMeta = (object) [
            'id' => 'u-bob',
            'name' => 'Bob Team2',
            'userName' => 'bob',
            '_scope' => User::ENTITY_TYPE,
        ];

        // Part A: Restricted editor (User.name forbidden!) edits typo on existing Note containing @bob
        $emNoQuery = $this->createMock(EntityManager::class);
        $emNoQuery->expects($this->never())->method('getRDBRepositoryByClass');

        $aclRestricted = $this->createMock(Acl::class);
        $aclRestricted->method('getScopeForbiddenAttributeList')->willReturn([Field::NAME]);
        $aclRestricted->method('checkField')->willReturn(false);

        $notifSvc = $this->createMock(NotificationService::class);
        $notifSvc->expects($this->never())->method('notifyAboutMentionInPost');

        $storedData = (object) [
            'mentions' => (object) ['@bob' => $existingBobMeta],
        ];
        $existingNote = $this->createMock(Note::class);
        $existingNote->method('getType')->willReturn(Note::TYPE_POST);
        $existingNote->method('isNew')->willReturn(false);
        $existingNote->method('getPost')->willReturn('Review @bob asap');
        $existingNote->method('getData')->willReturnCallback(static function () use (&$storedData): stdClass {
            return $storedData;
        });
        $existingNote->method('getFetched')->with('data')->willReturn($storedData);
        $existingNote->method('setData')->willReturnCallback(static function (stdClass $d) use (&$storedData, $existingNote): Note {
            $storedData = $d;

            return $existingNote;
        });

        $procA = new NoteMentionHookProcessor(
            $notifSvc,
            $emNoQuery,
            $editor,
            $aclRestricted,
            $this->createMock(NotificationAccessChecker::class),
        );
        $procA->beforeSave($existingNote);

        $this->assertObjectHasProperty(
            'mentions',
            $storedData,
            'Auditor #2a: Editing existing Note as restricted user must NOT wipe previously persisted note.data.mentions.'
        );
        $this->assertObjectHasProperty('@bob', $storedData->mentions);

        // Part B: Author who CAN read & mention @outsider posts @outsider on record outsider cannot view ->
        // mentionData preserves @outsider (no target-ACL oracle), while notifyAboutMentionInPost is NOT called!
        $userRepoB = $this->createMock(RDBRepository::class);
        $userRepoB->method('where')->willReturnCallback(function () use ($outsider): RDBSelectBuilder {
            $sb = $this->createMock(RDBSelectBuilder::class);
            $sb->method('findOne')->willReturn($outsider);

            return $sb;
        });
        $emB = $this->createMock(EntityManager::class);
        $emB->method('getRDBRepositoryByClass')->with(User::class)->willReturn($userRepoB);

        $aclAuthor = $this->createMock(Acl::class);
        $aclAuthor->method('getScopeForbiddenAttributeList')->willReturn([]);
        $aclAuthor->method('checkField')->willReturn(true);
        $aclAuthor->method('checkUserPermission')->willReturn(true);
        $aclAuthor->method('tryCheck')->willReturn(true);

        $accessDenied = $this->createMock(NotificationAccessChecker::class);
        $accessDenied->method('checkNote')->willReturn(false);

        $notifSvcB = $this->createMock(NotificationService::class);
        $notifSvcB->expects($this->never())->method('notifyAboutMentionInPost');

        $newData = new stdClass();
        $newNote = $this->createMock(Note::class);
        $newNote->method('getType')->willReturn(Note::TYPE_POST);
        $newNote->method('isNew')->willReturn(true);
        $newNote->method('getPost')->willReturn('Ping @outsider');
        $newNote->method('getData')->willReturnCallback(static function () use (&$newData): stdClass {
            return $newData;
        });
        $newNote->method('setData')->willReturnCallback(static function (stdClass $d) use (&$newData, $newNote): Note {
            $newData = $d;

            return $newNote;
        });

        (new NoteMentionHookProcessor($notifSvcB, $emB, $editor, $aclAuthor, $accessDenied))->beforeSave($newNote);
        $this->assertObjectHasProperty(
            'mentions',
            $newData,
            'Auditor #2b: Readable/mentionable user without note access must still render mention metadata (no target-ACL 1-bit oracle) while suppressing notification.'
        );
        $this->assertObjectHasProperty('@outsider', $newData->mentions);
    }

    /**
     * Auditor cbc031f7 #3:
     * GetNoteReactors must enforce config availableReactions and Note.post/reactionCounts field ACL
     * BEFORE calling entityProvider->getByClass(Note::class, $id) (closing 404/403 and TYPE_POST oracles).
     */
    public function testGetNoteReactorsChecksAvailableReactionsAndNoteFieldAclBeforeLoadingNote(): void
    {
        $entityProvider = $this->createMock(EntityProvider::class);
        $entityProvider->expects($this->never())->method('getByClass');

        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')->willReturnMap([
            [User::ENTITY_TYPE, Table::ACTION_READ, true],
            [Note::ENTITY_TYPE, Table::ACTION_READ, true],
        ]);
        $acl->method('getScopeForbiddenAttributeList')->willReturn([]);
        $acl->method('checkField')->willReturnCallback(
            static fn (string $scope, string $field): bool => !($scope === Note::ENTITY_TYPE && $field === 'reactionCounts')
        );

        $config = $this->createMock(Config::class);
        $config->method('get')->with('availableReactions', [])->willReturn(['Like']);

        $action = new GetNoteReactors(
            $entityProvider,
            $this->createMock(SearchParamsFetcher::class),
            $this->createMock(SelectBuilderFactory::class),
            $this->createMock(EntityManager::class),
            $acl,
            $this->createMock(Metadata::class),
        );
        $action->setConfig($config);

        $req = $this->createMock(Request::class);
        $req->method('getRouteParam')->willReturnMap([
            ['id', 'note-probe-1'],
            ['type', 'Like'],
        ]);

        $threw = false;
        try {
            $action->process($req);
        } catch (Forbidden) {
            $threw = true;
        }
        $this->assertTrue($threw, 'Auditor #3: Must throw Forbidden on denied Note.reactionCounts BEFORE loading Note entity.');
    }

    /**
     * Auditor cbc031f7 #4:
     * PostNotePin & DeleteNotePin must return Forbidden (not 404 NotFound) on missing Note IDs for non-admin/Portal users.
     */
    public function testNotePinHidesMissingNoteBehindForbiddenForNonAdmin(): void
    {
        $noteRepo = $this->createMock(RDBRepository::class);
        $noteRepo->method('getById')->with('note-missing')->willReturn(null);

        $em = $this->createMock(EntityManager::class);
        $em->method('getRDBRepositoryByClass')->with(Note::class)->willReturn($noteRepo);

        $nonAdmin = $this->createMock(User::class);
        $nonAdmin->method('isEffectiveAdmin')->willReturn(false);

        $req = $this->createMock(Request::class);
        $req->method('getRouteParam')->with('id')->willReturn('note-missing');

        $postEx = null;
        try {
            (new PostNotePin($this->createMock(Config::class), $em, $this->createMock(Acl::class), $this->createMock(Metadata::class), $nonAdmin))
                ->process($req);
        } catch (Forbidden|NotFound $e) {
            $postEx = $e;
        }
        $this->assertInstanceOf(Forbidden::class, $postEx, 'Auditor #4a: PostNotePin must throw Forbidden (not 404) for non-admin on missing Note ID.');

        $delEx = null;
        try {
            (new DeleteNotePin($em, $this->createMock(Acl::class), $this->createMock(Metadata::class), $nonAdmin))
                ->process($req);
        } catch (Forbidden|NotFound $e) {
            $delEx = $e;
        }
        $this->assertInstanceOf(Forbidden::class, $delEx, 'Auditor #4b: DeleteNotePin must throw Forbidden (not 404) for non-admin on missing Note ID.');
    }

    /**
     * Auditor cbc031f7 #6:
     * AssignmentCheck must reject teamsIds=[''] & portalsIds=[''] with BadRequest,
     * and allow [self, portalUser] under message=no & portal=yes.
     */
    public function testAssignmentCheckRejectsEmptyTeamOrPortalIdsAndAllowsSelfPlusPortalUnderMessageNo(): void
    {
        $caller = $this->makeTypedUserMock('u-self', 'self', 'Self');
        $caller->method('getTeamIdList')->willReturn([]);
        $portalTarget = $this->makeTypedUserMock('u-portal', 'p1', 'Portal 1', isPortal: true);

        $makeCheck = function (string $msgLevel, string $portalLevel, array $users = []) use ($caller): AssignmentCheck {
            $acl = $this->createMock(Acl::class);
            $acl->method('getPermissionLevel')->willReturnCallback(
                static fn (string $perm): string => $perm === Permission::MESSAGE ? $msgLevel : $portalLevel
            );
            $sb = $this->createMock(RDBSelectBuilder::class);
            $sb->method('select')->willReturnSelf();
            $sb->method('where')->willReturnSelf();
            $sb->method('find')->willReturn(new EntityCollection($users));
            $repo = $this->createMock(UserRepository::class);
            $repo->method('select')->willReturn($sb);
            $em = $this->createMock(EntityManager::class);
            $em->method('getRDBRepository')->with(User::ENTITY_TYPE)->willReturn($repo);
            $em->method('getRepository')->with(User::ENTITY_TYPE)->willReturn($repo);

            return new AssignmentCheck($caller, $acl, $em);
        };

        // 6a. teamsIds=[''] -> BadRequest
        $noteTeams = $this->createMock(Note::class);
        $noteTeams->method('getTargetType')->willReturn(Note::TARGET_TEAMS);
        $noteTeams->method('getLinkMultipleIdList')->willReturnCallback(
            static fn (string $l): array => $l === Field::TEAMS ? [''] : []
        );
        $threwTeams = false;
        try {
            $makeCheck(Table::LEVEL_ALL, Table::LEVEL_YES)->process($noteTeams);
        } catch (BadRequest) {
            $threwTeams = true;
        }
        $this->assertTrue($threwTeams, 'Auditor #6a: teamsIds=[\'\'] must throw BadRequest.');

        // 6b. portalsIds=[''] -> BadRequest
        $notePortals = $this->createMock(Note::class);
        $notePortals->method('getTargetType')->willReturn(Note::TARGET_PORTALS);
        $notePortals->method('getLinkMultipleIdList')->willReturnCallback(
            static fn (string $l): array => $l === 'portals' ? [''] : []
        );
        $threwPortals = false;
        try {
            $makeCheck(Table::LEVEL_ALL, Table::LEVEL_YES)->process($notePortals);
        } catch (BadRequest) {
            $threwPortals = true;
        }
        $this->assertTrue($threwPortals, 'Auditor #6b: portalsIds=[\'\'] must throw BadRequest.');

        // 6c. message=no & portal=yes targeting [self, portalUser] -> MUST SUCCEED
        $noteMixed = $this->createMock(Note::class);
        $noteMixed->method('getTargetType')->willReturn(Note::TARGET_USERS);
        $noteMixed->method('getLinkMultipleIdList')->willReturnCallback(
            static fn (string $l): array => $l === 'users' ? ['u-self', 'u-portal'] : []
        );
        $makeCheck(Table::LEVEL_NO, Table::LEVEL_YES, [$caller, $portalTarget])->process($noteMixed);
        $this->addToAssertionCount(1);
    }

    /**
     * Auditor cbc031f7 #7:
     * FollowerRecordService must return 404 NotFound (not 403) for missing records on boolean-ACL stream scopes
     * (where getLevel() returns LEVEL_NO even when checkScope() is true).
     */
    public function testFollowerRecordServicePreserves404ForBooleanAclStreamScopes(): void
    {
        $caller = $this->createMock(User::class);
        $caller->method('getId')->willReturn('u-1');
        $caller->method('isPortal')->willReturn(false);

        $repo = $this->createMock(RDBRepository::class);
        $repo->method('getById')->with('bool-missing')->willReturn(null);

        $em = $this->createMock(EntityManager::class);
        $em->method('hasRepository')->with('CustomBoolStream')->willReturn(true);
        $em->method('getRepository')->with('CustomBoolStream')->willReturn($repo);

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')->willReturnCallback(static fn (array|string $p): mixed => match ($p) {
            ['scopes', 'CustomBoolStream', 'stream'] => true,
            ['scopes', 'CustomBoolStream', 'acl'] => 'boolean',
            default => null,
        });

        $acl = $this->createMock(Acl::class);
        $acl->method('tryCheck')->willReturn(true);
        $acl->method('checkScope')->willReturn(true);
        // Boolean scopes return LEVEL_NO from getLevel()!
        $acl->method('getLevel')->willReturn(Table::LEVEL_NO);

        $svc = new FollowerRecordService(
            $em,
            $caller,
            $acl,
            $metadata,
            $this->createMock(StreamService::class),
            $this->createMock(UserAclManagerProvider::class),
            $this->createMock(SystemUser::class),
        );

        $ex = null;
        try {
            $svc->find('CustomBoolStream', 'bool-missing', SearchParams::create());
        } catch (Forbidden|NotFound $e) {
            $ex = $e;
        }
        $this->assertInstanceOf(
            NotFound::class,
            $ex,
            'Auditor #7: Authorized boolean-ACL stream scope must return 404 NotFound (not 403) for missing ID.'
        );
    }
}
