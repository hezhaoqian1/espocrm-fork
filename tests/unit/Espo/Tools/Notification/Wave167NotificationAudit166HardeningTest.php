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

namespace tests\unit\Espo\Tools\Notification;

use Espo\Core\Acl;
use Espo\Core\Acl\Permission;
use Espo\Core\Acl\Table;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Field\LinkParent;
use Espo\Core\Select\SearchParams;
use Espo\Core\Select\SelectBuilder as CoreSelectBuilder;
use Espo\Core\Select\SelectBuilderFactory;
use Espo\Core\Utils\Config;
use Espo\Core\Utils\Metadata;
use Espo\Entities\Email;
use Espo\Entities\Note;
use Espo\Entities\Notification;
use Espo\Entities\Preferences;
use Espo\Entities\Team;
use Espo\Entities\User;
use Espo\ORM\Entity;
use Espo\ORM\EntityCollection;
use Espo\ORM\EntityManager;
use Espo\ORM\Query\Select;
use Espo\ORM\Query\SelectBuilder;
use Espo\ORM\Repository\RDBRepository;
use Espo\ORM\Repository\RDBSelectBuilder;
use Espo\Tools\Notification\RecordService;
use Espo\Tools\Stream\NoteAccessControl;
use Espo\Tools\User\PreferencesProvider;
use PHPUnit\Framework\TestCase;

class Wave167NotificationAudit166HardeningTest extends TestCase
{
    /**
     * @param array<string, mixed> $attrs
     */
    private function makeNotification(string $id, string $type, array $attrs = []): Notification
    {
        $n = $this->getMockBuilder(Notification::class)
            ->setConstructorArgs([
                Notification::ENTITY_TYPE,
                [
                    'attributes' => [
                        'id' => ['type' => Entity::ID],
                        'number' => ['type' => Entity::INT],
                        'type' => ['type' => Entity::VARCHAR],
                        'groupType' => ['type' => Entity::VARCHAR],
                        'groupedUnreadCount' => ['type' => Entity::INT],
                        'read' => ['type' => Entity::BOOL],
                        'userId' => ['type' => Entity::FOREIGN_ID],
                        'relatedType' => ['type' => Entity::VARCHAR],
                        'relatedId' => ['type' => Entity::FOREIGN_ID],
                        'relatedParentType' => ['type' => Entity::VARCHAR],
                        'relatedParentId' => ['type' => Entity::FOREIGN_ID],
                        'data' => ['type' => Entity::JSON_OBJECT],
                        'message' => ['type' => Entity::TEXT],
                        'createdById' => ['type' => Entity::FOREIGN_ID],
                        'deleted' => ['type' => Entity::BOOL],
                    ],
                ],
            ])
            ->onlyMethods(['getRelated', 'getRelatedParent', 'getCreatedBy'])
            ->getMock();

        $n->set(array_merge([
            'id' => $id,
            'number' => 10,
            'type' => $type,
            'userId' => 'u-viewer',
            'read' => false,
            'data' => (object) [],
        ], $attrs));
        $n->setAsFetched();

        $relType = $attrs['relatedType'] ?? null;
        $relId = $attrs['relatedId'] ?? null;
        $n->method('getRelated')->willReturn(
            is_string($relType) && is_string($relId) ? LinkParent::create($relType, $relId) : null
        );
        $relPType = $attrs['relatedParentType'] ?? null;
        $relPId = $attrs['relatedParentId'] ?? null;
        $n->method('getRelatedParent')->willReturn(
            is_string($relPType) && is_string($relPId) ? LinkParent::create($relPType, $relPId) : null
        );

        return $n;
    }

    private function dumpQueryRaw(mixed $value): mixed
    {
        if ($value instanceof Select) {
            return $this->dumpQueryRaw($value->getRaw());
        }

        if (is_array($value)) {
            $out = [];
            foreach ($value as $k => $v) {
                $out[$k] = $this->dumpQueryRaw($v);
            }

            return $out;
        }

        return $value;
    }

    private function createSelectBuilderFactoryStub(): SelectBuilderFactory
    {
        $sbf = $this->createMock(SelectBuilderFactory::class);
        $sbf->method('create')->willReturnCallback(function (): CoreSelectBuilder {
            $csb = $this->createMock(CoreSelectBuilder::class);
            $from = Notification::ENTITY_TYPE;
            $csb->method('from')->willReturnCallback(static function (string $e) use (&$from, $csb): CoreSelectBuilder {
                $from = $e;

                return $csb;
            });
            $csb->method('forUser')->willReturnSelf();
            $csb->method('withAccessControlFilter')->willReturnSelf();
            $csb->method('withSearchParams')->willReturnSelf();
            $csb->method('withComplexExpressionsForbidden')->willReturnSelf();
            $csb->method('buildQueryBuilder')->willReturnCallback(static function () use (&$from): SelectBuilder {
                return SelectBuilder::create()->from($from);
            });

            return $csb;
        });

        return $sbf;
    }

    public function testDefect1NoteGroupEnforcesParentActionStreamExistenceAndParentlessTargetAcl(): void
    {
        $regularUser = $this->createMock(User::class);
        $regularUser->method('getId')->willReturn('u-reg');
        $regularUser->method('isPortal')->willReturn(false);
        $regularUser->method('isEffectiveAdmin')->willReturn(false);
        $regularUser->method('getTeamIdList')->willReturn(['team-a']);

        $acl = $this->createMock(Acl::class);
        $acl->method('checkAdmin')->willReturn(false);
        $acl->method('checkScope')->willReturnCallback(static function (string $scope, ?string $action = null): bool {
            // Account has READ=all but STREAM=no!
            if ($scope === 'Account' && $action === Table::ACTION_STREAM) {
                return false;
            }

            return true;
        });
        $acl->method('getLevel')->willReturnCallback(static function (string $scope, string $action): string {
            if ($scope === 'Account' && $action === Table::ACTION_STREAM) {
                return Table::LEVEL_NO;
            }

            return Table::LEVEL_ALL;
        });
        $acl->method('getPermissionLevel')->willReturnCallback(
            static fn (string $perm): string => $perm === Permission::PORTAL ? Table::LEVEL_NO : Table::LEVEL_ALL
        );

        $meta = $this->createMock(Metadata::class);
        $meta->method('get')->willReturnCallback(static function (mixed $key): mixed {
            if ($key === 'scopes') {
                return [
                    'Account' => ['entity' => true, 'object' => true, 'stream' => true, 'acl' => true],
                    'Case' => ['entity' => true, 'object' => true, 'stream' => true, 'acl' => true],
                    'Email' => ['entity' => true, 'object' => true, 'acl' => true],
                ];
            }

            return null;
        });

        $rdbRepo = $this->createMock(RDBRepository::class);
        $em = $this->createMock(EntityManager::class);
        $em->method('hasRepository')->willReturn(true);
        $em->method('getRepository')->willReturn($rdbRepo);

        $svc = new RecordService(
            $em,
            $acl,
            $meta,
            $this->createMock(NoteAccessControl::class),
            $this->createSelectBuilderFactoryStub(),
            $this->createMock(Config::class),
            $this->createMock(PreferencesProvider::class),
        );
        $svc->setUser($regularUser);

        $ref = new \ReflectionMethod($svc, 'prepareNoteGroupBuilder');
        /** @var SelectBuilder $builder */
        $builder = $ref->invoke($svc, SearchParams::create(), $regularUser, false, null);
        $json = (string) json_encode($this->dumpQueryRaw($builder->build()));

        // 1. Account (READ=all, STREAM=no) MUST be excluded from Note parent allowlist / ignored for Note.parentType!
        $this->assertStringNotContainsString(
            '"parentType":"Account"',
            $json,
            'Defect #1: prepareNoteGroupBuilder must NOT allow Account Note parent when STREAM=no.'
        );
        $this->assertStringContainsString(
            'Account',
            $json,
            'Defect #1: Account with STREAM=no must be referenced in Note parentType exclusion guard.'
        );
        // 2. Case (READ=all, STREAM=all) MUST enforce live parent existence via Case subquery!
        $this->assertStringContainsString(
            '"from":"Case"',
            $json,
            'Defect #1: prepareNoteGroupBuilder must verify live Case parent existence (deleted=0) inside Note subquery.'
        );
        // 3. Parentless notes MUST be constrained to type=Post + createdById/targetType/NoteTeam/NoteUser!
        $this->assertStringContainsString(
            '"from":"NoteTeam"',
            $json,
            'Defect #1: prepareNoteGroupBuilder must constrain parentless TARGET_TEAMS notes via NoteTeam subquery.'
        );
        $this->assertStringContainsString(
            '"from":"NoteUser"',
            $json,
            'Defect #1: prepareNoteGroupBuilder must constrain parentless TARGET_USERS notes via NoteUser subquery.'
        );
    }

    public function testDefect2EmailGroupEnforcesRelatedParentRecordAclAndRoutesDivergentDataEmailIdToRest(): void
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('u-viewer');
        $user->method('isPortal')->willReturn(false);
        $user->method('isEffectiveAdmin')->willReturn(false);

        $acl = $this->createMock(Acl::class);
        $acl->method('checkAdmin')->willReturn(false);
        $acl->method('checkScope')->willReturn(true);
        $acl->method('getLevel')->willReturnCallback(
            static fn (string $s): string => $s === 'Case' ? Table::LEVEL_OWN : Table::LEVEL_ALL
        );

        $meta = $this->createMock(Metadata::class);
        $meta->method('get')->willReturnCallback(static function (mixed $key): mixed {
            if ($key === 'scopes') {
                return [
                    'Case' => ['entity' => true, 'object' => true, 'acl' => true],
                    'Email' => ['entity' => true, 'object' => true, 'acl' => true],
                ];
            }

            return null;
        });

        $rdbRepo = $this->createMock(RDBRepository::class);
        $em = $this->createMock(EntityManager::class);
        $em->method('hasRepository')->willReturn(true);
        $em->method('getRepository')->willReturn($rdbRepo);

        $svc = new RecordService(
            $em,
            $acl,
            $meta,
            $this->createMock(NoteAccessControl::class),
            $this->createSelectBuilderFactoryStub(),
            $this->createMock(Config::class),
            $this->createMock(PreferencesProvider::class),
        );
        $svc->setUser($user);

        $refEmail = new \ReflectionMethod($svc, 'prepareEmailGroupBuilder');
        /** @var SelectBuilder $emailBuilder */
        $emailBuilder = $refEmail->invoke($svc, SearchParams::create(), $user, false, null);
        $emailJson = (string) json_encode($this->dumpQueryRaw($emailBuilder->build()));

        $this->assertStringContainsString(
            'relatedParentId=s',
            $emailJson,
            'Defect #2: prepareEmailGroupBuilder must enforce record-level relatedParentId IN readable Case subquery.'
        );
        $this->assertStringContainsString(
            '"from":"Case"',
            $emailJson,
            'Defect #2: prepareEmailGroupBuilder must subquery restricted relatedParentType (Case).'
        );
        $this->assertStringContainsString(
            'emailId',
            $emailJson,
            'Defect #2: prepareEmailGroupBuilder must guard against divergent data->emailId.'
        );

        $refRest = new \ReflectionMethod($svc, 'prepareRestBuilder');
        /** @var SelectBuilder $restBuilder */
        $restBuilder = $refRest->invoke($svc, SearchParams::create(), $user, false, null);
        $restJson = (string) json_encode($this->dumpQueryRaw($restBuilder->build()));

        $this->assertStringContainsString(
            'emailId',
            $restJson,
            'Defect #2: prepareRestBuilder must capture divergent data->emailId EmailReceived rows (exact De Morgan complement).'
        );
    }

    public function testDefect3EmailReceivedWithMissingEmailIdsFailsClosedWhenEmailReadNotAll(): void
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('u-viewer');
        $user->method('isPortal')->willReturn(false);

        $nMissingIds = $this->makeNotification('notif-em-empty', Notification::TYPE_EMAIL_RECEIVED, [
            'number' => 50,
            'relatedType' => Email::ENTITY_TYPE,
            'relatedId' => null,
            'data' => (object) ['emailName' => 'Secret Subject', 'fromString' => 'ceo@example.com'],
        ]);

        $notifRepo = $this->createMock(RDBRepository::class);
        $notifRepo->method('clone')->willReturnCallback(function () use ($nMissingIds): RDBSelectBuilder {
            $sb = $this->createMock(RDBSelectBuilder::class);
            $sb->method('find')->willReturn(new EntityCollection([$nMissingIds], Notification::ENTITY_TYPE));

            return $sb;
        });

        $em = $this->createMock(EntityManager::class);
        $em->method('getRDBRepositoryByClass')->willReturn($notifRepo);

        $prefs = $this->createMock(Preferences::class);
        $prefs->method('get')->willReturn(false);
        $prefsProvider = $this->createMock(PreferencesProvider::class);
        $prefsProvider->method('tryGet')->willReturn($prefs);

        $config = $this->createMock(Config::class);
        $config->method('get')->willReturn(false);

        $aclOwn = $this->createMock(Acl::class);
        $aclOwn->method('checkAdmin')->willReturn(false);
        $aclOwn->method('checkScope')->willReturn(true);
        $aclOwn->method('getLevel')->willReturn(Table::LEVEL_OWN);
        $aclOwn->method('getScopeForbiddenFieldList')->willReturn([]);
        $aclOwn->method('getScopeForbiddenAttributeList')->willReturn([]);
        $aclOwn->method('getScopeForbiddenLinkList')->willReturn([]);
        $aclOwn->method('checkField')->willReturn(true);

        $svcOwn = new RecordService(
            $em,
            $aclOwn,
            $this->createMock(Metadata::class),
            $this->createMock(NoteAccessControl::class),
            $this->createSelectBuilderFactoryStub(),
            $config,
            $prefsProvider,
        );
        $svcOwn->setUser($user);

        $col = new EntityCollection([$nMissingIds], Notification::ENTITY_TYPE);
        $prepared = $svcOwn->prepareCollection($col, $user);
        $this->assertCount(
            0,
            $prepared,
            'Defect #3: TYPE_EMAIL_RECEIVED with neither relatedId nor data->emailId MUST be dropped when Email READ=own.'
        );

        $unread = $svcOwn->getNotReadCount($user);
        $this->assertSame(
            0,
            $unread,
            'Defect #3: getNotReadCount() MUST NOT count TYPE_EMAIL_RECEIVED with missing email IDs when Email READ=own.'
        );
    }

    public function testDefect4ResolveUserAclFailsClosedWhenAclManagerNullForDifferentRegularUser(): void
    {
        $admin = $this->createMock(User::class);
        $admin->method('getId')->willReturn('1');
        $admin->method('isPortal')->willReturn(false);

        $otherRegular = $this->createMock(User::class);
        $otherRegular->method('getId')->willReturn('u-restricted');
        $otherRegular->method('isPortal')->willReturn(false);

        $svc = new RecordService(
            $this->createMock(EntityManager::class),
            $this->createMock(Acl::class),
            $this->createMock(Metadata::class),
            $this->createMock(NoteAccessControl::class),
            $this->createSelectBuilderFactoryStub(),
            $this->createMock(Config::class),
            $this->createMock(PreferencesProvider::class),
        );
        $svc->setUser($admin);
        // Deliberately DO NOT call $svc->setAclManager(...)!

        $threw = false;
        try {
            $svc->prepareCollection(new EntityCollection([], Notification::ENTITY_TYPE), $otherRegular);
        } catch (Forbidden) {
            $threw = true;
        }

        $this->assertTrue(
            $threw,
            'Defect #4: Evaluating a different regular user without AclManager MUST fail closed with Forbidden instead of reusing admin $this->acl.'
        );
    }

    public function testDefect5IgnoreAndRestrictedScopeListsIncludeNonObjectRdbEntityScopes(): void
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('u-viewer');
        $user->method('isPortal')->willReturn(false);
        $user->method('isEffectiveAdmin')->willReturn(false);

        $acl = $this->createMock(Acl::class);
        $acl->method('checkAdmin')->willReturn(false);
        $acl->method('checkScope')->willReturnCallback(
            static fn (string $scope): bool => $scope !== Team::ENTITY_TYPE
        );
        $acl->method('getLevel')->willReturnCallback(
            static fn (string $scope): string => match ($scope) {
                Team::ENTITY_TYPE => Table::LEVEL_NO,
                'EmailTemplate' => Table::LEVEL_OWN,
                default => Table::LEVEL_ALL,
            }
        );

        // Both Team and EmailTemplate have entity=true, acl=true, WITHOUT object=true!
        $meta = $this->createMock(Metadata::class);
        $meta->method('get')->willReturnCallback(static function (mixed $key): mixed {
            if ($key === 'scopes') {
                return [
                    Team::ENTITY_TYPE => ['entity' => true, 'acl' => true],
                    'EmailTemplate' => ['entity' => true, 'acl' => true],
                    'Account' => ['entity' => true, 'object' => true, 'stream' => true, 'acl' => true],
                ];
            }

            return null;
        });

        $rdbRepo = $this->createMock(RDBRepository::class);
        $em = $this->createMock(EntityManager::class);
        $em->method('hasRepository')->willReturn(true);
        $em->method('getRepository')->willReturn($rdbRepo);

        $svc = new RecordService(
            $em,
            $acl,
            $meta,
            $this->createMock(NoteAccessControl::class),
            $this->createSelectBuilderFactoryStub(),
            $this->createMock(Config::class),
            $this->createMock(PreferencesProvider::class),
        );
        $svc->setUser($user);

        $refIgnore = new \ReflectionMethod($svc, 'getIgnoreScopeList');
        /** @var string[] $ignored */
        $ignored = $refIgnore->invoke($svc);
        $this->assertContains(
            Team::ENTITY_TYPE,
            $ignored,
            'Defect #5: getIgnoreScopeList() must include non-object RDB scope Team when READ=no.'
        );

        $refRestricted = new \ReflectionMethod($svc, 'getRestrictedRelatedScopes');
        /** @var string[] $restricted */
        $restricted = $refRestricted->invoke($svc);
        $this->assertContains(
            'EmailTemplate',
            $restricted,
            'Defect #5: getRestrictedRelatedScopes() must include non-object RDB scope EmailTemplate when READ=own.'
        );
    }

    public function testDefect6EntityRemovedUsesIncludeDeletedOnRelatedParent(): void
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('u-owner');
        $user->method('isPortal')->willReturn(false);

        $ownDeletedCase = $this->createMock(Entity::class);
        $ownDeletedCase->method('getId')->willReturn('case-own-del');

        $caseRepo = $this->createMock(RDBRepository::class);
        $caseRepo->method('clone')->willReturnCallback(function (Select $q) use ($ownDeletedCase): RDBSelectBuilder {
            $sb = $this->createMock(RDBSelectBuilder::class);
            $raw = $q->getRaw();
            $id = $raw['whereClause']['id'] ?? null;
            $withDel = !empty($raw['withDeleted']);
            $sb->method('findOne')->willReturn($withDel && $id === 'case-own-del' ? $ownDeletedCase : null);

            return $sb;
        });

        $notif = $this->makeNotification('notif-rem-parent', Notification::TYPE_ENTITY_REMOVED, [
            'number' => 77,
            'relatedParentType' => 'Case',
            'relatedParentId' => 'case-own-del',
            'relatedType' => 'Case',
            'relatedId' => 'case-own-del',
        ]);

        $notifRepo = $this->createMock(RDBRepository::class);
        $notifRepo->method('clone')->willReturnCallback(function () use ($notif): RDBSelectBuilder {
            $sb = $this->createMock(RDBSelectBuilder::class);
            $sb->method('find')->willReturn(new EntityCollection([$notif], Notification::ENTITY_TYPE));

            return $sb;
        });

        $em = $this->createMock(EntityManager::class);
        $em->method('hasRepository')->willReturn(true);
        $em->method('getRepository')->willReturn($caseRepo);
        $em->method('getRDBRepositoryByClass')->willReturn($notifRepo);
        // Soft-deleted Case returns null from getEntityById()!
        $em->method('getEntityById')->willReturn(null);

        $acl = $this->createMock(Acl::class);
        $acl->method('checkAdmin')->willReturn(false);
        $acl->method('checkScope')->willReturn(true);
        $acl->method('getLevel')->willReturn(Table::LEVEL_OWN);
        $acl->method('tryCheck')->willReturnCallback(
            static fn (Entity $e): bool => $e->getId() === 'case-own-del'
        );
        $acl->method('getScopeForbiddenFieldList')->willReturn([]);
        $acl->method('getScopeForbiddenAttributeList')->willReturn([]);
        $acl->method('getScopeForbiddenLinkList')->willReturn([]);
        $acl->method('checkField')->willReturn(true);

        $prefs = $this->createMock(Preferences::class);
        $prefs->method('get')->willReturn(false);
        $prefsProvider = $this->createMock(PreferencesProvider::class);
        $prefsProvider->method('tryGet')->willReturn($prefs);

        $config = $this->createMock(Config::class);
        $config->method('get')->willReturn(false);

        $svc = new RecordService(
            $em,
            $acl,
            $this->createMock(Metadata::class),
            $this->createMock(NoteAccessControl::class),
            $this->createSelectBuilderFactoryStub(),
            $config,
            $prefsProvider,
        );
        $svc->setUser($user);

        $prepared = $svc->prepareCollection(new EntityCollection([$notif], Notification::ENTITY_TYPE), $user);
        $this->assertCount(
            1,
            $prepared,
            'Defect #6: TYPE_ENTITY_REMOVED must check soft-deleted relatedParent via withDeleted() instead of silently dropping own notifications.'
        );
        $this->assertSame(
            1,
            $svc->getNotReadCount($user),
            'Defect #6: getNotReadCount() must count own TYPE_ENTITY_REMOVED notification whose relatedParent is soft-deleted.'
        );
    }

    public function testDefect7BeforeNumberRejectsNonDigitMariaDbCoercionStrings(): void
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('u-viewer');
        $user->method('isPortal')->willReturn(false);

        $notifRepo = $this->createMock(RDBRepository::class);
        $notifRepo->method('clone')->willReturnCallback(function (): RDBSelectBuilder {
            $sb = $this->createMock(RDBSelectBuilder::class);
            $sb->method('find')->willReturn(new EntityCollection([], Notification::ENTITY_TYPE));

            return $sb;
        });

        $em = $this->createMock(EntityManager::class);
        $em->method('getRDBRepositoryByClass')->willReturn($notifRepo);

        $prefs = $this->createMock(Preferences::class);
        $prefs->method('get')->willReturn(false);
        $prefsProvider = $this->createMock(PreferencesProvider::class);
        $prefsProvider->method('tryGet')->willReturn($prefs);

        $config = $this->createMock(Config::class);
        $config->method('get')->willReturn(false);

        $svc = new RecordService(
            $em,
            $this->createMock(Acl::class),
            $this->createMock(Metadata::class),
            $this->createMock(NoteAccessControl::class),
            $this->createSelectBuilderFactoryStub(),
            $config,
            $prefsProvider,
        );
        $svc->setUser($user);

        foreach (['abc', '100abc', '-5', ' 42'] as $badCursor) {
            $threw = false;
            try {
                $svc->get($user, SearchParams::create()->withMaxSize(10), beforeNumber: $badCursor);
            } catch (BadRequest) {
                $threw = true;
            }
            $this->assertTrue(
                $threw,
                "Defect #7: Non-digit beforeNumber '$badCursor' MUST throw BadRequest instead of coercing silently in MariaDB BIGINT comparison."
            );
        }
    }
}
