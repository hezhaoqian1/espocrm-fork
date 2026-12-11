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
use Espo\Core\Record\Collection as RecordCollection;
use Espo\Core\Select\AccessControl\Filter as AccessControlFilter;
use Espo\Core\Select\AccessControl\FilterFactory as AccessControlFilterFactory;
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
use Espo\Entities\User;
use Espo\ORM\CollectionFactory;
use Espo\ORM\Entity;
use Espo\ORM\EntityCollection;
use Espo\ORM\EntityManager;
use Espo\ORM\Query\Select;
use Espo\ORM\Query\SelectBuilder;
use Espo\ORM\QueryBuilder;
use Espo\ORM\QueryComposer\QueryComposerWrapper;
use Espo\ORM\Repository\RDBRepository;
use Espo\ORM\Repository\RDBSelectBuilder;
use Espo\ORM\Repository\Repository;
use Espo\ORM\SthCollection;
use Espo\Tools\Stream\GlobalRecordService;
use Espo\Tools\Stream\MassNotePreparator;
use Espo\Tools\Stream\NoteAccessControl;
use Espo\Tools\Stream\RecordService as StreamRecordService;
use Espo\Tools\Stream\RecordService\Helper as StreamHelper;
use Espo\Tools\Stream\RecordService\NoteHelper;
use Espo\Tools\Stream\RecordService\QueryHelper;
use Espo\Tools\Stream\UserRecordService;
use PHPUnit\Framework\TestCase;

class Wave158StreamAndAttachmentAclHardeningTest extends TestCase
{
    /**
     * @param array<string, mixed> $extra
     */
    private function makeNote(string $id, string $type = Note::TYPE_POST, array $extra = []): Note
    {
        $note = $this->getMockBuilder(Note::class)
            ->setConstructorArgs([
                Note::ENTITY_TYPE,
                [
                    'attributes' => [
                        'id' => ['type' => Entity::ID],
                        'number' => ['type' => Entity::INT],
                        'type' => ['type' => Entity::VARCHAR],
                        'parentType' => ['type' => Entity::VARCHAR],
                        'parentId' => ['type' => Entity::FOREIGN_ID],
                        'relatedType' => ['type' => Entity::VARCHAR],
                        'relatedId' => ['type' => Entity::FOREIGN_ID],
                        'relatedName' => ['type' => Entity::VARCHAR],
                        'post' => ['type' => Entity::TEXT],
                        'data' => ['type' => Entity::JSON_OBJECT],
                        'isInternal' => ['type' => Entity::BOOL],
                        'createdById' => ['type' => Entity::FOREIGN_ID],
                        'createdByName' => ['type' => Entity::VARCHAR],
                        'createdByGender' => ['type' => Entity::VARCHAR],
                        'attachmentsIds' => ['type' => Entity::JSON_ARRAY],
                        'attachmentsNames' => ['type' => Entity::JSON_OBJECT],
                        'attachmentsTypes' => ['type' => Entity::JSON_OBJECT],
                    ],
                ],
            ])
            ->onlyMethods(['loadAdditionalFields'])
            ->getMock();

        $note->set(array_merge([
            'id' => $id,
            'type' => $type,
            'isInternal' => false,
            'data' => (object) [],
        ], $extra));
        $note->setAsFetched();

        return $note;
    }

    /**
     * @param array<string, mixed> $extra
     */
    private function makeAttachment(string $id, array $extra = []): Attachment
    {
        $att = new Attachment(Attachment::ENTITY_TYPE, [
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'name' => ['type' => Entity::VARCHAR],
                'type' => ['type' => Entity::VARCHAR],
                'size' => ['type' => Entity::INT],
                'parentType' => ['type' => Entity::VARCHAR],
                'parentId' => ['type' => Entity::FOREIGN_ID],
                'createdAt' => ['type' => Entity::DATETIME],
                'createdById' => ['type' => Entity::FOREIGN_ID],
                'createdByName' => ['type' => Entity::VARCHAR],
            ],
        ]);
        $att->set(array_merge(['id' => $id, 'name' => 'doc.pdf', 'parentType' => Note::ENTITY_TYPE], $extra));
        $att->setAsFetched();

        return $att;
    }

    public function testSuperParentRelatedGuardRecoversOwnAndTeamChildNotesWithReadAndStreamSubqueries(): void
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('u-1');
        $user->method('isPortal')->willReturn(false);
        $user->method('getTeamIdList')->willReturn(['team-1']);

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

        // Case: READ=all, STREAM=own -> needs STREAM onlyOwn subquery!
        // Opportunity: READ=team, STREAM=own -> needs READ subquery + STREAM onlyOwn subquery!
        $aclMgr = $this->createMock(AclManager::class);
        $aclMgr->method('checkReadOnlyTeam')->willReturnCallback(static fn (User $u, string $s): bool => $s === 'Opportunity');
        $aclMgr->method('checkReadOnlyOwn')->willReturn(false);
        $aclMgr->method('getLevel')->willReturnCallback(static fn (User $u, string $s, string $a): string => match ("$s:$a") {
            'Case:read' => Table::LEVEL_ALL,
            'Case:stream' => Table::LEVEL_OWN,
            'Opportunity:read' => Table::LEVEL_TEAM,
            'Opportunity:stream' => Table::LEVEL_OWN,
            default => Table::LEVEL_ALL,
        });
        $aclMgr->method('createUserAcl')->willReturn($this->createMock(Acl::class));

        $helper = new StreamHelper($meta, $aclMgr, $this->createMock(UserAclManagerProvider::class));

        $dummyRdb = $this->createMock(RDBRepository::class);
        $em = $this->createMock(EntityManager::class);
        $em->method('hasRepository')->willReturn(true);
        $em->method('getRepository')->willReturn($dummyRdb);

        $readSubqueryScopes = [];
        $lastFrom = Note::ENTITY_TYPE;
        $coreSb = $this->createMock(CoreSelectBuilder::class);
        $coreSb->method('from')->willReturnCallback(static function (string $t) use ($coreSb, &$lastFrom): CoreSelectBuilder {
            $lastFrom = $t;

            return $coreSb;
        });
        $coreSb->method('forUser')->willReturn($coreSb);
        $coreSb->method('withAccessControlFilter')->willReturnCallback(static function () use ($coreSb, &$lastFrom, &$readSubqueryScopes): CoreSelectBuilder {
            $readSubqueryScopes[] = $lastFrom;

            return $coreSb;
        });
        $coreSb->method('buildQueryBuilder')->willReturnCallback(static fn (): SelectBuilder => SelectBuilder::create()->from($lastFrom)->where(['readAclTag' => $lastFrom]));
        $sbf = $this->createMock(SelectBuilderFactory::class);
        $sbf->method('create')->willReturn($coreSb);

        $streamFiltersApplied = [];
        $filterFactory = $this->createMock(AccessControlFilterFactory::class);
        $filterFactory->method('has')->willReturnCallback(static fn (string $e, string $name): bool => in_array($name, ['onlyOwn', 'onlyTeam', 'mandatory'], true));
        $filterFactory->method('create')->willReturnCallback(function (string $e, User $u, string $name) use (&$streamFiltersApplied): AccessControlFilter {
            $streamFiltersApplied[] = "$e:$name";
            $f = $this->createMock(AccessControlFilter::class);
            $f->method('apply')->willReturnCallback(static function (SelectBuilder $b) use ($e, $name): void {
                $b->where(["stream_{$e}_{$name}" => true]);
            });

            return $f;
        });

        $injectableFactory = $this->createMock(InjectableFactory::class);
        $injectableFactory->method('createWithBinding')->willReturn($filterFactory);

        $qh = new QueryHelper($em, $sbf, $aclMgr, $helper, new Scanner($em));
        $qh->setInjectableFactory($injectableFactory);
        $qh->setMetadata($meta);

        $queryList = [];
        $qh->buildAccessQueries($user, SelectBuilder::create()->from(Note::ENTITY_TYPE), $queryList, super: true);
        $this->assertNotEmpty($queryList);

        $this->assertContains('Opportunity', $readSubqueryScopes, 'Defect 1: Opportunity (READ=team) must build a READ ACL subquery for child recovery.');
        $this->assertContains('Case:onlyOwn', $streamFiltersApplied, 'Defect 1: Case (READ=all, STREAM=own) must apply onlyOwn STREAM filter for child recovery.');
        $this->assertContains('Opportunity:onlyOwn', $streamFiltersApplied, 'Defect 1: Opportunity (READ=team, STREAM=own) must apply onlyOwn STREAM filter alongside READ.');

        $whereJson = (string) json_encode($queryList[0]->getRaw()['whereClause'] ?? []);
        $this->assertStringContainsString('IS_NULL:(relatedId):', $whereJson, 'Defect 1: Super-parent guard must preserve relatedId IS NULL notes.');
        $this->assertStringContainsString('IS_NULL:(parentType):', $whereJson, 'Defect 1: Super-parent guard must preserve parentType IS NULL notes against SQL NOT IN 3VL.');
        $this->assertStringContainsString("'Case'", $whereJson, 'Defect 1: Super-parent guard must include Case own-child recovery branch.');
        $this->assertStringContainsString("'Opportunity'", $whereJson, 'Defect 1: Super-parent guard must include Opportunity child recovery branch.');
    }

    public function testLegacyEmailNotesWithoutRelatedIdBlockedUnderRestrictedEmailReadAndScrubbedInNoteAccessControl(): void
    {
        // 1. NoteAccessControl::applyEmailNote() must clear data->emailId AND createdBy* for BOTH EmailReceived & EmailSent when !$canReadEmail!
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('u-1');
        $user->method('isPortal')->willReturn(false);

        $secretEmail = $this->createMock(Entity::class);
        $secretEmail->method('getId')->willReturn('em-secret');
        $secretEmail->method('getEntityType')->willReturn(Email::ENTITY_TYPE);

        $okEmail = $this->createMock(Entity::class);
        $okEmail->method('getId')->willReturn('em-ok');
        $okEmail->method('getEntityType')->willReturn(Email::ENTITY_TYPE);

        $dummyRdb = $this->createMock(RDBRepository::class);
        $em = $this->createMock(EntityManager::class);
        $em->method('hasRepository')->willReturn(true);
        $em->method('getRepository')->willReturn($dummyRdb);
        $em->method('getEntityById')->willReturnCallback(static fn (string $t, string $id): ?Entity => match ("$t:$id") {
            'Email:em-secret' => $secretEmail,
            'Email:em-ok' => $okEmail,
            default => null,
        });

        $aclMgr = $this->createMock(AclManager::class);
        $aclMgr->method('checkScope')->willReturn(true);
        $aclMgr->method('tryCheck')->willReturnCallback(static fn (User $u, Entity $e): bool => $e->getId() === 'em-ok');
        $aclMgr->method('checkField')->willReturn(true);
        $aclMgr->method('getScopeForbiddenFieldList')->willReturn([]);
        $aclMgr->method('getScopeForbiddenAttributeList')->willReturn([]);
        $aclMgr->method('getScopeForbiddenLinkList')->willReturn([]);
        $aclMgr->method('getLevel')->willReturn(Table::LEVEL_OWN);

        $provider = $this->createMock(UserAclManagerProvider::class);
        $provider->method('get')->willReturn($aclMgr);

        $meta = $this->createMock(Metadata::class);
        $meta->method('get')->willReturn([]);

        $nac = new NoteAccessControl($provider, $meta);
        $nac->setEntityManager($em);

        $deniedReceived = $this->makeNote('n-em-rec-denied', Note::TYPE_EMAIL_RECEIVED, [
            'relatedType' => Email::ENTITY_TYPE,
            'relatedId' => 'em-secret',
            'createdById' => 'u-other',
            'createdByName' => 'Other Agent',
            'createdByGender' => 'Female',
            'data' => (object) ['emailId' => 'em-secret', 'emailName' => 'Secret Subject'],
        ]);
        $nac->apply($deniedReceived, $user);

        $this->assertObjectNotHasProperty(
            'emailId',
            $deniedReceived->getData(),
            'Defect 2: NoteAccessControl::applyEmailNote() must unset data->emailId when email is unreadable.'
        );
        $this->assertFalse(
            $deniedReceived->has('createdById'),
            'Defect 2: NoteAccessControl::applyEmailNote() must clear createdById on TYPE_EMAIL_RECEIVED when email is unreadable.'
        );
        $this->assertFalse(
            $deniedReceived->has('createdByName'),
            'Defect 2: NoteAccessControl::applyEmailNote() must clear createdByName on TYPE_EMAIL_RECEIVED when email is unreadable.'
        );

        // Positive control: readable email keeps data->emailId!
        $allowedReceived = $this->makeNote('n-em-rec-ok', Note::TYPE_EMAIL_RECEIVED, [
            'relatedType' => Email::ENTITY_TYPE,
            'relatedId' => 'em-ok',
            'data' => (object) ['emailId' => 'em-ok', 'emailName' => 'Allowed Subject'],
        ]);
        $nac->apply($allowedReceived, $user);
        $this->assertSame('em-ok', $allowedReceived->getData()->emailId ?? null, 'Readable email must preserve data->emailId.');

        // 2. QueryHelper::buildAccessQueries() under Email READ=own must add top-level guard blocking legacy EmailReceived/EmailSent without relatedId!
        $metaScopes = $this->createMock(Metadata::class);
        $metaScopes->method('get')->willReturn([
            Email::ENTITY_TYPE => ['entity' => true, 'object' => true],
        ]);
        $aclMgrEmailOwn = $this->createMock(AclManager::class);
        $aclMgrEmailOwn->method('checkReadOnlyOwn')->willReturnCallback(static fn (User $u, string $s): bool => $s === Email::ENTITY_TYPE);
        $aclMgrEmailOwn->method('checkReadOnlyTeam')->willReturn(false);
        $aclMgrEmailOwn->method('getLevel')->willReturnCallback(static fn (User $u, string $s, string $a): string => $s === Email::ENTITY_TYPE ? Table::LEVEL_OWN : Table::LEVEL_ALL);

        $helper = new StreamHelper($metaScopes, $aclMgrEmailOwn, $provider);
        $qh = new QueryHelper($em, $this->createMock(SelectBuilderFactory::class), $aclMgrEmailOwn, $helper, new Scanner($em));

        $queryList = [];
        $qh->buildAccessQueries($user, SelectBuilder::create()->from(Note::ENTITY_TYPE), $queryList, super: false);
        $allWhereJson = (string) json_encode($queryList[0]->getRaw()['whereClause'] ?? []);
        $this->assertStringContainsString(
            Note::TYPE_EMAIL_RECEIVED,
            $allWhereJson,
            'Defect 2: buildAccessQueries() under Email READ=own must block legacy EmailReceived/EmailSent notes lacking relatedType=Email & relatedId!=null.'
        );
    }

    public function testPortalStreamReplacesLeftJoinNoteUserWithInSubqueryToPreventDuplicateRows(): void
    {
        $portalUser = $this->createMock(User::class);
        $portalUser->method('getId')->willReturn('u-portal');
        $portalUser->method('isPortal')->willReturn(true);
        $portalUser->method('getTeamIdList')->willReturn([]);
        $portalUser->method('getPortals')->willReturn(\Espo\Core\Field\LinkMultiple::create());

        $account = $this->createMock(Entity::class);
        $account->method('getId')->willReturn('acc-1');
        $account->method('getEntityType')->willReturn('Account');

        $meta = $this->createMock(Metadata::class);
        $meta->method('get')->willReturn([
            'Account' => ['entity' => true, 'object' => true],
            Email::ENTITY_TYPE => ['entity' => true, 'object' => true],
        ]);

        // Case A: Portal user with Email READ = account (in notAllEntityTypeList)
        $portalAclMgrRestricted = $this->createMock(AclManager::class);
        $portalAclMgrRestricted->method('check')->willReturn(true);
        $portalAclMgrRestricted->method('checkScope')->willReturn(true);
        $portalAclMgrRestricted->method('getLevel')->willReturnCallback(static fn (User $u, string $s): string => $s === Email::ENTITY_TYPE ? 'account' : Table::LEVEL_ALL);

        $providerRestricted = $this->createMock(UserAclManagerProvider::class);
        $providerRestricted->method('get')->willReturn($portalAclMgrRestricted);

        $helperRestricted = new StreamHelper($meta, $portalAclMgrRestricted, $providerRestricted);

        $capturedSelects = [];
        $noteSb = $this->createMock(RDBSelectBuilder::class);
        $noteSb->method('find')->willReturn(new EntityCollection([], Note::ENTITY_TYPE));
        $noteSb->method('count')->willReturn(0);
        $noteRepo = $this->createMock(RDBRepository::class);
        $noteRepo->method('clone')->willReturnCallback(static function (Select $q) use (&$capturedSelects, $noteSb): RDBSelectBuilder {
            $capturedSelects[] = $q;

            return $noteSb;
        });

        $em = $this->createMock(EntityManager::class);
        $em->method('getEntityById')->with('Account', 'acc-1')->willReturn($account);
        $em->method('getRDBRepositoryByClass')->with(Note::class)->willReturn($noteRepo);

        $aclRestricted = $this->createMock(Acl::class);
        $aclRestricted->method('check')->willReturn(true);
        $aclRestricted->method('checkScope')->willReturn(true);
        $aclRestricted->method('checkEntity')->willReturn(true);

        $qhMock = $this->createMock(QueryHelper::class);
        $qhMock->method('isValidRdbEntityType')->willReturn(true);
        $qhMock->method('buildBaseQueryBuilder')->willReturnCallback(static fn (): SelectBuilder => SelectBuilder::create()->from(Note::ENTITY_TYPE));
        $qhMock->method('buildRestrictedEmailNoteGuard')->willReturn(
            \Espo\ORM\Query\Part\Where\OrGroup::create(
                \Espo\ORM\Query\Part\Condition::notIn(
                    \Espo\ORM\Query\Part\Expression::column(Note::FIELD_TYPE),
                    [Note::TYPE_EMAIL_RECEIVED, Note::TYPE_EMAIL_SENT]
                )
            )
        );

        $recSvc = new StreamRecordService(
            $em,
            $portalUser,
            $aclRestricted,
            $this->createMock(NoteAccessControl::class),
            $helperRestricted,
            $qhMock,
            $this->createMock(NoteHelper::class),
            $this->createMock(MassNotePreparator::class),
            $this->createMock(SelectBuilderFactory::class),
        );

        $recSvc->find('Account', 'acc-1', SearchParams::create());
        $rawRestricted = $capturedSelects[0]->getRaw();
        $leftJoinsJson = (string) json_encode($rawRestricted['leftJoins'] ?? []);
        $whereRestrictedJson = (string) json_encode($rawRestricted['whereClause'] ?? []);

        $this->assertStringNotContainsString(
            'noteUser',
            $leftJoinsJson,
            'Defect 3: Portal applyPortalAccess() must NOT use LEFT JOIN noteUser (which multiplies multi-user email notes k-fold).'
        );
        $this->assertStringContainsString(
            'id=s',
            $whereRestrictedJson,
            'Defect 3: Portal applyPortalAccess() under restricted Email READ must filter via NoteUser IN subquery.'
        );
        $this->assertStringContainsString(
            Note::TYPE_EMAIL_RECEIVED,
            $whereRestrictedJson,
            'Defect 2: Portal applyPortalAccess() under restricted Email READ must guard legacy EmailReceived/EmailSent notes without relatedId.'
        );

        // Case B: Portal user with Email READ = all -> NO leftJoin noteUser AND NO NoteUser subquery!
        $portalAclMgrAll = $this->createMock(AclManager::class);
        $portalAclMgrAll->method('check')->willReturn(true);
        $portalAclMgrAll->method('checkScope')->willReturn(true);
        $portalAclMgrAll->method('getLevel')->willReturn(Table::LEVEL_ALL);

        $providerAll = $this->createMock(UserAclManagerProvider::class);
        $providerAll->method('get')->willReturn($portalAclMgrAll);

        $helperAll = new StreamHelper($meta, $portalAclMgrAll, $providerAll);

        $capturedSelects = [];
        $recSvcAll = new StreamRecordService(
            $em,
            $portalUser,
            $aclRestricted,
            $this->createMock(NoteAccessControl::class),
            $helperAll,
            $qhMock,
            $this->createMock(NoteHelper::class),
            $this->createMock(MassNotePreparator::class),
            $this->createMock(SelectBuilderFactory::class),
        );

        $recSvcAll->find('Account', 'acc-1', SearchParams::create());
        $rawAll = $capturedSelects[0]->getRaw();
        $this->assertStringNotContainsString('noteUser', (string) json_encode($rawAll['leftJoins'] ?? []));
        $this->assertStringNotContainsString('id=s', (string) json_encode($rawAll['whereClause'] ?? []), 'Defect 3: Portal Email READ=all needs neither LEFT JOIN nor NoteUser subquery.');
    }

    public function testGlobalRecordServiceFailsClosedOnSoftDeletedRelatedNonEmailEmailIdNonRdbAndMaxSize(): void
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('u-1');
        $user->method('isPortal')->willReturn(false);
        $user->method('isApi')->willReturn(false);
        $user->method('getTeamIdList')->willReturn([]);

        $account = $this->createMock(Entity::class);
        $account->method('getId')->willReturn('acc-1');
        $account->method('getEntityType')->willReturn('Account');

        $secretEmail = $this->createMock(Entity::class);
        $secretEmail->method('getId')->willReturn('em-secret');
        $secretEmail->method('getEntityType')->willReturn(Email::ENTITY_TYPE);

        // 1. EmailReceived with relatedType=Email, relatedId='em-deleted' (soft-deleted -> null) under Email READ=own -> MUST DROP!
        $nDeletedEmail = $this->makeNote('n-em-deleted', Note::TYPE_EMAIL_RECEIVED, [
            'number' => 305,
            'parentType' => 'Account',
            'parentId' => 'acc-1',
            'relatedType' => Email::ENTITY_TYPE,
            'relatedId' => 'em-deleted',
            'data' => (object) ['emailId' => 'em-deleted'],
        ]);
        // 2. EmailReceived with non-Email relatedType='Account' (readable!) but data->emailId='em-secret' (unreadable!) -> MUST DROP!
        $nNonEmailRelated = $this->makeNote('n-em-non-email-rel', Note::TYPE_EMAIL_RECEIVED, [
            'number' => 304,
            'parentType' => 'Account',
            'parentId' => 'acc-1',
            'relatedType' => 'Account',
            'relatedId' => 'acc-1',
            'data' => (object) ['emailId' => 'em-secret'],
        ]);
        // 3. CreateRelated with relatedType='Task', relatedId='task-deleted' (soft-deleted -> null) under Task READ=own -> MUST DROP!
        $nDeletedTask = $this->makeNote('n-task-deleted', Note::TYPE_CREATE_RELATED, [
            'number' => 303,
            'parentType' => 'Account',
            'parentId' => 'acc-1',
            'relatedType' => 'Task',
            'relatedId' => 'task-deleted',
        ]);
        // 4. CreateRelated with relatedType='Case', relatedId='case-deleted' under Case READ=all -> MUST KEEP (BC)!
        $nDeletedCaseAll = $this->makeNote('n-case-deleted-all', Note::TYPE_CREATE_RELATED, [
            'number' => 302,
            'parentType' => 'Account',
            'parentId' => 'acc-1',
            'relatedType' => 'Case',
            'relatedId' => 'case-deleted',
        ]);
        // 5. Note whose parentType is a skipRebuild/non-RDB scope -> MUST DROP!
        $nNonRdbParent = $this->makeNote('n-non-rdb', Note::TYPE_POST, [
            'number' => 301,
            'parentType' => 'VirtualScope',
            'parentId' => 'v-1',
        ]);

        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')->willReturn(true);
        $acl->method('getLevel')->willReturnCallback(static fn (string $s, string $a): string => match ($s) {
            Email::ENTITY_TYPE, 'Task' => Table::LEVEL_OWN,
            default => Table::LEVEL_ALL,
        });
        $acl->method('tryCheck')->willReturnCallback(static fn (Entity $e, string $action): bool => $e->getId() === 'acc-1');

        $meta = $this->createMock(Metadata::class);
        $meta->method('get')->willReturnCallback(static function (mixed $key): mixed {
            if ($key === 'scopes') {
                return [
                    'Account' => ['entity' => true, 'object' => true, 'stream' => true],
                    'Case' => ['entity' => true, 'object' => true, 'stream' => true],
                    'Task' => ['entity' => true, 'object' => true, 'stream' => true],
                    Email::ENTITY_TYPE => ['entity' => true, 'object' => true, 'stream' => false],
                    'VirtualScope' => ['entity' => true, 'object' => true, 'stream' => true, 'skipRebuild' => true],
                ];
            }
            if ($key === ['scopes', 'VirtualScope', 'skipRebuild']) {
                return true;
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
        $sthMock->method('getIterator')->willReturnCallback(static function () use (&$batchCalls, $nDeletedEmail, $nNonEmailRelated, $nDeletedTask, $nDeletedCaseAll, $nNonRdbParent): \ArrayIterator {
            $batchCalls++;

            return $batchCalls === 1
                ? new \ArrayIterator([$nDeletedEmail, $nNonEmailRelated, $nDeletedTask, $nDeletedCaseAll, $nNonRdbParent])
                : new \ArrayIterator([]);
        });

        $rdbRepo = $this->createMock(RDBRepository::class);
        $rdbRepo->method('findBySql')->willReturn($sthMock);
        $nonRdbRepo = $this->createMock(Repository::class);

        $collFactory = $this->createMock(CollectionFactory::class);
        $collFactory->method('create')->willReturnCallback(static fn (?string $t, array $items): EntityCollection => new EntityCollection($items, Note::ENTITY_TYPE));

        $composer = $this->createMock(QueryComposerWrapper::class);
        $composer->method('compose')->willReturn('SELECT 1');

        $em = $this->createMock(EntityManager::class);
        $em->method('hasRepository')->willReturn(true);
        $em->method('getRepository')->willReturnCallback(static fn (string $t): Repository => $t === 'VirtualScope' ? $nonRdbRepo : $rdbRepo);
        $em->method('getEntityById')->willReturnCallback(static fn (string $t, string $id): ?Entity => match ("$t:$id") {
            'Account:acc-1' => $account,
            'Email:em-secret' => $secretEmail,
            default => null,
        });
        $em->method('getQueryBuilder')->willReturnCallback(static fn (): QueryBuilder => new QueryBuilder());
        $em->method('getQueryComposer')->willReturn($composer);
        $em->method('getRDBRepositoryByClass')->with(Note::class)->willReturn($rdbRepo);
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

        $res = $svc->find(SearchParams::create()->withMaxSize(10));
        $keptIds = array_map(static fn (Note $n): string => $n->getId(), [...$res->getCollection()]);

        $this->assertSame(
            ['n-case-deleted-all'],
            $keptIds,
            'Defect 4 / QA #156 HIGH-1 & MEDIUM-1: GlobalRecordService must fail closed on soft-deleted related/Email, non-Email relatedType with unreadable data->emailId, and non-RDB/skipRebuild scopes.'
        );

        // QA #156 MEDIUM-3: maxSize=null must NOT truncate to 0 items!
        $batchCalls = 0;
        $resNoLimit = $svc->find(SearchParams::create());
        $this->assertCount(1, [...$resNoLimit->getCollection()], 'QA #156 MEDIUM-3: GlobalRecordService::find() with maxSize=null must not truncate valid notes to 0.');
    }

    public function testRecordServiceCheckAccessRequiresActionReadInAdditionToActionStream(): void
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('u-1');
        $user->method('isPortal')->willReturn(false);

        $account = $this->createMock(Entity::class);
        $account->method('getId')->willReturn('acc-other');
        $account->method('getEntityType')->willReturn('Account');

        $em = $this->createMock(EntityManager::class);
        $em->method('getEntityById')->with('Account', 'acc-other')->willReturn($account);

        // Role has Account: READ=own (false for acc-other), STREAM=all (true for acc-other)!
        $acl = $this->createMock(Acl::class);
        $acl->method('checkEntity')->willReturnCallback(static fn (Entity $e, string $action): bool => $action === Table::ACTION_STREAM);

        $qhCheck = $this->createMock(QueryHelper::class);
        $qhCheck->method('isValidRdbEntityType')->willReturn(true);

        $recSvc = new StreamRecordService(
            $em,
            $user,
            $acl,
            $this->createMock(NoteAccessControl::class),
            $this->createMock(StreamHelper::class),
            $qhCheck,
            $this->createMock(NoteHelper::class),
            $this->createMock(MassNotePreparator::class),
            $this->createMock(SelectBuilderFactory::class),
        );

        foreach (['find', 'getPinned', 'findAttachments'] as $method) {
            $threw = false;
            try {
                match ($method) {
                    'find' => $recSvc->find('Account', 'acc-other', SearchParams::create()),
                    'getPinned' => $recSvc->getPinned('Account', 'acc-other'),
                    'findAttachments' => $recSvc->findAttachments($account, SearchParams::create()),
                };
            } catch (Forbidden) {
                $threw = true;
            }
            $this->assertTrue($threw, "Defect 5 / QA #156 HIGH-2: RecordService::$method() must throw Forbidden when ACTION_STREAM=true but ACTION_READ=false.");
        }
    }

    public function testFindAttachmentsEnforcesNoteAndEmailAttachmentAclAndScrubsUnreadableAuthors(): void
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('u-1');
        $user->method('isPortal')->willReturn(false);
        $user->method('isSuperAdmin')->willReturn(false);

        $account = $this->createMock(Entity::class);
        $account->method('getId')->willReturn('acc-1');
        $account->method('getEntityType')->willReturn('Account');

        $helper = $this->createMock(StreamHelper::class);
        $helper->method('getOnlyTeamEntityTypeList')->willReturn([]);
        $helper->method('getOnlyOwnEntityTypeList')->willReturn([]);
        $helper->method('getIgnoreScopeList')->willReturn([]);

        // 1. When Note.attachments field is READ-forbidden -> returns empty collection without querying Attachment!
        $aclNoNoteAtt = $this->createMock(Acl::class);
        $aclNoNoteAtt->method('checkScope')->willReturn(true);
        $aclNoNoteAtt->method('checkEntity')->willReturn(true);
        $aclNoNoteAtt->method('getScopeForbiddenFieldList')->willReturnCallback(static fn (string $s): array => $s === Note::ENTITY_TYPE ? [Note::FIELD_ATTACHMENTS] : []);
        $aclNoNoteAtt->method('getScopeForbiddenAttributeList')->willReturn([]);
        $aclNoNoteAtt->method('getScopeForbiddenLinkList')->willReturn([]);
        $aclNoNoteAtt->method('checkField')->willReturnCallback(static fn (string $s, string $f): bool => !($s === Note::ENTITY_TYPE && $f === Note::FIELD_ATTACHMENTS));

        $collFactory = $this->createMock(CollectionFactory::class);
        $collFactory->method('create')->willReturnCallback(static fn (?string $t, array $items = []): EntityCollection => new EntityCollection($items, $t));

        $emNoNoteAtt = $this->createMock(EntityManager::class);
        $emNoNoteAtt->method('getEntityById')->with('Account', 'acc-1')->willReturn($account);
        $emNoNoteAtt->method('getCollectionFactory')->willReturn($collFactory);
        $emNoNoteAtt->expects($this->never())->method('getRDBRepositoryByClass');

        $qhNoNoteAtt = $this->createMock(QueryHelper::class);
        $qhNoNoteAtt->method('isValidRdbEntityType')->willReturn(true);

        $svcNoNoteAtt = new StreamRecordService(
            $emNoNoteAtt,
            $user,
            $aclNoNoteAtt,
            $this->createMock(NoteAccessControl::class),
            $helper,
            $qhNoNoteAtt,
            $this->createMock(NoteHelper::class),
            $this->createMock(MassNotePreparator::class),
            $this->createMock(SelectBuilderFactory::class),
        );
        $resNoNoteAtt = $svcNoNoteAtt->findAttachments($account, SearchParams::create());
        $this->assertCount(0, [...$resNoNoteAtt->getCollection()], 'Defect 5: findAttachments() must return empty when Note.attachments is READ-forbidden.');
        $this->assertSame(0, $resNoNoteAtt->getTotal());

        // 2. When Email.attachments is READ-forbidden -> note subquery MUST exclude EmailReceived/EmailSent,
        //    AND returned attachments with unreadable non-system createdById MUST have createdById/createdByName scrubbed!
        $aclNoEmailAtt = $this->createMock(Acl::class);
        $aclNoEmailAtt->method('checkEntity')->willReturn(true);
        $aclNoEmailAtt->method('checkScope')->willReturn(true);
        $aclNoEmailAtt->method('getLevel')->willReturn(Table::LEVEL_ALL);
        $aclNoEmailAtt->method('getScopeForbiddenFieldList')->willReturnCallback(static fn (string $s): array => $s === Email::ENTITY_TYPE ? ['attachments'] : []);
        $aclNoEmailAtt->method('getScopeForbiddenAttributeList')->willReturnCallback(static fn (string $s): array => $s === Attachment::ENTITY_TYPE ? ['size'] : []);
        $aclNoEmailAtt->method('getScopeForbiddenLinkList')->willReturn([]);
        $aclNoEmailAtt->method('checkField')->willReturnCallback(static fn (string $s, string $f): bool => !($s === Email::ENTITY_TYPE && $f === 'attachments'));
        $aclNoEmailAtt->method('tryCheck')->willReturn(false);

        $attBySecretUser = $this->makeAttachment('att-1', [
            'parentId' => 'note-1',
            'size' => 12345,
            'createdById' => 'u-other-team',
            'createdByName' => 'Secret Author',
        ]);
        $otherUserEntity = $this->createMock(User::class);
        $otherUserEntity->method('getId')->willReturn('u-other-team');
        $otherUserEntity->method('isSystem')->willReturn(false);

        $capturedAttQuery = null;
        $attSb = $this->createMock(RDBSelectBuilder::class);
        $attSb->method('find')->willReturn(new EntityCollection([$attBySecretUser], Attachment::ENTITY_TYPE));
        $attSb->method('count')->willReturn(1);
        $attRepo = $this->createMock(RDBRepository::class);
        $attRepo->method('clone')->willReturnCallback(static function (Select $q) use (&$capturedAttQuery, $attSb): RDBSelectBuilder {
            $capturedAttQuery = $q;

            return $attSb;
        });

        $userSb = $this->createMock(RDBSelectBuilder::class);
        $userSb->method('where')->willReturnSelf();
        $userSb->method('find')->willReturn(new EntityCollection([$otherUserEntity], User::ENTITY_TYPE));
        $userRepo = $this->createMock(RDBRepository::class);
        $userRepo->method('where')->willReturn($userSb);
        $userRepo->method('clone')->willReturn($userSb);

        $notePost = $this->makeNote('note-1', Note::TYPE_POST);
        $noteSb = $this->createMock(RDBSelectBuilder::class);
        $noteSb->method('where')->willReturnSelf();
        $noteSb->method('select')->willReturnSelf();
        $noteSb->method('find')->willReturn(new EntityCollection([$notePost], Note::ENTITY_TYPE));
        $noteRepo = $this->createMock(RDBRepository::class);
        $noteRepo->method('where')->willReturn($noteSb);
        $noteRepo->method('select')->willReturn($noteSb);

        $emAtt = $this->createMock(EntityManager::class);
        $emAtt->method('hasRepository')->willReturn(true);
        $emAtt->method('getRepository')->willReturn($attRepo);
        $emAtt->method('getQueryBuilder')->willReturnCallback(static fn (): QueryBuilder => new QueryBuilder());
        $emAtt->method('getEntityById')->with('Account', 'acc-1')->willReturn($account);
        $emAtt->method('getRDBRepositoryByClass')->willReturnCallback(static fn (string $c): RDBRepository => match ($c) {
            Attachment::class => $attRepo,
            User::class => $userRepo,
            Note::class => $noteRepo,
            default => $attRepo,
        });
        $emAtt->method('getCollectionFactory')->willReturn($collFactory);

        $coreSb = $this->createMock(CoreSelectBuilder::class);
        $coreSb->method('from')->willReturn($coreSb);
        $coreSb->method('withSearchParams')->willReturn($coreSb);
        $coreSb->method('withComplexExpressionsForbidden')->willReturn($coreSb);
        $coreSb->method('withWherePermissionCheck')->willReturn($coreSb);
        $coreSb->method('withAccessControlFilter')->willReturn($coreSb);
        $coreSb->method('buildQueryBuilder')->willReturnCallback(static fn (): SelectBuilder => SelectBuilder::create()->from(Attachment::ENTITY_TYPE));
        $sbf = $this->createMock(SelectBuilderFactory::class);
        $sbf->method('create')->willReturn($coreSb);

        $qh = new QueryHelper($emAtt, $sbf, $this->createMock(AclManager::class), $helper, new Scanner($emAtt));
        $qh->setAcl($aclNoEmailAtt);
        $qh->setUser($user);

        $svcAtt = new StreamRecordService(
            $emAtt,
            $user,
            $aclNoEmailAtt,
            $this->createMock(NoteAccessControl::class),
            $helper,
            $qh,
            $this->createMock(NoteHelper::class),
            $this->createMock(MassNotePreparator::class),
            $sbf,
        );

        $resAtt = $svcAtt->findAttachments($account, SearchParams::create());
        $this->assertInstanceOf(Select::class, $capturedAttQuery);

        $parentSub = $capturedAttQuery->getRaw()['whereClause']['parentId=s'] ?? null;
        $this->assertInstanceOf(Select::class, $parentSub);
        $parentSubJson = (string) json_encode($parentSub->getRaw()['whereClause'] ?? []);
        $this->assertStringContainsString(
            Note::TYPE_EMAIL_RECEIVED,
            $parentSubJson,
            'Defect 5 / QA #156 MEDIUM-2: findAttachments() must exclude EmailReceived/EmailSent notes when Email.attachments is READ-forbidden.'
        );

        $items = [...$resAtt->getCollection()];
        $this->assertCount(1, $items);
        $this->assertFalse($items[0]->has('createdById'), 'Defect 5: findAttachments() must scrub unreadable createdById.');
        $this->assertFalse($items[0]->has('createdByName'), 'Defect 5: findAttachments() must scrub unreadable createdByName.');
        $this->assertFalse($items[0]->has('size'), 'Defect 5: findAttachments() must strip forbidden Attachment attributes.');

        // #158 R1 B1: attachment.createdById in where MUST still trigger User ACL constraint & EmailSent exclusion!
        $attBuilder = SelectBuilder::create()->from(Attachment::ENTITY_TYPE);
        $noteBuilder = SelectBuilder::create()->from(Note::ENTITY_TYPE);
        $prefixedWhere = Item::createBuilder()
            ->setType(WhereItemType::EQUALS)
            ->setAttribute('attachment.createdById')
            ->setValue('u-other-team')
            ->build();
        $qh->applyAttachmentSearchAcl($attBuilder, $noteBuilder, SearchParams::create()->withWhere($prefixedWhere));
        $attWhereJson = (string) json_encode($attBuilder->build()->getRaw()['whereClause'] ?? []);
        $this->assertStringContainsString(
            'createdById=s',
            $attWhereJson,
            '#158 R1 B1: attachment.createdById in where must enforce User ACL constraint.'
        );

        // #158 R1 B1: isUserFromTeams on attachment.createdBy with User.teams forbidden MUST throw Forbidden!
        $aclNoUserTeams = $this->createMock(Acl::class);
        $aclNoUserTeams->method('checkScope')->willReturn(true);
        $aclNoUserTeams->method('getLevel')->willReturn(Table::LEVEL_ALL);
        $aclNoUserTeams->method('getScopeForbiddenFieldList')->willReturnCallback(static fn (string $s): array => $s === User::ENTITY_TYPE ? ['teams'] : []);
        $aclNoUserTeams->method('getScopeForbiddenAttributeList')->willReturn([]);
        $aclNoUserTeams->method('getScopeForbiddenLinkList')->willReturnCallback(static fn (string $s): array => $s === User::ENTITY_TYPE ? ['teams'] : []);
        $aclNoUserTeams->method('checkField')->willReturnCallback(static fn (string $s, string $f): bool => !($s === User::ENTITY_TYPE && $f === 'teams'));

        $qhNoTeams = new QueryHelper($emAtt, $sbf, $this->createMock(AclManager::class), $helper, new Scanner($emAtt));
        $qhNoTeams->setAcl($aclNoUserTeams);
        $qhNoTeams->setUser($user);
        $prefixedTeamsWhere = Item::createBuilder()
            ->setType('isUserFromTeams')
            ->setAttribute('attachment.createdBy')
            ->setValue(['team-1'])
            ->build();
        $teamsForbidden = false;
        try {
            $qhNoTeams->applyAttachmentSearchAcl(
                SelectBuilder::create()->from(Attachment::ENTITY_TYPE),
                SelectBuilder::create()->from(Note::ENTITY_TYPE),
                SearchParams::create()->withWhere($prefixedTeamsWhere),
            );
        } catch (Forbidden) {
            $teamsForbidden = true;
        }
        $this->assertTrue($teamsForbidden, '#158 R1 B1: isUserFromTeams on attachment.createdBy must enforce User.teams ACL.');

        // #158 R1 NB: ordering findAttachments() by forbidden Attachment attribute ('size') MUST throw Forbidden!
        $orderForbidden = false;
        try {
            $svcAtt->findAttachments($account, SearchParams::create()->withOrderBy('size'));
        } catch (Forbidden) {
            $orderForbidden = true;
        }
        $this->assertTrue($orderForbidden, '#158 R1 NB: findAttachments() must reject orderBy on a forbidden Attachment attribute.');

        // #158 R2 B1: ordering findAttachments() by bare link 'createdBy' / 'attachment.createdBy' when User.name is READ-forbidden
        //             MUST throw Forbidden (Order\Applier sorts link fields by User firstName/lastName!).
        $aclNoUserName = $this->createMock(Acl::class);
        $aclNoUserName->method('checkScope')->willReturn(true);
        $aclNoUserName->method('getLevel')->willReturn(Table::LEVEL_ALL);
        $aclNoUserName->method('getScopeForbiddenFieldList')->willReturnCallback(static fn (string $s): array => $s === User::ENTITY_TYPE ? ['name'] : []);
        $aclNoUserName->method('getScopeForbiddenAttributeList')->willReturnCallback(static fn (string $s): array => $s === User::ENTITY_TYPE ? ['name'] : []);
        $aclNoUserName->method('getScopeForbiddenLinkList')->willReturn([]);
        $aclNoUserName->method('checkField')->willReturnCallback(static fn (string $s, string $f): bool => !($s === User::ENTITY_TYPE && $f === 'name'));

        $qhNoUserName = new QueryHelper($emAtt, $sbf, $this->createMock(AclManager::class), $helper, new Scanner($emAtt));
        $qhNoUserName->setAcl($aclNoUserName);
        $qhNoUserName->setUser($user);
        foreach (['createdBy', 'attachment.createdBy'] as $orderAttr) {
            $sortByLinkForbidden = false;
            try {
                $qhNoUserName->applyAttachmentSearchAcl(
                    SelectBuilder::create()->from(Attachment::ENTITY_TYPE),
                    SelectBuilder::create()->from(Note::ENTITY_TYPE),
                    SearchParams::create()->withOrderBy($orderAttr),
                );
            } catch (Forbidden) {
                $sortByLinkForbidden = true;
            }
            $this->assertTrue($sortByLinkForbidden, "#158 R2 B1: orderBy='$orderAttr' must throw Forbidden when User.name is READ-forbidden.");
        }
    }
}
