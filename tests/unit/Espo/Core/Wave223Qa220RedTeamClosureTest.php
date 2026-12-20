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

use Espo\Classes\Acl\Attachment\AccessChecker as InternalAttachmentAccessChecker;
use Espo\Classes\AclPortal\Attachment\AccessChecker as PortalAttachmentAccessChecker;
use Espo\Core\Acl;
use Espo\Core\Acl\AccessChecker\ScopeChecker;
use Espo\Core\Acl\DefaultAccessChecker;
use Espo\Core\Acl\ScopeData;
use Espo\Core\Acl\Table;
use Espo\Core\AclManager;
use Espo\Core\ApplicationState;
use Espo\Core\Binding\BindingContainer;
use Espo\Core\FieldProcessing\Relation\LinkMultipleSaver;
use Espo\Core\FileStorage\Manager as FileStorageManager;
use Espo\Core\HookManager;
use Espo\Core\InjectableFactory;
use Espo\Core\Job\JobSchedulerFactory;
use Espo\Core\Mail\Importer\AutoReplyDetector;
use Espo\Core\Mail\Importer\Data as ImporterData;
use Espo\Core\Mail\Importer\DefaultImporter;
use Espo\Core\Mail\Importer\DefaultParentFinder;
use Espo\Core\Mail\Importer\DuplicateFinder;
use Espo\Core\Mail\Importer\EmailSaver;
use Espo\Core\Mail\Importer\ParentFinder;
use Espo\Tools\Email\GroupFolderApplier;
use Espo\Core\Mail\Message as MailMessage;
use Espo\Core\Mail\ParserFactory;
use Espo\Core\Mail\Parsers\MailMimeParser;
use Espo\Core\Notification\AssignmentNotificator;
use Espo\Core\Notification\AssignmentNotificatorFactory;
use Espo\Core\ORM\EntityFactory;
use Espo\Core\ORM\EntityManager;
use Espo\Core\Portal\Acl as PortalAcl;
use Espo\Core\Portal\Acl\DefaultAccessChecker as PortalDefaultAccessChecker;
use Espo\Core\Portal\AclManager as PortalAclManager;
use Espo\Core\Select\AccessControl\Applier as AccessControlApplier;
use Espo\Core\Select\AccessControl\DefaultPortalFilterResolver;
use Espo\Core\Select\AccessControl\Filter as AccessControlFilter;
use Espo\Core\Select\AccessControl\FilterFactory as AccessControlFilterFactory;
use Espo\Core\Select\AccessControl\FilterResolverFactory as AccessControlFilterResolverFactory;
use Espo\Core\Select\SelectBuilder as CoreSelectBuilder;
use Espo\Core\Select\SelectBuilderFactory;
use Espo\Core\Utils\Config;
use Espo\Core\Utils\Id\RecordIdGenerator;
use Espo\Core\Utils\Metadata;
use Espo\Core\Utils\SystemUser;
use Espo\Entities\Attachment;
use Espo\Entities\Email;
use Espo\Entities\User;
use Espo\Modules\Crm\Entities\Contact;
use Espo\ORM\Defs;
use Espo\ORM\Defs\EntityDefs;
use Espo\ORM\Defs\FieldDefs;
use Espo\ORM\Entity;
use Espo\ORM\EntityCollection;
use Espo\ORM\Exceptions\DeadlockException;
use Espo\ORM\Mapper\RDBMapper;
use Espo\ORM\Query\Select;
use Espo\ORM\Query\SelectBuilder;
use Espo\ORM\QueryBuilder;
use Espo\ORM\Repository\RDBRepository;
use Espo\ORM\Repository\RDBSelectBuilder;
use Espo\ORM\TransactionManager;
use Espo\Repositories\Attachment as AttachmentRepository;
use Espo\Repositories\Email as EmailRepository;
use Espo\Tools\Notification\RecordService as NotificationRecordService;
use Espo\Tools\Stream\Service as StreamService;
use PDO;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;
use RuntimeException;

class Wave223Qa220RedTeamClosureTest extends TestCase
{
    public function testHigh1AttachmentAccessCheckerBlocksSpoofedFieldEnforcesWysiwygAndSingularName(): void
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('u-1');
        $user->method('isAdmin')->willReturn(false);
        $user->method('isEffectiveAdmin')->willReturn(false);
        $user->method('isSuperAdmin')->willReturn(false);
        $user->method('isPortal')->willReturn(false);

        $portalUser = $this->createMock(User::class);
        $portalUser->method('getId')->willReturn('u-portal');
        $portalUser->method('isAdmin')->willReturn(false);
        $portalUser->method('isEffectiveAdmin')->willReturn(false);
        $portalUser->method('isSuperAdmin')->willReturn(false);
        $portalUser->method('isPortal')->willReturn(true);

        $metadataMap = [
            'Document' => [
                'name' => ['type' => 'varchar'],
                'file' => ['type' => 'file'],
            ],
            'Template' => [
                'name' => ['type' => 'varchar'],
                'body' => ['type' => 'wysiwyg'],
                'header' => ['type' => 'wysiwyg'],
                'footer' => ['type' => 'wysiwyg'],
            ],
            'KnowledgeBaseArticle' => [
                'name' => ['type' => 'varchar'],
                'body' => ['type' => 'wysiwyg'],
                'attachments' => ['type' => 'attachmentMultiple'],
            ],
        ];

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')->willReturnCallback(
            static function ($path) use ($metadataMap): mixed {
                if (is_array($path) && ($path[0] ?? null) === 'entityDefs' && ($path[2] ?? null) === 'fields') {
                    return $metadataMap[$path[1] ?? ''] ?? null;
                }
                return null;
            }
        );

        // 1a. Document.file read=no, attachment spoofed with field='name' -> MUST DENY (internal & portal).
        $doc = $this->createOwnerEntity('Document', 'doc-1', ['fileId' => 'att-doc-1']);
        $attDocSpoof = $this->createAttachmentEntity('att-doc-1', 'u-other', [
            'relatedType' => 'Document',
            'relatedId' => 'doc-1',
            'field' => 'name',
            'role' => Attachment::ROLE_ATTACHMENT,
        ]);

        foreach (['internal', 'portal'] as $mode) {
            [$checker, $actor] = $this->createAttachmentChecker(
                mode: $mode,
                user: $mode === 'portal' ? $portalUser : $user,
                ownersByKey: ['Document:doc-1' => $doc],
                metadata: $metadata,
                forbiddenFieldsByScope: ['Document' => ['file']]
            );

            $this->assertFalse(
                $checker->checkEntityRead($actor, $attDocSpoof, ScopeData::fromRaw(true)),
                "HIGH-1a ($mode): Spoofed field='name' on Document must not bypass Document.file read=no."
            );
            $this->assertFalse(
                $checker->checkEntityEdit($actor, $attDocSpoof, ScopeData::fromRaw(true)),
                "HIGH-1a ($mode): Spoofed field='name' on Document must not bypass Document.file edit=no."
            );
        }

        // 1b. Pure-wysiwyg Template with body read=no, inline attachment (field=null) embedded in body -> MUST DENY.
        $tpl = $this->createOwnerEntity('Template', 'tpl-1', [
            'body' => '<p><img src="?entryPoint=attachment&amp;id=att-tpl-1"></p>',
            'header' => '<p>public header</p>',
            'footer' => '<p>public footer</p>',
        ]);
        $attTpl = $this->createAttachmentEntity('att-tpl-1', 'u-other', [
            'relatedType' => 'Template',
            'relatedId' => 'tpl-1',
            'field' => null,
            'role' => Attachment::ROLE_INLINE_ATTACHMENT,
        ]);

        foreach (['internal', 'portal'] as $mode) {
            [$checker, $actor] = $this->createAttachmentChecker(
                mode: $mode,
                user: $mode === 'portal' ? $portalUser : $user,
                ownersByKey: ['Template:tpl-1' => $tpl],
                metadata: $metadata,
                forbiddenFieldsByScope: ['Template' => ['body']]
            );

            $this->assertFalse(
                $checker->checkEntityRead($actor, $attTpl, ScopeData::fromRaw(true)),
                "HIGH-1b ($mode): Pure-wysiwyg Template inline attachment must NOT fail open when Template.body is read=no."
            );
        }

        // 1c. Mixed KnowledgeBaseArticle: body=read:no, attachments=read:yes -> inline attachment MUST DENY;
        //     and vice versa (body=read:yes, attachments=read:no) -> inline attachment MUST ALLOW!
        $kba = $this->createOwnerEntity('KnowledgeBaseArticle', 'kba-1', [
            'body' => '<img src="?entryPoint=attachment&id=att-kba-inline">',
        ]);
        $attKbaInline = $this->createAttachmentEntity('att-kba-inline', 'u-other', [
            'relatedType' => 'KnowledgeBaseArticle',
            'relatedId' => 'kba-1',
            'field' => null,
            'role' => Attachment::ROLE_INLINE_ATTACHMENT,
        ]);

        foreach (['internal', 'portal'] as $mode) {
            [$checkerDeny, $actor] = $this->createAttachmentChecker(
                mode: $mode,
                user: $mode === 'portal' ? $portalUser : $user,
                ownersByKey: ['KnowledgeBaseArticle:kba-1' => $kba],
                metadata: $metadata,
                forbiddenFieldsByScope: ['KnowledgeBaseArticle' => ['body']]
            );
            $this->assertFalse(
                $checkerDeny->checkEntityRead($actor, $attKbaInline, ScopeData::fromRaw(true)),
                "HIGH-1c ($mode): KBA inline attachment must check wysiwyg body, not attachments."
            );

            [$checkerAllow, $actorAllow] = $this->createAttachmentChecker(
                mode: $mode,
                user: $mode === 'portal' ? $portalUser : $user,
                ownersByKey: ['KnowledgeBaseArticle:kba-1' => $kba],
                metadata: $metadata,
                forbiddenFieldsByScope: ['KnowledgeBaseArticle' => ['attachments']]
            );
            $this->assertTrue(
                $checkerAllow->checkEntityRead($actorAllow, $attKbaInline, ScopeData::fromRaw(true)),
                "HIGH-1c ($mode): KBA inline attachment must stay readable when body is allowed and attachments is read=no."
            );
        }

        // 1d. Singular attribute '$field . Name' ('fileName') in forbidden attribute list -> MUST DENY.
        $attDocValidField = $this->createAttachmentEntity('att-doc-2', 'u-other', [
            'relatedType' => 'Document',
            'relatedId' => 'doc-1',
            'field' => 'file',
            'role' => Attachment::ROLE_ATTACHMENT,
        ]);

        foreach (['internal', 'portal'] as $mode) {
            [$checkerAttr, $actor] = $this->createAttachmentChecker(
                mode: $mode,
                user: $mode === 'portal' ? $portalUser : $user,
                ownersByKey: ['Document:doc-1' => $doc],
                metadata: $metadata,
                forbiddenAttrsByScope: ['Document' => ['fileName']]
            );
            $this->assertFalse(
                $checkerAttr->checkEntityRead($actor, $attDocValidField, ScopeData::fromRaw(true)),
                "HIGH-1d ($mode): Forbidden singular attribute 'fileName' must deny access."
            );
        }

        // 1e. Multi-field ACTION_EDIT: shared attachment referenced by both publicFile (edit=yes) and secretFile (edit=no)
        //     with field='publicFile' MUST deny edit (internal & portal).
        $multiDocMetadata = $this->createMock(Metadata::class);
        $multiDocMetadata->method('get')->willReturnCallback(
            static function ($path): mixed {
                if (is_array($path) && ($path[0] ?? null) === 'entityDefs' && ($path[2] ?? null) === 'fields') {
                    return match ($path[1] ?? '') {
                        'MultiDoc' => [
                            'publicFile' => ['type' => 'file'],
                            'secretFile' => ['type' => 'file'],
                        ],
                        'Document' => [
                            'name' => ['type' => 'varchar'],
                            'file' => ['type' => 'file'],
                        ],
                        default => null,
                    };
                }
                return null;
            }
        );

        $multiDoc = $this->createOwnerEntity('MultiDoc', 'mdoc-1', [
            'publicFileId' => 'att-shared',
            'secretFileId' => 'att-shared',
        ]);
        $attShared = $this->createAttachmentEntity('att-shared', 'u-other', [
            'relatedType' => 'MultiDoc',
            'relatedId' => 'mdoc-1',
            'field' => 'publicFile',
            'role' => Attachment::ROLE_ATTACHMENT,
        ]);

        // 1f. Mismatched role (ROLE_INLINE_ATTACHMENT) on pure-file Document with file=read:no -> MUST DENY read!
        $attMismatchedRole = $this->createAttachmentEntity('att-doc-1', 'u-other', [
            'relatedType' => 'Document',
            'relatedId' => 'doc-1',
            'field' => null,
            'role' => Attachment::ROLE_INLINE_ATTACHMENT,
        ]);

        foreach (['internal', 'portal'] as $mode) {
            [$checkerMulti, $actorMulti] = $this->createAttachmentChecker(
                mode: $mode,
                user: $mode === 'portal' ? $portalUser : $user,
                ownersByKey: [
                    'MultiDoc:mdoc-1' => $multiDoc,
                    'Document:doc-1' => $doc,
                ],
                metadata: $multiDocMetadata,
                forbiddenFieldsByScope: [
                    'MultiDoc' => ['secretFile'],
                    'Document' => ['file'],
                ]
            );

            $this->assertTrue(
                $checkerMulti->checkEntityRead($actorMulti, $attShared, ScopeData::fromRaw(true)),
                "HIGH-1e ($mode): Shared attachment read via allowed field='publicFile' must be permitted."
            );
            $this->assertFalse(
                $checkerMulti->checkEntityEdit($actorMulti, $attShared, ScopeData::fromRaw(true)),
                "HIGH-1e ($mode): Shared attachment referenced by edit=no secretFile must deny edit even when field='publicFile'."
            );
            $this->assertFalse(
                $checkerMulti->checkEntityRead($actorMulti, $attMismatchedRole, ScopeData::fromRaw(true)),
                "HIGH-1f ($mode): Mismatched inline role on pure-file Document must still enforce matched file field ACL."
            );
        }
    }

    public function testMedium1NotificationRecordServiceBooleanScopeWithRealDefaultPortalFilterResolver(): void
    {
        $portalUser = $this->createMock(User::class);
        $portalUser->method('getId')->willReturn('u-portal');
        $portalUser->method('isPortal')->willReturn(true);
        $portalUser->method('isEffectiveAdmin')->willReturn(false);
        $portalUser->method('isSuperAdmin')->willReturn(false);

        $portalAcl = $this->createMock(PortalAcl::class);
        $portalAcl->method('checkScope')->willReturnCallback(
            static fn (string $scope, ?string $action = null): bool => $scope === 'CustomPortalDoc'
        );
        $portalAcl->method('getLevel')->willReturn(Table::LEVEL_NO);
        $portalAcl->method('checkReadNo')->willReturn(true); // Boolean ScopeData::fromRaw(true) -> getLevel(READ) === LEVEL_NO!

        $portalAclManager = $this->createMock(PortalAclManager::class);

        $customMandatoryFilter = new class implements AccessControlFilter {
            public function apply(SelectBuilder $queryBuilder): void
            {
                $queryBuilder->where(['isPublished' => true]);
            }
        };
        $customMandatoryClass = $customMandatoryFilter::class;

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')->willReturnCallback(
            static fn (mixed $path): mixed => match ($path) {
                'scopes', ['scopes'] => [
                    'CustomPortalDoc' => [
                        'entity' => true,
                        'stream' => true,
                        'acl' => true,
                        // aclPortal omitted -> Portal boolean scope
                    ],
                ],
                ['selectDefs', 'CustomPortalDoc', 'accessControlFilterClassNameMap', 'mandatory'] => $customMandatoryClass,
                default => null,
            }
        );

        $injectableFactory = $this->createMock(InjectableFactory::class);
        $injectableFactory->method('createWithBinding')->willReturnCallback(
            function (string $className, BindingContainer $binding) use (
                $metadata,
                $portalAclManager,
                $portalAcl,
                $customMandatoryFilter,
                $customMandatoryClass,
                $injectableFactory
            ): object {
                if ($className === AccessControlFilterFactory::class) {
                    return new AccessControlFilterFactory(
                        $injectableFactory,
                        $metadata,
                        $portalAclManager,
                        $portalAcl
                    );
                }
                if ($className === $customMandatoryClass) {
                    return $customMandatoryFilter;
                }
                if ($className === DefaultPortalFilterResolver::class) {
                    return new DefaultPortalFilterResolver('CustomPortalDoc', $portalAcl);
                }
                if ($className === \Espo\Core\Select\AccessControl\Filters\No::class) {
                    return new \Espo\Core\Select\AccessControl\Filters\No();
                }

                throw new RuntimeException("Unexpected createWithBinding: $className");
            }
        );

        // Wire a REAL DefaultPortalFilterResolver + AccessControl\Applier into SelectBuilderFactory
        // so the bug (DefaultPortalFilterResolver -> checkReadNo() -> Filters\No -> WHERE id IS NULL) reproduces faithfully!
        $realResolverFactory = new AccessControlFilterResolverFactory(
            $injectableFactory,
            $metadata,
            $portalAclManager,
            $portalAcl
        );
        $realFilterFactory = new AccessControlFilterFactory(
            $injectableFactory,
            $metadata,
            $portalAclManager,
            $portalAcl
        );
        $realApplier = new AccessControlApplier(
            'CustomPortalDoc',
            $portalUser,
            $realFilterFactory,
            $realResolverFactory
        );

        $coreSb = $this->createMock(CoreSelectBuilder::class);
        $coreSb->method('from')->willReturnSelf();
        $coreSb->method('forUser')->willReturnSelf();
        $coreSb->method('withAccessControlFilter')->willReturnSelf();
        $coreSb->method('buildQueryBuilder')->willReturnCallback(
            static function () use ($realApplier): SelectBuilder {
                $qb = SelectBuilder::create()->from('CustomPortalDoc');
                $realApplier->apply($qb);
                return $qb;
            }
        );

        $sbf = $this->createMock(SelectBuilderFactory::class);
        $sbf->method('create')->willReturn($coreSb);

        $em = $this->createMock(EntityManager::class);
        $em->method('hasRepository')->willReturn(true);
        $em->method('getRepository')->willReturn($this->createMock(RDBRepository::class));

        $ref = new ReflectionClass(NotificationRecordService::class);
        /** @var NotificationRecordService $svc */
        $svc = $ref->newInstanceWithoutConstructor();
        foreach ([
            'currentUser' => $portalUser,
            'acl' => $portalAcl,
            'aclManager' => $portalAclManager,
            'metadata' => $metadata,
            'entityManager' => $em,
            'selectBuilderFactory' => $sbf,
            'config' => $this->createMock(Config::class),
            'injectableFactory' => $injectableFactory,
        ] as $prop => $val) {
            $ref->getProperty($prop)->setValue($svc, $val);
        }

        $method = new ReflectionMethod(NotificationRecordService::class, 'buildNoteParentAclGuard');
        $guard = $method->invoke($svc, $portalUser);

        // Extract the CustomPortalDoc Select subquery from the generated WhereItem.
        $subQueries = [];
        $collect = static function (mixed $node) use (&$collect, &$subQueries): void {
            if ($node instanceof Select) {
                $subQueries[] = $node;
                return;
            }
            if ($node instanceof \Espo\ORM\Query\Part\WhereItem) {
                $collect($node->getRaw());
                return;
            }
            if (is_array($node)) {
                foreach ($node as $v) {
                    $collect($v);
                }
            }
        };
        $collect($guard);

        $docQueries = array_values(array_filter(
            $subQueries,
            static fn (Select $q): bool => $q->getFrom() === 'CustomPortalDoc'
        ));
        $this->assertCount(1, $docQueries, 'Expected CustomPortalDoc parentId subquery.');

        $rawWhere = $docQueries[0]->getRaw()['whereClause'] ?? [];
        $this->assertArrayNotHasKey(
            'id',
            $rawWhere,
            'MEDIUM-1: Boolean scope subquery must NOT hit DefaultPortalFilterResolver checkReadNo() -> Filters\\No (id => null).'
        );
        $this->assertSame(
            true,
            $rawWhere['isPublished'] ?? null,
            'MEDIUM-1: Custom mandatory filter on boolean scope must still be applied.'
        );
    }

    public function testMedium2AttachmentRepositoryUnlinksNewlyStoredFileOnInsertFailureAndOuterRollback(): void
    {
        // 2a. Non-tx INSERT failure: RDBRepository rollback clears $attachment->id to null,
        //     yet AttachmentRepository MUST unlink the newly written file!
        $unlinkedNonTx = [];
        [$repoNonTx, $attNonTx] = $this->createAttachmentRepoFixture(
            inTransaction: false,
            insertThrows: true,
            refCountOnCheck: 0,
            unlinkedIds: $unlinkedNonTx
        );

        try {
            $repoNonTx->save($attNonTx);
            $this->fail('Expected INSERT exception.');
        } catch (RuntimeException $e) {
            $this->assertSame('Simulated DB INSERT failure', $e->getMessage());
        }

        $this->assertFalse($attNonTx->hasId(), 'Sanity: RDBRepository rollback cleared entity ID to null.');
        $this->assertSame(
            ['att-stored-1'],
            $unlinkedNonTx,
            'MEDIUM-2a: AttachmentRepository must unlink newly stored file when non-tx INSERT fails.'
        );

        // 2b. Outer transaction rollback after successful saveEntity():
        //     RemoveFile afterCommitCallback would be discarded, so AttachmentRepository's afterRollbackCallback MUST unlink!
        $unlinkedRollback = [];
        [$repoTx, $attTx, $txManager] = $this->createAttachmentRepoFixture(
            inTransaction: true,
            insertThrows: false,
            refCountOnCheck: 0,
            unlinkedIds: $unlinkedRollback
        );

        $txManager->start();
        $repoTx->save($attTx);
        $this->assertSame([], $unlinkedRollback, 'File must not be unlinked while transaction is still open.');

        $txManager->rollback();
        $this->assertSame(
            ['att-stored-1'],
            $unlinkedRollback,
            'MEDIUM-2b: AttachmentRepository must unlink newly stored file when enclosing transaction rolls back.'
        );

        // 2c. Inside active tx, INSERT succeeds (uncommitted refCount=1), then afterSave hook throws;
        //     save() catch sees uncommitted row (MUST NOT permanently mark cleaned=true!), then outer rollback unlinks!
        $unlinkedAfterSaveFail = [];
        $currentRefCount = 0;
        [$repoAfterSave, $attAfterSave, $txAfterSave] = $this->createAttachmentRepoFixture(
            inTransaction: true,
            insertThrows: false,
            refCountOnCheck: 0,
            unlinkedIds: $unlinkedAfterSaveFail,
            afterSaveThrows: true,
            dynamicRefCount: $currentRefCount
        );

        $txAfterSave->start();
        $currentRefCount = 1; // Row inserted inside uncommitted tx before afterSave throws.
        try {
            $repoAfterSave->save($attAfterSave);
            $this->fail('Expected afterSave exception.');
        } catch (RuntimeException $e) {
            $this->assertSame('Simulated afterSave failure', $e->getMessage());
        }
        $this->assertSame([], $unlinkedAfterSaveFail, 'Must not unlink while uncommitted row exists in open tx.');

        $currentRefCount = 0; // Enclosing tx rolls back, removing uncommitted DB row.
        $txAfterSave->rollback();
        $this->assertSame(
            ['att-stored-1'],
            $unlinkedAfterSaveFail,
            'MEDIUM-2c: Outer rollback after in-tx afterSave failure must still unlink newly stored orphan file.'
        );
    }

    public function testMedium3DefaultImporterDuplicateBranchSkipsCleanupOnDeadlockInActiveTransaction(): void
    {
        $txManager = $this->createMock(TransactionManager::class);
        $txManager->method('getLevel')->willReturn(1);
        $txManager->expects($this->never())->method('run');

        $emailRepo = $this->createMock(EmailRepository::class);
        $emailRepo->method('fillAccount')->willThrowException(new DeadlockException('Deadlock inside duplicate branch'));

        $em = $this->createMock(EntityManager::class);
        $em->method('getTransactionManager')->willReturn($txManager);
        $em->method('getRepository')->willReturnCallback(
            static fn (string $type): RDBRepository => $emailRepo
        );
        $em->method('getRDBRepository')->willReturn($emailRepo);
        $em->method('getRDBRepositoryByClass')->with(Email::class)->willReturn($emailRepo);
        $em->expects($this->never())->method('removeEntity');

        $email = $this->createMock(Email::class);
        $email->method('get')->willReturnCallback(static fn (string $k): mixed => match ($k) {
            'attachmentsIds' => ['att-dup-1'],
            default => null,
        });
        $email->method('getDateSent')->willReturn(null);
        $email->method('getGroupFolder')->willReturn(null);
        $email->method('getSubject')->willReturn('Dup');
        $emailRepo->method('getNew')->willReturn($email);

        $duplicate = $this->createMock(Email::class);
        $duplicate->method('getId')->willReturn('email-dup-1');
        $duplicate->method('getStatus')->willReturn(Email::STATUS_BEING_IMPORTED);
        $duplicate->method('get')->willReturn(null);

        $em->method('getNewEntity')->with(Email::ENTITY_TYPE)->willReturn($email);
        $em->method('getEntityById')->with(Attachment::ENTITY_TYPE, 'att-dup-1')->willReturn($this->createMock(Attachment::class));

        $duplicateFinder = $this->createMock(DuplicateFinder::class);
        $duplicateFinder->method('find')->willReturn($duplicate);

        $parentFinder = $this->createMock(ParentFinder::class);
        $parentFinder->method('find')->willReturn(null);

        $parser = $this->createMock(MailMimeParser::class);
        $parser->method('hasHeader')->willReturn(false);
        $parser->method('getHeader')->willReturn(null);
        $parser->method('parseBodyAndAttachments')->willReturn([]);

        $config = $this->createMock(Config::class);
        $config->method('get')->willReturn(null);

        $parserFactory = $this->createMock(ParserFactory::class);
        $parserFactory->method('create')->willReturn($parser);

        $notificatorFactory = $this->createMock(AssignmentNotificatorFactory::class);
        $notificatorFactory->method('createByClass')->willReturn($this->createMock(AssignmentNotificator::class));

        $importer = new DefaultImporter(
            $em,
            $config,
            $notificatorFactory,
            $parserFactory,
            $this->createMock(LinkMultipleSaver::class),
            $duplicateFinder,
            $this->createMock(JobSchedulerFactory::class),
            $parentFinder,
            $this->createMock(AutoReplyDetector::class),
            $this->createMock(EmailSaver::class),
            $this->createMock(GroupFolderApplier::class)
        );

        $message = $this->createMock(MailMessage::class);

        $caughtDeadlock = false;
        try {
            $importer->import($message, ImporterData::create());
        } catch (DeadlockException) {
            $caughtDeadlock = true;
        }

        $this->assertTrue($caughtDeadlock, 'MEDIUM-3: DeadlockException in duplicate branch must propagate without invoking cleanup.');
    }

    public function testLow1AndLow2ParentFinderKeysetPaginationAndImporterForbiddenAttributeSymmetry(): void
    {
        // LOW-1: DefaultParentFinder::getByAddressForAcl() must use keyset (id > $lastId) with limit(0, 50), not OFFSET 50.
        $capturedLimits = [];
        $capturedWheres = [];
        $batchIndex = 0;

        $contactRepo = $this->createMock(RDBRepository::class);
        $contactRepo->method('where')->willReturnCallback(
            function ($where) use (&$capturedWheres, &$capturedLimits, &$batchIndex): RDBSelectBuilder {
                $capturedWheres[] = $where;
                $sb = $this->createMock(RDBSelectBuilder::class);
                $sb->method('where')->willReturnCallback(
                    function ($extra) use (&$capturedWheres, $sb): RDBSelectBuilder {
                        $capturedWheres[] = $extra;
                        return $sb;
                    }
                );
                $sb->method('order')->willReturnSelf();
                $sb->method('limit')->willReturnCallback(
                    function (?int $offset, ?int $limit) use (&$capturedLimits, $sb): RDBSelectBuilder {
                        $capturedLimits[] = [$offset, $limit];
                        return $sb;
                    }
                );
                $sb->method('find')->willReturnCallback(
                    function () use (&$batchIndex): EntityCollection {
                        $batchIndex++;
                        if ($batchIndex === 1) {
                            $items = [];
                            for ($i = 1; $i <= 50; $i++) {
                                $c = $this->createMock(Contact::class);
                                $c->method('getId')->willReturn(sprintf('c-%03d', $i));
                                $items[] = $c;
                            }
                            return new EntityCollection($items);
                        }
                        return new EntityCollection([]);
                    }
                );

                return $sb;
            }
        );

        $parentFieldDefs = $this->createMock(FieldDefs::class);
        $parentFieldDefs->method('getParam')->with('entityList')->willReturn(['Contact', 'Account', 'Lead']);
        $emailEntityDefs = $this->createMock(EntityDefs::class);
        $emailEntityDefs->method('getField')->with('parent')->willReturn($parentFieldDefs);
        $defsPf = $this->createMock(Defs::class);
        $defsPf->method('getEntity')->with(Email::ENTITY_TYPE)->willReturn($emailEntityDefs);

        $em = $this->createMock(EntityManager::class);
        $em->method('getDefs')->willReturn($defsPf);
        $em->method('getRDBRepositoryByClass')->with(Contact::class)->willReturn($contactRepo);

        $config = $this->createMock(Config::class);
        $config->method('get')->willReturn([]);

        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')->willReturnCallback(
            static fn (string $scope): bool => $scope === Contact::ENTITY_TYPE
        );
        $acl->method('checkField')->willReturn(true);
        $acl->method('checkEntityRead')->willReturn(false);

        $metadataPf = $this->createMock(Metadata::class);
        $metadataPf->method('get')->willReturn([]);

        $finder = new DefaultParentFinder($em, $config, $metadataPf);
        $method = new ReflectionMethod(DefaultParentFinder::class, 'getByAddressForAcl');
        $method->invoke($finder, 'alice@example.test', $acl);

        $this->assertCount(2, $capturedLimits, 'Expected 2 contact batches.');
        $this->assertSame([0, 50], $capturedLimits[0]);
        $this->assertSame([0, 50], $capturedLimits[1], 'LOW-1: Batch 2 must use keyset limit(0, 50), not OFFSET 50.');

        $whereJson = (string) json_encode($capturedWheres);
        $this->assertStringContainsString('c-050', $whereJson, 'LOW-1: Batch 2 must filter with id> last seen ID c-050.');

        // LOW-2: DefaultImporter must check getScopeForbiddenAttributeList() for attachmentsIds & body symmetry.
        $capturedSkipRegular = null;
        $capturedSkipInline = null;

        $parser = $this->createMock(MailMimeParser::class);
        $parser->method('hasHeader')->willReturn(false);
        $parser->method('getHeader')->willReturn(null);
        $parser->method('parseBodyAndAttachments')->willReturnCallback(
            static function (
                MailMessage $msg,
                Email $email,
                bool $skipAttachments,
                ?string $createdById,
                bool $skipInlineAttachments
            ) use (&$capturedSkipRegular, &$capturedSkipInline): array {
                $capturedSkipRegular = $skipAttachments;
                $capturedSkipInline = $skipInlineAttachments;
                throw new RuntimeException('stop-after-parse');
            }
        );

        $email2 = $this->createMock(Email::class);
        $email2->method('getDateSent')->willReturn(null);
        $email2->method('getGroupFolder')->willReturn(null);
        $email2->method('getSubject')->willReturn('AttrSym');
        $email2->method('get')->willReturn(null);

        $tx2 = $this->createMock(TransactionManager::class);
        $tx2->method('getLevel')->willReturn(0);

        $emailRepo2 = $this->createMock(EmailRepository::class);
        $emailRepo2->method('getNew')->willReturn($email2);

        $em2 = $this->createMock(EntityManager::class);
        $em2->method('getNewEntity')->with(Email::ENTITY_TYPE)->willReturn($email2);
        $em2->method('getRDBRepository')->willReturn($emailRepo2);
        $em2->method('getRDBRepositoryByClass')->with(Email::class)->willReturn($emailRepo2);
        $em2->method('getRepository')->willReturn($emailRepo2);
        $em2->method('getTransactionManager')->willReturn($tx2);

        $importingUser = $this->createMock(User::class);
        $importingUser->method('getId')->willReturn('u-imp');

        $forbiddenEditAttrs = ['attachmentsIds', 'body'];
        $importingUserAcl = $this->createMock(Acl::class);
        $importingUserAcl->method('checkScope')->willReturn(true);
        $importingUserAcl->method('checkField')->willReturn(true);
        $importingUserAcl->method('getScopeForbiddenLinkList')->willReturn([]);
        $importingUserAcl->method('getScopeForbiddenFieldList')->willReturn([]);
        $importingUserAcl->method('getScopeForbiddenAttributeList')->willReturnCallback(
            static function (string $scope, ?string $action = null) use (&$forbiddenEditAttrs): array {
                return $scope === Email::ENTITY_TYPE && $action === Table::ACTION_EDIT
                    ? $forbiddenEditAttrs
                    : [];
            }
        );

        $aclManager2 = $this->createMock(AclManager::class);
        $aclManager2->method('createUserAcl')->with($importingUser)->willReturn($importingUserAcl);

        $dupFinder2 = $this->createMock(DuplicateFinder::class);
        $dupFinder2->method('find')->willReturn(null);

        $parserFactory2 = $this->createMock(ParserFactory::class);
        $parserFactory2->method('create')->willReturn($parser);

        $notificatorFactory2 = $this->createMock(AssignmentNotificatorFactory::class);
        $notificatorFactory2->method('createByClass')->willReturn($this->createMock(AssignmentNotificator::class));

        $importer2 = new DefaultImporter(
            $em2,
            $config,
            $notificatorFactory2,
            $parserFactory2,
            $this->createMock(LinkMultipleSaver::class),
            $dupFinder2,
            $this->createMock(JobSchedulerFactory::class),
            $this->createMock(ParentFinder::class),
            $this->createMock(AutoReplyDetector::class),
            $this->createMock(EmailSaver::class),
            $this->createMock(GroupFolderApplier::class)
        );
        $importer2->setAclManager($aclManager2);

        try {
            $importer2->import(
                $this->createMock(MailMessage::class),
                ImporterData::create()->withUser($importingUser)
            );
        } catch (RuntimeException $e) {
            $this->assertSame('stop-after-parse', $e->getMessage());
        }

        $this->assertTrue($capturedSkipRegular, 'LOW-2: Forbidden attribute Email.attachmentsIds must disable regular attachment import.');
        $this->assertTrue($capturedSkipInline, 'LOW-2: Forbidden attribute Email.body must disable inline attachment import.');

        // Positive control: clearing forbidden attributes must allow BOTH regular & inline attachment import!
        $forbiddenEditAttrs = [];
        $capturedSkipRegular = null;
        $capturedSkipInline = null;

        try {
            $importer2->import(
                $this->createMock(MailMessage::class),
                ImporterData::create()->withUser($importingUser)
            );
        } catch (RuntimeException $e) {
            $this->assertSame('stop-after-parse', $e->getMessage());
        }

        $this->assertFalse($capturedSkipRegular, 'LOW-2 control: Allowed Email.attachmentsIds must enable regular attachment import.');
        $this->assertFalse($capturedSkipInline, 'LOW-2 control: Allowed Email.body must enable inline attachment import.');
    }

    /**
     * @param array<string, mixed> $values
     */
    private function createOwnerEntity(string $entityType, string $id, array $values): Entity
    {
        $attrs = ['id' => ['type' => Entity::ID]];
        foreach (array_keys($values) as $k) {
            $attrs[$k] = ['type' => Entity::TEXT];
        }
        $entity = new \Espo\Core\ORM\Entity($entityType, ['attributes' => $attrs, 'relations' => []]);
        $entity->set('id', $id);
        foreach ($values as $k => $v) {
            $entity->set($k, $v);
        }
        $entity->setAsNotNew();

        return $entity;
    }

    /**
     * @param array<string, mixed> $values
     */
    private function createAttachmentEntity(string $id, string $createdById, array $values): Attachment
    {
        $defs = [
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'createdById' => ['type' => Entity::FOREIGN_ID],
                'parentType' => ['type' => Entity::VARCHAR],
                'parentId' => ['type' => Entity::FOREIGN_ID],
                'relatedType' => ['type' => Entity::VARCHAR],
                'relatedId' => ['type' => Entity::FOREIGN_ID],
                'field' => ['type' => Entity::VARCHAR],
                'role' => ['type' => Entity::VARCHAR],
                'sourceId' => ['type' => Entity::FOREIGN_ID],
                'storage' => ['type' => Entity::VARCHAR],
                'storageFilePath' => ['type' => Entity::VARCHAR],
                'type' => ['type' => Entity::VARCHAR],
                'size' => ['type' => Entity::INT],
                'contents' => ['type' => Entity::TEXT, 'notStorable' => true],
                'isBeingUploaded' => ['type' => Entity::BOOL],
            ],
            'relations' => [],
        ];

        $att = new class (Attachment::ENTITY_TYPE, $defs) extends Attachment {
            public function getParent(): ?\Espo\Core\Field\LinkParent
            {
                return null;
            }

            public function getRelated(): ?\Espo\Core\Field\LinkParent
            {
                return null;
            }
        };
        $att->set('id', $id);
        $att->set('createdById', $createdById);
        $att->set('parentType', null);
        $att->set('parentId', null);
        $att->set('relatedType', null);
        $att->set('relatedId', null);
        $att->set('field', null);
        $att->set('role', null);
        foreach ($values as $k => $v) {
            $att->set($k, $v);
        }
        $att->setAsNotNew();

        return $att;
    }

    /**
     * @param array<string, Entity> $ownersByKey
     * @param array<string, string[]> $forbiddenFieldsByScope
     * @param array<string, string[]> $forbiddenAttrsByScope
     * @return array{InternalAttachmentAccessChecker|PortalAttachmentAccessChecker, User}
     */
    private function createAttachmentChecker(
        string $mode,
        User $user,
        array $ownersByKey,
        Metadata $metadata,
        array $forbiddenFieldsByScope = [],
        array $forbiddenAttrsByScope = []
    ): array {
        $aclManagerClass = $mode === 'portal' ? PortalAclManager::class : AclManager::class;
        $aclManager = $this->createMock($aclManagerClass);

        $aclManager->method('tryCheck')->willReturn(true);
        $aclManager->method('check')->willReturn(true);
        $aclManager->method('getScopeForbiddenFieldList')->willReturnCallback(
            static fn (User $u, string $scope): array => $forbiddenFieldsByScope[$scope] ?? []
        );
        $aclManager->method('getScopeForbiddenAttributeList')->willReturnCallback(
            static fn (User $u, string $scope): array => $forbiddenAttrsByScope[$scope] ?? []
        );
        $aclManager->method('getScopeForbiddenLinkList')->willReturn([]);
        $aclManager->method('checkField')->willReturnCallback(
            static fn (User $u, string $scope, string $field): bool =>
                !in_array($field, $forbiddenFieldsByScope[$scope] ?? [], true)
        );

        $entityDefs = $this->createMock(EntityDefs::class);
        $entityDefs->method('getParam')->willReturn(null);
        $entityDefs->method('getFieldList')->willReturn([]);

        $defs = $this->createMock(Defs::class);
        $defs->method('hasEntity')->willReturn(true);
        $defs->method('getEntity')->willReturn($entityDefs);

        $em = $this->createMock(EntityManager::class);
        $em->method('getDefs')->willReturn($defs);
        $em->method('hasRepository')->willReturn(true);
        $em->method('getRepository')->willReturn($this->createMock(RDBRepository::class));
        $em->method('getEntityById')->willReturnCallback(
            static fn (string $type, string $id): ?Entity => $ownersByKey["$type:$id"] ?? null
        );

        $streamService = $this->createMock(StreamService::class);

        if ($mode === 'portal') {
            /** @var PortalAclManager $aclManager */
            $defaultChecker = $this->createMock(PortalDefaultAccessChecker::class);
            $defaultChecker->method('checkEntityEdit')->willReturn(true);
            $defaultChecker->method('checkEntityDelete')->willReturn(true);
            $checker = new PortalAttachmentAccessChecker($defaultChecker, $aclManager, $em, $streamService);
            $checker->setMetadata($metadata);
        } else {
            $defaultChecker = $this->createMock(DefaultAccessChecker::class);
            $defaultChecker->method('checkEntityEdit')->willReturn(true);
            $defaultChecker->method('checkEntityDelete')->willReturn(true);
            $checker = new InternalAttachmentAccessChecker($defaultChecker, $aclManager, $em, $streamService);
            $checker->setMetadata($metadata);
        }

        return [$checker, $user];
    }

    /**
     * @param list<string> $unlinkedIds
     * @return array{AttachmentRepository, Attachment, TransactionManager}
     */
    private function createAttachmentRepoFixture(
        bool $inTransaction,
        bool $insertThrows,
        int $refCountOnCheck,
        array &$unlinkedIds,
        bool $afterSaveThrows = false,
        ?int &$dynamicRefCount = null
    ): array {
        $inPdoTx = false;
        $pdo = $this->createMock(PDO::class);
        $pdo->method('beginTransaction')->willReturnCallback(static function () use (&$inPdoTx): bool {
            $inPdoTx = true;
            return true;
        });
        $pdo->method('rollBack')->willReturnCallback(static function () use (&$inPdoTx): bool {
            $inPdoTx = false;
            return true;
        });
        $pdo->method('commit')->willReturnCallback(static function () use (&$inPdoTx): bool {
            $inPdoTx = false;
            return true;
        });
        $pdo->method('inTransaction')->willReturnCallback(static function () use (&$inPdoTx): bool {
            return $inPdoTx;
        });
        $pdo->method('exec')->willReturn(0);
        $queryComposer = $this->createMock(\Espo\ORM\QueryComposer\QueryComposer::class);
        $queryComposer->method('composeCreateSavepoint')->willReturn('SAVEPOINT sp');
        $queryComposer->method('composeReleaseSavepoint')->willReturn('RELEASE SAVEPOINT sp');
        $queryComposer->method('composeRollbackToSavepoint')->willReturn('ROLLBACK TO SAVEPOINT sp');
        $txManager = new TransactionManager($pdo, $queryComposer);

        $mapper = $this->createMock(RDBMapper::class);
        if ($insertThrows) {
            $mapper->method('insert')->willThrowException(new RuntimeException('Simulated DB INSERT failure'));
        }

        $selectBuilder = $this->createMock(RDBSelectBuilder::class);
        $selectBuilder->method('where')->willReturnSelf();
        $selectBuilder->method('count')->willReturnCallback(
            static function () use ($refCountOnCheck, &$dynamicRefCount): int {
                return $dynamicRefCount ?? $refCountOnCheck;
            }
        );

        $countRepo = $this->createMock(RDBRepository::class);
        $countRepo->method('where')->willReturn($selectBuilder);

        $entityDefs = $this->createMock(EntityDefs::class);
        $entityDefs->method('getRelationList')->willReturn([]);
        $defs = $this->createMock(Defs::class);
        $defs->method('tryGetEntity')->willReturn($entityDefs);

        $em = $this->createMock(EntityManager::class);
        $em->method('getTransactionManager')->willReturn($txManager);
        $em->method('getMapper')->willReturn($mapper);
        $em->method('getDefs')->willReturn($defs);
        $em->method('getRDBRepositoryByClass')->with(Attachment::class)->willReturn($countRepo);
        $em->method('getQueryBuilder')->willReturn(new QueryBuilder());

        $attDefs = [
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'sourceId' => ['type' => Entity::FOREIGN_ID],
                'storage' => ['type' => Entity::VARCHAR],
                'storageFilePath' => ['type' => Entity::VARCHAR],
                'type' => ['type' => Entity::VARCHAR],
                'size' => ['type' => Entity::INT],
                'contents' => ['type' => Entity::TEXT, 'notStorable' => true],
                'isBeingUploaded' => ['type' => Entity::BOOL],
                'createdAt' => ['type' => Entity::DATETIME],
                'createdById' => ['type' => Entity::FOREIGN_ID],
                'modifiedAt' => ['type' => Entity::DATETIME],
                'modifiedById' => ['type' => Entity::FOREIGN_ID],
            ],
            'relations' => [],
        ];

        $entityFactory = $this->createMock(EntityFactory::class);
        $entityFactory->method('create')->willReturnCallback(
            static fn (): Attachment => new Attachment(Attachment::ENTITY_TYPE, $attDefs)
        );

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')->willReturnCallback(
            static fn ($path): mixed => $path === 'entityDefs.Attachment.hooksDisabled' ? !$afterSaveThrows : false
        );

        $hookManager = $this->createMock(HookManager::class);
        if ($afterSaveThrows) {
            $hookManager->method('process')->willReturnCallback(
                static function (string $entityType, string $type): void {
                    if ($type === 'afterSave') {
                        throw new RuntimeException('Simulated afterSave failure');
                    }
                }
            );
        }

        $appState = $this->createMock(ApplicationState::class);
        $appState->method('hasUser')->willReturn(false);

        $idGenerator = $this->createMock(RecordIdGenerator::class);
        $idGenerator->method('generate')->willReturn('att-stored-1');

        $systemUser = $this->createMock(SystemUser::class);

        $repo = new AttachmentRepository(
            Attachment::ENTITY_TYPE,
            $em,
            $entityFactory,
            $metadata,
            $hookManager,
            $appState,
            $idGenerator,
            $systemUser,
            null
        );

        $fileStorageManager = $this->createMock(FileStorageManager::class);
        $fileStorageManager->method('putContents');
        $fileStorageManager->method('exists')->willReturn(true);
        $fileStorageManager->method('unlink')->willReturnCallback(
            static function (Attachment $a) use (&$unlinkedIds): void {
                $unlinkedIds[] = $a->getSourceId();
            }
        );

        $config = $this->createMock(Config::class);
        $config->method('get')->willReturn('EspoUploadDir');

        $repo->setFileStorageManager($fileStorageManager);
        $repo->setConfig($config);

        $att = new Attachment(Attachment::ENTITY_TYPE, $attDefs);
        $att->setContents('binary-payload');

        return [$repo, $att, $txManager];
    }
}
