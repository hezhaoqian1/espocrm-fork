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
 ************************************************************************/

namespace tests\unit\Espo\Tools\Stream;

use Espo\Classes\Acl\Attachment\AccessChecker as CrmAttachmentAccessChecker;
use Espo\Classes\Acl\Note\AccessChecker as CrmNoteAccessChecker;
use Espo\Classes\AclPortal\Attachment\AccessChecker as PortalAttachmentAccessChecker;
use Espo\Classes\AclPortal\Note\AccessChecker as PortalNoteAccessChecker;
use Espo\Core\Acl;
use Espo\Core\Acl\DefaultAccessChecker as CrmDefaultAccessChecker;
use Espo\Core\Acl\ScopeData;
use Espo\Core\Acl\Table;
use Espo\Core\AclManager;
use Espo\Core\Di\MetadataAware;
use Espo\Core\ORM\EntityManager;
use Espo\Core\Portal\Acl\DefaultAccessChecker as PortalDefaultAccessChecker;
use Espo\Core\Portal\AclManager as PortalAclManager;
use Espo\Core\Select\SearchParams;
use Espo\Core\Select\SelectBuilder as CoreSelectBuilder;
use Espo\Core\Select\SelectBuilderFactory;
use Espo\Core\Select\Where\Scanner;
use Espo\Core\Utils\Acl\UserAclManagerProvider;
use Espo\Core\Utils\Config;
use Espo\Core\Utils\Metadata;
use Espo\Entities\Attachment;
use Espo\Entities\Email;
use Espo\Entities\Note;
use Espo\Entities\User;
use Espo\ORM\CollectionFactory;
use Espo\ORM\Defs;
use Espo\ORM\Defs\EntityDefs;
use Espo\ORM\Entity;
use Espo\ORM\EntityCollection;
use Espo\ORM\Query\Query;
use Espo\ORM\Query\Select;
use Espo\ORM\Query\SelectBuilder;
use Espo\ORM\QueryBuilder;
use Espo\ORM\QueryComposer\QueryComposerWrapper;
use Espo\ORM\Repository\RDBRepository;
use Espo\ORM\Repository\RDBSelectBuilder;
use Espo\ORM\SthCollection;
use Espo\Tools\Stream\GlobalRecordService;
use Espo\Tools\Stream\MassNotePreparator;
use Espo\Tools\Stream\NoteAccessControl;
use Espo\Tools\Stream\RecordService as StreamRecordService;
use Espo\Tools\Stream\RecordService\Helper as StreamHelper;
use Espo\Tools\Stream\RecordService\NoteHelper;
use Espo\Tools\Stream\RecordService\QueryHelper;
use Espo\Tools\Stream\Service as StreamService;
use Espo\Tools\Stream\UserRecordService;
use PHPUnit\Framework\TestCase;
use stdClass;

/**
 * Wave #172: Strict quality audit closure for #163-#170 (4 confirmed Class 2 ACL defects).
 */
class Wave172Audit163To170HardeningTest extends TestCase
{
    /**
     * @param array<string, mixed> $attrs
     */
    private function makeNote(string $id, string $type, array $attrs = []): Note
    {
        $note = $this->createMock(Note::class);
        $note->method('getId')->willReturn($id);
        $note->method('getType')->willReturn($type);
        $note->method('getParentType')->willReturn($attrs['parentType'] ?? null);
        $note->method('getParentId')->willReturn($attrs['parentId'] ?? null);
        $note->method('getRelatedType')->willReturn($attrs['relatedType'] ?? null);
        $note->method('getRelatedId')->willReturn($attrs['relatedId'] ?? null);
        $note->method('getTargetType')->willReturn($attrs['targetType'] ?? null);
        $note->method('getCreatedById')->willReturn($attrs['createdById'] ?? null);
        $note->method('isInternal')->willReturn((bool) ($attrs['isInternal'] ?? false));
        $note->method('isGlobal')->willReturn((bool) ($attrs['isGlobal'] ?? false));
        $note->method('getNumber')->willReturn((int) ($attrs['number'] ?? 1));
        $note->method('getData')->willReturn($attrs['data'] ?? new stdClass());
        $note->method('get')->willReturnCallback(
            static fn (string $k): mixed => $attrs[$k] ?? ($k === 'id' ? $id : ($k === 'type' ? $type : null))
        );

        return $note;
    }

    /**
     * @param array<string, mixed> $attrs
     */
    private function makeAttachment(string $id, array $attrs = []): Attachment
    {
        $att = $this->createMock(Attachment::class);
        $att->method('getId')->willReturn($id);
        $att->method('getParentType')->willReturn($attrs['parentType'] ?? null);
        $att->method('getParentId')->willReturn($attrs['parentId'] ?? null);
        $att->method('getParent')->willReturn(null);
        $att->method('getRelatedType')->willReturn($attrs['relatedType'] ?? null);
        $att->method('getRelatedId')->willReturn($attrs['relatedId'] ?? null);
        $att->method('getRelated')->willReturn(null);
        $att->method('getTargetField')->willReturn($attrs['targetField'] ?? null);
        $att->method('getRole')->willReturn($attrs['role'] ?? Attachment::ROLE_ATTACHMENT);
        $att->method('get')->willReturnCallback(
            static fn (string $k): mixed => $attrs[$k] ?? ($k === 'id' ? $id : null)
        );

        return $att;
    }

    private function makeDefs(): Defs
    {
        $entityDefs = $this->createMock(EntityDefs::class);
        $entityDefs->method('getParam')->willReturn(null);

        $defs = $this->createMock(Defs::class);
        $defs->method('hasEntity')->willReturn(true);
        $defs->method('getEntity')->willReturn($entityDefs);

        return $defs;
    }

    /**
     * Defect 1 [HIGH]: Stream\RecordService::findAttachments() inverted-privilege leak when
     * Email READ=no or Email.attachments is forbidden — Post notes with data->emailId MUST be
     * excluded while plain Post notes mentioning 'emailId' in text/comment MUST be preserved.
     */
    public function testDefect1FindAttachmentsExcludesDataEmailIdNotesWhenEmailReadNoOrAttachmentsForbiddenWhilePreservingPlainPost(): void
    {
        foreach (['email_read_no', 'email_attachments_forbidden'] as $mode) {
            $user = $this->createMock(User::class);
            $user->method('getId')->willReturn('u-1');
            $user->method('isPortal')->willReturn(false);
            $user->method('isEffectiveAdmin')->willReturn(false);
            $user->method('isSuperAdmin')->willReturn(false);
            $user->method('getTeamIdList')->willReturn([]);

            $account = $this->createMock(Entity::class);
            $account->method('getId')->willReturn('acc-1');
            $account->method('getEntityType')->willReturn('Account');

            $noteWithDataEmailId = $this->makeNote('note-data-email', Note::TYPE_POST, [
                'parentType' => 'Account',
                'parentId' => 'acc-1',
                'data' => (object) ['emailId' => 'em-secret'],
            ]);
            $notePlainComment = $this->makeNote('note-plain-comment', Note::TYPE_POST, [
                'parentType' => 'Account',
                'parentId' => 'acc-1',
                'data' => (object) ['comment' => 'please check emailId value'],
            ]);

            $acl = $this->createMock(Acl::class);
            $acl->method('checkScope')->willReturnCallback(
                static fn (string $scope, ?string $action = null): bool => $scope === Email::ENTITY_TYPE
                    ? ($mode !== 'email_read_no')
                    : true
            );
            $acl->method('checkEntity')->willReturn(true);
            $acl->method('checkField')->willReturnCallback(
                static fn (string $scope, string $field): bool => !(
                    $mode === 'email_attachments_forbidden' &&
                    $scope === Email::ENTITY_TYPE &&
                    $field === 'attachments'
                )
            );
            $acl->method('getScopeForbiddenFieldList')->willReturn([]);
            $acl->method('getScopeForbiddenAttributeList')->willReturn([]);
            $acl->method('getScopeForbiddenLinkList')->willReturn([]);
            $acl->method('getLevel')->willReturnCallback(
                static fn (string $scope, string $action): string => $scope === Email::ENTITY_TYPE && $mode === 'email_read_no'
                    ? Table::LEVEL_NO
                    : Table::LEVEL_ALL
            );

            $aclMgr = $this->createMock(AclManager::class);
            $aclMgr->method('checkScope')->willReturnCallback(
                static fn (User $u, string $scope, ?string $action = null): bool => $scope === Email::ENTITY_TYPE
                    ? ($mode !== 'email_read_no')
                    : true
            );
            $aclMgr->method('getLevel')->willReturnCallback(
                static fn (User $u, string $scope, string $action): string => $scope === Email::ENTITY_TYPE && $mode === 'email_read_no'
                    ? Table::LEVEL_NO
                    : Table::LEVEL_ALL
            );

            $helper = $this->createMock(StreamHelper::class);
            $helper->method('getOnlyTeamEntityTypeList')->willReturn([]);
            $helper->method('getOnlyOwnEntityTypeList')->willReturn([]);
            $helper->method('getIgnoreScopeList')->willReturn(
                $mode === 'email_read_no' ? [Email::ENTITY_TYPE] : []
            );

            $capturedAttQuery = null;
            $attOk = $this->makeAttachment('att-plain', ['parentId' => 'note-plain-comment']);
            $attSb = $this->createMock(RDBSelectBuilder::class);
            $attSb->method('find')->willReturn(new EntityCollection([$attOk], Attachment::ENTITY_TYPE));
            $attSb->method('count')->willReturn(1);
            $attRepo = $this->createMock(RDBRepository::class);
            $attRepo->method('clone')->willReturnCallback(static function (Select $q) use (&$capturedAttQuery, $attSb): RDBSelectBuilder {
                $capturedAttQuery = $q;

                return $attSb;
            });

            $candidateScanCalls = 0;
            $noteCloneSb = $this->createMock(RDBSelectBuilder::class);
            $noteCloneSb->method('find')->willReturnCallback(
                static function () use (&$candidateScanCalls, $noteWithDataEmailId, $notePlainComment): EntityCollection {
                    $candidateScanCalls++;

                    return $candidateScanCalls === 1
                        ? new EntityCollection([$noteWithDataEmailId, $notePlainComment], Note::ENTITY_TYPE)
                        : new EntityCollection([], Note::ENTITY_TYPE);
                }
            );
            $noteWhereSb = $this->createMock(RDBSelectBuilder::class);
            $noteWhereSb->method('select')->willReturnSelf();
            $noteWhereSb->method('where')->willReturnSelf();
            $noteWhereSb->method('find')->willReturn(
                new EntityCollection([$noteWithDataEmailId, $notePlainComment], Note::ENTITY_TYPE)
            );

            $noteRepo = $this->createMock(RDBRepository::class);
            $noteRepo->method('clone')->willReturn($noteCloneSb);
            $noteRepo->method('select')->willReturn($noteWhereSb);
            $noteRepo->method('where')->willReturn($noteWhereSb);

            $em = $this->createMock(EntityManager::class);
            $em->method('hasRepository')->willReturn(true);
            $em->method('getRepository')->willReturnCallback(
                static fn (string $t): RDBRepository => $t === Note::ENTITY_TYPE ? $noteRepo : $attRepo
            );
            $em->method('getRDBRepository')->willReturnCallback(
                static fn (string $t): RDBRepository => $t === Note::ENTITY_TYPE ? $noteRepo : $attRepo
            );
            $em->method('getRDBRepositoryByClass')->willReturnCallback(
                static fn (string $c): RDBRepository => $c === Note::class ? $noteRepo : $attRepo
            );
            $em->method('getEntityById')->with('Account', 'acc-1')->willReturn($account);
            $em->method('getQueryBuilder')->willReturnCallback(static fn (): QueryBuilder => new QueryBuilder());

            $lastFrom = Attachment::ENTITY_TYPE;
            $coreSb = $this->createMock(CoreSelectBuilder::class);
            $coreSb->method('from')->willReturnCallback(static function (string $t) use ($coreSb, &$lastFrom): CoreSelectBuilder {
                $lastFrom = $t;

                return $coreSb;
            });
            $coreSb->method('forUser')->willReturn($coreSb);
            $coreSb->method('withSearchParams')->willReturn($coreSb);
            $coreSb->method('withComplexExpressionsForbidden')->willReturn($coreSb);
            $coreSb->method('withWherePermissionCheck')->willReturn($coreSb);
            $coreSb->method('withAccessControlFilter')->willReturn($coreSb);
            $coreSb->method('buildQueryBuilder')->willReturnCallback(static fn (): SelectBuilder => SelectBuilder::create()->from($lastFrom));
            $sbf = $this->createMock(SelectBuilderFactory::class);
            $sbf->method('create')->willReturn($coreSb);

            $qh = new QueryHelper($em, $sbf, $aclMgr, $helper, new Scanner($em));
            $qh->setAcl($acl);
            $qh->setUser($user);

            $svc = new StreamRecordService(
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

            $svc->findAttachments($account, SearchParams::create());
            $this->assertInstanceOf(Select::class, $capturedAttQuery);
            $parentSub = $capturedAttQuery->getRaw()['whereClause']['parentId=s'] ?? null;
            $this->assertInstanceOf(Select::class, $parentSub);
            $parentSubJson = (string) json_encode($parentSub->getRaw()['whereClause'] ?? []);

            $this->assertStringContainsString(
                'note-data-email',
                $parentSubJson,
                "Defect 1 ($mode): findAttachments() must exclude Post note carrying data->emailId when Email READ=no or Email.attachments is forbidden."
            );
            $this->assertStringNotContainsString(
                'note-plain-comment',
                $parentSubJson,
                "Defect 1 ($mode) positive control: plain Post note merely mentioning 'emailId' in comment must NOT be excluded."
            );
        }
    }

    /**
     * Defect 2 [HIGH]: GlobalRecordService::checkRelatedAccess() must enforce live Email READ ACL on:
     * (a) Post notes carrying data->emailId,
     * (b) Post notes with relatedType='Email' (including soft-deleted Email under Email READ=all),
     * (c) EmailReceived/EmailSent notes pointing to soft-deleted Email under Email READ=all,
     * (d) Hybrid Post notes with readable data->emailId AND forbidden non-Email relatedType,
     * (e) Hard-deleted non-Email related records on Mandatory-filter scopes (e.g., Case READ=all).
     */
    public function testDefect2GlobalRecordServiceEnforcesEmailAclOnDataEmailIdRelatedEmailSoftDeletedEmailAndHybridNotes(): void
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('u-1');
        $user->method('isPortal')->willReturn(false);
        $user->method('isEffectiveAdmin')->willReturn(false);
        $user->method('isSuperAdmin')->willReturn(false);
        $user->method('isApi')->willReturn(false);
        $user->method('getTeamIdList')->willReturn([]);

        $account = $this->createMock(Entity::class);
        $account->method('getId')->willReturn('acc-1');
        $account->method('getEntityType')->willReturn('Account');

        $readableEmail = $this->createMock(Entity::class);
        $readableEmail->method('getId')->willReturn('em-ok');
        $readableEmail->method('getEntityType')->willReturn(Email::ENTITY_TYPE);

        $secretEmail = $this->createMock(Entity::class);
        $secretEmail->method('getId')->willReturn('em-secret');
        $secretEmail->method('getEntityType')->willReturn(Email::ENTITY_TYPE);

        $secretOpp = $this->createMock(Entity::class);
        $secretOpp->method('getId')->willReturn('opp-secret');
        $secretOpp->method('getEntityType')->willReturn('Opportunity');

        $notes = [
            // (a) Post note with forbidden data->emailId
            $this->makeNote('n-post-secret-email', Note::TYPE_POST, [
                'number' => 506,
                'parentType' => 'Account',
                'parentId' => 'acc-1',
                'data' => (object) ['emailId' => 'em-secret'],
            ]),
            // (b) Post note with relatedType=Email pointing to soft-deleted Email under Email READ=all
            $this->makeNote('n-post-deleted-rel-email', Note::TYPE_POST, [
                'number' => 505,
                'parentType' => 'Account',
                'parentId' => 'acc-1',
                'relatedType' => Email::ENTITY_TYPE,
                'relatedId' => 'em-soft-deleted',
            ]),
            // (c) EmailReceived note pointing to soft-deleted Email under Email READ=all
            $this->makeNote('n-email-soft-deleted', Note::TYPE_EMAIL_RECEIVED, [
                'number' => 504,
                'parentType' => 'Account',
                'parentId' => 'acc-1',
                'relatedType' => Email::ENTITY_TYPE,
                'relatedId' => 'em-soft-deleted',
                'data' => (object) ['emailId' => 'em-soft-deleted'],
            ]),
            // (d) Hybrid Post note: readable data->emailId + forbidden Opportunity related record
            $this->makeNote('n-hybrid-forbidden-opp', Note::TYPE_POST, [
                'number' => 503,
                'parentType' => 'Account',
                'parentId' => 'acc-1',
                'relatedType' => 'Opportunity',
                'relatedId' => 'opp-secret',
                'data' => (object) ['emailId' => 'em-ok'],
            ]),
            // (e) Hard-deleted Case (mandatory-filter scope) under Case READ=all (non-admin)
            $this->makeNote('n-hard-deleted-case', Note::TYPE_CREATE_RELATED, [
                'number' => 502,
                'parentType' => 'Account',
                'parentId' => 'acc-1',
                'relatedType' => 'Case',
                'relatedId' => 'case-hard-deleted',
            ]),
            // Positive control: Post note with readable data->emailId and no forbidden related
            $this->makeNote('n-post-ok-email', Note::TYPE_POST, [
                'number' => 501,
                'parentType' => 'Account',
                'parentId' => 'acc-1',
                'data' => (object) ['emailId' => 'em-ok'],
            ]),
        ];

        $acl = $this->createMock(Acl::class);
        $acl->method('checkAdmin')->willReturn(false);
        $acl->method('checkScope')->willReturn(true);
        $acl->method('getLevel')->willReturnCallback(
            static fn (string $scope, string $action): string => $scope === 'Opportunity' ? Table::LEVEL_OWN : Table::LEVEL_ALL
        );
        $acl->method('tryCheck')->willReturnCallback(
            static fn (Entity $e, string $action): bool => in_array($e->getId(), ['acc-1', 'em-ok'], true) &&
                in_array($action, [Table::ACTION_READ, Table::ACTION_STREAM], true)
        );

        $meta = $this->createMock(Metadata::class);
        $meta->method('get')->willReturnCallback(static function (mixed $key): mixed {
            if ($key === 'scopes') {
                return [
                    'Account' => ['entity' => true, 'object' => true, 'stream' => true],
                    'Case' => ['entity' => true, 'object' => true, 'stream' => true],
                    'Opportunity' => ['entity' => true, 'object' => true, 'stream' => true],
                    Email::ENTITY_TYPE => ['entity' => true, 'object' => true, 'stream' => false],
                ];
            }
            if ($key === ['selectDefs', 'Case', 'accessControlFilterClassNameMap', 'mandatory']) {
                return 'Espo\\Modules\\Crm\\Classes\\Select\\Case\\AccessControlFilters\\Mandatory';
            }

            return null;
        });

        $queryHelper = $this->createMock(QueryHelper::class);
        $queryHelper->method('buildBaseQueryBuilder')->willReturnCallback(static fn (): SelectBuilder => SelectBuilder::create()->from(Note::ENTITY_TYPE));
        $queryHelper->method('getUserQuerySelect')->willReturn(['id', 'number', 'type', 'parentType', 'parentId', 'relatedType', 'relatedId', 'data']);
        $queryHelper->method('buildAccessQueries')->willReturnCallback(static function (User $u, SelectBuilder $b, array &$q): void {
            $q[] = $b->build();
        });
        $queryHelper->method('buildPostedToUserQuery')->willReturnCallback(static fn (User $u, SelectBuilder $b): Select => $b->build());
        $queryHelper->method('buildPostedByUserQuery')->willReturnCallback(static fn (User $u, SelectBuilder $b): Select => $b->build());

        $batchCalls = 0;
        $sthMock = $this->createMock(SthCollection::class);
        $sthMock->method('getIterator')->willReturnCallback(
            static function () use (&$batchCalls, $notes): \ArrayIterator {
                $batchCalls++;

                return $batchCalls === 1 ? new \ArrayIterator($notes) : new \ArrayIterator([]);
            }
        );

        $emptySb = $this->createMock(RDBSelectBuilder::class);
        $emptySb->method('findOne')->willReturn(null);

        $noteRepo = $this->createMock(RDBRepository::class);
        $noteRepo->method('findBySql')->willReturn($sthMock);
        $noteRepo->method('clone')->willReturn($emptySb);

        $collFactory = $this->createMock(CollectionFactory::class);
        $collFactory->method('create')->willReturnCallback(
            static fn (?string $t, array $items): EntityCollection => new EntityCollection($items, Note::ENTITY_TYPE)
        );

        $composer = $this->createMock(QueryComposerWrapper::class);
        $composer->method('compose')->willReturn('SELECT 1');

        $em = $this->createMock(EntityManager::class);
        $em->method('hasRepository')->willReturn(true);
        $em->method('getRepository')->willReturn($noteRepo);
        $em->method('getEntityById')->willReturnCallback(static fn (string $t, string $id): ?Entity => match ("$t:$id") {
            'Account:acc-1' => $account,
            'Email:em-ok' => $readableEmail,
            'Email:em-secret' => $secretEmail,
            'Opportunity:opp-secret' => $secretOpp,
            default => null,
        });
        $em->method('getQueryBuilder')->willReturnCallback(static fn (): QueryBuilder => new QueryBuilder());
        $em->method('getQueryComposer')->willReturn($composer);
        $em->method('getRDBRepositoryByClass')->with(Note::class)->willReturn($noteRepo);
        $em->method('getCollectionFactory')->willReturn($collFactory);

        $svc = new GlobalRecordService(
            $acl,
            $user,
            $meta,
            $em,
            $queryHelper,
            $this->createMock(NoteAccessControl::class),
            $this->createMock(NoteHelper::class),
            $this->createMock(MassNotePreparator::class),
        );

        $res = $svc->find(SearchParams::create()->withMaxSize(20));
        $keptIds = array_map(static fn (Note $n): string => $n->getId(), [...$res->getCollection()]);

        $this->assertSame(
            ['n-post-ok-email'],
            $keptIds,
            'Defect 2: GlobalRecordService must deny Post data->emailId, relatedType=Email & EmailReceived soft-deleted emails under READ=all, hybrid forbidden related, and hard-deleted mandatory-filter scopes.'
        );
    }

    /**
     * Defect 3 [HIGH]: Stream\RecordService::find()/getPinned() AND same-user UserRecordService::find()
     * must filter out data->emailId-bearing Post notes pointing to unreadable/soft-deleted Emails
     * (keeping total/pagination accurate and preserving plain Post notes mentioning 'emailId').
     */
    public function testDefect3RecordStreamAndSameUserStreamFilterUnreadableDataEmailIdPostNotes(): void
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('u-self');
        $user->method('isPortal')->willReturn(false);
        $user->method('isEffectiveAdmin')->willReturn(false);
        $user->method('isSuperAdmin')->willReturn(false);
        $user->method('getTeamIdList')->willReturn([]);

        $account = $this->createMock(Entity::class);
        $account->method('getId')->willReturn('acc-1');
        $account->method('getEntityType')->willReturn('Account');

        $okEmail = $this->createMock(Entity::class);
        $okEmail->method('getId')->willReturn('em-ok');
        $okEmail->method('getEntityType')->willReturn(Email::ENTITY_TYPE);

        $secretEmail = $this->createMock(Entity::class);
        $secretEmail->method('getId')->willReturn('em-secret');
        $secretEmail->method('getEntityType')->willReturn(Email::ENTITY_TYPE);

        $noteSecretDataEmail = $this->makeNote('n-secret-data', Note::TYPE_POST, [
            'number' => 304,
            'parentType' => 'Account',
            'parentId' => 'acc-1',
            'data' => (object) ['emailId' => 'em-secret'],
        ]);
        $noteDeletedDataEmail = $this->makeNote('n-deleted-data', Note::TYPE_POST, [
            'number' => 303,
            'parentType' => 'Account',
            'parentId' => 'acc-1',
            'data' => (object) ['emailId' => 'em-deleted'],
        ]);
        $noteOkDataEmail = $this->makeNote('n-ok-data', Note::TYPE_POST, [
            'number' => 302,
            'parentType' => 'Account',
            'parentId' => 'acc-1',
            'data' => (object) ['emailId' => 'em-ok'],
        ]);
        $notePlainComment = $this->makeNote('n-plain-comment', Note::TYPE_POST, [
            'number' => 301,
            'parentType' => 'Account',
            'parentId' => 'acc-1',
            'data' => (object) ['comment' => 'mention emailId in text'],
        ]);

        // --- Part 3A: Stream\RecordService::find() and getPinned() ---
        $acl = $this->createMock(Acl::class);
        $acl->method('checkAdmin')->willReturn(false);
        $acl->method('checkScope')->willReturn(true);
        $acl->method('checkEntity')->willReturn(true);
        $acl->method('checkUserPermission')->willReturn(true);
        $acl->method('tryCheck')->willReturnCallback(
            static fn (Entity $e, string $action): bool => in_array($e->getId(), ['acc-1', 'em-ok'], true)
        );
        $acl->method('getLevel')->willReturnCallback(
            static fn (string $scope, string $action): string => $scope === Email::ENTITY_TYPE ? Table::LEVEL_OWN : Table::LEVEL_ALL
        );

        $aclMgr = $this->createMock(AclManager::class);
        $aclMgr->method('checkScope')->willReturn(true);
        $aclMgr->method('getLevel')->willReturnCallback(
            static fn (User $u, string $scope, string $action): string => $scope === Email::ENTITY_TYPE ? Table::LEVEL_OWN : Table::LEVEL_ALL
        );

        $helper = $this->createMock(StreamHelper::class);
        $helper->method('getOnlyTeamEntityTypeList')->willReturn([]);
        $helper->method('getOnlyOwnEntityTypeList')->willReturn([]);
        $helper->method('getIgnoreScopeList')->willReturn([]);

        $capturedFindQueries = [];
        $cloneCall = 0;
        $noteRepo = $this->createMock(RDBRepository::class);
        $noteRepo->method('clone')->willReturnCallback(
            function (Select $q) use (&$capturedFindQueries, &$cloneCall, $noteSecretDataEmail, $noteDeletedDataEmail, $noteOkDataEmail, $notePlainComment): RDBSelectBuilder {
                $capturedFindQueries[] = $q;
                $cloneCall++;
                $sb = $this->createMock(RDBSelectBuilder::class);
                $raw = $q->getRaw();
                // Candidate scan queries select ['id'] and order by id ASC; return all 4 candidates once.
                if (($raw['select'] ?? []) === ['id']) {
                    $sb->method('find')->willReturn(
                        new EntityCollection([$noteSecretDataEmail, $noteDeletedDataEmail, $noteOkDataEmail, $notePlainComment], Note::ENTITY_TYPE)
                    );
                } else {
                    $sb->method('find')->willReturn(new EntityCollection([$noteOkDataEmail, $notePlainComment], Note::ENTITY_TYPE));
                    $sb->method('count')->willReturn(2);
                }

                return $sb;
            }
        );
        $noteWhereSb = $this->createMock(RDBSelectBuilder::class);
        $noteWhereSb->method('select')->willReturnSelf();
        $noteWhereSb->method('where')->willReturnSelf();
        $noteWhereSb->method('find')->willReturn(
            new EntityCollection([$noteSecretDataEmail, $noteDeletedDataEmail, $noteOkDataEmail, $notePlainComment], Note::ENTITY_TYPE)
        );
        $noteRepo->method('select')->willReturn($noteWhereSb);
        $noteRepo->method('where')->willReturn($noteWhereSb);

        $emailSb = $this->createMock(RDBSelectBuilder::class);
        $emailSb->method('where')->willReturnSelf();
        $emailSb->method('find')->willReturn(new EntityCollection([$okEmail, $secretEmail], Email::ENTITY_TYPE));
        $emailRepo = $this->createMock(RDBRepository::class);
        $emailRepo->method('where')->willReturn($emailSb);

        $em = $this->createMock(EntityManager::class);
        $em->method('hasRepository')->willReturn(true);
        $em->method('getRepository')->willReturnCallback(
            static fn (string $t): RDBRepository => $t === Email::ENTITY_TYPE ? $emailRepo : $noteRepo
        );
        $em->method('getRDBRepository')->willReturnCallback(
            static fn (string $t): RDBRepository => $t === Email::ENTITY_TYPE ? $emailRepo : $noteRepo
        );
        $em->method('getRDBRepositoryByClass')->willReturnCallback(
            static fn (string $c): RDBRepository => $c === Email::class ? $emailRepo : $noteRepo
        );
        $em->method('getEntityById')->with('Account', 'acc-1')->willReturn($account);
        $em->method('getQueryBuilder')->willReturnCallback(static fn (): QueryBuilder => new QueryBuilder());

        $coreSb = $this->createMock(CoreSelectBuilder::class);
        $coreSb->method('from')->willReturnSelf();
        $coreSb->method('forUser')->willReturnSelf();
        $coreSb->method('withAccessControlFilter')->willReturnSelf();
        $coreSb->method('buildQueryBuilder')->willReturnCallback(static fn (): SelectBuilder => SelectBuilder::create()->from(Email::ENTITY_TYPE));
        $sbf = $this->createMock(SelectBuilderFactory::class);
        $sbf->method('create')->willReturn($coreSb);

        $qh = new QueryHelper($em, $sbf, $aclMgr, $helper, new Scanner($em));
        $qh->setAcl($acl);
        $qh->setUser($user);

        $recSvc = new StreamRecordService(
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

        $capturedFindQueries = [];
        $recSvc->find('Account', 'acc-1', SearchParams::create()->withMaxSize(10));
        $finalFindWhere = (string) json_encode(end($capturedFindQueries)->getRaw()['whereClause'] ?? []);
        $this->assertStringContainsString(
            'n-secret-data',
            $finalFindWhere,
            'Defect 3A: Stream\\RecordService::find() must exclude Post note carrying forbidden data->emailId before find() and count().'
        );
        $this->assertStringContainsString(
            'n-deleted-data',
            $finalFindWhere,
            'Defect 3A: Stream\\RecordService::find() must exclude Post note carrying soft-deleted data->emailId before find() and count().'
        );
        $this->assertStringNotContainsString(
            'n-ok-data',
            $finalFindWhere,
            'Defect 3A positive control: readable data->emailId Post note must NOT be excluded.'
        );
        $this->assertStringNotContainsString(
            'n-plain-comment',
            $finalFindWhere,
            'Defect 3A positive control: plain Post note mentioning emailId in comment must NOT be excluded.'
        );

        $capturedFindQueries = [];
        $recSvc->getPinned('Account', 'acc-1');
        $finalPinnedWhere = (string) json_encode(end($capturedFindQueries)->getRaw()['whereClause'] ?? []);
        $this->assertStringContainsString(
            'n-secret-data',
            $finalPinnedWhere,
            'Defect 3A: Stream\\RecordService::getPinned() must exclude Post note carrying forbidden data->emailId.'
        );
        $this->assertStringNotContainsString(
            'n-plain-comment',
            $finalPinnedWhere,
            'Defect 3A positive control: getPinned() must preserve plain Post note mentioning emailId.'
        );

        // --- Part 3B: Same-user UserRecordService::find('u-self', maxSize=2) ---
        $allSelfNotes = [$noteSecretDataEmail, $noteDeletedDataEmail, $noteOkDataEmail, $notePlainComment];
        $lastUnionSql = '';
        $composer = $this->createMock(QueryComposerWrapper::class);
        $composer->method('compose')->willReturnCallback(static function (Query $q): string {
            $raw = $q->getRaw();
            $firstSubRaw = isset($raw['queries'][0]) ? $raw['queries'][0]->getRaw() : [];
            $cursor = $firstSubRaw['whereClause']['number<'] ?? null;

            return json_encode(['cursor' => $cursor, 'offset' => $raw['offset'] ?? 0, 'limit' => $raw['limit'] ?? 100], JSON_THROW_ON_ERROR);
        });

        $sthMock = $this->createMock(SthCollection::class);
        $selfNoteRepo = $this->createMock(RDBRepository::class);
        $selfNoteRepo->method('findBySql')->willReturnCallback(static function (string $sql) use (&$lastUnionSql, $sthMock): SthCollection {
            $lastUnionSql = $sql;

            return $sthMock;
        });

        $collFactory = $this->createMock(CollectionFactory::class);
        $collFactory->method('createFromSthCollection')->willReturnCallback(
            static function () use (&$lastUnionSql, $allSelfNotes): EntityCollection {
                /** @var array{cursor: ?int, offset: int, limit: int} $meta */
                $meta = json_decode($lastUnionSql, true, 512, JSON_THROW_ON_ERROR);
                $filtered = array_values(array_filter(
                    $allSelfNotes,
                    static fn (Note $n): bool => $meta['cursor'] === null || (int) $n->getNumber() < $meta['cursor']
                ));

                return new EntityCollection(array_slice($filtered, $meta['offset'], $meta['limit']), Note::ENTITY_TYPE);
            }
        );

        $selfEm = $this->createMock(EntityManager::class);
        $selfEm->method('hasRepository')->willReturn(true);
        $selfEm->method('getRepository')->willReturnCallback(
            static fn (string $t): RDBRepository => $t === Email::ENTITY_TYPE ? $emailRepo : $selfNoteRepo
        );
        $selfEm->method('getRDBRepository')->willReturnCallback(
            static fn (string $t): RDBRepository => $t === Email::ENTITY_TYPE ? $emailRepo : $selfNoteRepo
        );
        $selfEm->method('getRDBRepositoryByClass')->willReturnCallback(
            static fn (string $c): RDBRepository => $c === Email::class ? $emailRepo : $selfNoteRepo
        );
        $selfEm->method('getQueryBuilder')->willReturnCallback(static fn (): QueryBuilder => new QueryBuilder());
        $selfEm->method('getQueryComposer')->willReturn($composer);
        $selfEm->method('getCollectionFactory')->willReturn($collFactory);

        $selfQh = $this->createMock(QueryHelper::class);
        $selfQh->method('isValidRdbEntityType')->willReturn(true);
        $selfQh->method('buildBaseQueryBuilder')->willReturnCallback(static fn (): SelectBuilder => SelectBuilder::create()->from(Note::ENTITY_TYPE));
        $selfQh->method('getUserQuerySelect')->willReturn(['id', 'number', 'type', 'relatedType', 'relatedId', 'data']);
        $selfQh->method('buildPostedToUserQuery')->willReturnCallback(static fn (User $u, SelectBuilder $b): Select => (clone $b)->build());
        $selfQh->method('buildPostedByUserQuery')->willReturnCallback(static fn (User $u, SelectBuilder $b): Select => (clone $b)->build());

        $userStreamSvc = new UserRecordService(
            $selfEm,
            $user,
            $acl,
            $this->createMock(UserAclManagerProvider::class),
            $this->createMock(NoteAccessControl::class),
            $helper,
            $selfQh,
            $this->createMock(NoteHelper::class),
            $this->createMock(MassNotePreparator::class),
        );

        $selfRes = $userStreamSvc->find('u-self', SearchParams::create()->withMaxSize(2));
        $selfKeptIds = array_map(static fn (Note $n): string => $n->getId(), [...$selfRes->getCollection()]);
        $this->assertSame(
            ['n-ok-data', 'n-plain-comment'],
            $selfKeptIds,
            'Defect 3B: Same-user UserRecordService::find() must drop Post notes with unreadable/soft-deleted data->emailId and backfill remaining readable notes.'
        );
    }

    /**
     * Defect 4 [MEDIUM]: Acl\Note, AclPortal\Note, Acl\Attachment, and AclPortal\Attachment AccessCheckers
     * must implement Di\MetadataAware (preserving 4-arg ctor BC) and fail closed on physically hard-deleted
     * non-Email related records when selectDefs.<scope>.accessControlFilterClassNameMap.mandatory is configured.
     */
    public function testDefect4AccessCheckersFailClosedOnHardDeletedMandatoryFilterRelatedScope(): void
    {
        $crmUser = $this->createMock(User::class);
        $crmUser->method('getId')->willReturn('u-crm');
        $crmUser->method('isEffectiveAdmin')->willReturn(false);
        $crmUser->method('isPortal')->willReturn(false);

        $portalUser = $this->createMock(User::class);
        $portalUser->method('getId')->willReturn('u-portal');
        $portalUser->method('isEffectiveAdmin')->willReturn(false);
        $portalUser->method('isPortal')->willReturn(true);

        $parentAccount = $this->createMock(Entity::class);
        $parentAccount->method('getId')->willReturn('acc-1');
        $parentAccount->method('getEntityType')->willReturn('Account');

        $noteHardDeletedCase = $this->makeNote('n-hd-case', Note::TYPE_CREATE_RELATED, [
            'parentType' => 'Account',
            'parentId' => 'acc-1',
            'relatedType' => 'Case',
            'relatedId' => 'case-hard-deleted',
        ]);
        $noteHardDeletedAccount = $this->makeNote('n-hd-acc', Note::TYPE_CREATE_RELATED, [
            'parentType' => 'Account',
            'parentId' => 'acc-1',
            'relatedType' => 'Account',
            'relatedId' => 'acc-hard-deleted',
        ]);

        $attHardDeletedCase = $this->makeAttachment('att-hd-case', [
            'parentType' => Note::ENTITY_TYPE,
            'parentId' => 'n-hd-case',
        ]);
        $attHardDeletedAccount = $this->makeAttachment('att-hd-acc', [
            'parentType' => Note::ENTITY_TYPE,
            'parentId' => 'n-hd-acc',
        ]);

        $emptySb = $this->createMock(RDBSelectBuilder::class);
        $emptySb->method('findOne')->willReturn(null);
        $rdbRepo = $this->createMock(RDBRepository::class);
        $rdbRepo->method('clone')->willReturn($emptySb);

        $em = $this->createMock(EntityManager::class);
        $em->method('hasRepository')->willReturn(true);
        $em->method('getRepository')->willReturn($rdbRepo);
        $em->method('getDefs')->willReturn($this->makeDefs());
        $em->method('getEntityById')->willReturnCallback(static fn (string $t, string $id): ?Entity => match ("$t:$id") {
            'Account:acc-1' => $parentAccount,
            'Note:n-hd-case' => $noteHardDeletedCase,
            'Note:n-hd-acc' => $noteHardDeletedAccount,
            default => null,
        });

        $crmAclMgr = $this->createMock(AclManager::class);
        $crmAclMgr->method('tryCheck')->willReturn(true);
        $crmAclMgr->method('checkField')->willReturn(true);
        $crmAclMgr->method('getScopeForbiddenFieldList')->willReturn([]);
        $crmAclMgr->method('getScopeForbiddenAttributeList')->willReturn([]);
        $crmAclMgr->method('getScopeForbiddenLinkList')->willReturn([]);
        $crmAclMgr->method('getLevel')->willReturn(Table::LEVEL_ALL);

        $portalAclMgr = $this->createMock(PortalAclManager::class);
        $portalAclMgr->method('tryCheck')->willReturn(true);
        $portalAclMgr->method('checkField')->willReturn(true);
        $portalAclMgr->method('getScopeForbiddenFieldList')->willReturn([]);
        $portalAclMgr->method('getScopeForbiddenAttributeList')->willReturn([]);
        $portalAclMgr->method('getScopeForbiddenLinkList')->willReturn([]);
        $portalAclMgr->method('getLevel')->willReturn(Table::LEVEL_ALL);

        $meta = $this->createMock(Metadata::class);
        $meta->method('get')->willReturnCallback(
            static fn (mixed $k): mixed => $k === ['selectDefs', 'Case', 'accessControlFilterClassNameMap', 'mandatory']
                ? 'Espo\\Modules\\Crm\\Classes\\Select\\Case\\AccessControlFilters\\Mandatory'
                : null
        );

        $scopeData = ScopeData::fromRaw((object) ['read' => Table::LEVEL_ALL]);

        $crmNoteChecker = new CrmNoteAccessChecker(
            $this->createMock(CrmDefaultAccessChecker::class),
            $crmAclMgr,
            $em,
            $this->createMock(Config::class),
        );
        $portalNoteChecker = new PortalNoteAccessChecker(
            $this->createMock(PortalDefaultAccessChecker::class),
            $portalAclMgr,
            $em,
            $this->createMock(Config::class),
        );
        $crmAttChecker = new CrmAttachmentAccessChecker(
            $this->createMock(CrmDefaultAccessChecker::class),
            $crmAclMgr,
            $em,
            $this->createMock(StreamService::class),
        );
        $portalAttChecker = new PortalAttachmentAccessChecker(
            $this->createMock(PortalDefaultAccessChecker::class),
            $portalAclMgr,
            $em,
            $this->createMock(StreamService::class),
        );

        foreach ([$crmNoteChecker, $portalNoteChecker, $crmAttChecker, $portalAttChecker] as $checker) {
            $this->assertInstanceOf(
                MetadataAware::class,
                $checker,
                'Defect 4: ' . $checker::class . ' must implement Di\\MetadataAware while keeping 4-arg constructor BC.'
            );
            $checker->setMetadata($meta);
        }

        // Mandatory-filter scope (Case) hard-deleted -> MUST FAIL CLOSED across all 4 checkers!
        $this->assertFalse(
            $crmNoteChecker->checkEntityRead($crmUser, $noteHardDeletedCase, $scopeData),
            'Defect 4: Acl\\Note\\AccessChecker must fail closed on hard-deleted mandatory-filter Case related record.'
        );
        $this->assertFalse(
            $portalNoteChecker->checkEntityRead($portalUser, $noteHardDeletedCase, $scopeData),
            'Defect 4: AclPortal\\Note\\AccessChecker must fail closed on hard-deleted mandatory-filter Case related record.'
        );
        $this->assertFalse(
            $crmAttChecker->checkEntityRead($crmUser, $attHardDeletedCase, $scopeData),
            'Defect 4: Acl\\Attachment\\AccessChecker must fail closed on Note with hard-deleted mandatory-filter Case related record.'
        );
        $this->assertFalse(
            $portalAttChecker->checkEntityRead($portalUser, $attHardDeletedCase, $scopeData),
            'Defect 4: AclPortal\\Attachment\\AccessChecker must fail closed on Note with hard-deleted mandatory-filter Case related record.'
        );

        // Positive control: Non-mandatory scope (Account) hard-deleted with READ=all -> still allowed!
        $this->assertTrue(
            $crmNoteChecker->checkEntityRead($crmUser, $noteHardDeletedAccount, $scopeData),
            'Defect 4 positive control: Acl\\Note\\AccessChecker allows hard-deleted non-mandatory Account when READ=all.'
        );
        $this->assertTrue(
            $portalNoteChecker->checkEntityRead($portalUser, $noteHardDeletedAccount, $scopeData),
            'Defect 4 positive control: AclPortal\\Note\\AccessChecker allows hard-deleted non-mandatory Account when READ=all.'
        );
        $this->assertTrue(
            $crmAttChecker->checkEntityRead($crmUser, $attHardDeletedAccount, $scopeData),
            'Defect 4 positive control: Acl\\Attachment\\AccessChecker allows Note with hard-deleted non-mandatory Account when READ=all.'
        );
        $this->assertTrue(
            $portalAttChecker->checkEntityRead($portalUser, $attHardDeletedAccount, $scopeData),
            'Defect 4 positive control: AclPortal\\Attachment\\AccessChecker allows Note with hard-deleted non-mandatory Account when READ=all.'
        );
    }
}
