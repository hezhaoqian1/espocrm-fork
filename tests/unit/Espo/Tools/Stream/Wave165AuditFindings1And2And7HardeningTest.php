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

namespace tests\unit\Espo\Tools\Stream;

use Espo\Core\Acl;
use Espo\Core\Acl\Table;
use Espo\Core\AclManager;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\InjectableFactory;
use Espo\Core\Select\SearchParams;
use Espo\Core\Select\SelectBuilder as CoreSelectBuilder;
use Espo\Core\Select\SelectBuilderFactory;
use Espo\Core\Select\Where\Item;
use Espo\Core\Select\Where\Item\Type as WhereItemType;
use Espo\Core\Select\Where\Scanner;
use Espo\Core\Utils\Acl\UserAclManagerProvider;
use Espo\Core\Utils\Config;
use Espo\Core\Utils\Metadata;
use Espo\Entities\Attachment;
use Espo\Entities\Email;
use Espo\Entities\Note;
use Espo\Entities\Team;
use Espo\Entities\User;
use Espo\ORM\Entity;
use Espo\ORM\EntityCollection;
use Espo\ORM\EntityManager;
use Espo\ORM\Query\Select;
use Espo\ORM\Query\SelectBuilder;
use Espo\ORM\Repository\RDBRepository;
use Espo\ORM\Repository\RDBSelectBuilder;
use Espo\Tools\Stream\MassNotePreparator;
use Espo\Tools\Stream\NoteAccessControl;
use Espo\Tools\Stream\RecordService;
use Espo\Tools\Stream\RecordService\Helper as StreamHelper;
use Espo\Tools\Stream\RecordService\NoteHelper;
use Espo\Tools\Stream\RecordService\QueryHelper;
use PHPUnit\Framework\TestCase;

class Wave165AuditFindings1And2And7HardeningTest extends TestCase
{
    /**
     * @param string[] $readableTeamIds
     */
    private function createQueryHelper(
        ?Acl $acl,
        User $user,
        array $readableTeamIds = ['team-a'],
        ?AclManager $aclManager = null,
        ?StreamHelper $helper = null,
        ?Metadata $metadata = null,
    ): QueryHelper {
        $readableTeams = [];
        foreach ($readableTeamIds as $tid) {
            $e = $this->createMock(Entity::class);
            $e->method('getId')->willReturn($tid);
            $readableTeams[$tid] = $e;
        }

        $repo = $this->createMock(RDBRepository::class);
        $repo->method('clone')->willReturnCallback(function (Select $q) use ($readableTeams): RDBSelectBuilder {
            $sb = $this->createMock(RDBSelectBuilder::class);
            $where = $q->getRaw()['whereClause'] ?? [];
            $requested = $where['id'] ?? null;
            $matched = [];

            if (is_array($requested)) {
                foreach ($requested as $id) {
                    if (is_string($id) && isset($readableTeams[$id])) {
                        $matched[] = $readableTeams[$id];
                    }
                }
            } elseif (is_string($requested) && isset($readableTeams[$requested])) {
                $matched[] = $readableTeams[$requested];
            }

            $sb->method('find')->willReturn(new EntityCollection($matched));

            return $sb;
        });

        $em = $this->createMock(EntityManager::class);
        $em->method('hasRepository')->willReturn(true);
        $em->method('getRepository')->willReturn($repo);
        $em->method('getRDBRepository')->willReturn($repo);

        $sbf = $this->createMock(SelectBuilderFactory::class);
        $sbf->method('create')->willReturnCallback(function (): CoreSelectBuilder {
            $csb = $this->createMock(CoreSelectBuilder::class);
            $from = Note::ENTITY_TYPE;
            $csb->method('from')->willReturnCallback(static function (string $e) use (&$from, $csb): CoreSelectBuilder {
                $from = $e;

                return $csb;
            });
            $csb->method('forUser')->willReturnSelf();
            $csb->method('withAccessControlFilter')->willReturnSelf();
            $csb->method('withSearchParams')->willReturnSelf();
            $csb->method('withComplexExpressionsForbidden')->willReturnSelf();
            $csb->method('withWherePermissionCheck')->willReturnSelf();
            $csb->method('buildQueryBuilder')->willReturnCallback(static function () use (&$from): SelectBuilder {
                return SelectBuilder::create()->from($from);
            });

            return $csb;
        });

        $qh = new QueryHelper(
            $em,
            $sbf,
            $aclManager ?? $this->createMock(AclManager::class),
            $helper ?? $this->createMock(StreamHelper::class),
            new Scanner($em),
        );

        if ($acl !== null) {
            $qh->setAcl($acl);
        }

        $qh->setUser($user);

        if ($metadata !== null) {
            $qh->setMetadata($metadata);
        }

        $config = $this->createMock(Config::class);
        $config->method('get')->willReturnCallback(static fn (string $k): mixed => $k === 'personNameFormat' ? 'firstLast' : null);
        $qh->setConfig($config);

        return $qh;
    }

    public function testAuditFinding1IsUserFromTeamsEnforcesTeamRecordAclAndRejectsNumericCoercionAndNullAcl(): void
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('u-alice');
        $user->method('isSuperAdmin')->willReturn(false);
        $user->method('isEffectiveAdmin')->willReturn(false);

        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')->willReturn(true);
        $acl->method('checkAdmin')->willReturn(false);
        $acl->method('getLevel')->willReturnCallback(
            static fn (string $s): string => $s === Team::ENTITY_TYPE ? Table::LEVEL_TEAM : Table::LEVEL_ALL
        );
        $acl->method('getScopeForbiddenFieldList')->willReturn([]);
        $acl->method('getScopeForbiddenAttributeList')->willReturn([]);
        $acl->method('getScopeForbiddenLinkList')->willReturn([]);
        $acl->method('checkField')->willReturn(true);

        $qh = $this->createQueryHelper($acl, $user, readableTeamIds: ['team-a']);

        // 1. Unreadable Team B under Team READ=team MUST throw Forbidden (both Note stream & findAttachments).
        $threwNoteTeamB = false;
        try {
            $qh->buildBaseQueryBuilder(SearchParams::create()->withWhere(Item::fromRaw([
                'type' => 'isUserFromTeams',
                'attribute' => 'createdBy',
                'value' => ['team-secret-b'],
            ])));
        } catch (Forbidden) {
            $threwNoteTeamB = true;
        }
        $this->assertTrue($threwNoteTeamB, 'Audit #1: isUserFromTeams(createdBy, [unreadableTeamB]) MUST throw Forbidden under Team READ=team.');

        $threwAttTeamB = false;
        try {
            $qh->applyAttachmentSearchAcl(
                SelectBuilder::create()->from(Attachment::ENTITY_TYPE),
                SelectBuilder::create()->from(Note::ENTITY_TYPE),
                SearchParams::create()->withWhere(Item::fromRaw([
                    'type' => 'isUserFromTeams',
                    'attribute' => 'createdBy',
                    'value' => ['team-secret-b'],
                ]))
            );
        } catch (Forbidden) {
            $threwAttTeamB = true;
        }
        $this->assertTrue($threwAttTeamB, 'Audit #1: findAttachments isUserFromTeams(createdBy, [unreadableTeamB]) MUST throw Forbidden under Team READ=team.');

        // 2. Non-string scalar / empty / null values MUST throw Forbidden (blocks MariaDB VARCHAR-to-numeric coercion).
        foreach ([
            'numeric [0]' => [0],
            'numeric [1]' => [1],
            'scalar int 0' => 0,
            'empty []' => [],
            'null' => null,
            'mixed [team-a, 0]' => ['team-a', 0],
        ] as $label => $badVal) {
            $threwBad = false;
            try {
                $qh->buildBaseQueryBuilder(SearchParams::create()->withWhere(Item::fromRaw([
                    'type' => 'isUserFromTeams',
                    'attribute' => 'createdBy',
                    'value' => $badVal,
                ])));
            } catch (Forbidden) {
                $threwBad = true;
            }
            $this->assertTrue($threwBad, "Audit #1: isUserFromTeams with $label MUST throw Forbidden.");
        }

        // 3. Fail closed when $this->acl is null.
        $qhNoAcl = $this->createQueryHelper(null, $user);
        $threwNoAcl = false;
        try {
            $qhNoAcl->buildBaseQueryBuilder(SearchParams::create()->withWhere(Item::fromRaw([
                'type' => 'isUserFromTeams',
                'attribute' => 'createdBy',
                'value' => ['team-a'],
            ])));
        } catch (Forbidden) {
            $threwNoAcl = true;
        }
        $this->assertTrue($threwNoAcl, 'Audit #1: isUserFromTeams MUST fail closed (Forbidden) when Acl is not injected.');

        // 4. Positive control: readable Team A is allowed.
        $qh->buildBaseQueryBuilder(SearchParams::create()->withWhere(Item::fromRaw([
            'type' => 'isUserFromTeams',
            'attribute' => 'createdBy',
            'value' => ['team-a'],
        ])));
    }

    public function testAuditFinding2FindAttachmentsOrderByCreatedByRejectsWhenRestrictedInsteadOfSilentlyDroppingRows(): void
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('u-alice');
        $user->method('isSuperAdmin')->willReturn(false);
        $user->method('isEffectiveAdmin')->willReturn(false);

        // Case A: User READ=team -> orderBy=createdById (no where!) MUST throw Forbidden instead of adding WHERE filters!
        $aclTeamUser = $this->createMock(Acl::class);
        $aclTeamUser->method('checkScope')->willReturn(true);
        $aclTeamUser->method('checkAdmin')->willReturn(false);
        $aclTeamUser->method('getLevel')->willReturnCallback(
            static fn (string $s): string => $s === User::ENTITY_TYPE ? Table::LEVEL_TEAM : Table::LEVEL_ALL
        );
        $aclTeamUser->method('getScopeForbiddenFieldList')->willReturn([]);
        $aclTeamUser->method('getScopeForbiddenAttributeList')->willReturn([]);
        $aclTeamUser->method('getScopeForbiddenLinkList')->willReturn([]);
        $aclTeamUser->method('checkField')->willReturn(true);

        $qhTeamUser = $this->createQueryHelper($aclTeamUser, $user);

        foreach (['createdById', 'createdBy', 'createdByName'] as $ord) {
            $threw = false;
            try {
                $qhTeamUser->applyAttachmentSearchAcl(
                    SelectBuilder::create()->from(Attachment::ENTITY_TYPE),
                    SelectBuilder::create()->from(Note::ENTITY_TYPE),
                    SearchParams::create()->withOrderBy($ord)
                );
            } catch (Forbidden) {
                $threw = true;
            }
            $this->assertTrue($threw, "Audit #2: findAttachments orderBy=$ord under User READ=team MUST throw Forbidden instead of silently mutating WHERE.");
        }

        // Case B: User READ=all, Email.from FORBIDDEN -> orderBy=createdById MUST throw Forbidden instead of excluding Email notes!
        $aclNoEmailFrom = $this->createMock(Acl::class);
        $aclNoEmailFrom->method('checkScope')->willReturn(true);
        $aclNoEmailFrom->method('checkAdmin')->willReturn(false);
        $aclNoEmailFrom->method('getLevel')->willReturn(Table::LEVEL_ALL);
        $aclNoEmailFrom->method('getScopeForbiddenFieldList')->willReturnCallback(
            static fn (string $s): array => $s === Email::ENTITY_TYPE ? ['from'] : []
        );
        $aclNoEmailFrom->method('getScopeForbiddenAttributeList')->willReturn([]);
        $aclNoEmailFrom->method('getScopeForbiddenLinkList')->willReturn([]);
        $aclNoEmailFrom->method('checkField')->willReturnCallback(
            static fn (string $s, string $f): bool => !($s === Email::ENTITY_TYPE && $f === 'from')
        );

        $qhNoEmailFrom = $this->createQueryHelper($aclNoEmailFrom, $user);
        $threwNoFrom = false;
        try {
            $qhNoEmailFrom->applyAttachmentSearchAcl(
                SelectBuilder::create()->from(Attachment::ENTITY_TYPE),
                SelectBuilder::create()->from(Note::ENTITY_TYPE),
                SearchParams::create()->withOrderBy('createdById')
            );
        } catch (Forbidden) {
            $threwNoFrom = true;
        }
        $this->assertTrue($threwNoFrom, 'Audit #2: findAttachments orderBy=createdById when Email.from is forbidden MUST throw Forbidden instead of silently excluding Email notes.');

        // Case C (Positive control): SuperAdmin with User READ=all + readable Email.from -> orderBy=createdById succeeds with ZERO WHERE mutation!
        $superAdmin = $this->createMock(User::class);
        $superAdmin->method('getId')->willReturn('1');
        $superAdmin->method('isSuperAdmin')->willReturn(true);
        $superAdmin->method('isEffectiveAdmin')->willReturn(true);

        $aclAll = $this->createMock(Acl::class);
        $aclAll->method('checkScope')->willReturn(true);
        $aclAll->method('checkAdmin')->willReturn(true);
        $aclAll->method('getLevel')->willReturn(Table::LEVEL_ALL);
        $aclAll->method('getScopeForbiddenFieldList')->willReturn([]);
        $aclAll->method('getScopeForbiddenAttributeList')->willReturn([]);
        $aclAll->method('getScopeForbiddenLinkList')->willReturn([]);
        $aclAll->method('checkField')->willReturn(true);

        $qhAll = $this->createQueryHelper($aclAll, $superAdmin);
        $attBuilder = SelectBuilder::create()->from(Attachment::ENTITY_TYPE);
        $noteBuilder = SelectBuilder::create()->from(Note::ENTITY_TYPE);
        $qhAll->applyAttachmentSearchAcl($attBuilder, $noteBuilder, SearchParams::create()->withOrderBy('createdById'));
        $this->assertSame([], $attBuilder->build()->getRaw()['whereClause'] ?? [], 'Audit #2 positive control: unrestricted orderBy=createdById must NOT mutate attachment WHERE.');
        $this->assertSame([], $noteBuilder->build()->getRaw()['whereClause'] ?? [], 'Audit #2 positive control: unrestricted orderBy=createdById must NOT mutate note WHERE.');
    }

    public function testAuditFinding7SuperParentGuardDropsRelatedIdNullExemptionAndLiveRelatedRecordGuardEnforcesAcl(): void
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('u-alice');
        $user->method('isPortal')->willReturn(false);
        $user->method('getTeamIdList')->willReturn(['team-a']);

        $meta = $this->createMock(Metadata::class);
        $meta->method('get')->willReturnCallback(static function (mixed $key): mixed {
            if ($key === 'scopes') {
                return [
                    'Account' => ['entity' => true, 'object' => true],
                    'Case' => ['entity' => true, 'object' => true],
                    'Opportunity' => ['entity' => true, 'object' => true],
                ];
            }

            return null;
        });

        $aclMgr = $this->createMock(AclManager::class);
        $aclMgr->method('checkScope')->willReturn(true);
        $aclMgr->method('checkReadOnlyTeam')->willReturnCallback(
            static fn (User $u, string $s): bool => $s === 'Case'
        );
        $aclMgr->method('checkReadOnlyOwn')->willReturn(false);
        $aclMgr->method('getLevel')->willReturnCallback(
            static fn (User $u, string $s, string $a): string => $s === 'Case' ? Table::LEVEL_TEAM : Table::LEVEL_ALL
        );

        $helper = new StreamHelper($meta, $aclMgr, $this->createMock(UserAclManagerProvider::class));
        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')->willReturn(true);
        $acl->method('getLevel')->willReturn(Table::LEVEL_ALL);

        $qh = $this->createQueryHelper($acl, $user, aclManager: $aclMgr, helper: $helper, metadata: $meta);

        // 1. buildSuperParentRelatedGuard MUST NOT contain IS_NULL:(relatedId) (which exempted child Case TYPE_POST notes!).
        $spGuard = $qh->buildSuperParentRelatedGuard($user, 'Account', 'acc-1');
        $this->assertNotNull($spGuard);
        $spJson = (string) json_encode($spGuard->getRaw());
        $this->assertStringNotContainsString(
            'IS_NULL:(relatedId)',
            $spJson,
            'Audit #7: buildSuperParentRelatedGuard() must NOT exempt relatedId IS NULL child-entity notes from live parent READ/STREAM ACL.'
        );
        $this->assertStringContainsString(
            'Account',
            $spJson,
            'Audit #7: Direct notes on target Account/acc-1 must remain allowed.'
        );
        $this->assertStringContainsString(
            'Case',
            $spJson,
            'Audit #7: Restricted child Case notes must be checked via live parentId subquery.'
        );

        // 2. Stream\RecordService::applyAccess() MUST constrain restricted non-Email relatedType ('Case')
        // with a live relatedId IN (readable Case subquery) so reassigned/soft-deleted Case notes cannot leak via stale NoteTeam!
        $em = $this->createMock(EntityManager::class);
        $repo = $this->createMock(RDBRepository::class);
        $em->method('hasRepository')->willReturn(true);
        $em->method('getRepository')->willReturn($repo);

        $sbf = $this->createMock(SelectBuilderFactory::class);
        $sbf->method('create')->willReturnCallback(function (): CoreSelectBuilder {
            $csb = $this->createMock(CoreSelectBuilder::class);
            $from = Note::ENTITY_TYPE;
            $csb->method('from')->willReturnCallback(static function (string $e) use (&$from, $csb): CoreSelectBuilder {
                $from = $e;

                return $csb;
            });
            $csb->method('forUser')->willReturnSelf();
            $csb->method('withAccessControlFilter')->willReturnSelf();
            $csb->method('buildQueryBuilder')->willReturnCallback(static function () use (&$from): SelectBuilder {
                return SelectBuilder::create()->from($from);
            });

            return $csb;
        });

        $recordService = new RecordService(
            $em,
            $user,
            $acl,
            $this->createMock(NoteAccessControl::class),
            $helper,
            $qh,
            $this->createMock(NoteHelper::class),
            $this->createMock(MassNotePreparator::class),
            $sbf,
        );

        $noteBuilder = SelectBuilder::create()->from(Note::ENTITY_TYPE);
        $where = [];
        $ref = new \ReflectionMethod($recordService, 'applyAccess');
        $ref->invokeArgs($recordService, [$noteBuilder, 'acc-1', 'Account', &$where, true]);

        $rawWhereJson = (string) json_encode($noteBuilder->build()->getRaw()['whereClause'] ?? []);
        $this->assertStringContainsString(
            'relatedId=s',
            $rawWhereJson,
            'Audit #7: Stream\RecordService::applyAccess() must enforce live relatedId IN (readable Case subquery) for restricted non-Email relatedType.'
        );
    }

    public function testAuditFinding7PortalAccessEnforcesLiveEmailSubqueryAndSkipsEmptyNotAllList(): void
    {
        $portalUser = $this->createMock(User::class);
        $portalUser->method('getId')->willReturn('u-portal');
        $portalUser->method('isPortal')->willReturn(true);

        $em = $this->createMock(EntityManager::class);
        $repo = $this->createMock(RDBRepository::class);
        $em->method('hasRepository')->willReturn(true);
        $em->method('getRepository')->willReturn($repo);

        $sbf = $this->createMock(SelectBuilderFactory::class);
        $sbf->method('create')->willReturnCallback(function (): CoreSelectBuilder {
            $csb = $this->createMock(CoreSelectBuilder::class);
            $from = Note::ENTITY_TYPE;
            $csb->method('from')->willReturnCallback(static function (string $e) use (&$from, $csb): CoreSelectBuilder {
                $from = $e;

                return $csb;
            });
            $csb->method('forUser')->willReturnSelf();
            $csb->method('withAccessControlFilter')->willReturnSelf();
            $csb->method('buildQueryBuilder')->willReturnCallback(static function () use (&$from): SelectBuilder {
                return SelectBuilder::create()->from($from);
            });

            return $csb;
        });

        $acl = $this->createMock(Acl::class);
        $acl->method('check')->willReturn(true);
        $acl->method('checkScope')->willReturn(true);
        $acl->method('getLevel')->willReturn(Table::LEVEL_OWN);

        $helperRestricted = $this->createMock(StreamHelper::class);
        $helperRestricted->method('getNotAllEntityTypeList')->willReturn([Email::ENTITY_TYPE]);

        $qh = $this->createQueryHelper($acl, $portalUser, helper: $helperRestricted);

        $recordService = new RecordService(
            $em,
            $portalUser,
            $acl,
            $this->createMock(NoteAccessControl::class),
            $helperRestricted,
            $qh,
            $this->createMock(NoteHelper::class),
            $this->createMock(MassNotePreparator::class),
            $sbf,
        );

        $builder = SelectBuilder::create()->from(Note::ENTITY_TYPE);
        $where = [];
        $ref = new \ReflectionMethod($recordService, 'applyPortalAccess');
        $ref->invokeArgs($recordService, [$builder, &$where]);

        $whereJson = (string) json_encode($where);
        $this->assertStringContainsString(
            'relatedId=s',
            $whereJson,
            'Audit #7: Portal applyPortalAccess() must intersect NoteUser with live readable Email relatedId subquery.'
        );

        // Empty $notAllEntityTypeList must NOT emit relatedType!= []!
        $helperAll = $this->createMock(StreamHelper::class);
        $helperAll->method('getNotAllEntityTypeList')->willReturn([]);
        $recordServiceAll = new RecordService(
            $em,
            $portalUser,
            $acl,
            $this->createMock(NoteAccessControl::class),
            $helperAll,
            $qh,
            $this->createMock(NoteHelper::class),
            $this->createMock(MassNotePreparator::class),
            $sbf,
        );

        $builderAll = SelectBuilder::create()->from(Note::ENTITY_TYPE);
        $whereAll = [];
        $ref->invokeArgs($recordServiceAll, [$builderAll, &$whereAll]);
        $this->assertStringNotContainsString(
            '"relatedType!="',
            (string) json_encode($whereAll),
            'Audit #7: Empty $notAllEntityTypeList must NOT emit relatedType!= [].'
        );
    }
}
