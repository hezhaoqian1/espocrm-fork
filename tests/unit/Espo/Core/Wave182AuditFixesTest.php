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
use Espo\Core\Acl\Permission;
use Espo\Core\Acl\Table;
use Espo\Core\Api\Request;
use Espo\Core\Api\Response as ApiResponse;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Exceptions\NotFound;
use Espo\Core\FileStorage\Manager as FileStorageManager;
use Espo\Core\Name\Field;
use Espo\Core\ORM\EntityManager as CoreEntityManager;
use Espo\Core\Record\EntityProvider;
use Espo\Core\Record\SearchParamsFetcher;
use Espo\Core\Select\SearchParams;
use Espo\Core\Select\SelectBuilder as CoreSelectBuilder;
use Espo\Core\Select\SelectBuilderFactory;
use Espo\Core\Utils\Acl\UserAclManagerProvider;
use Espo\Core\Utils\Config;
use Espo\Core\Utils\Metadata;
use Espo\Core\Utils\SystemUser;
use Espo\Entities\Attachment;
use Espo\Entities\Note;
use Espo\Entities\User;
use Espo\EntryPoints\Download;
use Espo\ORM\BaseEntity;
use Espo\ORM\Entity;
use Espo\ORM\EntityCollection;
use Espo\ORM\EntityManager;
use Espo\ORM\Name\Attribute;
use Espo\ORM\Query\Select as SelectQuery;
use Espo\ORM\Query\SelectBuilder as OrmSelectBuilder;
use Espo\ORM\Repository\RDBRepository;
use Espo\ORM\Repository\RDBSelectBuilder;
use Espo\Tools\Notification\AccessChecker as NotificationAccessChecker;
use Espo\Tools\Notification\NoteMentionHookProcessor;
use Espo\Tools\Notification\Service as NotificationService;
use Espo\Tools\Stream\Api\DeleteNotePin;
use Espo\Tools\Stream\Api\GetNoteReactors;
use Espo\Tools\Stream\Api\PostNotePin;
use Espo\Tools\Stream\FollowerRecordService;
use Espo\Tools\Stream\Service as StreamService;
use GuzzleHttp\Psr7\Utils;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use stdClass;

/**
 * Wave #182: Strict audit fixes across NoteMentionHookProcessor, GetNoteReactors,
 * FollowerRecordService, EntryPoints\Download, PostNotePin, and DeleteNotePin.
 */
class Wave182AuditFixesTest extends TestCase
{
    public function testNoteMentionHookProcessorHidesPortalSystemApiUnreadableAndUnauthorizedUsersFromMentionData(): void
    {
        $makeUser = function (
            string $id,
            string $userName,
            string $name,
            bool $isPortal = false,
            bool $isSystem = false,
            bool $isApi = false,
        ): User {
            $u = $this->createMock(User::class);
            (new ReflectionProperty(BaseEntity::class, 'entityType'))->setValue($u, User::ENTITY_TYPE);
            $u->method('getId')->willReturn($id);
            $u->method('getUserName')->willReturn($userName);
            $u->method('getName')->willReturn($name);
            $u->method('isPortal')->willReturn($isPortal);
            $u->method('isSystem')->willReturn($isSystem);
            $u->method('isApi')->willReturn($isApi);

            return $u;
        };

        $author = $makeUser('u-author', 'author', 'Author User');
        $portalUser = $makeUser('u-portal', 'secret_portal', 'Portal Secret', isPortal: true);
        $systemUser = $makeUser('u-sys', 'system', 'System', isSystem: true);
        $apiUser = $makeUser('u-api', 'api_bot', 'API Secret', isApi: true);
        $unreadableUser = $makeUser('u-hidden', 'hidden_exec', 'CEO Hidden');
        $noNoteAccessUser = $makeUser('u-noaccess', 'outsider', 'Outsider User');
        $allowedUser = $makeUser('u-ok', 'colleague', 'Colleague Ok');

        $usersByName = [
            'secret_portal' => $portalUser,
            'system' => $systemUser,
            'api_bot' => $apiUser,
            'hidden_exec' => $unreadableUser,
            'outsider' => $noNoteAccessUser,
            'colleague' => $allowedUser,
        ];

        $userRepo = $this->createMock(RDBRepository::class);
        $userRepo->method('where')->willReturnCallback(function (array $where) use ($usersByName): RDBSelectBuilder {
            $sb = $this->createMock(RDBSelectBuilder::class);
            $sb->method('findOne')->willReturn($usersByName[$where['userName'] ?? ''] ?? null);

            return $sb;
        });

        $em = $this->createMock(EntityManager::class);
        $em->method('getRDBRepositoryByClass')->with(User::class)->willReturn($userRepo);

        $acl = $this->createMock(Acl::class);
        $acl->method('checkUserPermission')->with($this->anything(), Permission::MENTION)->willReturn(true);
        $acl->method('tryCheck')->willReturnCallback(
            static fn (object $e, string $a): bool => $e !== $unreadableUser
        );
        $acl->method('checkField')->willReturn(true);
        $acl->method('getScopeForbiddenAttributeList')->willReturn([]);

        $accessChecker = $this->createMock(NotificationAccessChecker::class);
        $accessChecker->method('checkNote')->willReturnCallback(
            static fn (User $u, Note $n): bool => $u === $allowedUser
        );

        $notifiedIds = [];
        $notifService = $this->createMock(NotificationService::class);
        $notifService->method('notifyAboutMentionInPost')->willReturnCallback(
            static function (string $uid) use (&$notifiedIds): void {
                $notifiedIds[] = $uid;
            }
        );

        $storedData = new stdClass();
        $note = $this->createMock(Note::class);
        $note->method('getType')->willReturn(Note::TYPE_POST);
        $note->method('isNew')->willReturn(true);
        $note->method('getPost')->willReturn(
            'Hi @secret_portal @system @api_bot @hidden_exec @outsider @colleague'
        );
        $note->method('getData')->willReturnCallback(static function () use (&$storedData): stdClass {
            return $storedData;
        });
        $note->method('setData')->willReturnCallback(static function (stdClass $d) use (&$storedData, $note): Note {
            $storedData = $d;

            return $note;
        });

        $processor = new NoteMentionHookProcessor($notifService, $em, $author, $acl, $accessChecker);
        $processor->beforeSave($note);

        $mentions = isset($storedData->mentions) ? get_object_vars($storedData->mentions) : [];
        $this->assertSame(
            ['@outsider', '@colleague'],
            array_keys($mentions),
            'Defect 1: Only readable non-portal/non-system/non-API users may be written into note.data.mentions (while checkNote gates notifications to avoid target-ACL oracle).'
        );
        $this->assertSame(['u-ok'], $notifiedIds);

        // 1b. Forbidden User.userName field ACL must block mentions before querying User repository
        $emNoUserName = $this->createMock(EntityManager::class);
        $emNoUserName->expects($this->never())->method('getRDBRepositoryByClass');
        $aclNoUserName = $this->createMock(Acl::class);
        $aclNoUserName->method('getScopeForbiddenAttributeList')->willReturn([User::FIELD_USER_NAME]);
        $aclNoUserName->method('checkField')->willReturn(true);

        $storedDataNoUserName = new stdClass();
        $note2 = $this->createMock(Note::class);
        $note2->method('getType')->willReturn(Note::TYPE_POST);
        $note2->method('isNew')->willReturn(true);
        $note2->method('getPost')->willReturn('Ping @colleague');
        $note2->method('getData')->willReturnCallback(static function () use (&$storedDataNoUserName): stdClass {
            return $storedDataNoUserName;
        });
        $note2->method('setData')->willReturnCallback(static function (stdClass $d) use (&$storedDataNoUserName, $note2): Note {
            $storedDataNoUserName = $d;

            return $note2;
        });

        (new NoteMentionHookProcessor($notifService, $emNoUserName, $author, $aclNoUserName, $accessChecker))
            ->beforeSave($note2);
        $this->assertObjectNotHasProperty(
            'mentions',
            $storedDataNoUserName,
            'Defect 1b: Forbidden User.userName must prevent mention resolution and persistence.'
        );
    }

    public function testGetNoteReactorsEnforcesNoteTypeAvailableReactionsFieldAclAndCompositeUserName(): void
    {
        $makeRequest = function (string $id, string $type): Request {
            $req = $this->createMock(Request::class);
            $req->method('getRouteParam')->willReturnMap([
                ['id', $id],
                ['type', $type],
            ]);

            return $req;
        };

        $makeAction = function (
            Note $note,
            array $forbiddenUserAttrs = [],
            array $forbiddenNoteAttrs = [],
            bool $canReadPost = true,
            bool $canReadReactionCounts = true,
            array $availableReactions = ['Like'],
            ?array &$capturedUsers = null,
        ): GetNoteReactors {
            $entityProvider = $this->createMock(EntityProvider::class);
            $entityProvider->method('getByClass')->with(Note::class, $note->getId())->willReturn($note);

            $searchParamsFetcher = $this->createMock(SearchParamsFetcher::class);
            $searchParamsFetcher->method('fetch')->willReturn(SearchParams::create());

            $ormSb = OrmSelectBuilder::create()->from(User::ENTITY_TYPE);
            $coreSb = $this->createMock(CoreSelectBuilder::class);
            $coreSb->method('from')->willReturnSelf();
            $coreSb->method('withSearchParams')->willReturnSelf();
            $coreSb->method('withStrictAccessControl')->willReturnSelf();
            $coreSb->method('withDefaultOrder')->willReturnSelf();
            $coreSb->method('buildQueryBuilder')->willReturn($ormSb);

            $sbf = $this->createMock(SelectBuilderFactory::class);
            $sbf->method('create')->willReturn($coreSb);

            $u = $this->createMock(User::class);
            (new ReflectionProperty(BaseEntity::class, 'entityType'))->setValue($u, User::ENTITY_TYPE);
            $u->method('getId')->willReturn('u-reactor');
            $u->method('getName')->willReturn('Secret First Last');
            $u->method('getUserName')->willReturn('reactor1');

            $findSb = $this->createMock(RDBSelectBuilder::class);
            $findSb->method('find')->willReturn(new EntityCollection([$u]));
            $findSb->method('count')->willReturn(1);

            $userRepo = $this->createMock(RDBRepository::class);
            $userRepo->method('clone')->willReturnCallback(function (SelectQuery $q) use ($findSb, &$capturedUsers): RDBSelectBuilder {
                $capturedUsers = array_map(static fn ($s): string => $s->getExpression()->getValue(), $q->getSelect());

                return $findSb;
            });

            $em = $this->createMock(EntityManager::class);
            $em->method('getRDBRepositoryByClass')->with(User::class)->willReturn($userRepo);

            $acl = $this->createMock(Acl::class);
            $acl->method('checkScope')->willReturnMap([
                [User::ENTITY_TYPE, Table::ACTION_READ, true],
                [Note::ENTITY_TYPE, Table::ACTION_READ, true],
            ]);
            $acl->method('getScopeForbiddenAttributeList')->willReturnCallback(
                static fn (string $scope): array => $scope === Note::ENTITY_TYPE ? $forbiddenNoteAttrs : $forbiddenUserAttrs
            );
            $acl->method('checkField')->willReturnCallback(
                static function (string $scope, string $field) use ($canReadPost, $canReadReactionCounts): bool {
                    if ($scope === Note::ENTITY_TYPE && $field === Note::FIELD_POST) {
                        return $canReadPost;
                    }
                    if ($scope === Note::ENTITY_TYPE && $field === 'reactionCounts') {
                        return $canReadReactionCounts;
                    }

                    return true;
                }
            );

            $config = $this->createMock(Config::class);
            $config->method('get')->willReturnCallback(
                static fn (string $k, mixed $d = null): mixed => $k === 'availableReactions' ? $availableReactions : $d
            );

            $action = new GetNoteReactors(
                $entityProvider,
                $searchParamsFetcher,
                $sbf,
                $em,
                $acl,
                $this->createMock(Metadata::class),
            );
            if (method_exists($action, 'setConfig')) {
                $action->setConfig($config);
            }

            return $action;
        };

        $postNote = $this->getMockBuilder(Note::class)
            ->setConstructorArgs([Note::ENTITY_TYPE, []])
            ->getMock();
        $postNote->method('getId')->willReturn('note-post');
        $postNote->method('getType')->willReturn(Note::TYPE_POST);

        $updateNote = $this->getMockBuilder(Note::class)
            ->setConstructorArgs([Note::ENTITY_TYPE, []])
            ->getMock();
        $updateNote->method('getId')->willReturn('note-upd');
        $updateNote->method('getType')->willReturn(Note::TYPE_UPDATE);

        // 2a. Non-POST note must throw Forbidden
        $threwNonPost = false;
        try {
            $makeAction($updateNote)->process($makeRequest('note-upd', 'Like'));
        } catch (Forbidden) {
            $threwNonPost = true;
        }
        $this->assertTrue($threwNonPost, 'Defect 2a: GetNoteReactors must reject non-Post notes.');

        // 2b. Disabled/unavailable reaction type must throw Forbidden
        $threwUnavail = false;
        try {
            $makeAction($postNote, availableReactions: ['Like'])->process($makeRequest('note-post', 'Dislike'));
        } catch (Forbidden) {
            $threwUnavail = true;
        }
        $this->assertTrue($threwUnavail, 'Defect 2b: GetNoteReactors must reject reaction types outside availableReactions.');

        // 2c. Forbidden Note.reactionCounts field ACL must throw Forbidden
        $threwFieldAcl = false;
        try {
            $makeAction($postNote, canReadReactionCounts: false)->process($makeRequest('note-post', 'Like'));
        } catch (Forbidden) {
            $threwFieldAcl = true;
        }
        $this->assertTrue($threwFieldAcl, 'Defect 2c: GetNoteReactors must enforce Note.reactionCounts field ACL.');

        // 2d. Forbidden User.firstName must suppress composite User.name from select & JSON response
        $selectedCols = null;
        $resp = $makeAction($postNote, forbiddenUserAttrs: ['firstName'], capturedUsers: $selectedCols)
            ->process($makeRequest('note-post', 'Like'));
        $decoded = json_decode((string) $resp->getBody(), true);
        $this->assertNotContains(Field::NAME, $selectedCols ?? [], 'Defect 2d: Must not select composite User.name when firstName is forbidden.');
        $this->assertArrayNotHasKey('name', $decoded['list'][0] ?? [], 'Defect 2d: Must not expose User.name when firstName is forbidden.');
    }

    public function testFollowerRecordServiceClosesEntityIdExistenceOracleForRestrictedCallers(): void
    {
        $caller = $this->createMock(User::class);
        $caller->method('getId')->willReturn('u-team');
        $caller->method('isPortal')->willReturn(false);

        $repo = $this->createMock(RDBRepository::class);
        $repo->expects($this->atLeastOnce())->method('getById')->with('acc-missing')->willReturn(null);

        $em = $this->createMock(EntityManager::class);
        $em->method('hasRepository')->with('Account')->willReturn(true);
        $em->method('getRepository')->with('Account')->willReturn($repo);

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')->willReturnCallback(
            static fn (array|string $p): mixed => $p === ['scopes', 'Account', 'stream'] ? true : null
        );

        // Restricted user: read=team, edit=team, stream=team -> missing ID MUST throw Forbidden (NOT 404 NotFound)!
        $aclTeam = $this->createMock(Acl::class);
        $aclTeam->method('tryCheck')->willReturn(true);
        $aclTeam->method('checkScope')->willReturn(true);
        $aclTeam->method('getLevel')->willReturn(Table::LEVEL_TEAM);

        $svcTeam = new FollowerRecordService(
            $em,
            $caller,
            $aclTeam,
            $metadata,
            $this->createMock(StreamService::class),
            $this->createMock(UserAclManagerProvider::class),
            $this->createMock(SystemUser::class),
        );

        $findException = null;
        try {
            $svcTeam->find('Account', 'acc-missing', SearchParams::create());
        } catch (Forbidden|NotFound $e) {
            $findException = $e;
        }
        $this->assertInstanceOf(
            Forbidden::class,
            $findException,
            'Defect 3a: find() on missing ID for non-LEVEL_ALL caller must throw Forbidden (no 404-vs-403 oracle).'
        );

        $linkException = null;
        try {
            $svcTeam->link('Account', 'acc-missing', 'u-team');
        } catch (Forbidden|NotFound $e) {
            $linkException = $e;
        }
        $this->assertInstanceOf(
            Forbidden::class,
            $linkException,
            'Defect 3b: link() on missing ID for non-LEVEL_ALL caller must throw Forbidden (no 404-vs-403 oracle).'
        );

        // LEVEL_ALL caller still receives 404 NotFound
        $aclAll = $this->createMock(Acl::class);
        $aclAll->method('tryCheck')->willReturn(true);
        $aclAll->method('checkScope')->willReturn(true);
        $aclAll->method('getLevel')->willReturn(Table::LEVEL_ALL);

        $svcAll = new FollowerRecordService(
            $em,
            $caller,
            $aclAll,
            $metadata,
            $this->createMock(StreamService::class),
            $this->createMock(UserAclManagerProvider::class),
            $this->createMock(SystemUser::class),
        );

        $allException = null;
        try {
            $svcAll->find('Account', 'acc-missing', SearchParams::create());
        } catch (Forbidden|NotFound $e) {
            $allException = $e;
        }
        $this->assertInstanceOf(NotFound::class, $allException, 'Defect 3c: LEVEL_ALL caller keeps 404 NotFound.');

        // Defect 3d: read=all, stream=team must return exact "No 'stream' access." matching post-load denial
        $aclReadAllStreamTeam = $this->createMock(Acl::class);
        $aclReadAllStreamTeam->method('tryCheck')->willReturn(true);
        $aclReadAllStreamTeam->method('checkScope')->willReturn(true);
        $aclReadAllStreamTeam->method('getLevel')->willReturnMap([
            ['Account', Table::ACTION_READ, Table::LEVEL_ALL],
            ['Account', Table::ACTION_STREAM, Table::LEVEL_TEAM],
        ]);
        $svcStreamRestricted = new FollowerRecordService(
            $em,
            $caller,
            $aclReadAllStreamTeam,
            $metadata,
            $this->createMock(StreamService::class),
            $this->createMock(UserAclManagerProvider::class),
            $this->createMock(SystemUser::class),
        );
        $streamEx = null;
        try {
            $svcStreamRestricted->find('Account', 'acc-missing', SearchParams::create());
        } catch (Forbidden|NotFound $e) {
            $streamEx = $e;
        }
        $this->assertInstanceOf(Forbidden::class, $streamEx);
        $this->assertSame("No 'stream' access.", $streamEx->getMessage());
    }

    public function testDownloadValidatesRfc9110MimeTypeAndHandlesMixedCaseInlineMime(): void
    {
        $runDownload = function (string $mimeType, string $fileName = 'doc.pdf'): array {
            $att = $this->createMock(Attachment::class);
            $att->method('getName')->willReturn($fileName);
            $att->method('getType')->willReturn($mimeType);
            $att->method('isBeingUploaded')->willReturn(false);

            $storage = $this->createMock(FileStorageManager::class);
            $storage->method('getStream')->willReturn(Utils::streamFor('%PDF-1.7'));
            $storage->method('getSize')->willReturn(8);

            $acl = $this->createMock(Acl::class);
            $acl->method('checkEntity')->willReturn(true);

            $em = $this->createMock(CoreEntityManager::class);
            $em->method('getEntityById')->with(Attachment::ENTITY_TYPE, 'att-1')->willReturn($att);

            $metadata = $this->createMock(Metadata::class);
            $metadata->method('get')
                ->with(['app', 'file', 'inlineMimeTypeList'])
                ->willReturn(['application/pdf', 'image/png']);

            $req = $this->createMock(Request::class);
            $req->method('getQueryParam')->with('id')->willReturn('att-1');

            $headers = [];
            $resp = $this->createMock(ApiResponse::class);
            $resp->method('setHeader')->willReturnCallback(static function (string $k, string $v) use (&$headers, $resp): ApiResponse {
                $headers[$k] = $v;

                return $resp;
            });
            $resp->method('setBody')->willReturnSelf();

            (new Download($storage, $acl, $em, $metadata))->run($req, $resp);

            return $headers;
        };

        // 4a. Mixed-case inline MIME 'Application/PDF' -> inline + CSP + lowercase Content-Type
        $hMixed = $runDownload('Application/PDF');
        $this->assertSame('application/pdf', $hMixed['Content-Type'] ?? null, 'Defect 4a: Mixed-case inline MIME must normalize to lowercase.');
        $this->assertStringStartsWith('inline;', $hMixed['Content-Disposition'] ?? '', 'Defect 4a: Mixed-case Application/PDF must match inlineMimeTypeList.');
        $this->assertArrayHasKey('Content-Security-Policy', $hMixed);

        // 4b. Valid RFC 9110 parameterized MIME preserves Content-Type while forcing attachment disposition
        $hParamValid = $runDownload('text/plain; charset=utf-8', 'notes.txt');
        $this->assertSame('text/plain; charset=utf-8', $hParamValid['Content-Type'] ?? null);
        $this->assertStringStartsWith('attachment;', $hParamValid['Content-Disposition'] ?? '');

        // 4c. Malformed / non-ASCII / invalid-parameter MIME must fall back to application/octet-stream
        foreach ([
            'not-a-mime',
            'text/html bad',
            "application/pdf\x80",
            'application/pdf; not a param',
            'text/plain; charset="unterminated',
            'application/pdf;',
        ] as $badMime) {
            $hBad = $runDownload($badMime);
            $this->assertSame(
                'application/octet-stream',
                $hBad['Content-Type'] ?? null,
                "Defect 4c: Malformed/non-ASCII MIME '$badMime' must fall back to application/octet-stream."
            );
            $this->assertStringStartsWith('attachment;', $hBad['Content-Disposition'] ?? '');
        }
    }

    public function testPostAndDeleteNotePinEnforceParentStreamAccessUnconditionallyForNonAdmins(): void
    {
        $parent = $this->createMock(Entity::class);
        $note = $this->createMock(Note::class);
        $note->method('getType')->willReturn(Note::TYPE_EMAIL_RECEIVED);
        $note->method('getParentType')->willReturn('Case');
        $note->method('getParentId')->willReturn('case-1');
        $note->method('getParent')->willReturn($parent);
        $note->method('isPinned')->willReturn(true);

        $noteRepo = $this->createMock(RDBRepository::class);
        $noteRepo->method('getById')->with('note-1')->willReturn($note);

        $parentRepo = $this->createMock(RDBRepository::class);

        $em = $this->createMock(EntityManager::class);
        $em->method('getRDBRepositoryByClass')->with(Note::class)->willReturn($noteRepo);
        $em->method('hasRepository')->with('Case')->willReturn(true);
        $em->method('getRepository')->with('Case')->willReturn($parentRepo);
        $em->expects($this->never())->method('saveEntity');

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')->with(['scopes', 'Case', 'stream'])->willReturn(true);

        $user = $this->createMock(User::class);
        $user->method('isEffectiveAdmin')->willReturn(false);
        $user->method('isPortal')->willReturn(false);

        $acl = $this->createMock(Acl::class);
        $acl->method('checkEntityRead')->with($note)->willReturn(true);
        $acl->method('tryCheck')->willReturnMap([
            [$parent, Table::ACTION_EDIT, true],
            [$parent, Table::ACTION_STREAM, false],
        ]);

        $req = $this->createMock(Request::class);
        $req->method('getRouteParam')->with('id')->willReturn('note-1');

        $postAction = new PostNotePin($this->createMock(Config::class), $em, $acl, $metadata, $user);
        $threwPost = false;
        try {
            $postAction->process($req);
        } catch (Forbidden $e) {
            $threwPost = str_contains($e->getMessage(), 'stream');
        }
        $this->assertTrue($threwPost, 'Defect 5a: PostNotePin must enforce parent ACTION_STREAM for non-admin users.');

        $deleteAction = new DeleteNotePin($em, $acl, $metadata, $user);
        $threwDelete = false;
        try {
            $deleteAction->process($req);
        } catch (Forbidden $e) {
            $threwDelete = str_contains($e->getMessage(), 'stream');
        }
        $this->assertTrue($threwDelete, 'Defect 5b: DeleteNotePin must enforce parent ACTION_STREAM for non-admin users.');
    }
}
