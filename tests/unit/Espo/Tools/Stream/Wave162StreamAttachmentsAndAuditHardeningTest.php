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

use Espo\Classes\Acl\Attachment\AccessChecker as AttachmentAccessChecker;
use Espo\Core\Acl;
use Espo\Core\Acl\DefaultAccessChecker;
use Espo\Core\Acl\ScopeData;
use Espo\Core\Acl\Table;
use Espo\Core\AclManager;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Exceptions\NotFound;
use Espo\Core\Field\LinkParent;
use Espo\Core\InjectableFactory;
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
use Espo\Core\ORM\EntityManager as CoreEntityManager;
use Espo\ORM\EntityManager;
use Espo\ORM\Query\Select;
use Espo\ORM\Query\SelectBuilder;
use Espo\ORM\QueryBuilder;
use Espo\ORM\Repository\RDBRepository;
use Espo\ORM\Repository\RDBSelectBuilder;
use Espo\ORM\Repository\Repository;
use Espo\Tools\Stream\MassNotePreparator;
use Espo\Tools\Stream\NoteAccessControl;
use Espo\Tools\Stream\RecordService as StreamRecordService;
use Espo\Tools\Stream\RecordService\Helper as StreamHelper;
use Espo\Tools\Stream\RecordService\NoteHelper;
use Espo\Tools\Stream\RecordService\QueryHelper;
use Espo\Tools\Stream\Service as StreamService;
use PHPUnit\Framework\TestCase;

class Wave162StreamAttachmentsAndAuditHardeningTest extends TestCase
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
                        'type' => ['type' => Entity::VARCHAR],
                        'targetType' => ['type' => Entity::VARCHAR],
                        'parentType' => ['type' => Entity::VARCHAR],
                        'parentId' => ['type' => Entity::FOREIGN_ID],
                        'relatedType' => ['type' => Entity::VARCHAR],
                        'relatedId' => ['type' => Entity::FOREIGN_ID],
                        'data' => ['type' => Entity::JSON_OBJECT],
                        'isInternal' => ['type' => Entity::BOOL],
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
                'relatedType' => ['type' => Entity::VARCHAR],
                'relatedId' => ['type' => Entity::FOREIGN_ID],
                'field' => ['type' => Entity::VARCHAR],
                'createdAt' => ['type' => Entity::DATETIME],
                'createdById' => ['type' => Entity::FOREIGN_ID],
                'createdByName' => ['type' => Entity::VARCHAR],
            ],
        ]);
        $att->set(array_merge(['id' => $id, 'name' => 'file.pdf', 'parentType' => Note::ENTITY_TYPE], $extra));
        $att->setAsFetched();

        return $att;
    }

    public function testQa158High1AttachmentAccessCheckerEnforcesLiveEmailSurvivalAndAcl(): void
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('u-1');
        $user->method('isPortal')->willReturn(false);

        $account = $this->createMock(Entity::class);
        $account->method('getId')->willReturn('acc-1');
        $account->method('getEntityType')->willReturn('Account');

        $secretEmail = $this->createMock(Entity::class);
        $secretEmail->method('getId')->willReturn('em-secret');
        $secretEmail->method('getEntityType')->willReturn(Email::ENTITY_TYPE);

        $okEmail = $this->createMock(Entity::class);
        $okEmail->method('getId')->willReturn('em-ok');
        $okEmail->method('getEntityType')->willReturn(Email::ENTITY_TYPE);

        $noteDeletedEmail = $this->makeNote('note-em-deleted', Note::TYPE_EMAIL_RECEIVED, [
            'parentType' => 'Account',
            'parentId' => 'acc-1',
            'relatedType' => Email::ENTITY_TYPE,
            'relatedId' => 'em-deleted',
            'data' => (object) ['emailId' => 'em-deleted'],
        ]);

        $noteUnreadableEmail = $this->makeNote('note-em-secret', Note::TYPE_EMAIL_SENT, [
            'parentType' => 'Account',
            'parentId' => 'acc-1',
            'relatedType' => Email::ENTITY_TYPE,
            'relatedId' => 'em-secret',
            'data' => (object) ['emailId' => 'em-secret'],
        ]);

        $noteNonEmailRelatedWithSecretEmailId = $this->makeNote('note-em-data-only', Note::TYPE_EMAIL_RECEIVED, [
            'parentType' => 'Account',
            'parentId' => 'acc-1',
            'relatedType' => 'Account',
            'relatedId' => 'acc-1',
            'data' => (object) ['emailId' => 'em-secret'],
        ]);

        $noteNoEmailRef = $this->makeNote('note-em-empty', Note::TYPE_EMAIL_RECEIVED, [
            'parentType' => 'Account',
            'parentId' => 'acc-1',
            'data' => (object) [],
        ]);

        $noteOkEmail = $this->makeNote('note-em-ok', Note::TYPE_EMAIL_RECEIVED, [
            'parentType' => 'Account',
            'parentId' => 'acc-1',
            'relatedType' => Email::ENTITY_TYPE,
            'relatedId' => 'em-ok',
            'data' => (object) ['emailId' => 'em-ok'],
        ]);

        $notePost = $this->makeNote('note-post', Note::TYPE_POST, [
            'parentType' => 'Account',
            'parentId' => 'acc-1',
        ]);

        $rdbRepo = $this->createMock(RDBRepository::class);
        $em = $this->createMock(CoreEntityManager::class);
        $em->method('hasRepository')->willReturn(true);
        $em->method('getRepository')->willReturn($rdbRepo);
        $em->method('getEntityById')->willReturnCallback(
            static fn (string $t, string $id): ?Entity => match ("$t:$id") {
                'Account:acc-1' => $account,
                'Email:em-secret' => $secretEmail,
                'Email:em-ok' => $okEmail,
                'Note:note-em-deleted' => $noteDeletedEmail,
                'Note:note-em-secret' => $noteUnreadableEmail,
                'Note:note-em-data-only' => $noteNonEmailRelatedWithSecretEmailId,
                'Note:note-em-empty' => $noteNoEmailRef,
                'Note:note-em-ok' => $noteOkEmail,
                'Note:note-post' => $notePost,
                default => null,
            }
        );

        $emailAttachmentsForbidden = false;
        $aclMgr = $this->createMock(AclManager::class);
        $aclMgr->method('checkEntityStream')->willReturn(true);
        $aclMgr->method('checkEntity')->willReturn(true);
        $aclMgr->method('checkScope')->willReturn(true);
        $aclMgr->method('getScopeForbiddenFieldList')->willReturnCallback(
            static function (User $u, string $s) use (&$emailAttachmentsForbidden): array {
                return ($emailAttachmentsForbidden && $s === Email::ENTITY_TYPE) ? ['attachments'] : [];
            }
        );
        $aclMgr->method('getScopeForbiddenAttributeList')->willReturn([]);
        $aclMgr->method('getScopeForbiddenLinkList')->willReturn([]);
        $aclMgr->method('checkField')->willReturnCallback(
            static function (User $u, string $s, string $f) use (&$emailAttachmentsForbidden): bool {
                return !($emailAttachmentsForbidden && $s === Email::ENTITY_TYPE && $f === 'attachments');
            }
        );
        $aclMgr->method('tryCheck')->willReturnCallback(
            static fn (User $u, Entity $e, ?string $a = null): bool => in_array($e->getId(), ['em-ok', 'acc-1'], true)
        );

        $defaultChecker = $this->createMock(DefaultAccessChecker::class);
        $defaultChecker->method('checkEntityRead')->willReturn(true);

        $streamService = $this->createMock(StreamService::class);
        $streamService->method('checkIsEnabled')->willReturn(true);

        $checker = new AttachmentAccessChecker($defaultChecker, $aclMgr, $em, $streamService);
        $scopeData = ScopeData::fromRaw(true);

        $makeCheckerAtt = function (string $id, string $noteId): Attachment {
            $att = $this->createMock(Attachment::class);
            $att->method('getId')->willReturn($id);
            $att->method('getParentType')->willReturn(Note::ENTITY_TYPE);
            $att->method('getParent')->willReturn(LinkParent::create(Note::ENTITY_TYPE, $noteId));
            $att->method('getRelatedType')->willReturn(null);
            $att->method('getRelated')->willReturn(null);
            $att->method('getTargetField')->willReturn(null);

            return $att;
        };

        $this->assertFalse(
            $checker->checkEntityRead($user, $makeCheckerAtt('att-del', 'note-em-deleted'), $scopeData),
            'QA #158 HIGH-1: Attachment on soft-deleted Email note MUST be denied (must not fall through to defaultAccessChecker).'
        );
        $this->assertFalse(
            $checker->checkEntityRead($user, $makeCheckerAtt('att-sec', 'note-em-secret'), $scopeData),
            'QA #158 HIGH-1: Attachment on unreadable EmailSent note MUST be denied.'
        );
        $this->assertFalse(
            $checker->checkEntityRead($user, $makeCheckerAtt('att-data', 'note-em-data-only'), $scopeData),
            'QA #158 HIGH-1: Attachment on Email note with non-Email relatedType and unreadable data->emailId MUST be denied.'
        );
        $this->assertFalse(
            $checker->checkEntityRead($user, $makeCheckerAtt('att-empty', 'note-em-empty'), $scopeData),
            'QA #158 HIGH-1: Attachment on Email note without any emailId/relatedId MUST be denied.'
        );

        // Positive control: live readable Email + readable Email.attachments -> allowed.
        $this->assertTrue(
            $checker->checkEntityRead($user, $makeCheckerAtt('att-ok', 'note-em-ok'), $scopeData),
            'Positive control: Attachment on live readable Email note MUST be allowed.'
        );

        // Email.attachments field forbidden -> denied even for readable Email!
        $emailAttachmentsForbidden = true;
        $this->assertFalse(
            $checker->checkEntityRead($user, $makeCheckerAtt('att-ok2', 'note-em-ok'), $scopeData),
            'QA #158 HIGH-1: Attachment on Email note MUST be denied when Email.attachments field is READ-forbidden.'
        );
        $emailAttachmentsForbidden = false;

        // Positive control: non-email Post note on readable Account -> allowed.
        $this->assertTrue(
            $checker->checkEntityRead($user, $makeCheckerAtt('att-post', 'note-post'), $scopeData),
            'Positive control: Attachment on Post note MUST remain allowed.'
        );
    }

    public function testQa158High1FindAttachmentsFiltersDeletedAndUnreadableEmailsBeforeCountAndPagination(): void
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('u-1');
        $user->method('isPortal')->willReturn(false);
        $user->method('isSuperAdmin')->willReturn(false);

        $account = $this->createMock(Entity::class);
        $account->method('getId')->willReturn('acc-1');
        $account->method('getEntityType')->willReturn('Account');

        $okEmail = $this->createMock(Entity::class);
        $okEmail->method('getId')->willReturn('em-ok');
        $okEmail->method('getEntityType')->willReturn(Email::ENTITY_TYPE);

        $secretEmail = $this->createMock(Entity::class);
        $secretEmail->method('getId')->willReturn('em-secret');
        $secretEmail->method('getEntityType')->willReturn(Email::ENTITY_TYPE);

        $noteDeletedEmail = $this->makeNote('note-1-del', Note::TYPE_EMAIL_RECEIVED, [
            'relatedType' => Email::ENTITY_TYPE,
            'relatedId' => 'em-deleted',
            'data' => (object) ['emailId' => 'em-deleted'],
        ]);
        $noteSecretEmail = $this->makeNote('note-2-sec', Note::TYPE_EMAIL_SENT, [
            'relatedType' => Email::ENTITY_TYPE,
            'relatedId' => 'em-secret',
            'data' => (object) ['emailId' => 'em-secret'],
        ]);
        $noteOkEmail = $this->makeNote('note-3-ok', Note::TYPE_EMAIL_RECEIVED, [
            'relatedType' => Email::ENTITY_TYPE,
            'relatedId' => 'em-ok',
            'data' => (object) ['emailId' => 'em-ok'],
        ]);

        $acl = $this->createMock(Acl::class);
        $acl->method('checkEntity')->willReturn(true);
        $acl->method('checkScope')->willReturn(true);
        $acl->method('getLevel')->willReturnCallback(
            static fn (string $s, string $a): string => $s === Email::ENTITY_TYPE ? Table::LEVEL_OWN : Table::LEVEL_ALL
        );
        $acl->method('getScopeForbiddenFieldList')->willReturn([]);
        $acl->method('getScopeForbiddenAttributeList')->willReturn([]);
        $acl->method('getScopeForbiddenLinkList')->willReturn([]);
        $acl->method('checkField')->willReturn(true);
        $acl->method('tryCheck')->willReturnCallback(
            static fn (Entity $e, ?string $a = null): bool => $e->getId() === 'em-ok'
        );

        $aclMgr = $this->createMock(AclManager::class);
        $aclMgr->method('checkScope')->willReturn(true);
        $aclMgr->method('getLevel')->willReturnCallback(
            static fn (User $u, string $s, string $a): string => $s === Email::ENTITY_TYPE ? Table::LEVEL_OWN : Table::LEVEL_ALL
        );

        $helper = $this->createMock(StreamHelper::class);
        $helper->method('getOnlyTeamEntityTypeList')->willReturn([]);
        $helper->method('getOnlyOwnEntityTypeList')->willReturn([]);
        $helper->method('getIgnoreScopeList')->willReturn([]);

        $capturedAttQuery = null;
        $attOk = $this->makeAttachment('att-ok', ['parentId' => 'note-3-ok']);
        $attSb = $this->createMock(RDBSelectBuilder::class);
        $attSb->method('find')->willReturn(new EntityCollection([$attOk], Attachment::ENTITY_TYPE));
        $attSb->method('count')->willReturn(1);
        $attRepo = $this->createMock(RDBRepository::class);
        $attRepo->method('clone')->willReturnCallback(static function (Select $q) use (&$capturedAttQuery, $attSb): RDBSelectBuilder {
            $capturedAttQuery = $q;

            return $attSb;
        });

        // Candidate Email notes batch (1st page returns all 3 candidates; next keyset page returns empty).
        $noteCandidateCall = 0;
        $noteCloneSb = $this->createMock(RDBSelectBuilder::class);
        $noteCloneSb->method('find')->willReturnCallback(static function () use (&$noteCandidateCall, $noteDeletedEmail, $noteSecretEmail, $noteOkEmail): EntityCollection {
            $noteCandidateCall++;

            return $noteCandidateCall === 1
                ? new EntityCollection([$noteDeletedEmail, $noteSecretEmail, $noteOkEmail], Note::ENTITY_TYPE)
                : new EntityCollection([], Note::ENTITY_TYPE);
        });
        $noteWhereSb = $this->createMock(RDBSelectBuilder::class);
        $noteWhereSb->method('select')->willReturnSelf();
        $noteWhereSb->method('where')->willReturnSelf();
        $noteWhereSb->method('find')->willReturn(new EntityCollection([$noteDeletedEmail, $noteSecretEmail, $noteOkEmail], Note::ENTITY_TYPE));

        $noteRepo = $this->createMock(RDBRepository::class);
        $noteRepo->method('clone')->willReturn($noteCloneSb);
        $noteRepo->method('select')->willReturn($noteWhereSb);
        $noteRepo->method('where')->willReturn($noteWhereSb);

        // Live Email repo returns em-ok & em-secret (em-deleted is absent because soft-deleted!).
        $emailSb = $this->createMock(RDBSelectBuilder::class);
        $emailSb->method('where')->willReturnSelf();
        $emailSb->method('find')->willReturn(new EntityCollection([$okEmail, $secretEmail], Email::ENTITY_TYPE));
        $emailRepo = $this->createMock(RDBRepository::class);
        $emailRepo->method('where')->willReturn($emailSb);

        $em = $this->createMock(EntityManager::class);
        $em->method('hasRepository')->willReturn(true);
        $em->method('getRepository')->willReturnCallback(static fn (string $t): RDBRepository => match ($t) {
            Email::ENTITY_TYPE => $emailRepo,
            Note::ENTITY_TYPE => $noteRepo,
            default => $attRepo,
        });
        $em->method('getRDBRepository')->willReturnCallback(static fn (string $t): RDBRepository => match ($t) {
            Email::ENTITY_TYPE => $emailRepo,
            Note::ENTITY_TYPE => $noteRepo,
            default => $attRepo,
        });
        $em->method('getRDBRepositoryByClass')->willReturnCallback(static fn (string $c): RDBRepository => match ($c) {
            Attachment::class => $attRepo,
            Note::class => $noteRepo,
            Email::class => $emailRepo,
            default => $attRepo,
        });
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
            'note-1-del',
            $parentSubJson,
            'QA #158 HIGH-1: findAttachments() must exclude soft-deleted Email note IDs from note subquery before find() and count().'
        );
        $this->assertStringContainsString(
            'note-2-sec',
            $parentSubJson,
            'QA #158 HIGH-1: findAttachments() must exclude live-unreadable Email note IDs from note subquery before find() and count().'
        );
        $this->assertStringNotContainsString(
            'note-3-ok',
            $parentSubJson,
            'Positive control: readable live Email note ID must NOT be excluded.'
        );
    }

    public function testQa158M2FindAttachmentsWhitelistsAttachmentWhereAndOrderByAttributes(): void
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('u-1');
        $user->method('isPortal')->willReturn(false);
        $user->method('isSuperAdmin')->willReturn(false);

        $account = $this->createMock(Entity::class);
        $account->method('getId')->willReturn('acc-1');
        $account->method('getEntityType')->willReturn('Account');

        $acl = $this->createMock(Acl::class);
        $acl->method('checkEntity')->willReturn(true);
        $acl->method('checkScope')->willReturn(true);
        $acl->method('getLevel')->willReturn(Table::LEVEL_ALL);
        $acl->method('getScopeForbiddenFieldList')->willReturn([]);
        $acl->method('getScopeForbiddenAttributeList')->willReturn([]);
        $acl->method('getScopeForbiddenLinkList')->willReturn([]);
        $acl->method('checkField')->willReturn(true);

        $helper = $this->createMock(StreamHelper::class);
        $helper->method('getOnlyTeamEntityTypeList')->willReturn([]);
        $helper->method('getOnlyOwnEntityTypeList')->willReturn([]);
        $helper->method('getIgnoreScopeList')->willReturn([]);

        $attSb = $this->createMock(RDBSelectBuilder::class);
        $attSb->method('find')->willReturn(new EntityCollection([], Attachment::ENTITY_TYPE));
        $attSb->method('count')->willReturn(0);
        $attRepo = $this->createMock(RDBRepository::class);
        $attRepo->method('clone')->willReturn($attSb);

        $noteSb = $this->createMock(RDBSelectBuilder::class);
        $noteSb->method('find')->willReturn(new EntityCollection([], Note::ENTITY_TYPE));
        $noteRepo = $this->createMock(RDBRepository::class);
        $noteRepo->method('clone')->willReturn($noteSb);

        $em = $this->createMock(EntityManager::class);
        $em->method('hasRepository')->willReturn(true);
        $em->method('getRepository')->willReturn($attRepo);
        $em->method('getRDBRepository')->willReturn($attRepo);
        $em->method('getRDBRepositoryByClass')->willReturnCallback(static fn (string $c): RDBRepository => match ($c) {
            Note::class => $noteRepo,
            default => $attRepo,
        });
        $em->method('getEntityById')->with('Account', 'acc-1')->willReturn($account);
        $em->method('getQueryBuilder')->willReturnCallback(static fn (): QueryBuilder => new QueryBuilder());

        $coreSb = $this->createMock(CoreSelectBuilder::class);
        $coreSb->method('from')->willReturn($coreSb);
        $coreSb->method('forUser')->willReturn($coreSb);
        $coreSb->method('withSearchParams')->willReturn($coreSb);
        $coreSb->method('withComplexExpressionsForbidden')->willReturn($coreSb);
        $coreSb->method('withWherePermissionCheck')->willReturn($coreSb);
        $coreSb->method('withAccessControlFilter')->willReturn($coreSb);
        $coreSb->method('buildQueryBuilder')->willReturnCallback(static fn (): SelectBuilder => SelectBuilder::create()->from(Attachment::ENTITY_TYPE));
        $sbf = $this->createMock(SelectBuilderFactory::class);
        $sbf->method('create')->willReturn($coreSb);

        $aclMgr = $this->createMock(AclManager::class);
        $aclMgr->method('checkScope')->willReturn(true);
        $aclMgr->method('getLevel')->willReturn(Table::LEVEL_ALL);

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

        $forbiddenWhereProbes = [
            'storageFilePath' => Item::createBuilder()->setType(WhereItemType::CONTAINS)->setAttribute('storageFilePath')->setValue('/var')->build(),
            'attachment.storage' => Item::createBuilder()->setType(WhereItemType::EQUALS)->setAttribute('attachment.storage')->setValue('EspoUploadDir')->build(),
            'role' => Item::createBuilder()->setType(WhereItemType::EQUALS)->setAttribute('role')->setValue('Attachment')->build(),
            'relatedId' => Item::createBuilder()->setType(WhereItemType::EQUALS)->setAttribute('relatedId')->setValue('rel-1')->build(),
            'OR(sourceId)' => Item::createBuilder()->setType(WhereItemType::OR)->setValue([
                Item::createBuilder()->setType(WhereItemType::EQUALS)->setAttribute('name')->setValue('a.pdf')->build(),
                Item::createBuilder()->setType(WhereItemType::EQUALS)->setAttribute('sourceId')->setValue('src-1')->build(),
            ])->build(),
            'parent.post' => Item::createBuilder()->setType(WhereItemType::CONTAINS)->setAttribute('parent.post')->setValue('secret')->build(),
        ];

        foreach ($forbiddenWhereProbes as $label => $whereItem) {
            $threw = false;
            try {
                $svc->findAttachments($account, SearchParams::create()->withWhere($whereItem));
            } catch (Forbidden) {
                $threw = true;
            }
            $this->assertTrue($threw, "QA #158 M2: findAttachments() must reject non-whitelisted Attachment where probe '$label'.");
        }

        foreach (['storageFilePath', 'attachment.relatedId', 'role', 'sourceId'] as $forbiddenOrder) {
            $threw = false;
            try {
                $svc->findAttachments($account, SearchParams::create()->withOrderBy($forbiddenOrder));
            } catch (Forbidden) {
                $threw = true;
            }
            $this->assertTrue($threw, "QA #158 M2: findAttachments() must reject non-whitelisted Attachment orderBy '$forbiddenOrder'.");
        }

        // Positive control: whitelisted Attachment filters & sorts MUST continue to work.
        $allowedWhere = Item::createBuilder()
            ->setType(WhereItemType::AND)
            ->setValue([
                Item::createBuilder()->setType(WhereItemType::CONTAINS)->setAttribute('name')->setValue('invoice')->build(),
                Item::createBuilder()->setType(WhereItemType::EQUALS)->setAttribute('type')->setValue('application/pdf')->build(),
            ])
            ->build();
        $resAllowed = $svc->findAttachments(
            $account,
            SearchParams::create()->withWhere($allowedWhere)->withOrderBy('createdAt')
        );
        $this->assertSame(0, $resAllowed->getTotal());
    }

    public function testQa158M3EmailReadOwnPreservesOwnReadableEmailSentAuthorAndAllowsCreatedByFilter(): void
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('u-1');
        $user->method('isPortal')->willReturn(false);
        $user->method('isSuperAdmin')->willReturn(false);
        $user->method('isSystem')->willReturn(false);

        $account = $this->createMock(Entity::class);
        $account->method('getId')->willReturn('acc-1');
        $account->method('getEntityType')->willReturn('Account');

        $ownEmail = $this->createMock(Entity::class);
        $ownEmail->method('getId')->willReturn('em-own');
        $ownEmail->method('getEntityType')->willReturn(Email::ENTITY_TYPE);

        $ownEmailNote = $this->makeNote('note-em-own', Note::TYPE_EMAIL_SENT, [
            'relatedType' => Email::ENTITY_TYPE,
            'relatedId' => 'em-own',
            'data' => (object) ['emailId' => 'em-own'],
        ]);

        $attOwnSent = $this->makeAttachment('att-own-sent', [
            'parentId' => 'note-em-own',
            'createdById' => 'u-1',
            'createdByName' => 'Alice Own',
        ]);

        // Email READ = own, Email.from READ = yes, User READ = own (can read self u-1).
        $acl = $this->createMock(Acl::class);
        $acl->method('checkEntity')->willReturn(true);
        $acl->method('checkScope')->willReturn(true);
        $acl->method('getLevel')->willReturnCallback(
            static fn (string $s, string $a): string => match ($s) {
                Email::ENTITY_TYPE, User::ENTITY_TYPE => Table::LEVEL_OWN,
                default => Table::LEVEL_ALL,
            }
        );
        $acl->method('getScopeForbiddenFieldList')->willReturn([]);
        $acl->method('getScopeForbiddenAttributeList')->willReturn([]);
        $acl->method('getScopeForbiddenLinkList')->willReturn([]);
        $acl->method('checkField')->willReturn(true);
        $acl->method('tryCheck')->willReturnCallback(
            static fn (Entity $e, ?string $a = null): bool => in_array($e->getId(), ['em-own', 'u-1'], true)
        );

        $aclMgr = $this->createMock(AclManager::class);
        $aclMgr->method('checkScope')->willReturn(true);
        $aclMgr->method('getLevel')->willReturnCallback(
            static fn (User $u, string $s, string $a): string => match ($s) {
                Email::ENTITY_TYPE, User::ENTITY_TYPE => Table::LEVEL_OWN,
                default => Table::LEVEL_ALL,
            }
        );

        $helper = $this->createMock(StreamHelper::class);
        $helper->method('getOnlyTeamEntityTypeList')->willReturn([]);
        $helper->method('getOnlyOwnEntityTypeList')->willReturn([]);
        $helper->method('getIgnoreScopeList')->willReturn([]);

        $attSb = $this->createMock(RDBSelectBuilder::class);
        $attSb->method('find')->willReturn(new EntityCollection([$attOwnSent], Attachment::ENTITY_TYPE));
        $attSb->method('count')->willReturn(1);
        $attRepo = $this->createMock(RDBRepository::class);
        $attRepo->method('clone')->willReturn($attSb);

        $noteCloneCall = 0;
        $noteCloneSb = $this->createMock(RDBSelectBuilder::class);
        $noteCloneSb->method('find')->willReturnCallback(static function () use (&$noteCloneCall, $ownEmailNote): EntityCollection {
            $noteCloneCall++;

            return $noteCloneCall === 1
                ? new EntityCollection([$ownEmailNote], Note::ENTITY_TYPE)
                : new EntityCollection([], Note::ENTITY_TYPE);
        });
        $noteWhereSb = $this->createMock(RDBSelectBuilder::class);
        $noteWhereSb->method('select')->willReturnSelf();
        $noteWhereSb->method('where')->willReturnSelf();
        $noteWhereSb->method('find')->willReturn(new EntityCollection([$ownEmailNote], Note::ENTITY_TYPE));
        $noteRepo = $this->createMock(RDBRepository::class);
        $noteRepo->method('clone')->willReturn($noteCloneSb);
        $noteRepo->method('select')->willReturn($noteWhereSb);
        $noteRepo->method('where')->willReturn($noteWhereSb);

        $emailSb = $this->createMock(RDBSelectBuilder::class);
        $emailSb->method('where')->willReturnSelf();
        $emailSb->method('find')->willReturn(new EntityCollection([$ownEmail], Email::ENTITY_TYPE));
        $emailRepo = $this->createMock(RDBRepository::class);
        $emailRepo->method('where')->willReturn($emailSb);

        $userSb = $this->createMock(RDBSelectBuilder::class);
        $userSb->method('find')->willReturn(new EntityCollection([$user], User::ENTITY_TYPE));
        $userRepo = $this->createMock(RDBRepository::class);
        $userRepo->method('clone')->willReturn($userSb);

        $em = $this->createMock(EntityManager::class);
        $em->method('hasRepository')->willReturn(true);
        $em->method('getRepository')->willReturnCallback(static fn (string $t): RDBRepository => match ($t) {
            Email::ENTITY_TYPE => $emailRepo,
            Note::ENTITY_TYPE => $noteRepo,
            User::ENTITY_TYPE => $userRepo,
            default => $attRepo,
        });
        $em->method('getRDBRepository')->willReturnCallback(static fn (string $t): RDBRepository => match ($t) {
            Email::ENTITY_TYPE => $emailRepo,
            Note::ENTITY_TYPE => $noteRepo,
            User::ENTITY_TYPE => $userRepo,
            default => $attRepo,
        });
        $em->method('getRDBRepositoryByClass')->willReturnCallback(static fn (string $c): RDBRepository => match ($c) {
            Attachment::class => $attRepo,
            Note::class => $noteRepo,
            Email::class => $emailRepo,
            User::class => $userRepo,
            default => $attRepo,
        });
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

        // 1. applyAttachmentSearchAcl with Email READ=own + Email.from readable must NOT blanket-exclude EmailSent notes!
        $attBuilder = SelectBuilder::create()->from(Attachment::ENTITY_TYPE);
        $noteBuilder = SelectBuilder::create()->from(Note::ENTITY_TYPE);
        $createdByWhere = Item::createBuilder()
            ->setType(WhereItemType::EQUALS)
            ->setAttribute('createdById')
            ->setValue('u-1')
            ->build();
        $qh->applyAttachmentSearchAcl($attBuilder, $noteBuilder, SearchParams::create()->withWhere($createdByWhere));
        $noteWhereJson = (string) json_encode($noteBuilder->build()->getRaw()['whereClause'] ?? []);
        $this->assertStringNotContainsString(
            Note::TYPE_EMAIL_SENT,
            $noteWhereJson,
            'QA #158 M3: applyAttachmentSearchAcl() under Email READ=own with readable Email.from must NOT blanket-exclude own EmailSent attachments.'
        );

        // 2. findAttachments() must preserve own readable EmailSent attachment author under Email READ=own!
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

        $res = $svc->findAttachments($account, SearchParams::create());
        $items = [...$res->getCollection()];
        $this->assertCount(1, $items);
        $this->assertSame(
            'u-1',
            $items[0]->get('createdById'),
            'QA #158 M3: findAttachments() under Email READ=own must preserve createdById for user\'s own readable EmailSent attachment.'
        );
        $this->assertSame(
            'Alice Own',
            $items[0]->get('createdByName'),
            'QA #158 M3: findAttachments() under Email READ=own must preserve createdByName for user\'s own readable EmailSent attachment.'
        );
    }

    public function testQa158M4SuperParentRelatedGuardSkipsRedundantOnlyTeamWhenReadOwnAndStreamTeam(): void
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

        // Case: READ=own, STREAM=team (READ is already strictly narrower than STREAM; no onlyTeam filter on Case).
        // Opportunity: READ=team, STREAM=own (STREAM IS strictly narrower than READ -> must apply both READ and onlyOwn!).
        $aclMgr = $this->createMock(AclManager::class);
        $aclMgr->method('checkReadOnlyTeam')->willReturnCallback(static fn (User $u, string $s): bool => $s === 'Opportunity');
        $aclMgr->method('checkReadOnlyOwn')->willReturnCallback(static fn (User $u, string $s): bool => $s === 'Case');
        $aclMgr->method('getLevel')->willReturnCallback(static fn (User $u, string $s, string $a): string => match ("$s:$a") {
            'Case:read' => Table::LEVEL_OWN,
            'Case:stream' => Table::LEVEL_TEAM,
            'Opportunity:read' => Table::LEVEL_TEAM,
            'Opportunity:stream' => Table::LEVEL_OWN,
            default => Table::LEVEL_ALL,
        });
        $aclMgr->method('createUserAcl')->willReturn($this->createMock(Acl::class));

        $helper = new StreamHelper($meta, $aclMgr, $this->createMock(UserAclManagerProvider::class));

        $rdbRepo = $this->createMock(RDBRepository::class);
        $em = $this->createMock(CoreEntityManager::class);
        $em->method('hasRepository')->willReturn(true);
        $em->method('getRepository')->willReturn($rdbRepo);

        $lastFrom = Note::ENTITY_TYPE;
        $coreSb = $this->createMock(CoreSelectBuilder::class);
        $coreSb->method('from')->willReturnCallback(static function (string $t) use ($coreSb, &$lastFrom): CoreSelectBuilder {
            $lastFrom = $t;

            return $coreSb;
        });
        $coreSb->method('forUser')->willReturn($coreSb);
        $coreSb->method('withAccessControlFilter')->willReturn($coreSb);
        $coreSb->method('buildQueryBuilder')->willReturnCallback(static fn (): SelectBuilder => SelectBuilder::create()->from($lastFrom)->where(['readAclTag' => $lastFrom]));
        $sbf = $this->createMock(SelectBuilderFactory::class);
        $sbf->method('create')->willReturn($coreSb);

        $streamFiltersApplied = [];
        $filterFactory = $this->createMock(AccessControlFilterFactory::class);
        // Simulate Case lacking 'onlyTeam' (e.g., entity without teams field) while Opportunity has 'onlyOwn'.
        $filterFactory->method('has')->willReturnCallback(
            static fn (string $e, string $name): bool => $name === 'mandatory' || ($e === 'Opportunity' && $name === 'onlyOwn')
        );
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

        $guard = $qh->buildSuperParentRelatedGuard($user);
        $this->assertNotNull($guard);
        $whereJson = (string) json_encode($guard->getRaw());

        $this->assertStringContainsString(
            "'Case'",
            $whereJson,
            'QA #158 M4: Case with READ=own, STREAM=team must NOT be dropped even when onlyTeam filter is absent.'
        );
        $this->assertNotContains(
            'Case:onlyTeam',
            $streamFiltersApplied,
            'QA #158 M4: Redundant onlyTeam stream filter must NOT be applied when READ=own is already strictly narrower than STREAM=team.'
        );
        $this->assertContains(
            'Opportunity:onlyOwn',
            $streamFiltersApplied,
            'QA #158 M4: Opportunity with READ=team, STREAM=own MUST apply onlyOwn stream filter.'
        );

        // R2 Blocker 1: Portal level READ='account' (or 'contact') with STREAM='own' MUST still apply onlyOwn!
        $portalMeta = $this->createMock(Metadata::class);
        $portalMeta->method('get')->willReturnCallback(static function (mixed $key): mixed {
            if ($key === 'scopes') {
                return [
                    'Account' => ['entity' => true, 'object' => true],
                    'Case' => ['entity' => true, 'object' => true],
                ];
            }

            return null;
        });
        $portalAclMgr = $this->createMock(AclManager::class);
        $portalAclMgr->method('checkReadOnlyTeam')->willReturn(false);
        $portalAclMgr->method('checkReadOnlyOwn')->willReturn(false);
        $portalAclMgr->method('getLevel')->willReturnCallback(static fn (User $u, string $s, string $a): string => match ("$s:$a") {
            'Case:read' => 'account',
            'Case:stream' => Table::LEVEL_OWN,
            default => Table::LEVEL_ALL,
        });
        $portalAclMgr->method('createUserAcl')->willReturn($this->createMock(Acl::class));

        $portalStreamFilters = [];
        $portalFilterFactory = $this->createMock(AccessControlFilterFactory::class);
        $portalFilterFactory->method('has')->willReturn(true);
        $portalFilterFactory->method('create')->willReturnCallback(function (string $e, User $u, string $name) use (&$portalStreamFilters): AccessControlFilter {
            $portalStreamFilters[] = "$e:$name";
            $f = $this->createMock(AccessControlFilter::class);
            $f->method('apply')->willReturnCallback(static function (SelectBuilder $b) use ($e, $name): void {
                $b->where(["stream_{$e}_{$name}" => true]);
            });

            return $f;
        });
        $portalInj = $this->createMock(InjectableFactory::class);
        $portalInj->method('createWithBinding')->willReturn($portalFilterFactory);

        $portalHelper = new StreamHelper($portalMeta, $portalAclMgr, $this->createMock(UserAclManagerProvider::class));
        $qhPortal = new QueryHelper($em, $sbf, $portalAclMgr, $portalHelper, new Scanner($em));
        $qhPortal->setInjectableFactory($portalInj);
        $qhPortal->setMetadata($portalMeta);

        $portalGuard = $qhPortal->buildSuperParentRelatedGuard($user);
        $this->assertNotNull($portalGuard);
        $this->assertContains(
            'Case:onlyOwn',
            $portalStreamFilters,
            'R2 B1: Case with Portal READ=account and STREAM=own MUST apply Case:onlyOwn stream filter.'
        );
    }

    public function testQa158Low7RecordServiceCheckAccessRejectsNonRdbAndSkipRebuildScopes(): void
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('u-1');
        $user->method('isPortal')->willReturn(false);

        $virtualEntity = $this->createMock(Entity::class);
        $virtualEntity->method('getId')->willReturn('v-1');
        $virtualEntity->method('getEntityType')->willReturn('VirtualScope');

        $nonRdbRepo = $this->createMock(Repository::class);
        $em = $this->createMock(EntityManager::class);
        $em->method('hasRepository')->willReturnCallback(static fn (string $s): bool => $s === 'VirtualScope');
        $em->method('getRepository')->willReturn($nonRdbRepo);
        $em->expects($this->never())->method('getEntityById');

        $meta = $this->createMock(Metadata::class);
        $meta->method('get')->willReturnCallback(
            static fn (mixed $k): mixed => $k === ['scopes', 'VirtualScope', 'skipRebuild'] ? true : null
        );

        $acl = $this->createMock(Acl::class);
        $qh = new QueryHelper(
            $em,
            $this->createMock(SelectBuilderFactory::class),
            $this->createMock(AclManager::class),
            $this->createMock(StreamHelper::class),
            new Scanner($em),
        );
        $qh->setMetadata($meta);
        $qh->setAcl($acl);
        $qh->setUser($user);

        $svc = new StreamRecordService(
            $em,
            $user,
            $acl,
            $this->createMock(NoteAccessControl::class),
            $this->createMock(StreamHelper::class),
            $qh,
            $this->createMock(NoteHelper::class),
            $this->createMock(MassNotePreparator::class),
            $this->createMock(SelectBuilderFactory::class),
        );

        foreach ([
            'find(VirtualScope)' => static fn () => $svc->find('VirtualScope', 'v-1', SearchParams::create()),
            'getPinned(NonExistentScope)' => static fn () => $svc->getPinned('NonExistentScope', 'id-1'),
            'findAttachments(VirtualScope)' => static fn () => $svc->findAttachments($virtualEntity, SearchParams::create()),
        ] as $label => $call) {
            $threwNotFound = false;
            try {
                $call();
            } catch (NotFound) {
                $threwNotFound = true;
            }
            $this->assertTrue($threwNotFound, "QA #158 LOW-7: $label must fail closed with NotFound before calling getEntityById().");
        }
    }

    public function testR1BlockersAttachmentParentDenialNoFallthroughTextFilterAndCreatedByWhitelist(): void
    {
        // R1 Blocker 1: Attachment\AccessChecker must return false (NOT null falling through to defaultAccessChecker!)
        // when Note's parent is missing/deleted or fails READ/STREAM, or when Portal user views isInternal Note!
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('u-1');
        $user->method('isPortal')->willReturn(false);

        $portalUser = $this->createMock(User::class);
        $portalUser->method('getId')->willReturn('u-portal');
        $portalUser->method('isPortal')->willReturn(true);

        $account = $this->createMock(Entity::class);
        $account->method('getId')->willReturn('acc-1');
        $account->method('getEntityType')->willReturn('Account');

        $noteOnAccount = $this->makeNote('note-acc', Note::TYPE_POST, [
            'parentType' => 'Account',
            'parentId' => 'acc-1',
        ]);
        $noteOnDeletedParent = $this->makeNote('note-del-parent', Note::TYPE_POST, [
            'parentType' => 'Account',
            'parentId' => 'acc-deleted',
        ]);
        $noteInternal = $this->makeNote('note-internal', Note::TYPE_POST, [
            'parentType' => 'Account',
            'parentId' => 'acc-1',
            'isInternal' => true,
        ]);

        $rdbRepo = $this->createMock(RDBRepository::class);
        $em = $this->createMock(CoreEntityManager::class);
        $em->method('hasRepository')->willReturn(true);
        $em->method('getRepository')->willReturn($rdbRepo);
        $em->method('getEntityById')->willReturnCallback(
            static fn (string $t, string $id): ?Entity => match ("$t:$id") {
                'Account:acc-1' => $account,
                'Note:note-acc' => $noteOnAccount,
                'Note:note-del-parent' => $noteOnDeletedParent,
                'Note:note-internal' => $noteInternal,
                default => null,
            }
        );

        // User has Account STREAM=true but READ=false (and Portal has both true on acc-1).
        $aclMgr = $this->createMock(AclManager::class);
        $aclMgr->method('getScopeForbiddenFieldList')->willReturn([]);
        $aclMgr->method('getScopeForbiddenAttributeList')->willReturn([]);
        $aclMgr->method('getScopeForbiddenLinkList')->willReturn([]);
        $aclMgr->method('checkField')->willReturn(true);
        $aclMgr->method('checkEntityStream')->willReturn(true);
        $aclMgr->method('checkEntity')->willReturnCallback(
            static fn (User $u, Entity $e, ?string $action = null): bool => $u->isPortal()
        );

        // defaultAccessChecker returns TRUE (as for acl:false Attachment!) to verify no fallthrough!
        $defaultChecker = $this->createMock(DefaultAccessChecker::class);
        $defaultChecker->method('checkEntityRead')->willReturn(true);

        $streamService = $this->createMock(StreamService::class);
        $streamService->method('checkIsEnabled')->willReturn(true);

        $checker = new AttachmentAccessChecker($defaultChecker, $aclMgr, $em, $streamService);
        $scopeData = ScopeData::fromRaw(true);

        $makeAtt = function (string $id, string $noteId): Attachment {
            $att = $this->createMock(Attachment::class);
            $att->method('getId')->willReturn($id);
            $att->method('getParentType')->willReturn(Note::ENTITY_TYPE);
            $att->method('getParent')->willReturn(LinkParent::create(Note::ENTITY_TYPE, $noteId));
            $att->method('getRelatedType')->willReturn(null);
            $att->method('getRelated')->willReturn(null);
            $att->method('getTargetField')->willReturn(null);

            return $att;
        };

        $this->assertFalse(
            $checker->checkEntityRead($user, $makeAtt('att-noread', 'note-acc'), $scopeData),
            'R1 B1: Note parent READ denial MUST return false (must not fall through to defaultAccessChecker).'
        );
        $this->assertFalse(
            $checker->checkEntityRead($user, $makeAtt('att-delp', 'note-del-parent'), $scopeData),
            'R1 B1: Soft-deleted Note parent MUST return false (must not fall through to defaultAccessChecker).'
        );
        $this->assertFalse(
            $checker->checkEntityRead($portalUser, $makeAtt('att-int', 'note-internal'), $scopeData),
            'R1 NB4: Portal user MUST be denied downloading attachment on isInternal Note.'
        );

        // R1 Blocker 2 & 3: QueryHelper::checkAttachmentSearchParams()
        $qh = new QueryHelper(
            $em,
            $this->createMock(SelectBuilderFactory::class),
            $aclMgr,
            $this->createMock(StreamHelper::class),
            new Scanner($em),
        );

        // R1 B2: textFilter with non-empty attribute ('id') MUST still be blocked when Attachment.name is forbidden!
        $textFilterWithAttr = Item::createBuilder()
            ->setType('textFilter')
            ->setAttribute('id')
            ->setValue('secret')
            ->build();
        $threwB2 = false;
        try {
            $qh->checkAttachmentSearchParams(
                SearchParams::create()->withWhere($textFilterWithAttr),
                ['name'],
                ['name'],
                [],
            );
        } catch (Forbidden) {
            $threwB2 = true;
        }
        $this->assertTrue($threwB2, 'R1 B2: textFilter with attribute=id must NOT bypass Attachment.name forbidden check.');

        // R1 B3a: Over-permissive createdBy.* (e.g. createdBy.isActive, createdBy.authMethod, createdBy.teams.id) MUST be rejected!
        foreach (['createdBy.isActive', 'createdBy.authMethod', 'createdBy.teams.id', 'attachment.createdBy.type'] as $badAttr) {
            $threw = false;
            try {
                $qh->checkAttachmentSearchParams(
                    SearchParams::create()->withWhere(
                        Item::createBuilder()->setType(WhereItemType::EQUALS)->setAttribute($badAttr)->setValue('x')->build()
                    ),
                    [],
                    [],
                    [],
                );
            } catch (Forbidden) {
                $threw = true;
            }
            $this->assertTrue($threw, "R1 B3a: Non-allowlisted attribute '$badAttr' must throw Forbidden.");
        }

        // R1 B3b: Forbidden Attachment.createdBy field must block createdByGender in where/orderBy,
        //         and forbidden Attachment.createdByName attr must block createdBy.name / createdBy.firstName!
        $threwB3Order = false;
        try {
            $qh->checkAttachmentSearchParams(
                SearchParams::create()->withOrderBy('createdByGender'),
                [],
                ['createdBy'],
                [],
            );
        } catch (Forbidden) {
            $threwB3Order = true;
        }
        $this->assertTrue($threwB3Order, 'R1 B3b: orderBy=createdByGender must throw Forbidden when Attachment.createdBy field is forbidden.');

        $threwB3Name = false;
        try {
            $qh->checkAttachmentSearchParams(
                SearchParams::create()->withWhere(
                    Item::createBuilder()->setType(WhereItemType::EQUALS)->setAttribute('createdBy.firstName')->setValue('Alice')->build()
                ),
                ['createdByName'],
                [],
                [],
            );
        } catch (Forbidden) {
            $threwB3Name = true;
        }
        $this->assertTrue($threwB3Name, 'R1 B3b: where createdBy.firstName must throw Forbidden when Attachment.createdByName is forbidden.');
    }
}
