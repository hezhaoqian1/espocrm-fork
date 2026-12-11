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

use Espo\Classes\Acl\Attachment\AccessChecker as CrmAttachmentAccessChecker;
use Espo\Classes\Acl\Note\AccessChecker as CrmNoteAccessChecker;
use Espo\Classes\AclPortal\Attachment\AccessChecker as PortalAttachmentAccessChecker;
use Espo\Classes\AclPortal\Note\AccessChecker as PortalNoteAccessChecker;
use Espo\Core\Acl;
use Espo\Core\Acl\AccessEntityCREDSChecker;
use Espo\Core\Acl\DefaultAccessChecker;
use Espo\Core\Acl\Permission;
use Espo\Core\Acl\ScopeData;
use Espo\Core\Acl\Table;
use Espo\Core\AclManager;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\FieldProcessing\ListLoadProcessor;
use Espo\Core\Portal\Acl\DefaultAccessChecker as PortalDefaultAccessChecker;
use Espo\Core\Portal\AclManager as PortalAclManager;
use Espo\Tools\Stream\MassNotePreparator;
use Espo\Tools\Stream\RecordService\Helper as StreamRecordHelper;
use Espo\Tools\Stream\RecordService\NoteHelper as StreamNoteHelper;
use Espo\Core\Select\SearchParams;
use Espo\Core\Select\SelectBuilder as CoreSelectBuilder;
use Espo\Core\Select\SelectBuilderFactory;
use Espo\Core\Utils\Config;
use Espo\Core\Utils\Metadata;
use Espo\Entities\Attachment;
use Espo\Entities\Email;
use Espo\Entities\Note;
use Espo\Entities\Notification;
use Espo\Entities\Preferences;
use Espo\Entities\User;
use Espo\Core\ORM\EntityManager;
use Espo\ORM\CollectionFactory;
use Espo\ORM\Defs;
use Espo\ORM\Entity;
use Espo\ORM\EntityCollection;
use Espo\ORM\Query\Delete;
use Espo\ORM\Query\Part\WhereItem;
use Espo\ORM\Query\Select;
use Espo\ORM\Query\SelectBuilder;
use Espo\ORM\Query\Update;
use Espo\ORM\Executor\QueryExecutor;
use Espo\ORM\Repository\RDBRelation;
use Espo\ORM\Repository\RDBRepository;
use Espo\ORM\Repository\RDBSelectBuilder;
use Espo\Tools\Notification\GroupAllService;
use Espo\Tools\Notification\RecordService;
use Espo\Tools\Stream\NoteAccessControl;
use Espo\Tools\Stream\RecordService as StreamRecordService;
use Espo\Tools\Stream\RecordService\QueryHelper;
use Espo\Tools\Stream\Service as StreamService;
use Espo\Tools\User\PreferencesProvider;
use Espo\Core\Acl\Exceptions\NotImplemented as AclNotImplemented;
use Espo\Core\Utils\Acl\UserAclManagerProvider;
use Espo\Core\Select\Where\Scanner as WhereScanner;
use Espo\Tools\Stream\UserRecordService;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

class Wave170Audit167And169HardeningTest extends TestCase
{
    private function dumpQueryRaw(mixed $value): mixed
    {
        if ($value instanceof Select || $value instanceof Update || $value instanceof Delete) {
            return $this->dumpQueryRaw($value->getRaw());
        }

        if ($value instanceof WhereItem) {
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

    /**
     * @param array<string, mixed> $attrs
     */
    private function makeNote(string $id, array $attrs): Note
    {
        $note = $this->getMockBuilder(Note::class)
            ->setConstructorArgs([
                Note::ENTITY_TYPE,
                [
                    'attributes' => [
                        'id' => ['type' => Entity::ID],
                        'type' => ['type' => Entity::VARCHAR],
                        'parentType' => ['type' => Entity::VARCHAR],
                        'parentId' => ['type' => Entity::FOREIGN_ID],
                        'relatedType' => ['type' => Entity::VARCHAR],
                        'relatedId' => ['type' => Entity::FOREIGN_ID],
                        'targetType' => ['type' => Entity::VARCHAR],
                        'isInternal' => ['type' => Entity::BOOL],
                        'isGlobal' => ['type' => Entity::BOOL],
                        'createdById' => ['type' => Entity::FOREIGN_ID],
                        'data' => ['type' => Entity::JSON_OBJECT],
                    ],
                ],
            ])
            ->onlyMethods(['getLinkMultipleIdList'])
            ->getMock();

        $note->set(array_merge([
            'id' => $id,
            'isInternal' => false,
            'isGlobal' => false,
            'data' => (object) [],
        ], $attrs));
        $note->setAsFetched();
        $note->method('getLinkMultipleIdList')->willReturn([]);

        return $note;
    }

    private function makeAttachment(string $id, string $parentType, string $parentId): Attachment
    {
        $att = $this->getMockBuilder(Attachment::class)
            ->setConstructorArgs([
                Attachment::ENTITY_TYPE,
                [
                    'attributes' => [
                        'id' => ['type' => Entity::ID],
                        'parentType' => ['type' => Entity::VARCHAR],
                        'parentId' => ['type' => Entity::FOREIGN_ID],
                        'relatedType' => ['type' => Entity::VARCHAR],
                        'relatedId' => ['type' => Entity::FOREIGN_ID],
                        'field' => ['type' => Entity::VARCHAR],
                        'role' => ['type' => Entity::VARCHAR],
                        'createdById' => ['type' => Entity::FOREIGN_ID],
                    ],
                ],
            ])
            ->onlyMethods(['getParent', 'getRelated'])
            ->getMock();

        $att->set([
            'id' => $id,
            'parentType' => $parentType,
            'parentId' => $parentId,
            'role' => Attachment::ROLE_ATTACHMENT,
            'field' => 'attachments',
            'createdById' => 'u-other',
        ]);
        $att->setAsFetched();
        $att->method('getParent')->willReturn(null);
        $att->method('getRelated')->willReturn(null);

        return $att;
    }

    public function testDefect1EmailBackedNoteStillEnforcesGenericNonEmailRelatedAclAcrossAllFourAccessCheckers(): void
    {
        $crmUser = $this->createMock(User::class);
        $crmUser->method('getId')->willReturn('u-crm');
        $crmUser->method('isEffectiveAdmin')->willReturn(false);
        $crmUser->method('isPortal')->willReturn(false);
        $crmUser->method('isApi')->willReturn(false);

        $portalUser = $this->createMock(User::class);
        $portalUser->method('getId')->willReturn('u-portal');
        $portalUser->method('isEffectiveAdmin')->willReturn(false);
        $portalUser->method('isPortal')->willReturn(true);
        $portalUser->method('getPortalId')->willReturn('portal-1');

        $account = $this->createMock(Entity::class);
        $account->method('getEntityType')->willReturn('Account');
        $account->method('getId')->willReturn('acc-ok');

        $readableEmail = $this->createMock(Entity::class);
        $readableEmail->method('getEntityType')->willReturn(Email::ENTITY_TYPE);
        $readableEmail->method('getId')->willReturn('em-ok');

        $secretOpp = $this->createMock(Entity::class);
        $secretOpp->method('getEntityType')->willReturn('Opportunity');
        $secretOpp->method('getId')->willReturn('opp-secret');

        // Note has BOTH data->emailId pointing to a readable Email AND relatedType='Opportunity' pointing to a FORBIDDEN Opportunity!
        $noteWithForbiddenRelated = $this->makeNote('note-hybrid-1', [
            'type' => Note::TYPE_POST,
            'parentType' => 'Account',
            'parentId' => 'acc-ok',
            'relatedType' => 'Opportunity',
            'relatedId' => 'opp-secret',
            'data' => (object) ['emailId' => 'em-ok'],
        ]);

        // Also test half-populated relatedId without relatedType while data->emailId is readable!
        $noteWithHalfRelated = $this->makeNote('note-hybrid-2', [
            'type' => Note::TYPE_POST,
            'parentType' => 'Account',
            'parentId' => 'acc-ok',
            'relatedType' => null,
            'relatedId' => 'opp-secret',
            'data' => (object) ['emailId' => 'em-ok'],
        ]);

        $att1 = $this->makeAttachment('att-hybrid-1', Note::ENTITY_TYPE, 'note-hybrid-1');
        $att2 = $this->makeAttachment('att-hybrid-2', Note::ENTITY_TYPE, 'note-hybrid-2');

        $rdbRepo = $this->createMock(RDBRepository::class);
        $defs = $this->createMock(Defs::class);
        $defs->method('hasEntity')->willReturn(true);

        $em = $this->createMock(EntityManager::class);
        $em->method('getDefs')->willReturn($defs);
        $em->method('hasRepository')->willReturn(true);
        $em->method('getRepository')->willReturn($rdbRepo);
        $em->method('getEntityById')->willReturnCallback(static fn (string $t, string $id): ?Entity => match ("$t:$id") {
            'Account:acc-ok' => $account,
            'Email:em-ok' => $readableEmail,
            'Opportunity:opp-secret' => $secretOpp,
            'Note:note-hybrid-1' => $noteWithForbiddenRelated,
            'Note:note-hybrid-2' => $noteWithHalfRelated,
            default => null,
        });

        $meta = $this->createMock(Metadata::class);
        $meta->method('get')->willReturnCallback(static function (mixed $key): mixed {
            if (is_array($key) && $key[0] === 'scopes') {
                return ($key[2] ?? '') === 'skipRebuild' ? false : true;
            }

            return null;
        });

        $configureAclMgr = static function ($mgr): void {
            $mgr->method('getScopeForbiddenFieldList')->willReturn([]);
            $mgr->method('getScopeForbiddenAttributeList')->willReturn([]);
            $mgr->method('getScopeForbiddenLinkList')->willReturn([]);
            $mgr->method('checkField')->willReturn(true);
            $mgr->method('getLevel')->willReturn(Table::LEVEL_OWN);
            $mgr->method('tryCheck')->willReturnCallback(static function (User $u, string|Entity $target, ?string $action = null): bool {
                if ($target instanceof Entity) {
                    return $target->getEntityType() !== 'Opportunity';
                }

                return true;
            });
            $mgr->method('checkEntity')->willReturnCallback(static fn (User $u, Entity $e, ?string $a = null): bool => $e->getEntityType() !== 'Opportunity');
            $mgr->method('checkEntityStream')->willReturn(true);
        };

        $crmAclMgr = $this->createMock(AclManager::class);
        $configureAclMgr($crmAclMgr);

        $portalAclMgr = $this->createMock(PortalAclManager::class);
        $configureAclMgr($portalAclMgr);

        $streamSvc = $this->createMock(StreamService::class);
        $streamSvc->method('checkIsEnabled')->willReturn(true);

        $defaultChecker = $this->createMock(DefaultAccessChecker::class);
        $defaultChecker->method('checkEntityRead')->willReturn(true);

        $portalDefaultChecker = $this->createMock(PortalDefaultAccessChecker::class);
        $portalDefaultChecker->method('checkEntityRead')->willReturn(true);

        $config = $this->createMock(Config::class);
        $scopeData = ScopeData::fromRaw(true);

        $crmNoteChecker = new CrmNoteAccessChecker($defaultChecker, $crmAclMgr, $em, $config);
        $portalNoteChecker = new PortalNoteAccessChecker($portalDefaultChecker, $portalAclMgr, $em, $config);
        $crmAttChecker = new CrmAttachmentAccessChecker($defaultChecker, $crmAclMgr, $em, $streamSvc);
        $portalAttChecker = new PortalAttachmentAccessChecker($portalDefaultChecker, $portalAclMgr, $em, $streamSvc);

        $this->assertFalse(
            $crmNoteChecker->checkEntityRead($crmUser, $noteWithForbiddenRelated, $scopeData),
            'Defect 1: Acl\\Note\\AccessChecker must deny email-backed note whose non-Email related Opportunity is unreadable.'
        );
        $this->assertFalse(
            $portalNoteChecker->checkEntityRead($portalUser, $noteWithForbiddenRelated, $scopeData),
            'Defect 1: AclPortal\\Note\\AccessChecker must deny email-backed note whose non-Email related Opportunity is unreadable.'
        );
        $this->assertFalse(
            $crmAttChecker->checkEntityRead($crmUser, $att1, $scopeData),
            'Defect 1: Acl\\Attachment\\AccessChecker must deny attachment on email-backed note whose non-Email related Opportunity is unreadable.'
        );
        $this->assertFalse(
            $portalAttChecker->checkEntityRead($portalUser, $att1, $scopeData),
            'Defect 1: AclPortal\\Attachment\\AccessChecker must deny attachment on email-backed note whose non-Email related Opportunity is unreadable.'
        );

        // Half-populated relatedId without relatedType must ALSO be denied on email-backed notes!
        $this->assertFalse(
            $crmNoteChecker->checkEntityRead($crmUser, $noteWithHalfRelated, $scopeData),
            'Defect 1: Acl\\Note\\AccessChecker must reject half-populated relatedId even when data->emailId is present.'
        );
        $this->assertFalse(
            $portalNoteChecker->checkEntityRead($portalUser, $noteWithHalfRelated, $scopeData),
            'Defect 1: AclPortal\\Note\\AccessChecker must reject half-populated relatedId even when data->emailId is present.'
        );
        $this->assertFalse(
            $crmAttChecker->checkEntityRead($crmUser, $att2, $scopeData),
            'Defect 1: Acl\\Attachment\\AccessChecker must reject half-populated relatedId even when data->emailId is present.'
        );
        $this->assertFalse(
            $portalAttChecker->checkEntityRead($portalUser, $att2, $scopeData),
            'Defect 1: AclPortal\\Attachment\\AccessChecker must reject half-populated relatedId even when data->emailId is present.'
        );
    }

    public function testDefect2StreamRecordServiceFilterAccessibleEmailNotesCoversDataEmailIdBackedNotes(): void
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('u-reg');

        $acl = $this->createMock(Acl::class);
        $acl->method('tryCheck')->willReturn(false);

        $queryHelper = $this->createMock(QueryHelper::class);
        $queryHelper->method('isEmailReadRestricted')->willReturn(true);

        $capturedCandidateQueries = [];

        $noteRepo = $this->createMock(RDBRepository::class);
        $noteRepo->method('clone')->willReturnCallback(function (Select $query) use (&$capturedCandidateQueries): RDBSelectBuilder {
            $capturedCandidateQueries[] = $query;
            $sb = $this->createMock(RDBSelectBuilder::class);
            $sb->method('find')->willReturn(new EntityCollection([], Note::ENTITY_TYPE));

            return $sb;
        });

        $emailRepo = $this->createMock(RDBRepository::class);
        $em = $this->createMock(EntityManager::class);
        $em->method('getRDBRepositoryByClass')->with(Note::class)->willReturn($noteRepo);
        $em->method('getRDBRepository')->with(Email::ENTITY_TYPE)->willReturn($emailRepo);

        $svc = new StreamRecordService(
            $em,
            $user,
            $acl,
            $this->createMock(NoteAccessControl::class),
            $this->createMock(StreamRecordHelper::class),
            $queryHelper,
            $this->createMock(StreamNoteHelper::class),
            $this->createMock(MassNotePreparator::class),
            $this->createSelectBuilderFactoryStub(),
        );

        $noteBuilder = SelectBuilder::create()->from(Note::ENTITY_TYPE);
        $refFilter = new ReflectionMethod($svc, 'filterAccessibleEmailNotesForAttachments');
        $refFilter->invoke($svc, $noteBuilder);

        $noteBuilderJson = (string) json_encode($this->dumpQueryRaw($noteBuilder->build()));
        $this->assertNotEmpty($capturedCandidateQueries, 'Candidate email-note scan query must execute.');
        $candidateJson = (string) json_encode($this->dumpQueryRaw($capturedCandidateQueries[0]));

        $this->assertStringContainsString(
            'emailId',
            $noteBuilderJson,
            'Defect 2: filterAccessibleEmailNotesForAttachments() must guard data->emailId inside $emailOrBranches[0].'
        );
        $this->assertStringContainsString(
            'emailId',
            $candidateJson,
            'Defect 2: filterAccessibleEmailNotesForAttachments() candidate scan must include data->emailId-bearing notes.'
        );

        // Verify canReadLiveEmailNote(): Post note with plain non-emailId data stays readable, while Post note with forbidden data->emailId is denied!
        $refCanRead = new ReflectionMethod($svc, 'canReadLiveEmailNote');

        $plainPostMentioningWord = $this->makeNote('note-plain', [
            'type' => Note::TYPE_POST,
            'relatedType' => null,
            'relatedId' => null,
            'data' => (object) ['comment' => 'please check emailId column'],
        ]);
        $this->assertTrue(
            $refCanRead->invoke($svc, $plainPostMentioningWord, []),
            'Defect 2: Non-email Post note whose data merely contains the word emailId (not data->emailId) must NOT be falsely denied.'
        );

        $postWithForbiddenDataEmailId = $this->makeNote('note-data-em', [
            'type' => Note::TYPE_POST,
            'relatedType' => null,
            'relatedId' => null,
            'data' => (object) ['emailId' => 'em-secret'],
        ]);
        $this->assertFalse(
            $refCanRead->invoke($svc, $postWithForbiddenDataEmailId, []),
            'Defect 2: Post note carrying unreadable/deleted data->emailId must be denied.'
        );
    }

    public function testDefect3PortalAttachmentAccessCheckerDeniesParentlessTargetUsersPostMatchingNoteAcl(): void
    {
        $portalUser = $this->createMock(User::class);
        $portalUser->method('getId')->willReturn('u-portal');
        $portalUser->method('isPortal')->willReturn(true);
        $portalUser->method('getPortalId')->willReturn('portal-1');

        $note = $this->makeNote('note-target-users', [
            'type' => Note::TYPE_POST,
            'parentType' => null,
            'parentId' => null,
            'targetType' => Note::TARGET_USERS,
            'createdById' => 'u-internal-author',
            'isInternal' => false,
        ]);

        $att = $this->makeAttachment('att-target-users', Note::ENTITY_TYPE, 'note-target-users');

        $relation = $this->createMock(RDBRelation::class);
        $relation->method('isRelated')->with($portalUser)->willReturn(true);

        $rdbRepo = $this->createMock(RDBRepository::class);
        $defs = $this->createMock(Defs::class);
        $defs->method('hasEntity')->willReturn(true);

        $em = $this->createMock(EntityManager::class);
        $em->method('getDefs')->willReturn($defs);
        $em->method('hasRepository')->willReturn(true);
        $em->method('getRepository')->willReturn($rdbRepo);
        $em->method('getEntityById')->willReturnCallback(static fn (string $t, string $id): ?Entity => $t === Note::ENTITY_TYPE && $id === 'note-target-users' ? $note : null);
        $em->method('getRelation')->with($note, Note::LINK_USERS)->willReturn($relation);

        $portalAclMgr = $this->createMock(PortalAclManager::class);
        $portalAclMgr->method('getScopeForbiddenFieldList')->willReturn([]);
        $portalAclMgr->method('getScopeForbiddenAttributeList')->willReturn([]);
        $portalAclMgr->method('getScopeForbiddenLinkList')->willReturn([]);
        $portalAclMgr->method('checkField')->willReturn(true);

        $meta = $this->createMock(Metadata::class);
        $meta->method('get')->willReturnCallback(static fn (mixed $k): mixed => is_array($k) && ($k[2] ?? '') === 'skipRebuild' ? false : true);

        $checker = new PortalAttachmentAccessChecker(
            $this->createMock(PortalDefaultAccessChecker::class),
            $portalAclMgr,
            $em,
            $this->createMock(StreamService::class),
        );

        $this->assertFalse(
            $checker->checkEntityRead($portalUser, $att, ScopeData::fromRaw(true)),
            'Defect 3: AclPortal\\Attachment\\AccessChecker must deny parentless TARGET_USERS Post attachments (matching AclPortal\\Note\\AccessChecker).'
        );
    }

    public function testDefect4AndQaHigh2AndHigh3NoteGroupAndRestPartitionCoversPhpOnlyNoteRelatedAndRelatedParentGuards(): void
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('u-reg');
        $user->method('isPortal')->willReturn(false);
        $user->method('isEffectiveAdmin')->willReturn(false);
        $user->method('isApi')->willReturn(false);
        $user->method('getTeamIdList')->willReturn([]);

        $acl = $this->createMock(Acl::class);
        $acl->method('checkAdmin')->willReturn(false);
        $acl->method('checkScope')->willReturn(true);
        $acl->method('getLevel')->willReturnCallback(static fn (string $scope, string $action): string => match ($scope) {
            'CustomPhpOnly' => Table::LEVEL_NO,
            'Case' => Table::LEVEL_OWN,
            default => Table::LEVEL_ALL,
        });
        $acl->method('getPermissionLevel')->willReturn(Table::LEVEL_NO);

        $meta = $this->createMock(Metadata::class);
        $meta->method('get')->willReturnCallback(static function (mixed $key): mixed {
            if ($key === 'scopes') {
                return [
                    'Case' => ['entity' => true, 'object' => true, 'stream' => true, 'acl' => true],
                    'Email' => ['entity' => true, 'object' => true, 'acl' => true],
                    'CustomPhpOnly' => ['entity' => true, 'acl' => 'boolean'],
                ];
            }
            if ($key === ['aclDefs', 'CustomPhpOnly', 'accessCheckerClassName']) {
                return 'Espo\\Classes\\Acl\\CustomPhpOnly\\AccessChecker';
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

        $refNote = new ReflectionMethod($svc, 'prepareNoteGroupBuilder');
        /** @var SelectBuilder $noteBuilder */
        $noteBuilder = $refNote->invoke($svc, SearchParams::create(), $user, false, null);
        $noteJson = (string) json_encode($this->dumpQueryRaw($noteBuilder->build()));

        // QA #167 HIGH-3 (i): prepareNoteGroupBuilder MUST enforce record-level SQL ACL on Notification.relatedParentId!
        $this->assertStringContainsString(
            'relatedParentId=s',
            $noteJson,
            'QA #167 HIGH-3 (i): prepareNoteGroupBuilder() must enforce record-level SQL ACL on Notification.relatedParentId.'
        );
        // QA #167 HIGH-3 (iii): prepareNoteGroupBuilder Note subquery must check Note.data->emailId safety!
        $this->assertStringContainsString(
            'emailId',
            $noteJson,
            'QA #167 HIGH-3 (iii): prepareNoteGroupBuilder() Note subquery must guard Note.data->emailId.'
        );

        $refRest = new ReflectionMethod($svc, 'prepareRestBuilder');
        /** @var SelectBuilder $restBuilder */
        $restBuilder = $refRest->invoke($svc, SearchParams::create(), $user, false, null);
        $restJson = (string) json_encode($this->dumpQueryRaw($restBuilder->build()));

        // Defect 4 + QA #167 HIGH-2 (i): prepareRestBuilder MUST recover Note-backed notifications whose Note.relatedType is in phpOnlyRestrictedScopes!
        $this->assertStringContainsString(
            '"from":"Note"',
            $restJson,
            'Defect 4 / QA #167 HIGH-2 (i): prepareRestBuilder() must capture Note-backed notifications referencing phpOnlyRestrictedScopes via Note subquery.'
        );
        $this->assertStringContainsString(
            'CustomPhpOnly',
            $restJson,
            'Defect 4: prepareRestBuilder() must reference phpOnlyRestrictedScopes in Note complement subquery.'
        );
    }

    public function testDefect5AndQaHigh1EmailGroupDataGuardEliminatesLikeWildcardsAndNestedKeyBypass(): void
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('u-reg');
        $user->method('isPortal')->willReturn(false);
        $user->method('isEffectiveAdmin')->willReturn(false);

        $acl = $this->createMock(Acl::class);
        $acl->method('checkAdmin')->willReturn(false);
        $acl->method('checkScope')->willReturn(true);
        $acl->method('getLevel')->willReturn(Table::LEVEL_OWN);

        $meta = $this->createMock(Metadata::class);
        $meta->method('get')->willReturnCallback(static fn (mixed $k): mixed => $k === 'scopes' ? ['Email' => ['entity' => true, 'object' => true, 'acl' => true]] : null);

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

        $refEmail = new ReflectionMethod($svc, 'prepareEmailGroupBuilder');
        /** @var SelectBuilder $emailBuilder */
        $emailBuilder = $refEmail->invoke($svc, SearchParams::create(), $user, false, null);
        $emailJson = (string) json_encode($this->dumpQueryRaw($emailBuilder->build()));

        $refRest = new ReflectionMethod($svc, 'prepareRestBuilder');
        /** @var SelectBuilder $restBuilder */
        $restBuilder = $refRest->invoke($svc, SearchParams::create(), $user, false, null);
        $restJson = (string) json_encode($this->dumpQueryRaw($restBuilder->build()));

        $this->assertStringNotContainsString(
            '%"emailId":"',
            $emailJson,
            'Defect 5 / QA #167 HIGH-1: prepareEmailGroupBuilder() must NOT use unescaped LIKE CONCAT(%"emailId":"..., relatedId, "%).'
        );
        $this->assertStringNotContainsString(
            '%"emailId":"',
            $restJson,
            'Defect 5 / QA #167 HIGH-1: prepareRestBuilder() must NOT use unescaped LIKE CONCAT(%"emailId":"..., relatedId, "%).'
        );
        $this->assertStringContainsString(
            'BINARY:',
            $emailJson,
            'Defect 5 / QA #167 HIGH-1: prepareEmailGroupBuilder() must use case-sensitive BINARY/REPLACE exact JSON prefix matching.'
        );
        $this->assertStringContainsString(
            'REPLACE:',
            $emailJson,
            'Defect 5 / QA #167 HIGH-1: prepareEmailGroupBuilder() must use wildcard-free REPLACE exact matching.'
        );
    }

    public function testDefect6StreamSubqueryFallbackPartitionsToRestAndApiUserDeniedTargetAll(): void
    {
        $apiUser = $this->createMock(User::class);
        $apiUser->method('getId')->willReturn('u-api');
        $apiUser->method('isPortal')->willReturn(false);
        $apiUser->method('isEffectiveAdmin')->willReturn(false);
        $apiUser->method('isApi')->willReturn(true);
        $apiUser->method('getTeamIdList')->willReturn([]);

        $acl = $this->createMock(Acl::class);
        $acl->method('checkAdmin')->willReturn(false);
        $acl->method('checkScope')->willReturn(true);
        // Account has READ=all, STREAM=team (differs from readLevel!), and NO injectableFactory injected (10.1.4 7-arg BC ctor)!
        $acl->method('getLevel')->willReturnCallback(static function (string $scope, string $action): string {
            if ($scope === 'Account' && $action === Table::ACTION_STREAM) {
                return Table::LEVEL_TEAM;
            }

            return Table::LEVEL_ALL;
        });
        $acl->method('getPermissionLevel')->willReturn(Table::LEVEL_NO);

        $meta = $this->createMock(Metadata::class);
        $meta->method('get')->willReturnCallback(static fn (mixed $k): mixed => $k === 'scopes'
            ? ['Account' => ['entity' => true, 'object' => true, 'stream' => true, 'acl' => true]]
            : null);

        $rdbRepo = $this->createMock(RDBRepository::class);
        $em = $this->createMock(EntityManager::class);
        $em->method('hasRepository')->willReturn(true);
        $em->method('getRepository')->willReturn($rdbRepo);

        // Deliberately do NOT call setInjectableFactory() to simulate 10.1.4 BC 7-arg DI caller!
        $svc = new RecordService(
            $em,
            $acl,
            $meta,
            $this->createMock(NoteAccessControl::class),
            $this->createSelectBuilderFactoryStub(),
            $this->createMock(Config::class),
            $this->createMock(PreferencesProvider::class),
        );
        $svc->setUser($apiUser);

        $refNote = new ReflectionMethod($svc, 'prepareNoteGroupBuilder');
        /** @var SelectBuilder $noteBuilder */
        $noteBuilder = $refNote->invoke($svc, SearchParams::create(), $apiUser, false, null);
        $noteJson = (string) json_encode($this->dumpQueryRaw($noteBuilder->build()));

        // Defect 6b: API user MUST NOT match parentless Note::TARGET_ALL!
        $this->assertStringNotContainsString(
            '"targetType":"all"',
            $noteJson,
            'Defect 6b: API user must NOT be granted parentless TARGET_ALL notes in buildNoteParentAclGuard().'
        );

        // Defect 6a / QA #167 HIGH-2 (ii): Because Account stream subquery is unavailable (no injectableFactory),
        // prepareRestBuilder MUST recover Note-backed notifications with Note.parentType='Account' instead of silently dropping them!
        $refRest = new ReflectionMethod($svc, 'prepareRestBuilder');
        /** @var SelectBuilder $restBuilder */
        $restBuilder = $refRest->invoke($svc, SearchParams::create(), $apiUser, false, null);
        $restJson = (string) json_encode($this->dumpQueryRaw($restBuilder->build()));

        $this->assertStringContainsString(
            '"parentType":["Account"]',
            $restJson,
            'Defect 6a / QA #167 HIGH-2 (ii): When buildStreamableEntityIdSubQuery() returns null (10.1.4 BC ctor), prepareRestBuilder() must capture Note.parentType=Account instead of silently dropping notifications.'
        );
    }

    public function testQa167M1M2M3Low1ResolveUserAclPrecedenceHardDeletedMandatoryGroupAllPartitionAndBigIntCursor(): void
    {
        // --- QA M1: currentUser === null with AclManager injected MUST still call createUserAcl($user) and reject Portal on internal AclManager ---
        $targetUser = $this->createMock(User::class);
        $targetUser->method('getId')->willReturn('u-target');
        $targetUser->method('isPortal')->willReturn(false);

        $portalUser = $this->createMock(User::class);
        $portalUser->method('getId')->willReturn('u-portal');
        $portalUser->method('isPortal')->willReturn(true);

        $targetUserAcl = $this->createMock(Acl::class);
        $containerDefaultAcl = $this->createMock(Acl::class);
        $containerDefaultAcl->method('checkAdmin')->willReturn(false);
        $containerDefaultAcl->method('getLevel')->willReturn(Table::LEVEL_ALL);

        $internalAclManager = $this->createMock(AclManager::class);
        $internalAclManager->expects($this->once())
            ->method('createUserAcl')
            ->with($targetUser)
            ->willReturn($targetUserAcl);

        $rdbRepo = $this->createMock(RDBRepository::class);
        $deletedSelectBuilder = $this->createMock(RDBSelectBuilder::class);
        $deletedSelectBuilder->method('findOne')->willReturn(null);
        $rdbRepo->method('clone')->willReturn($deletedSelectBuilder);

        $em = $this->createMock(EntityManager::class);
        $em->method('hasRepository')->willReturn(true);
        $em->method('getRepository')->willReturn($rdbRepo);
        $em->method('getEntityById')->willReturn(null);

        $meta = $this->createMock(Metadata::class);
        $meta->method('get')->willReturnCallback(static function (mixed $key): mixed {
            if ($key === ['selectDefs', 'Case', 'accessControlFilterClassNameMap', 'mandatory']) {
                return 'Espo\\Classes\\Select\\CaseObj\\AccessControlFilters\\PortalMandatory';
            }
            if ($key === 'scopes') {
                return ['Email' => ['entity' => true, 'object' => true, 'acl' => true]];
            }

            return null;
        });

        $svcM1 = new RecordService(
            $em,
            $containerDefaultAcl,
            $meta,
            $this->createMock(NoteAccessControl::class),
            $this->createSelectBuilderFactoryStub(),
            $this->createMock(Config::class),
            $this->createMock(PreferencesProvider::class),
        );
        // Deliberately DO NOT call setUser(), ONLY setAclManager()!
        $svcM1->setAclManager($internalAclManager);

        $refResolve = new ReflectionMethod($svcM1, 'resolveUserAcl');
        $this->assertSame(
            $targetUserAcl,
            $refResolve->invoke($svcM1, $targetUser),
            'QA #167 M1: When currentUser is null but AclManager is injected, resolveUserAcl() must create per-user ACL instead of falling back to container default $this->acl.'
        );

        $portalThrew = false;
        try {
            $refResolve->invoke($svcM1, $portalUser);
        } catch (Forbidden) {
            $portalThrew = true;
        }
        $this->assertTrue(
            $portalThrew,
            'QA #167 M1: When currentUser is null and internal (non-Portal) AclManager is injected, Portal user must fail closed with Forbidden.'
        );

        // --- QA M2: Hard-deleted Case under READ=all + Mandatory filter must fail closed (false) ---
        $svcM2 = new RecordService(
            $em,
            $containerDefaultAcl,
            $meta,
            $this->createMock(NoteAccessControl::class),
            $this->createSelectBuilderFactoryStub(),
            $this->createMock(Config::class),
            $this->createMock(PreferencesProvider::class),
        );
        $refCanReadRec = new ReflectionMethod($svcM2, 'canReadRecord');
        $this->assertFalse(
            $refCanReadRec->invoke($svcM2, 'Case', 'hard-deleted-case-id', $portalUser, true),
            'QA #167 M2: Hard-deleted record on a scope with Mandatory filter must fail closed even when READ=all.'
        );

        // --- QA LOW-1: beforeNumber exceeding signed 64-bit BIGINT max (9223372036854775807) must throw BadRequest ---
        $threwOverflow = false;
        try {
            $svcM2->get($targetUser, SearchParams::create()->withMaxSize(5), beforeNumber: '9223372036854775808');
        } catch (BadRequest) {
            $threwOverflow = true;
        }
        $this->assertTrue(
            $threwOverflow,
            'QA #167 LOW-1: beforeNumber > 9223372036854775807 (64-bit signed BIGINT max) must throw BadRequest.'
        );

        // --- QA M3: GroupAllService::markRead('EmailReceived_') must constrain to EmailGroup partition (relatedId != null & safe data->emailId) ---
        $executedQueries = [];
        $executor = $this->createMock(QueryExecutor::class);
        $executor->method('execute')->willReturnCallback(function ($q) use (&$executedQueries): \PDOStatement {
            $executedQueries[] = $q;

            return $this->createMock(\PDOStatement::class);
        });

        $emGroup = $this->createMock(EntityManager::class);
        $emGroup->method('getQueryExecutor')->willReturn($executor);
        $emGroup->method('hasRepository')->willReturn(true);
        $emGroup->method('getRepository')->willReturn($rdbRepo);

        $groupAcl = $this->createMock(Acl::class);
        $groupAcl->method('checkAdmin')->willReturn(false);
        $groupAcl->method('checkScope')->willReturn(true);
        $groupAcl->method('getLevel')->willReturn(Table::LEVEL_OWN);

        $recSvcForGroup = new RecordService(
            $emGroup,
            $groupAcl,
            $meta,
            $this->createMock(NoteAccessControl::class),
            $this->createSelectBuilderFactoryStub(),
            $this->createMock(Config::class),
            $this->createMock(PreferencesProvider::class),
        );
        $recSvcForGroup->setUser($targetUser);

        $groupSvc = new GroupAllService(
            $emGroup,
            $groupAcl,
            $targetUser,
            $recSvcForGroup,
            $this->createSelectBuilderFactoryStub(),
        );

        $groupSvc->markRead(Notification::GROUP_TYPE_EMAIL_RECEIVED . '_');
        $this->assertCount(1, $executedQueries);
        $markReadJson = (string) json_encode($this->dumpQueryRaw($executedQueries[0]));

        $this->assertStringContainsString(
            'IS_NOT_NULL:(relatedId)',
            $markReadJson,
            'QA #167 M3: GroupAllService::markReadEmailReceived() must exclude relatedId IS NULL rows routed to Rest.'
        );
        $this->assertStringContainsString(
            'emailId',
            $markReadJson,
            'QA #167 M3: GroupAllService::markReadEmailReceived() must mirror EmailGroup safe data->emailId partition so Rest-routed rows are not mutated.'
        );
    }

    public function testQa169High3M1M3M5AttachmentAndNoteAccessCheckersStreamParentTargetFieldAndEditDeleteGuards(): void
    {
        $crmUser = $this->createMock(User::class);
        $crmUser->method('getId')->willReturn('u-crm');
        $crmUser->method('isEffectiveAdmin')->willReturn(false);
        $crmUser->method('isPortal')->willReturn(false);
        $crmUser->method('isApi')->willReturn(false);

        $portalUser = $this->createMock(User::class);
        $portalUser->method('getId')->willReturn('u-portal');
        $portalUser->method('isEffectiveAdmin')->willReturn(false);
        $portalUser->method('isPortal')->willReturn(true);
        $portalUser->method('getPortalId')->willReturn('portal-1');

        $kbParent = $this->createMock(Entity::class);
        $kbParent->method('getEntityType')->willReturn('KnowledgeBaseArticle');
        $kbParent->method('getId')->willReturn('kb-1');

        $emailParent = $this->createMock(Entity::class);
        $emailParent->method('getEntityType')->willReturn(Email::ENTITY_TYPE);
        $emailParent->method('getId')->willReturn('em-1');

        $emailEntity = $this->getMockBuilder(Email::class)
            ->setConstructorArgs([
                Email::ENTITY_TYPE,
                ['attributes' => ['id' => ['type' => Entity::ID]]],
            ])
            ->onlyMethods([])
            ->getMock();
        $emailEntity->set('id', 'em-1');
        $emailEntity->setAsFetched();

        $noteOnKb = $this->makeNote('note-kb', [
            'type' => Note::TYPE_POST,
            'parentType' => 'KnowledgeBaseArticle',
            'parentId' => 'kb-1',
            'createdById' => 'u-crm',
        ]);

        // M1: TARGET_ALL with isGlobal=false must be denied by Acl\Note\AccessChecker!
        $noteTargetAllNotGlobal = $this->makeNote('note-all-nonglobal', [
            'type' => Note::TYPE_POST,
            'parentType' => null,
            'parentId' => null,
            'targetType' => Note::TARGET_ALL,
            'isGlobal' => false,
            'createdById' => 'u-other',
        ]);

        $attOnNoteKb = $this->makeAttachment('att-kb', Note::ENTITY_TYPE, 'note-kb');

        // M3: Email attachment with empty targetField must still enforce Email.attachments READ ACL!
        $attEmailNoField = $this->makeAttachment('att-em-nofield', Email::ENTITY_TYPE, 'em-1');
        $attEmailNoField->set('field', null);

        $rdbRepo = $this->createMock(RDBRepository::class);
        $defs = $this->createMock(Defs::class);
        $defs->method('hasEntity')->willReturn(true);
        $entityDefs = $this->createMock(\Espo\ORM\Defs\EntityDefs::class);
        $entityDefs->method('getParam')->willReturn(null);
        $defs->method('getEntity')->willReturn($entityDefs);

        $em = $this->createMock(EntityManager::class);
        $em->method('getDefs')->willReturn($defs);
        $em->method('hasRepository')->willReturn(true);
        $em->method('getRepository')->willReturn($rdbRepo);
        $em->method('getEntityById')->willReturnCallback(static fn (string $t, string $id): ?Entity => match ("$t:$id") {
            'KnowledgeBaseArticle:kb-1' => $kbParent,
            'Email:em-1' => $emailEntity,
            'Note:note-kb' => $noteOnKb,
            default => null,
        });

        $crmAclMgr = $this->createMock(AclManager::class);
        $crmAclMgr->method('getScopeForbiddenFieldList')->willReturnCallback(
            static fn (User $u, string $scope): array => $scope === Email::ENTITY_TYPE ? ['attachments'] : []
        );
        $crmAclMgr->method('getScopeForbiddenAttributeList')->willReturn([]);
        $crmAclMgr->method('getScopeForbiddenLinkList')->willReturn([]);
        $crmAclMgr->method('checkField')->willReturnCallback(
            static fn (User $u, string $scope, string $field): bool => !($scope === Email::ENTITY_TYPE && $field === 'attachments')
        );
        $crmAclMgr->method('checkOwnershipOwn')->willReturn(true);
        $crmAclMgr->method('tryCheck')->willReturnCallback(static function (User $u, string|Entity $target, ?string $action = null): bool {
            // KnowledgeBaseArticle has READ=true, STREAM=false!
            if ($target instanceof Entity && $target->getEntityType() === 'KnowledgeBaseArticle') {
                return $action !== Table::ACTION_STREAM;
            }

            return true;
        });
        $crmAclMgr->method('checkEntity')->willReturn(true);
        $crmAclMgr->method('checkEntityStream')->willThrowException(new AclNotImplemented());

        $streamSvcDisabled = $this->createMock(StreamService::class);
        $streamSvcDisabled->method('checkIsEnabled')->willReturn(false);

        $defaultChecker = $this->createMock(DefaultAccessChecker::class);
        $defaultChecker->method('checkEntityRead')->willReturn(true);
        $defaultChecker->method('checkEntityEdit')->willReturn(true);
        $defaultChecker->method('checkEntityDelete')->willReturn(true);

        $scopeData = ScopeData::fromRaw(true);

        $crmAttChecker = new CrmAttachmentAccessChecker($defaultChecker, $crmAclMgr, $em, $streamSvcDisabled);
        $crmNoteChecker = new CrmNoteAccessChecker($defaultChecker, $crmAclMgr, $em, $this->createMock(Config::class));

        // QA #169 HIGH-3: Note parent with STREAM denied MUST be rejected by Attachment AccessChecker even if streamService->checkIsEnabled() is false!
        $this->assertFalse(
            $crmAttChecker->checkEntityRead($crmUser, $attOnNoteKb, $scopeData),
            'QA #169 HIGH-3: Attachment\\AccessChecker must enforce parent ACTION_STREAM unconditionally (never fail open when streamService->checkIsEnabled is false).'
        );

        // QA #169 M3: Email attachment with null targetField must still enforce Email.attachments READ ACL!
        $this->assertFalse(
            $crmAttChecker->checkEntityRead($crmUser, $attEmailNoField, $scopeData),
            'QA #169 M3: Attachment on Email with null targetField must still check Email.attachments READ ACL.'
        );

        // R1 Blocker 4: Dual-linked Attachment (parent=readable Account, related=Email with Email.attachments=no) MUST deny!
        $accParent = $this->createMock(Entity::class);
        $accParent->method('getEntityType')->willReturn('Account');
        $accParent->method('getId')->willReturn('acc-dual');
        $dualEmailAtt = $this->makeAttachment('att-dual-em', 'Account', 'acc-dual');
        $dualEmailAtt->set([
            'relatedType' => Email::ENTITY_TYPE,
            'relatedId' => 'em-1',
            'field' => 'attachments',
        ]);
        $emDual = $this->createMock(EntityManager::class);
        $emDual->method('getDefs')->willReturn($defs);
        $emDual->method('hasRepository')->willReturn(true);
        $emDual->method('getRepository')->willReturn($rdbRepo);
        $emDual->method('getEntityById')->willReturnCallback(static fn (string $t, string $id): ?Entity => match ("$t:$id") {
            'Account:acc-dual' => $accParent,
            'Email:em-1' => $emailEntity,
            default => null,
        });
        $crmAttDualChecker = new CrmAttachmentAccessChecker($defaultChecker, $crmAclMgr, $emDual, $streamSvcDisabled);
        $this->assertFalse(
            $crmAttDualChecker->checkEntityRead($crmUser, $dualEmailAtt, $scopeData),
            'R1 Blocker 4: Dual-linked Attachment with relatedType=Email must enforce Email.attachments READ ACL.'
        );

        // QA #169 M1: Acl\Note\AccessChecker TARGET_ALL must require isGlobal=true!
        $this->assertFalse(
            $crmNoteChecker->checkEntityRead($crmUser, $noteTargetAllNotGlobal, $scopeData),
            'QA #169 M1: Acl\\Note\\AccessChecker TARGET_ALL must require isGlobal=true.'
        );

        // QA #169 M5: checkEntityEdit() and checkEntityDelete() must deny when checkEntityRead() fails (revoked parent STREAM)!
        $this->assertFalse(
            $crmNoteChecker->checkEntityEdit($crmUser, $noteOnKb, $scopeData),
            'QA #169 M5: Acl\\Note\\AccessChecker::checkEntityEdit() must re-verify read access (parent READ & STREAM).'
        );
        $this->assertFalse(
            $crmNoteChecker->checkEntityDelete($crmUser, $noteOnKb, $scopeData),
            'QA #169 M5: Acl\\Note\\AccessChecker::checkEntityDelete() must re-verify read access (parent READ & STREAM).'
        );
    }

    public function testQa169High1M4L1QueryHelperExcludeEmailAndActivePortalIdAndUserRecordServiceOracle(): void
    {
        $portalUser = $this->createMock(User::class);
        $portalUser->method('getId')->willReturn('u-portal');
        $portalUser->method('isPortal')->willReturn(true);
        $portalUser->method('getPortalId')->willReturn('active-portal-1');
        $portalUser->expects($this->never())->method('getPortals');

        $aclMgr = $this->createMock(AclManager::class);
        $qh = new QueryHelper(
            $this->createMock(EntityManager::class),
            $this->createSelectBuilderFactoryStub(),
            $aclMgr,
            $this->createMock(StreamRecordHelper::class),
            $this->createMock(WhereScanner::class),
        );
        $qh->setUser($portalUser);

        // QA #169 HIGH-1 + R1 Blocker 2 & 3: buildExcludeEmailNoteTypesWhere() must return OrGroup (10.1.4 BC),
        // exclude relatedType='Email', and NOT perform lossy string-drop on non-email data!
        $exclWhere = $qh->buildExcludeEmailNoteTypesWhere();
        $this->assertInstanceOf(
            \Espo\ORM\Query\Part\Where\OrGroup::class,
            $exclWhere,
            'R1 Blocker 3: QueryHelper::buildExcludeEmailNoteTypesWhere() must preserve OrGroup return type for 10.1.4 BC.'
        );
        $exclJson = (string) json_encode($this->dumpQueryRaw($exclWhere));
        $this->assertStringContainsString(
            'relatedType',
            $exclJson,
            'QA #169 HIGH-1: QueryHelper::buildExcludeEmailNoteTypesWhere() must also exclude relatedType=Email.'
        );
        $this->assertStringNotContainsString(
            'REPLACE:',
            $exclJson,
            'R1 Blocker 2: QueryHelper::buildExcludeEmailNoteTypesWhere() must NOT use lossy REPLACE substring drops on Stream queries.'
        );

        // QA #169 M4: buildPostedToPortalQuery() for Portal user must use active getPortalId() (never getPortals()!).
        $portalSelect = $qh->buildPostedToPortalQuery($portalUser, SelectBuilder::create()->from(Note::ENTITY_TYPE));
        $this->assertNotNull($portalSelect);
        $portalJson = (string) json_encode($this->dumpQueryRaw($portalSelect));
        $this->assertStringContainsString(
            '"portalId":"active-portal-1"',
            $portalJson,
            'QA #169 M4: buildPostedToPortalQuery() must constrain to active $user->getPortalId() (not all portals).'
        );

        // QA #169 L1: UserRecordService::find()/findOwn() must reject userPermission=no BEFORE getById() (no 404-vs-403 oracle)!
        $caller = $this->createMock(User::class);
        $caller->method('getId')->willReturn('u-caller');

        $callerAcl = $this->createMock(Acl::class);
        $callerAcl->method('getPermissionLevel')->with(Permission::USER)->willReturn(Table::LEVEL_NO);

        $userRepo = $this->createMock(RDBRepository::class);
        $userRepo->expects($this->never())->method('getById');

        $emOracle = $this->createMock(EntityManager::class);
        $emOracle->method('getRDBRepositoryByClass')->with(User::class)->willReturn($userRepo);

        $userStreamSvc = new UserRecordService(
            $emOracle,
            $caller,
            $callerAcl,
            $this->createMock(UserAclManagerProvider::class),
            $this->createMock(NoteAccessControl::class),
            $this->createMock(StreamRecordHelper::class),
            $qh,
            $this->createMock(StreamNoteHelper::class),
            $this->createMock(MassNotePreparator::class),
        );

        $threwFind = false;
        try {
            $userStreamSvc->find('nonexistent-other-user', SearchParams::create());
        } catch (Forbidden) {
            $threwFind = true;
        }
        $this->assertTrue($threwFind, 'QA #169 L1: UserRecordService::find() must throw Forbidden before User lookup when userPermission=no.');

        $threwFindOwn = false;
        try {
            $userStreamSvc->findOwn('nonexistent-other-user', SearchParams::create());
        } catch (Forbidden) {
            $threwFindOwn = true;
        }
        $this->assertTrue($threwFindOwn, 'QA #169 L1: UserRecordService::findOwn() must throw Forbidden before User lookup when userPermission=no.');
    }
}
