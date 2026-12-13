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

declare(strict_types=1);

namespace tests\integration\Espo\QaRegression;

use Espo\Core\Acl;
use Espo\Core\Acl\Table;
use Espo\Core\Api\Auth;
use Espo\Core\Api\AuthBuilderFactory;
use Espo\Core\Api\ControllerActionProcessor;
use Espo\Core\Api\Method;
use Espo\Core\Api\RequestWrapper;
use Espo\Core\Api\ResponseWrapper;
use Espo\Core\ApplicationState;
use Espo\Core\Authentication\Authentication;
use Espo\Core\Authentication\Oidc\PkceUtil;
use Espo\Core\Binding\Binder;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\Conflict;
use Espo\Core\Exceptions\Error;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Exceptions\ForbiddenSilent;
use Espo\Core\Exceptions\NotFound;
use Espo\Core\Field\Date;
use Espo\Core\Field\DateTime;
use Espo\Core\FileStorage\Manager as FileStorageManager;
use Espo\Core\FileStorage\Storages\EspoUploadDir;
use Espo\Core\Name\Field;
use Espo\Core\Name\Link;
use Espo\Core\Record\CreateParams;
use Espo\Core\Record\ReadParams;
use Espo\Core\Record\ServiceContainer;
use Espo\Core\Select\SearchParams;
use Espo\Core\Session\Session;
use Espo\Core\Utils\Config\ConfigWriter;
use Espo\Core\Utils\Json;
use Espo\Entities\Attachment;
use Espo\Entities\Autofollow;
use Espo\Entities\DashboardTemplate;
use Espo\Entities\EmailAddress;
use Espo\Entities\Job;
use Espo\Entities\PhoneNumber;
use Espo\Entities\Portal;
use Espo\Entities\Preferences;
use Espo\Entities\Role;
use Espo\Entities\Team;
use Espo\Entities\User;
use Espo\Modules\Crm\Entities\Account;
use Espo\Modules\Crm\Entities\Contact;
use Espo\Modules\Crm\Entities\Document;
use Espo\Modules\Crm\Entities\Lead;
use Espo\Modules\Crm\Entities\Task;
use Espo\ORM\Name\Attribute;
use Espo\Repositories\Attachment as AttachmentRepository;
use Espo\Tools\Attachment\Api\PostChunk;
use Espo\Tools\Attachment\Jobs\MoveToStorage;
use Espo\Tools\DataPrivacy\Erasor;
use Espo\Tools\OAuthServer\Api\AccessToken\PostRevoke;
use Espo\Tools\OAuthServer\ClientType;
use Espo\Tools\OAuthServer\Entities\AccessToken;
use Espo\Tools\OAuthServer\Entities\AuthorizationCode;
use Espo\Tools\OAuthServer\Entities\Client;
use Espo\Tools\OAuthServer\Entities\ClientSecret;
use Espo\Tools\OAuthServer\Entities\RefreshToken;
use Espo\Tools\OAuthServer\EntryPoints\Authorize;
use Espo\Tools\OAuthServer\EntryPoints\AuthorizeComplete;
use Espo\Tools\OAuthServer\EntryPoints\Token;
use Espo\Tools\OAuthServer\EntryPoints\TokenRevoke;
use Espo\Tools\OAuthServer\Jobs\OAuthServerControl;
use Espo\Tools\OAuthServer\Repository\AccessTokenRepository;
use Espo\Tools\OAuthServer\Repository\AuthorizationCodeRepository;
use Espo\Tools\OAuthServer\Repository\RefreshTokenRepository;
use Espo\Tools\OAuthServer\Utils\Crypt;
use Espo\Tools\OAuthServer\Utils\RefreshTokenDataExtractor;
use integration\Core\NoTransaction;
use stdClass;
use tests\integration\Core\BaseTestCase;
use Throwable;

class AuthUploadAndDataPrivacyRegressionTest extends BaseTestCase
{
    private const string OAUTH_REDIRECT_URI = 'http://localhost/qa-oauth/callback';

    /**
     * End-to-end real-MariaDB & real-filesystem regression test for chunked Attachment uploads:
     * - Multi-chunk binary assembly (null bytes, high bytes, PNG magic bytes, UTF-8) with exact
     *   size & SHA-256 parity and MoveToStorage job scheduling upon final chunk.
     * - Boundary rejections: malformed non-`;base64,` data (400), empty body (400), chunk
     *   exceeding `attachmentUploadMaxSize` (403), cross-user append (403), non-existent ID (404),
     *   post-finalization append (403), declared-size overflow (500 Error), and spoofed image
     *   content rejected via mandatory ext-fileinfo (403 ForbiddenSilent + DB soft-delete + physical
     *   disk unlink in `data/upload/`, run under `#[NoTransaction]` so hardening after-commit file
     *   removal callbacks execute deterministically during the test).
     *
     * @noinspection PhpUnhandledExceptionInspection
     */
    // Physical file removal in RemoveFile defers to TransactionManager::addAfterCommitCallback()
    // when an outer transaction is active (hardening b8d4f336e1+), so Step 9's physical unlink check
    // runs outside BaseTestCase's rollback-only outer transaction (matching UserWorkflowSequenceRegressionTest).
    #[NoTransaction] // @phpstan-ignore attribute.notFound
    public function testChunkedAttachmentUploadAssemblyIntegrityAndRejectionBoundaries(): void
    {
        $hadOriginalMaxSize = $this->getConfig()->has('attachmentUploadMaxSize');
        $originalMaxSize = $this->getConfig()->get('attachmentUploadMaxSize');
        /** @var list<string> $createdUploadPaths */
        $createdUploadPaths = [];

        try {
            $this->setConfigParams(['attachmentUploadMaxSize' => 1]);
            $this->assertSame(1, $this->getConfig()->get('attachmentUploadMaxSize'));

            $this->createUser([
                User::FIELD_USER_NAME => 'qa-upload-owner',
                'lastName' => 'UploadOwner',
            ], [
                Role::FIELD_DATA => [
                    Task::ENTITY_TYPE => [
                        Table::ACTION_CREATE => Table::LEVEL_YES,
                        Table::ACTION_READ => Table::LEVEL_ALL,
                        Table::ACTION_EDIT => Table::LEVEL_ALL,
                        Table::ACTION_DELETE => Table::LEVEL_ALL,
                    ],
                    User::ENTITY_TYPE => [
                        Table::ACTION_READ => Table::LEVEL_OWN,
                        Table::ACTION_EDIT => Table::LEVEL_OWN,
                    ],
                ],
            ]);

            $this->createUser([
                User::FIELD_USER_NAME => 'qa-upload-other',
                'lastName' => 'UploadOther',
            ], [
                Role::FIELD_DATA => [
                    Task::ENTITY_TYPE => [
                        Table::ACTION_CREATE => Table::LEVEL_YES,
                        Table::ACTION_READ => Table::LEVEL_ALL,
                        Table::ACTION_EDIT => Table::LEVEL_ALL,
                        Table::ACTION_DELETE => Table::LEVEL_ALL,
                    ],
                ],
            ]);

            $seedBlock = "\x89PNG\r\n\x1a\n\x00\x01\x02\xFE\xFFQA-CHUNK-UTF8-€-日本語-Ω-\x00\xFF";
            $fullPayload = str_repeat($seedBlock, 128);
            $fullPayloadSize = strlen($fullPayload);
            $this->assertGreaterThan(5500, $fullPayloadSize);

            $chunk1 = substr($fullPayload, 0, 1777);
            $chunk2 = substr($fullPayload, 1777, 2411);
            $chunk3 = substr($fullPayload, 4188);

            $this->assertSame($fullPayload, $chunk1 . $chunk2 . $chunk3);
            $this->assertNotSame(strlen($chunk1), strlen($chunk2));
            $this->assertNotSame(strlen($chunk2), strlen($chunk3));

            $expectedSha256 = hash('sha256', $fullPayload);
            $chunk1Sha256 = hash('sha256', $chunk1);
            $chunk12Sha256 = hash('sha256', $chunk1 . $chunk2);

            $this->authenticate('qa-upload-owner');

            $attachmentService = $this->getContainer()
                ->getByClass(ServiceContainer::class)
                ->getByClass(Attachment::class);

            $createdAttachment = $attachmentService->create((object) [
                Field::NAME => 'qa-chunked-binary.bin',
                'type' => 'application/octet-stream',
                'size' => $fullPayloadSize,
                Attachment::FIELD_ROLE => Attachment::ROLE_ATTACHMENT,
                'parentType' => Task::ENTITY_TYPE,
                'field' => 'attachments',
                'isBeingUploaded' => true,
            ], CreateParams::create())->getEntity();

            $attachmentId = $createdAttachment->getId();

            /** @var AttachmentRepository $attachmentRepo */
            $attachmentRepo = $this->getEntityManager()->getRepositoryByClass(Attachment::class);

            $dbAttachment = $attachmentRepo->getById($attachmentId);
            $this->assertNotNull($dbAttachment);
            $this->assertTrue($dbAttachment->isBeingUploaded());
            $this->assertSame(EspoUploadDir::NAME, $dbAttachment->getStorage());
            $this->assertSame($fullPayloadSize, $dbAttachment->getSize());

            $filePath = $attachmentRepo->getFilePath($dbAttachment);
            $createdUploadPaths[] = $filePath;

            clearstatcache(true, $filePath);
            $this->assertTrue(is_file($filePath), 'In-progress attachment must initialize upload file on disk.');
            $this->assertSame(0, filesize($filePath));

            $uploadFileCountSnapshot = count($this->getFileManager()->getFileList('data/upload', false, '', true));

            // 1. Upload Chunk 1 via PostChunk::process().
            $postChunkOwner = $this->getInjectableFactory()->create(PostChunk::class);
            $chunk1Response = $postChunkOwner->process(
                $this->createChunkRequest($attachmentId, $this->encodeBase64DataUri('application/octet-stream', $chunk1))
            );

            $this->assertSame(200, $chunk1Response->getStatusCode());
            $this->assertSame('true', (string) $chunk1Response->getBody());

            $afterChunk1 = $this->getEntityManager()->getRDBRepositoryByClass(Attachment::class)->getById($attachmentId);
            $this->assertNotNull($afterChunk1);
            $this->assertTrue($afterChunk1->isBeingUploaded());

            clearstatcache(true, $filePath);
            $this->assertSame(strlen($chunk1), filesize($filePath));
            $this->assertSame($chunk1Sha256, hash_file('sha256', $filePath));

            // 2. Reject malformed non-`;base64,` chunk (400 BadRequest) and empty body (400 BadRequest).
            $this->assertThrows(
                BadRequest::class,
                400,
                function () use ($postChunkOwner, $attachmentId): void {
                    $postChunkOwner->process(
                        $this->createChunkRequest($attachmentId, 'data:application/octet-stream,not-base64-encoded')
                    );
                },
                'Chunk payload missing ;base64, marker must throw BadRequest (400).'
            );

            $this->assertThrows(
                BadRequest::class,
                400,
                function () use ($postChunkOwner, $attachmentId): void {
                    $postChunkOwner->process(
                        $this->createChunkRequest($attachmentId, '')
                    );
                },
                'Empty chunk body must throw BadRequest (400).'
            );

            clearstatcache(true, $filePath);
            $this->assertSame(strlen($chunk1), filesize($filePath));
            $this->assertSame($chunk1Sha256, hash_file('sha256', $filePath));
            $afterBadChunks = $this->getEntityManager()->getRDBRepositoryByClass(Attachment::class)->getById($attachmentId);
            $this->assertNotNull($afterBadChunks);
            $this->assertTrue($afterBadChunks->isBeingUploaded());
            $this->assertSame(
                $uploadFileCountSnapshot,
                count($this->getFileManager()->getFileList('data/upload', false, '', true)),
                'Rejected malformed/empty chunks must not create stray files in data/upload.'
            );

            // 3. Reject oversized chunk (> maxFileSize = 1 MiB) -> Forbidden (403).
            $oversizedChunk = str_repeat('Z', (1024 * 1024) + 16);

            $this->assertThrows(
                Forbidden::class,
                403,
                function () use ($postChunkOwner, $attachmentId, $oversizedChunk): void {
                    $postChunkOwner->process(
                        $this->createChunkRequest(
                            $attachmentId,
                            $this->encodeBase64DataUri('application/octet-stream', $oversizedChunk)
                        )
                    );
                },
                'Chunk exceeding attachmentUploadMaxSize must throw Forbidden (403).'
            );

            clearstatcache(true, $filePath);
            $this->assertSame(strlen($chunk1), filesize($filePath));
            $this->assertSame($chunk1Sha256, hash_file('sha256', $filePath));
            $this->assertSame(
                $uploadFileCountSnapshot,
                count($this->getFileManager()->getFileList('data/upload', false, '', true)),
                'Rejected oversized chunk must not create stray files in data/upload.'
            );

            // 4. Reject cross-user chunk append (`qa-upload-other`) -> Forbidden (403).
            $this->authenticate('qa-upload-other');
            $postChunkOther = $this->getInjectableFactory()->create(PostChunk::class);

            $this->assertThrows(
                Forbidden::class,
                403,
                function () use ($postChunkOther, $attachmentId, $chunk2): void {
                    $postChunkOther->process(
                        $this->createChunkRequest(
                            $attachmentId,
                            $this->encodeBase64DataUri('application/octet-stream', $chunk2)
                        )
                    );
                },
                'Non-owner user attempting chunk append must throw Forbidden (403).'
            );

            clearstatcache(true, $filePath);
            $this->assertSame(strlen($chunk1), filesize($filePath));
            $this->assertSame($chunk1Sha256, hash_file('sha256', $filePath));
            $afterCrossUser = $this->getEntityManager()->getRDBRepositoryByClass(Attachment::class)->getById($attachmentId);
            $this->assertNotNull($afterCrossUser);
            $this->assertTrue($afterCrossUser->isBeingUploaded());

            // 5. Reject non-existent attachment ID with valid `;base64,` chunk -> NotFound (404).
            $this->authenticate('qa-upload-owner');
            $postChunkOwner = $this->getInjectableFactory()->create(PostChunk::class);

            $this->assertThrows(
                NotFound::class,
                404,
                function () use ($postChunkOwner): void {
                    $postChunkOwner->process(
                        $this->createChunkRequest(
                            'nonexistent-qa-chunk-id-999',
                            $this->encodeBase64DataUri('application/octet-stream', 'valid-chunk')
                        )
                    );
                },
                'Valid base64 chunk for non-existent attachment ID must throw NotFound (404).'
            );

            // 6. Complete assembly (Chunk 2 + Chunk 3) as `qa-upload-owner`.
            $chunk2Response = $postChunkOwner->process(
                $this->createChunkRequest($attachmentId, $this->encodeBase64DataUri('application/octet-stream', $chunk2))
            );
            $this->assertSame(200, $chunk2Response->getStatusCode());
            $this->assertSame('true', (string) $chunk2Response->getBody());

            $afterChunk2 = $this->getEntityManager()->getRDBRepositoryByClass(Attachment::class)->getById($attachmentId);
            $this->assertNotNull($afterChunk2);
            $this->assertTrue($afterChunk2->isBeingUploaded());

            clearstatcache(true, $filePath);
            $this->assertSame(strlen($chunk1) + strlen($chunk2), filesize($filePath));
            $this->assertSame($chunk12Sha256, hash_file('sha256', $filePath));

            $chunk3Response = $postChunkOwner->process(
                $this->createChunkRequest($attachmentId, $this->encodeBase64DataUri('application/octet-stream', $chunk3))
            );
            $this->assertSame(200, $chunk3Response->getStatusCode());
            $this->assertSame('true', (string) $chunk3Response->getBody());

            $finalizedAttachment = $this->getEntityManager()
                ->getRDBRepositoryByClass(Attachment::class)
                ->getById($attachmentId);
            $this->assertNotNull($finalizedAttachment);
            $this->assertFalse($finalizedAttachment->isBeingUploaded());
            $this->assertSame($fullPayloadSize, $finalizedAttachment->getSize());

            clearstatcache(true, $filePath);
            $this->assertSame($fullPayloadSize, filesize($filePath));
            $this->assertSame($expectedSha256, hash_file('sha256', $filePath));

            $moveJob = $this->getEntityManager()
                ->getRDBRepositoryByClass(Job::class)
                ->where([
                    'className' => MoveToStorage::class,
                    Job::ATTR_TARGET_ID => $attachmentId,
                ])
                ->findOne();
            $this->assertNotNull(
                $moveJob,
                'Finalized chunked upload must schedule a MoveToStorage Job row in MariaDB.'
            );
            $this->assertSame(MoveToStorage::class, $moveJob->getClassName());
            $this->assertSame($attachmentId, $moveJob->getTargetId());

            // 7. Post-finalization chunk -> Forbidden (403) & disk SHA-256 unchanged.
            $this->assertThrows(
                Forbidden::class,
                403,
                function () use ($postChunkOwner, $attachmentId): void {
                    $postChunkOwner->process(
                        $this->createChunkRequest(
                            $attachmentId,
                            $this->encodeBase64DataUri('application/octet-stream', 'extra-tail')
                        )
                    );
                },
                'Uploading a chunk after finalization must throw Forbidden (403).'
            );

            clearstatcache(true, $filePath);
            $this->assertSame($fullPayloadSize, filesize($filePath));
            $this->assertSame($expectedSha256, hash_file('sha256', $filePath));

            // 8. Separate 16-byte in-progress attachment: 10 bytes OK, next 10 bytes (> declared size, <= maxFileSize) -> Error (500).
            $ownerAttachmentService = $this->getContainer()
                ->getByClass(ServiceContainer::class)
                ->getByClass(Attachment::class);

            $overflowAttachment = $ownerAttachmentService->create((object) [
                Field::NAME => 'qa-declared-overflow.bin',
                'type' => 'application/octet-stream',
                'size' => 16,
                Attachment::FIELD_ROLE => Attachment::ROLE_ATTACHMENT,
                'parentType' => Task::ENTITY_TYPE,
                'field' => 'attachments',
                'isBeingUploaded' => true,
            ], CreateParams::create())->getEntity();

            $overflowId = $overflowAttachment->getId();
            /** @var AttachmentRepository $ownerAttachmentRepo */
            $ownerAttachmentRepo = $this->getEntityManager()->getRepositoryByClass(Attachment::class);
            $overflowPath = $ownerAttachmentRepo->getFilePath($overflowAttachment);
            $createdUploadPaths[] = $overflowPath;

            $firstTenResponse = $postChunkOwner->process(
                $this->createChunkRequest($overflowId, $this->encodeBase64DataUri('application/octet-stream', '0123456789'))
            );
            $this->assertSame(200, $firstTenResponse->getStatusCode());
            $this->assertSame('true', (string) $firstTenResponse->getBody());

            $this->assertThrows(
                Error::class,
                500,
                function () use ($postChunkOwner, $overflowId): void {
                    $postChunkOwner->process(
                        $this->createChunkRequest(
                            $overflowId,
                            $this->encodeBase64DataUri('application/octet-stream', 'abcdefghij')
                        )
                    );
                },
                'Uploading bytes exceeding declared attachment size must throw Error (500).'
            );

            $reloadedOverflow = $this->getEntityManager()
                ->getRDBRepositoryByClass(Attachment::class)
                ->getById($overflowId);
            $this->assertNotNull($reloadedOverflow);
            $this->assertTrue($reloadedOverflow->isBeingUploaded());

            clearstatcache(true, $overflowPath);
            $this->assertFileExists($overflowPath);
            $overflowBytes = file_get_contents($overflowPath);
            $this->assertIsString($overflowBytes);
            // Hardened UploadService checks declared size before writing (keeps exact 10 bytes);
            // unpatched 10.1.4 appends before throwing Error(500) (20 bytes) while keeping upload unfinalized.
            $this->assertContains(
                $overflowBytes,
                ['0123456789', '0123456789abcdefghij'],
                'Overflow rejection must preserve prior 10-byte prefix (exact 10B hardened, or 20B unpatched append-before-check).'
            );
            $this->assertSame(strlen($overflowBytes), filesize($overflowPath));

            $overflowMoveJob = $this->getEntityManager()
                ->getRDBRepositoryByClass(Job::class)
                ->where([
                    'className' => MoveToStorage::class,
                    Job::ATTR_TARGET_ID => $overflowId,
                ])
                ->findOne();
            $this->assertNull(
                $overflowMoveJob,
                'Rejected declared-size overflow chunk must NOT schedule a MoveToStorage Job.'
            );

            // 9. Mandatory ext-fileinfo enforcement: spoofed PNG image rejected on final chunk with ForbiddenSilent (403) & soft-deleted.
            $disabledClassesRaw = ini_get('disable_classes');
            $disabledClasses = is_string($disabledClassesRaw)
                ? array_map(static fn (string $c): string => strtolower(ltrim(trim($c), '\\')), explode(',', $disabledClassesRaw))
                : [];
            $this->assertTrue(
                extension_loaded('fileinfo')
                && class_exists('\finfo')
                && !in_array('finfo', $disabledClasses, true)
                && defined('FILEINFO_MIME_TYPE'),
                'ext-fileinfo must be enabled and \\finfo must not be listed in disable_classes to verify spoofed image MIME rejection on chunked uploads.'
            );

            $spoofedPayload = 'PLAIN TEXT NOT PNG';

            $spoofedAttachment = $ownerAttachmentService->create((object) [
                Field::NAME => 'qa-spoofed.png',
                'type' => 'image/png',
                'size' => strlen($spoofedPayload),
                Attachment::FIELD_ROLE => Attachment::ROLE_ATTACHMENT,
                'parentType' => User::ENTITY_TYPE,
                'field' => 'avatar',
                'isBeingUploaded' => true,
            ], CreateParams::create())->getEntity();

            $spoofedId = $spoofedAttachment->getId();
            $spoofedPath = $ownerAttachmentRepo->getFilePath($spoofedAttachment);
            $createdUploadPaths[] = $spoofedPath;

            $this->assertThrows(
                ForbiddenSilent::class,
                403,
                function () use ($postChunkOwner, $spoofedId, $spoofedPayload): void {
                    $postChunkOwner->process(
                        $this->createChunkRequest(
                            $spoofedId,
                            $this->encodeBase64DataUri('image/png', $spoofedPayload)
                        )
                    );
                },
                'Spoofed image content in chunked upload must throw ForbiddenSilent (403).'
            );

            $this->assertNull(
                $this->getEntityManager()->getRDBRepositoryByClass(Attachment::class)->getById($spoofedId),
                'Spoofed image attachment must be soft-deleted from active Attachment queries.'
            );
            $this->assertSame(
                1,
                $this->fetchRawDeletedFlag(Attachment::ENTITY_TYPE, $spoofedId),
                'Spoofed image attachment must have deleted=1 in MariaDB.'
            );
            clearstatcache(true, $spoofedPath);
            $this->assertFalse(
                is_file($spoofedPath),
                'Spoofed image/png upload rejection must physically unlink the uploaded file from data/upload.'
            );
        } finally {
            foreach ($createdUploadPaths as $path) {
                if ($path !== '' && is_file($path)) {
                    @unlink($path);
                }
            }

            $configWriter = $this->getInjectableFactory()->create(ConfigWriter::class);

            if ($hadOriginalMaxSize) {
                $configWriter->set('attachmentUploadMaxSize', $originalMaxSize);
            } else {
                $configWriter->remove('attachmentUploadMaxSize');
            }

            $configWriter->save();
        }
    }

    /**
     * End-to-end real-MariaDB regression test for OAuth2 Authorization Code + PKCE (S256):
     * - Real EspoCRM `EntryPoints\Authorize` & `EntryPoints\AuthorizeComplete` flow using an in-memory
     *   `Session` implementation (zero mocking): unauthorized scope (400 `invalid_scope`), consent
     *   scope escalation (403) + one-time session consumption (404), user consent denial (302
     *   `error=access_denied` with 0 codes minted), and valid PKCE S256 authorization code issuance.
     * - PKCE rejection for malformed short verifier (400 `invalid_request`) and valid-length
     *   mismatched verifier (400 `invalid_grant`) with 0 access tokens minted.
     * - Valid PKCE S256 token exchange, single-use authorization code replay rejection (400
     *   `invalid_grant`), scoped Bearer auth enforcing `[Account]` scope while blocking `Contact`,
     *   OAuthAccessToken controller admin-only & create denial, regular-user `PostRevoke` denial (403),
     *   cross-client `TokenRevoke` isolation (200 no-op), wrong-secret `TokenRevoke` (401), admin
     *   `PostRevoke` (200 -> 409 Conflict), `grant_type=refresh_token` rotation + old-refresh replay
     *   (400), RFC 7009 `TokenRevoke` on `access_token` (leaving refresh active) and on `refresh_token`
     *   (cascade-revoking both refresh and linked access token in MariaDB + Bearer 401 `access_denied`).
     *
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testOAuth2PkceEnforcementCodeReplayScopedAclAndTokenRevocation(): void
    {
        $em = $this->getEntityManager();

        $oauthUser = $this->createUser([
            User::FIELD_USER_NAME => 'qa-oauth-user',
            'lastName' => 'OAuthUser',
        ], [
            Role::FIELD_DATA => [
                Account::ENTITY_TYPE => [
                    Table::ACTION_CREATE => Table::LEVEL_YES,
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_EDIT => Table::LEVEL_ALL,
                ],
                Contact::ENTITY_TYPE => [
                    Table::ACTION_CREATE => Table::LEVEL_YES,
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_EDIT => Table::LEVEL_ALL,
                ],
            ],
        ]);

        $this->createUser([
            User::FIELD_USER_NAME => 'qa-oauth-admin',
            'lastName' => 'OAuthAdmin',
            User::FIELD_TYPE => User::TYPE_ADMIN,
        ]);

        $account = $em->createEntity(Account::ENTITY_TYPE, [
            Field::NAME => 'QA OAuth Scoped Account',
        ]);
        $contact = $em->createEntity(Contact::ENTITY_TYPE, [
            'firstName' => 'QA',
            'lastName' => 'OAuthContact',
        ]);

        $accountId = $account->getId();
        $contactId = $contact->getId();
        $oauthUserId = $oauthUser->getId();

        // 1. Positive control: unscoped login reads BOTH Account and Contact.
        $this->authenticate('qa-oauth-user');
        $unscopedSc = $this->getContainer()->getByClass(ServiceContainer::class);

        $this->assertSame(
            $accountId,
            $unscopedSc->getByClass(Account::class)->read($accountId, ReadParams::create())->getEntity()->getId()
        );
        $this->assertSame(
            $contactId,
            $unscopedSc->getByClass(Contact::class)->read($contactId, ReadParams::create())->getEntity()->getId()
        );

        // 2. Create Confidential OAuthClient scoped ONLY to Account (NO global, NO Contact) + active ClientSecret.
        $this->authenticate();
        $em = $this->getEntityManager();

        $client = $em->getRDBRepositoryByClass(Client::class)->getNew();
        $client
            ->setName('QA PKCE Scoped Account Client')
            ->setScopes([Account::ENTITY_TYPE])
            ->setClientType(ClientType::Confidential)
            ->setRedirectUris([self::OAUTH_REDIRECT_URI])
            ->setActive();
        $em->saveEntity($client);

        $clientIdentifier = $client->getIdentifier();
        $this->assertIsString($clientIdentifier);
        $this->assertNotSame('', $clientIdentifier);

        $secret = $em->getRDBRepositoryByClass(ClientSecret::class)->getNew();
        $secret
            ->setClient($client)
            ->setExpirationDate(Date::createToday()->addYears(1));
        $em->saveEntity($secret);

        $this->assertTrue($secret->isActive());
        $secretValue = $secret->getValue();
        $this->assertNotSame('', $secretValue);

        // 3. Exercise real EspoCRM OAuth2 entry points (Authorize & AuthorizeComplete) with an in-memory Session (zero mocks).
        $session = new class implements Session {
            /** @var array<string, mixed> */
            private array $store = [];

            public function get(string $key): mixed
            {
                return $this->store[$key] ?? null;
            }

            public function set(string $key, mixed $value): self
            {
                $this->store[$key] = $value;

                return $this;
            }

            public function clear(string $key): void
            {
                unset($this->store[$key]);
            }

            public function clearAll(): void
            {
                $this->store = [];
            }

            public function has(string $key): bool
            {
                return array_key_exists($key, $this->store);
            }

            public function countKeys(): int
            {
                return count($this->store);
            }
        };

        $bindSession = $this->prepareBinding(static function (Binder $binder) use ($session): void {
            $binder->bindInstance(Session::class, $session);
        });

        $codeVerifier = PkceUtil::generateCodeVerifier();
        $codeChallenge = PkceUtil::hashAndEncodeCodeVerifier($codeVerifier);
        $oauthState = 'qa-pkce-state-01';

        // 3a. Authorize rejects unauthorized client scope (`Contact` not in client's `[Account]`) with HTTP 400 `invalid_scope`.
        $this->reCreateApplication(reuse: true, noUser: true, binding: $bindSession);
        $badScopeResponse = $this->createResponse();
        $this->getInjectableFactory()->create(Authorize::class)->run(
            $this->createRequest(
                method: Method::GET,
                queryParams: [
                    'response_type' => 'code',
                    'client_id' => $clientIdentifier,
                    'redirect_uri' => self::OAUTH_REDIRECT_URI,
                    'scope' => Contact::ENTITY_TYPE,
                    'code_challenge' => $codeChallenge,
                    'code_challenge_method' => 'S256',
                    'state' => $oauthState,
                ],
                resourcePath: '/oauth/authorize',
            ),
            $badScopeResponse,
        );
        $this->assertSame(400, $badScopeResponse->getStatusCode());
        $badScopeBody = $this->decodeJsonObject((string) $badScopeResponse->getBody());
        $this->assertSame('invalid_scope', $badScopeBody->error ?? null);
        $this->assertSame(0, $session->countKeys(), 'Rejected authorize request must not populate OAuth session.');

        // 3b. Valid Authorize stores request in Session -> AuthorizeComplete rejects consent-time scope escalation (403) & clears one-time session.
        $startResponse1 = $this->createResponse();
        $this->getInjectableFactory()->create(Authorize::class)->run(
            $this->createRequest(
                method: Method::GET,
                queryParams: [
                    'response_type' => 'code',
                    'client_id' => $clientIdentifier,
                    'redirect_uri' => self::OAUTH_REDIRECT_URI,
                    'scope' => Account::ENTITY_TYPE,
                    'code_challenge' => $codeChallenge,
                    'code_challenge_method' => 'S256',
                    'state' => $oauthState,
                ],
                resourcePath: '/oauth/authorize',
            ),
            $startResponse1,
        );
        $this->assertSame(200, $startResponse1->getStatusCode());
        $this->assertSame(1, $session->countKeys(), 'Valid Authorize must store pending authorization request in Session.');

        $this->auth('qa-oauth-user');
        $this->reCreateApplication(reuse: true, binding: $bindSession);

        $completeEntryPoint = $this->getInjectableFactory()->create(AuthorizeComplete::class);
        $this->assertThrows(
            Forbidden::class,
            403,
            function () use ($completeEntryPoint, $clientIdentifier): void {
                $completeEntryPoint->run(
                    $this->createRequest(
                        method: Method::POST,
                        headers: ['Content-Type' => 'application/x-www-form-urlencoded'],
                        body: http_build_query([
                            'clientId' => $clientIdentifier,
                            'approved' => 'true',
                            'scopes' => Account::ENTITY_TYPE . ' ' . Contact::ENTITY_TYPE,
                        ]),
                        resourcePath: '?entryPoint=oAuthAuthorizeComplete',
                    ),
                    $this->createResponse(),
                );
            },
            'Consent completion with escalated scope outside stored request must throw Forbidden (403).'
        );
        $this->assertSame(0, $session->countKeys(), 'AuthorizeComplete must consume pending OAuth session entry (clear: true).');

        // Re-submitting AuthorizeComplete after one-time session consumption must throw NotFound (404).
        $this->assertThrows(
            NotFound::class,
            404,
            function () use ($completeEntryPoint, $clientIdentifier): void {
                $completeEntryPoint->run(
                    $this->createRequest(
                        method: Method::POST,
                        headers: ['Content-Type' => 'application/x-www-form-urlencoded'],
                        body: http_build_query([
                            'clientId' => $clientIdentifier,
                            'approved' => 'true',
                            'scopes' => Account::ENTITY_TYPE,
                        ]),
                        resourcePath: '?entryPoint=oAuthAuthorizeComplete',
                    ),
                    $this->createResponse(),
                );
            },
            'Re-submitting AuthorizeComplete without fresh Authorize session must throw NotFound (404).'
        );

        // 3c. User consent denial (`approved => 'false'`) -> HTTP 302 `error=access_denied`, 0 codes minted, session cleared.
        $this->reCreateApplication(reuse: true, noUser: true, binding: $bindSession);
        $denyStartResp = $this->createResponse();
        $this->getInjectableFactory()->create(Authorize::class)->run(
            $this->createRequest(
                method: Method::GET,
                queryParams: [
                    'response_type' => 'code',
                    'client_id' => $clientIdentifier,
                    'redirect_uri' => self::OAUTH_REDIRECT_URI,
                    'scope' => Account::ENTITY_TYPE,
                    'code_challenge' => $codeChallenge,
                    'code_challenge_method' => 'S256',
                    'state' => $oauthState,
                ],
                resourcePath: '/oauth/authorize',
            ),
            $denyStartResp,
        );
        $this->assertSame(200, $denyStartResp->getStatusCode());
        $this->assertSame(1, $session->countKeys());

        $this->auth('qa-oauth-user');
        $this->reCreateApplication(reuse: true, binding: $bindSession);

        $denyCompleteResp = $this->createResponse();
        $this->getInjectableFactory()->create(AuthorizeComplete::class)->run(
            $this->createRequest(
                method: Method::POST,
                headers: ['Content-Type' => 'application/x-www-form-urlencoded'],
                body: http_build_query([
                    'clientId' => $clientIdentifier,
                    'approved' => 'false',
                    'scopes' => Account::ENTITY_TYPE,
                ]),
                resourcePath: '?entryPoint=oAuthAuthorizeComplete',
            ),
            $denyCompleteResp,
        );
        $this->assertSame(302, $denyCompleteResp->getStatusCode());
        $this->assertSame(0, $session->countKeys(), 'Denied OAuth consent must clear session entry.');
        $denyLocation = $denyCompleteResp->toPsr7()->getHeaderLine('Location');
        $this->assertStringStartsWith(self::OAUTH_REDIRECT_URI, $denyLocation);
        $denyQueryString = parse_url($denyLocation, PHP_URL_QUERY);
        $this->assertIsString($denyQueryString);
        parse_str($denyQueryString, $denyQuery);
        $this->assertSame('access_denied', $denyQuery['error'] ?? null);
        $this->assertSame($oauthState, $denyQuery['state'] ?? null);
        $this->assertArrayNotHasKey('code', $denyQuery);
        $this->assertSame(
            0,
            $this->getEntityManager()
                ->getRDBRepositoryByClass(AuthorizationCode::class)
                ->where([AuthorizationCode::FILED_CLIENT . 'Id' => $client->getId()])
                ->count(),
            'Denied OAuth consent must mint 0 AuthorizationCode rows.'
        );

        // 3d. Fresh Authorize + valid AuthorizeComplete -> HTTP 302 redirect with PKCE S256 authorization code & matching state.
        $this->reCreateApplication(reuse: true, noUser: true, binding: $bindSession);
        $startResponse2 = $this->createResponse();
        $this->getInjectableFactory()->create(Authorize::class)->run(
            $this->createRequest(
                method: Method::GET,
                queryParams: [
                    'response_type' => 'code',
                    'client_id' => $clientIdentifier,
                    'redirect_uri' => self::OAUTH_REDIRECT_URI,
                    'scope' => Account::ENTITY_TYPE,
                    'code_challenge' => $codeChallenge,
                    'code_challenge_method' => 'S256',
                    'state' => $oauthState,
                ],
                resourcePath: '/oauth/authorize',
            ),
            $startResponse2,
        );
        $this->assertSame(200, $startResponse2->getStatusCode());
        $this->assertSame(1, $session->countKeys());

        $this->auth('qa-oauth-user');
        $this->reCreateApplication(reuse: true, binding: $bindSession);

        $completeResponse = $this->createResponse();
        $this->getInjectableFactory()->create(AuthorizeComplete::class)->run(
            $this->createRequest(
                method: Method::POST,
                headers: ['Content-Type' => 'application/x-www-form-urlencoded'],
                body: http_build_query([
                    'clientId' => $clientIdentifier,
                    'approved' => 'true',
                    'scopes' => Account::ENTITY_TYPE,
                ]),
                resourcePath: '?entryPoint=oAuthAuthorizeComplete',
            ),
            $completeResponse,
        );

        $this->assertSame(302, $completeResponse->getStatusCode());
        $this->assertSame(0, $session->countKeys(), 'Completed OAuth authorization must clear session entry.');

        $location = $completeResponse->toPsr7()->getHeaderLine('Location');
        $this->assertStringStartsWith(self::OAUTH_REDIRECT_URI, $location);

        $redirectQueryString = parse_url($location, PHP_URL_QUERY);
        $this->assertIsString($redirectQueryString);

        parse_str($redirectQueryString, $redirectQuery);
        $this->assertArrayHasKey('code', $redirectQuery);
        $this->assertIsString($redirectQuery['code']);
        $this->assertNotSame('', $redirectQuery['code']);
        $this->assertSame($oauthState, $redirectQuery['state'] ?? null);

        $authCode = $redirectQuery['code'];

        $authCodeRow = $this->getEntityManager()
            ->getRDBRepositoryByClass(AuthorizationCode::class)
            ->where([
                AuthorizationCode::FILED_CLIENT . 'Id' => $client->getId(),
                AuthorizationCode::FIELD_USER . 'Id' => $oauthUserId,
            ])
            ->findOne();
        $this->assertNotNull($authCodeRow);
        $this->assertSame(AuthorizationCode::STATUS_ACTIVE, $authCodeRow->get(AuthorizationCode::FIELD_STATUS));
        $this->assertTrue($authCodeRow->isActive());
        $this->assertSame([Account::ENTITY_TYPE], $authCodeRow->getScopes());

        // 4. Reject wrong PKCE verifiers via Token entry point (`POST /oauth/token`).
        $shortVerifierResponse = $this->callOAuthTokenEndpoint([
            'grant_type' => 'authorization_code',
            'client_id' => $clientIdentifier,
            'client_secret' => $secretValue,
            'redirect_uri' => self::OAUTH_REDIRECT_URI,
            'code' => $authCode,
            'code_verifier' => 'too-short',
        ]);
        $this->assertSame(400, $shortVerifierResponse->getStatusCode());
        $shortVerifierBody = $this->decodeJsonObject((string) $shortVerifierResponse->getBody());
        $this->assertSame('invalid_request', $shortVerifierBody->error ?? null);

        $wrongVerifier = PkceUtil::generateCodeVerifier();

        while ($wrongVerifier === $codeVerifier) {
            $wrongVerifier = PkceUtil::generateCodeVerifier();
        }

        $wrongVerifierResponse = $this->callOAuthTokenEndpoint([
            'grant_type' => 'authorization_code',
            'client_id' => $clientIdentifier,
            'client_secret' => $secretValue,
            'redirect_uri' => self::OAUTH_REDIRECT_URI,
            'code' => $authCode,
            'code_verifier' => $wrongVerifier,
        ]);
        $this->assertSame(400, $wrongVerifierResponse->getStatusCode());
        $wrongVerifierBody = $this->decodeJsonObject((string) $wrongVerifierResponse->getBody());
        $this->assertSame('invalid_grant', $wrongVerifierBody->error ?? null);

        $wrongSecretTokenResp = $this->callOAuthTokenEndpoint([
            'grant_type' => 'authorization_code',
            'client_id' => $clientIdentifier,
            'client_secret' => 'wrong-token-endpoint-secret',
            'redirect_uri' => self::OAUTH_REDIRECT_URI,
            'code' => $authCode,
            'code_verifier' => $codeVerifier,
        ]);
        $this->assertSame(401, $wrongSecretTokenResp->getStatusCode());
        $wrongSecretTokenBody = $this->decodeJsonObject((string) $wrongSecretTokenResp->getBody());
        $this->assertSame('invalid_client', $wrongSecretTokenBody->error ?? null);

        $wrongRedirectTokenResp = $this->callOAuthTokenEndpoint([
            'grant_type' => 'authorization_code',
            'client_id' => $clientIdentifier,
            'client_secret' => $secretValue,
            'redirect_uri' => 'https://evil.example/cb',
            'code' => $authCode,
            'code_verifier' => $codeVerifier,
        ]);
        $this->assertSame(400, $wrongRedirectTokenResp->getStatusCode());
        $wrongRedirectTokenBody = $this->decodeJsonObject((string) $wrongRedirectTokenResp->getBody());
        $this->assertContains($wrongRedirectTokenBody->error ?? null, ['invalid_grant', 'invalid_request']);

        $mintedCountBeforeValid = $this->getEntityManager()
            ->getRDBRepositoryByClass(AccessToken::class)
            ->where([AccessToken::FIELD_CLIENT . 'Id' => $client->getId()])
            ->count();
        $this->assertSame(0, $mintedCountBeforeValid, 'Failed PKCE verifiers, bad secret, or redirect_uri mismatch must mint 0 OAuthAccessToken rows.');

        // 5. Valid PKCE S256 token exchange -> HTTP 200 Bearer + access_token + refresh_token.
        $tokenResponse = $this->callOAuthTokenEndpoint([
            'grant_type' => 'authorization_code',
            'client_id' => $clientIdentifier,
            'client_secret' => $secretValue,
            'redirect_uri' => self::OAUTH_REDIRECT_URI,
            'code' => $authCode,
            'code_verifier' => $codeVerifier,
        ]);
        $this->assertSame(200, $tokenResponse->getStatusCode());
        $tokenBody = $this->decodeJsonObject((string) $tokenResponse->getBody());
        $this->assertSame('Bearer', $tokenBody->token_type ?? null);
        $this->assertIsString($tokenBody->access_token ?? null);
        $this->assertNotSame('', $tokenBody->access_token);
        $this->assertIsString($tokenBody->refresh_token ?? null);
        $this->assertNotSame('', $tokenBody->refresh_token);

        $accessTokenValue = $tokenBody->access_token;
        $refreshTokenValue = $tokenBody->refresh_token;

        $accessTokenRepo = $this->getInjectableFactory()->create(AccessTokenRepository::class);
        $accessTokenEntity = $accessTokenRepo->getByIdentifier($accessTokenValue);
        $this->assertNotNull($accessTokenEntity);
        $this->assertTrue($accessTokenEntity->isActive());
        $this->assertFalse($accessTokenEntity->isRevoked());
        $this->assertSame([Account::ENTITY_TYPE], $accessTokenEntity->getScopes());
        $accessTokenEntityId = $accessTokenEntity->getId();

        $reloadedAuthCode = $this->getEntityManager()
            ->getRDBRepositoryByClass(AuthorizationCode::class)
            ->getById($authCodeRow->getId());
        $this->assertNotNull($reloadedAuthCode);
        $this->assertTrue($reloadedAuthCode->isRevoked());

        // 6. Code replay with same $code + $verifier -> HTTP 400 `invalid_grant`.
        $replayResponse = $this->callOAuthTokenEndpoint([
            'grant_type' => 'authorization_code',
            'client_id' => $clientIdentifier,
            'client_secret' => $secretValue,
            'redirect_uri' => self::OAUTH_REDIRECT_URI,
            'code' => $authCode,
            'code_verifier' => $codeVerifier,
        ]);
        $this->assertSame(400, $replayResponse->getStatusCode());
        $replayBody = $this->decodeJsonObject((string) $replayResponse->getBody());
        $this->assertSame('invalid_grant', $replayBody->error ?? null);

        $this->assertSame(
            1,
            $this->getEntityManager()
                ->getRDBRepositoryByClass(AccessToken::class)
                ->where([AccessToken::FIELD_CLIENT . 'Id' => $client->getId()])
                ->count(),
            'Replayed authorization code must not mint an additional OAuthAccessToken.'
        );

        // 7. Scoped Bearer auth & ACL enforcement.
        $this->reCreateApplication(reuse: true, noUser: true);

        $bearerAuth = $this->buildApiAuth();
        $bearerResponse = $this->createResponse();
        $bearerResult = $bearerAuth->process(
            $this->createRequest(
                method: Method::GET,
                headers: ['Authorization' => 'Bearer ' . $accessTokenValue],
            ),
            $bearerResponse
        );

        $this->assertTrue($bearerResult->isResolved());

        $appState = $this->getContainer()->getByClass(ApplicationState::class);
        $this->assertTrue($appState->hasUser());
        $this->assertSame($oauthUserId, $appState->getUserId());
        $this->assertSame([Account::ENTITY_TYPE], $appState->getUser()->getScopes());

        $scopedSc = $this->getContainer()->getByClass(ServiceContainer::class);

        // Account is within token scope -> read succeeds.
        $scopedAccount = $scopedSc->getByClass(Account::class)->read($accountId, ReadParams::create())->getEntity();
        $this->assertSame($accountId, $scopedAccount->getId());

        // Contact is outside token scope (despite Role granting Contact all) -> read & find throw Forbidden (403).
        $this->assertThrows(
            Forbidden::class,
            403,
            static function () use ($scopedSc, $contactId): void {
                $scopedSc->getByClass(Contact::class)->read($contactId, ReadParams::create());
            },
            'Scoped OAuth2 token without Contact scope must deny Contact::read().'
        );

        $this->assertThrows(
            Forbidden::class,
            403,
            static function () use ($scopedSc): void {
                $scopedSc->getByClass(Contact::class)->find(SearchParams::create());
            },
            'Scoped OAuth2 token without Contact scope must deny Contact::find().'
        );

        // OAuthAccessToken controller index is admin-only -> Forbidden (403) for regular user.
        $this->assertThrows(
            Forbidden::class,
            403,
            function (): void {
                $this->invokeControllerJson(
                    controller: AccessToken::ENTITY_TYPE,
                    action: 'index',
                    method: Method::GET,
                    resourcePath: '/OAuthAccessToken',
                );
            },
            'Regular user must be denied OAuthAccessToken controller index.'
        );

        // Admin OAuthAccessToken postActionCreate is unconditionally Forbidden (403).
        $this->authenticate('qa-oauth-admin');
        $this->assertTrue($this->getContainer()->getByClass(ApplicationState::class)->getUser()->isAdmin());

        $this->assertThrows(
            Forbidden::class,
            403,
            function (): void {
                $this->invokeControllerJson(
                    controller: AccessToken::ENTITY_TYPE,
                    action: 'create',
                    method: Method::POST,
                    payload: (object) [],
                    resourcePath: '/OAuthAccessToken',
                );
            },
            'Admin postActionCreate on OAuthAccessToken must throw Forbidden (403).'
        );

        // 8a. Regular non-admin PostRevoke on active token must throw Forbidden (403) and keep token active.
        $this->authenticate('qa-oauth-user');
        $regPostRevokeAction = $this->getInjectableFactory()->create(PostRevoke::class);
        $this->assertThrows(
            Forbidden::class,
            403,
            function () use ($regPostRevokeAction, $accessTokenEntityId): void {
                $regPostRevokeAction->process(
                    $this->createRequest(
                        method: Method::POST,
                        routeParams: ['id' => $accessTokenEntityId],
                        resourcePath: '/OAuthAccessToken/' . $accessTokenEntityId . '/revoke',
                    )
                );
            },
            'Regular user PostRevoke on OAuthAccessToken must throw Forbidden (403).'
        );

        // 8b. TokenRevoke with wrong client_secret -> HTTP 401 `invalid_client` and token remains active in MariaDB.
        $this->reCreateApplication(reuse: true, noUser: true);
        $badSecretRevokeResp = $this->createResponse();
        $this->getInjectableFactory()->create(TokenRevoke::class)->run(
            $this->createRequest(
                method: Method::POST,
                headers: ['Content-Type' => 'application/x-www-form-urlencoded'],
                body: http_build_query([
                    'token' => $accessTokenValue,
                    'token_type_hint' => 'access_token',
                    'client_id' => $clientIdentifier,
                    'client_secret' => 'qa-wrong-secret-value',
                ]),
                resourcePath: '/oauth/token/revoke',
            ),
            $badSecretRevokeResp,
        );
        $this->assertSame(401, $badSecretRevokeResp->getStatusCode());
        $badSecretRevokeBody = $this->decodeJsonObject((string) $badSecretRevokeResp->getBody());
        $this->assertSame('invalid_client', $badSecretRevokeBody->error ?? null);

        $stillActiveAfterBadRevoke = $this->getInjectableFactory()
            ->create(AccessTokenRepository::class)
            ->getByIdentifier($accessTokenValue);
        $this->assertNotNull($stillActiveAfterBadRevoke);
        $this->assertTrue($stillActiveAfterBadRevoke->isActive());
        $this->assertFalse($stillActiveAfterBadRevoke->isRevoked());

        // 8b2. Cross-client TokenRevoke isolation: another confidential Client B submitting Client A's token
        // returns RFC 7009 HTTP 200 while leaving Client A's token active in MariaDB.
        $this->authenticate();
        $emCross = $this->getEntityManager();
        $crossClient = $emCross->getRDBRepositoryByClass(Client::class)->getNew();
        $crossClient
            ->setName('QA Cross-Client Revoke Isolation')
            ->setScopes([Account::ENTITY_TYPE])
            ->setClientType(ClientType::Confidential)
            ->setRedirectUris([self::OAUTH_REDIRECT_URI])
            ->setActive();
        $emCross->saveEntity($crossClient);
        $crossClientId = $crossClient->getIdentifier();
        $this->assertIsString($crossClientId);

        $crossSecret = $emCross->getRDBRepositoryByClass(ClientSecret::class)->getNew();
        $crossSecret
            ->setClient($crossClient)
            ->setExpirationDate(Date::createToday()->addYears(1));
        $emCross->saveEntity($crossSecret);
        $crossSecretValue = $crossSecret->getValue();
        $this->assertNotSame('', $crossSecretValue);

        $this->reCreateApplication(reuse: true, noUser: true);
        $crossClientRevokeResp = $this->createResponse();
        $this->getInjectableFactory()->create(TokenRevoke::class)->run(
            $this->createRequest(
                method: Method::POST,
                headers: ['Content-Type' => 'application/x-www-form-urlencoded'],
                body: http_build_query([
                    'token' => $accessTokenValue,
                    'token_type_hint' => 'access_token',
                    'client_id' => $crossClientId,
                    'client_secret' => $crossSecretValue,
                ]),
                resourcePath: '/oauth/token/revoke',
            ),
            $crossClientRevokeResp,
        );
        $this->assertSame(200, $crossClientRevokeResp->getStatusCode());

        $stillActiveAfterCrossClient = $this->getInjectableFactory()
            ->create(AccessTokenRepository::class)
            ->getByIdentifier($accessTokenValue);
        $this->assertNotNull($stillActiveAfterCrossClient);
        $this->assertTrue(
            $stillActiveAfterCrossClient->isActive(),
            'Cross-client TokenRevoke must NOT revoke another client\'s OAuthAccessToken.'
        );
        $this->assertFalse($stillActiveAfterCrossClient->isRevoked());

        // 8c. Admin PostRevoke on active token succeeds (HTTP 200), persists revoked in MariaDB, and repeat throws Conflict (409).
        $this->authenticate('qa-oauth-admin');
        $postRevokeAction = $this->getInjectableFactory()->create(PostRevoke::class);
        $adminRevokeResp = $postRevokeAction->process(
            $this->createRequest(
                method: Method::POST,
                routeParams: ['id' => $accessTokenEntityId],
                resourcePath: '/OAuthAccessToken/' . $accessTokenEntityId . '/revoke',
            )
        );
        $this->assertSame(200, $adminRevokeResp->getStatusCode());

        $revokedToken = $this->getInjectableFactory()
            ->create(AccessTokenRepository::class)
            ->getByIdentifier($accessTokenValue);
        $this->assertNotNull($revokedToken);
        $this->assertTrue($revokedToken->isRevoked());
        $this->assertFalse($revokedToken->isActive());

        $this->assertThrows(
            Conflict::class,
            409,
            function () use ($postRevokeAction, $accessTokenEntityId): void {
                $postRevokeAction->process(
                    $this->createRequest(
                        method: Method::POST,
                        routeParams: ['id' => $accessTokenEntityId],
                        resourcePath: '/OAuthAccessToken/' . $accessTokenEntityId . '/revoke',
                    )
                );
            },
            'Admin PostRevoke on already-revoked OAuthAccessToken must throw Conflict (409).'
        );

        // 8d. Re-auth with revoked Bearer token -> !isResolved(), HTTP 401 `access_denied`, hasUser() === false.
        $this->reCreateApplication(reuse: true, noUser: true);
        $reAuth = $this->buildApiAuth();
        $reAuthResponse = $this->createResponse();
        $reAuthResult = $reAuth->process(
            $this->createRequest(
                method: Method::GET,
                headers: ['Authorization' => 'Bearer ' . $accessTokenValue],
            ),
            $reAuthResponse
        );

        $this->assertFalse($reAuthResult->isResolved());
        $this->assertSame(401, $reAuthResponse->getStatusCode());
        $reAuthBody = $this->decodeJsonObject((string) $reAuthResponse->getBody());
        $this->assertSame('access_denied', $reAuthBody->error ?? null);
        $this->assertFalse($this->getContainer()->getByClass(ApplicationState::class)->hasUser());

        // 9. Refresh-token rotation, old refresh-token replay rejection, and cascading refresh_token revocation.
        $refreshResp = $this->callOAuthTokenEndpoint([
            'grant_type' => 'refresh_token',
            'refresh_token' => $refreshTokenValue,
            'client_id' => $clientIdentifier,
            'client_secret' => $secretValue,
            'redirect_uri' => self::OAUTH_REDIRECT_URI,
        ]);
        $this->assertSame(200, $refreshResp->getStatusCode());
        $refreshBody = $this->decodeJsonObject((string) $refreshResp->getBody());
        $this->assertSame('Bearer', $refreshBody->token_type ?? null);
        $this->assertIsString($refreshBody->access_token ?? null);
        $this->assertNotSame('', $refreshBody->access_token);
        $this->assertNotSame($accessTokenValue, $refreshBody->access_token);
        $this->assertIsString($refreshBody->refresh_token ?? null);
        $this->assertNotSame('', $refreshBody->refresh_token);
        $this->assertNotSame($refreshTokenValue, $refreshBody->refresh_token);

        $rotatedAccessToken = $refreshBody->access_token;
        $rotatedRefreshToken = $refreshBody->refresh_token;

        // Replaying the rotated-out refresh_token must fail with HTTP 400 `invalid_grant`.
        $replayRefreshResp = $this->callOAuthTokenEndpoint([
            'grant_type' => 'refresh_token',
            'refresh_token' => $refreshTokenValue,
            'client_id' => $clientIdentifier,
            'client_secret' => $secretValue,
            'redirect_uri' => self::OAUTH_REDIRECT_URI,
        ]);
        $this->assertSame(400, $replayRefreshResp->getStatusCode());
        $replayRefreshBody = $this->decodeJsonObject((string) $replayRefreshResp->getBody());
        $this->assertSame('invalid_grant', $replayRefreshBody->error ?? null);

        // 9c. Valid RFC 7009 TokenRevoke with `token_type_hint => 'access_token'` exercises TokenRevokeService::revokeAccessToken():
        // revokes `$rotatedAccessToken` in MariaDB, denies Bearer auth (401), and leaves `$rotatedRefreshToken` active.
        $revokeAccessResp = $this->createResponse();
        $this->getInjectableFactory()->create(TokenRevoke::class)->run(
            $this->createRequest(
                method: Method::POST,
                headers: ['Content-Type' => 'application/x-www-form-urlencoded'],
                body: http_build_query([
                    'token' => $rotatedAccessToken,
                    'token_type_hint' => 'access_token',
                    'client_id' => $clientIdentifier,
                    'client_secret' => $secretValue,
                ]),
                resourcePath: '/oauth/token/revoke',
            ),
            $revokeAccessResp,
        );
        $this->assertSame(200, $revokeAccessResp->getStatusCode());

        $revokedRotatedAccess = $this->getInjectableFactory()
            ->create(AccessTokenRepository::class)
            ->getByIdentifier($rotatedAccessToken);
        $this->assertNotNull($revokedRotatedAccess);
        $this->assertTrue(
            $revokedRotatedAccess->isRevoked(),
            'Valid TokenRevoke(token_type_hint=access_token) must revoke OAuthAccessToken in MariaDB.'
        );
        $this->assertFalse($revokedRotatedAccess->isActive());

        $this->reCreateApplication(reuse: true, noUser: true);
        $revokedRotatedBearerResp = $this->createResponse();
        $revokedRotatedBearerRes = $this->buildApiAuth()->process(
            $this->createRequest(
                method: Method::GET,
                headers: ['Authorization' => 'Bearer ' . $rotatedAccessToken],
            ),
            $revokedRotatedBearerResp,
        );
        $this->assertFalse($revokedRotatedBearerRes->isResolved());
        $this->assertSame(401, $revokedRotatedBearerResp->getStatusCode());
        $this->assertSame('access_denied', $this->decodeJsonObject((string) $revokedRotatedBearerResp->getBody())->error ?? null);

        // `$rotatedRefreshToken` remains active after access_token-only revocation and can mint a fresh pair.
        $refreshResp2 = $this->callOAuthTokenEndpoint([
            'grant_type' => 'refresh_token',
            'refresh_token' => $rotatedRefreshToken,
            'client_id' => $clientIdentifier,
            'client_secret' => $secretValue,
            'redirect_uri' => self::OAUTH_REDIRECT_URI,
        ]);
        $this->assertSame(200, $refreshResp2->getStatusCode());
        $refreshBody2 = $this->decodeJsonObject((string) $refreshResp2->getBody());
        $this->assertIsString($refreshBody2->access_token ?? null);
        $this->assertNotSame('', $refreshBody2->access_token);
        $this->assertIsString($refreshBody2->refresh_token ?? null);
        $this->assertNotSame('', $refreshBody2->refresh_token);

        $thirdAccessToken = $refreshBody2->access_token;
        $thirdRefreshToken = $refreshBody2->refresh_token;

        // 9d. Revoking `$thirdRefreshToken` via TokenRevoke (`token_type_hint => 'refresh_token'`) must cascade-revoke
        // BOTH the OAuthRefreshToken row AND its linked `$thirdAccessToken` OAuthAccessToken row in MariaDB.
        $refreshExtractor = $this->getInjectableFactory()->create(RefreshTokenDataExtractor::class);
        $thirdRefreshId = $refreshExtractor->extractIdentifier($thirdRefreshToken);
        $refreshTokenRepo = $this->getInjectableFactory()->create(RefreshTokenRepository::class);
        $activeThirdRefresh = $refreshTokenRepo->getActiveByIdentifier($thirdRefreshId);
        $this->assertInstanceOf(RefreshToken::class, $activeThirdRefresh);

        // 9d0. Cross-client TokenRevoke with `token_type_hint => 'refresh_token'` MUST NOT revoke Client A's refresh or access token.
        $crossRefreshRevokeResp = $this->createResponse();
        $this->getInjectableFactory()->create(TokenRevoke::class)->run(
            $this->createRequest(
                method: Method::POST,
                headers: ['Content-Type' => 'application/x-www-form-urlencoded'],
                body: http_build_query([
                    'token' => $thirdRefreshToken,
                    'token_type_hint' => 'refresh_token',
                    'client_id' => $crossClientId,
                    'client_secret' => $crossSecretValue,
                ]),
                resourcePath: '/oauth/token/revoke',
            ),
            $crossRefreshRevokeResp,
        );
        $this->assertSame(200, $crossRefreshRevokeResp->getStatusCode());
        $this->assertInstanceOf(
            RefreshToken::class,
            $refreshTokenRepo->getActiveByIdentifier($thirdRefreshId),
            'Cross-client TokenRevoke(refresh_token) must leave Client A refresh_token active in MariaDB.'
        );
        $thirdAccessStillActive = $this->getInjectableFactory()
            ->create(AccessTokenRepository::class)
            ->getByIdentifier($thirdAccessToken);
        $this->assertNotNull($thirdAccessStillActive);
        $this->assertTrue(
            $thirdAccessStillActive->isActive(),
            'Cross-client TokenRevoke(refresh_token) must leave Client A linked access_token active in MariaDB.'
        );

        // 9d1. Unsupported `token_type_hint` on TokenRevoke -> HTTP 400 `unsupported_token_type` (RFC 7009).
        $badHintRevokeResp = $this->createResponse();
        $this->getInjectableFactory()->create(TokenRevoke::class)->run(
            $this->createRequest(
                method: Method::POST,
                headers: ['Content-Type' => 'application/x-www-form-urlencoded'],
                body: http_build_query([
                    'token' => $thirdRefreshToken,
                    'token_type_hint' => 'id_token',
                    'client_id' => $clientIdentifier,
                    'client_secret' => $secretValue,
                ]),
                resourcePath: '/oauth/token/revoke',
            ),
            $badHintRevokeResp,
        );
        $this->assertSame(400, $badHintRevokeResp->getStatusCode());
        $this->assertSame(
            'unsupported_token_type',
            $this->decodeJsonObject((string) $badHintRevokeResp->getBody())->error ?? null
        );

        // 9d2. Valid RFC 7009 TokenRevoke using HTTP Basic client auth with OMITTED `token_type_hint`
        // must locate `$thirdRefreshToken` and cascade-revoke BOTH the OAuthRefreshToken row AND its linked `$thirdAccessToken`.
        $revokeRefreshResp = $this->createResponse();
        $this->getInjectableFactory()->create(TokenRevoke::class)->run(
            $this->createRequest(
                method: Method::POST,
                headers: [
                    'Content-Type' => 'application/x-www-form-urlencoded',
                    'Authorization' => 'Basic ' . base64_encode($clientIdentifier . ':' . $secretValue),
                ],
                body: http_build_query([
                    'token' => $thirdRefreshToken,
                ]),
                resourcePath: '/oauth/token/revoke',
            ),
            $revokeRefreshResp,
        );
        $this->assertSame(200, $revokeRefreshResp->getStatusCode());

        $this->assertNull(
            $refreshTokenRepo->getActiveByIdentifier($thirdRefreshId),
            'Revoked refresh_token must no longer be active in MariaDB.'
        );
        $reloadedRefresh = $this->getEntityManager()
            ->getRDBRepositoryByClass(RefreshToken::class)
            ->getById($activeThirdRefresh->getId());
        $this->assertNotNull($reloadedRefresh);
        $this->assertTrue($reloadedRefresh->isRevoked());

        $cascadedAccess = $this->getInjectableFactory()
            ->create(AccessTokenRepository::class)
            ->getByIdentifier($thirdAccessToken);
        $this->assertNotNull($cascadedAccess);
        $this->assertTrue(
            $cascadedAccess->isRevoked(),
            'Revoking refresh_token must cascade-revoke its linked OAuthAccessToken in MariaDB.'
        );
        $this->assertFalse($cascadedAccess->isActive());

        // Subsequent refresh with revoked refresh_token -> HTTP 400 `invalid_grant`.
        $postRevokeRefreshResp = $this->callOAuthTokenEndpoint([
            'grant_type' => 'refresh_token',
            'refresh_token' => $thirdRefreshToken,
            'client_id' => $clientIdentifier,
            'client_secret' => $secretValue,
            'redirect_uri' => self::OAUTH_REDIRECT_URI,
        ]);
        $this->assertSame(400, $postRevokeRefreshResp->getStatusCode());
        $postRevokeRefreshBody = $this->decodeJsonObject((string) $postRevokeRefreshResp->getBody());
        $this->assertSame('invalid_grant', $postRevokeRefreshBody->error ?? null);

        // Subsequent Bearer auth with cascade-revoked access_token -> HTTP 401 `access_denied`.
        $this->reCreateApplication(reuse: true, noUser: true);
        $cascadedReAuthResp = $this->createResponse();
        $cascadedReAuthRes = $this->buildApiAuth()->process(
            $this->createRequest(
                method: Method::GET,
                headers: ['Authorization' => 'Bearer ' . $thirdAccessToken],
            ),
            $cascadedReAuthResp,
        );
        $this->assertFalse($cascadedReAuthRes->isResolved());
        $this->assertSame(401, $cascadedReAuthResp->getStatusCode());
        $cascadedReAuthBody = $this->decodeJsonObject((string) $cascadedReAuthResp->getBody());
        $this->assertSame('access_denied', $cascadedReAuthBody->error ?? null);
        $this->assertFalse($this->getContainer()->getByClass(ApplicationState::class)->hasUser());
    }

    /**
     * End-to-end real-MariaDB regression test for OAuth2 Server security & expiry denial boundaries:
     * - Expired `OAuthAccessToken` (`expiresAt <= now`) fails Bearer auth with HTTP 401 `access_denied`
     *   (`'The access token expired.'`) while leaving `ApplicationState::hasUser() === false`.
     * - Deactivated `OAuthClient` (`status = Inactive`) immediately invalidates existing active Bearer
     *   tokens (HTTP 401 `access_denied`, `'The client is not active.'`) AND rejects new `GET /oauth/authorize`
     *   requests with HTTP 401 `invalid_client`.
     * - Anti-escalation guards on `AuthorizeComplete`: OAuth-scoped Bearer user (`getScopes() !== null`),
     *   API user (`User::TYPE_API`), and Portal user (`User::TYPE_PORTAL`) are all rejected with HTTP 302
     *   `error=access_denied` and 0 `OAuthAuthorizationCode` rows minted in MariaDB.
     * - Duplicate scopes (`'Account Account'`) on `AuthorizeComplete` throw `BadRequest` (400) and mint 0 codes.
     *
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testOAuth2ExpiryClientDeactivationAndAuthorizeCompleteUserGuards(): void
    {
        $em = $this->getEntityManager();

        $this->createUser([
            User::FIELD_USER_NAME => 'qa-oauth-guard-user',
            'lastName' => 'OAuthGuardUser',
        ], [
            Role::FIELD_DATA => [
                Account::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                ],
            ],
        ]);

        $apiKeyValue = 'qa-oauth-guard-api-key-0123456789abcdef';
        $this->createUser([
            User::FIELD_USER_NAME => 'qa-oauth-guard-api',
            'lastName' => 'OAuthGuardApi',
            User::FIELD_TYPE => User::TYPE_API,
            'authMethod' => 'ApiKey',
            'apiKey' => $apiKeyValue,
        ]);

        $portal = $em->createEntity(Portal::ENTITY_TYPE, [
            Field::NAME => 'QA OAuth Guard Portal',
            'isActive' => true,
        ]);
        $portalUser = $this->createUser([
            User::FIELD_USER_NAME => 'qa-oauth-guard-portal',
            'lastName' => 'OAuthGuardPortal',
            User::FIELD_TYPE => User::TYPE_PORTAL,
        ]);
        $em->getRDBRepositoryByClass(Portal::class)->getRelation($portal, 'users')->relate($portalUser);

        $client = $em->getRDBRepositoryByClass(Client::class)->getNew();
        $client
            ->setName('QA OAuth Guard Client')
            ->setScopes([Account::ENTITY_TYPE])
            ->setClientType(ClientType::Confidential)
            ->setRedirectUris([self::OAUTH_REDIRECT_URI])
            ->setActive();
        $em->saveEntity($client);

        $clientId = $client->getId();
        $clientIdentifier = $client->getIdentifier();
        $this->assertIsString($clientIdentifier);
        $this->assertNotSame('', $clientIdentifier);

        $secret = $em->getRDBRepositoryByClass(ClientSecret::class)->getNew();
        $secret
            ->setClient($client)
            ->setExpirationDate(Date::createToday()->addYears(1));
        $em->saveEntity($secret);
        $secretId = $secret->getId();
        $secretValue = $secret->getValue();
        $this->assertNotSame('', $secretValue);

        $this->createUser([
            User::FIELD_USER_NAME => 'qa-oauth-guard-admin',
            'lastName' => 'OAuthGuardAdmin',
            User::FIELD_TYPE => User::TYPE_ADMIN,
        ]);

        $scopedAllowedAccount = $em->createEntity(Account::ENTITY_TYPE, [
            Field::NAME => 'QA OAuth Scoped Admin Allowed Account',
        ]);
        $scopedDeniedContact = $em->createEntity(Contact::ENTITY_TYPE, [
            'firstName' => 'QA',
            'lastName' => 'OAuthScopedAdminDeniedContact',
        ]);
        $scopedAllowedAccountId = $scopedAllowedAccount->getId();
        $scopedDeniedContactId = $scopedDeniedContact->getId();

        $session = new class implements Session {
            /** @var array<string, mixed> */
            private array $store = [];

            public function get(string $key): mixed
            {
                return $this->store[$key] ?? null;
            }

            public function set(string $key, mixed $value): self
            {
                $this->store[$key] = $value;

                return $this;
            }

            public function clear(string $key): void
            {
                unset($this->store[$key]);
            }

            public function clearAll(): void
            {
                $this->store = [];
            }

            public function has(string $key): bool
            {
                return array_key_exists($key, $this->store);
            }

            public function countKeys(): int
            {
                return count($this->store);
            }
        };

        $bindSession = $this->prepareBinding(static function (Binder $binder) use ($session): void {
            $binder->bindInstance(Session::class, $session);
        });

        $startAuthorize = function (string $state) use ($clientIdentifier, $bindSession, $session): string {
            $verifier = PkceUtil::generateCodeVerifier();
            $challenge = PkceUtil::hashAndEncodeCodeVerifier($verifier);

            $this->reCreateApplication(reuse: true, noUser: true, binding: $bindSession);
            $startResp = $this->createResponse();
            $this->getInjectableFactory()->create(Authorize::class)->run(
                $this->createRequest(
                    method: Method::GET,
                    queryParams: [
                        'response_type' => 'code',
                        'client_id' => $clientIdentifier,
                        'redirect_uri' => self::OAUTH_REDIRECT_URI,
                        'scope' => Account::ENTITY_TYPE,
                        'code_challenge' => $challenge,
                        'code_challenge_method' => 'S256',
                        'state' => $state,
                    ],
                    resourcePath: '/oauth/authorize',
                ),
                $startResp,
            );
            $this->assertSame(200, $startResp->getStatusCode());
            $this->assertSame(1, $session->countKeys());

            return $verifier;
        };

        /**
         * @return array{code: string, verifier: string}
         */
        $issueAuthCode = function (string $state, string $userName = 'qa-oauth-guard-user') use (
            $startAuthorize,
            $clientIdentifier,
            $bindSession,
            $session,
        ): array {
            $verifier = $startAuthorize($state);

            $this->auth($userName);
            $this->reCreateApplication(reuse: true, binding: $bindSession);
            $completeResp = $this->createResponse();
            $this->getInjectableFactory()->create(AuthorizeComplete::class)->run(
                $this->createRequest(
                    method: Method::POST,
                    headers: ['Content-Type' => 'application/x-www-form-urlencoded'],
                    body: http_build_query([
                        'clientId' => $clientIdentifier,
                        'approved' => 'true',
                        'scopes' => Account::ENTITY_TYPE,
                    ]),
                    resourcePath: '?entryPoint=oAuthAuthorizeComplete',
                ),
                $completeResp,
            );
            $this->assertSame(302, $completeResp->getStatusCode());
            $this->assertSame(0, $session->countKeys());

            $loc = $completeResp->getHeader('Location');
            $this->assertIsString($loc);
            $qStr = parse_url($loc, PHP_URL_QUERY);
            $this->assertIsString($qStr);
            $qParams = [];
            parse_str($qStr, $qParams);
            $code = $qParams['code'] ?? null;
            $this->assertIsString($code);
            $this->assertNotSame('', $code);

            return [
                'code' => $code,
                'verifier' => $verifier,
            ];
        };

        /**
         * @return array{accessToken: string, refreshToken: string}
         */
        $mintTokenPair = function (string $state, string $userName = 'qa-oauth-guard-user') use (
            $issueAuthCode,
            $clientIdentifier,
            $secretValue,
        ): array {
            $authCode = $issueAuthCode($state, $userName);

            $tokenResp = $this->callOAuthTokenEndpoint([
                'grant_type' => 'authorization_code',
                'code' => $authCode['code'],
                'client_id' => $clientIdentifier,
                'client_secret' => $secretValue,
                'redirect_uri' => self::OAUTH_REDIRECT_URI,
                'code_verifier' => $authCode['verifier'],
            ]);
            $this->assertSame(200, $tokenResp->getStatusCode());
            $tokenBody = $this->decodeJsonObject((string) $tokenResp->getBody());
            $accessToken = $tokenBody->access_token ?? null;
            $refreshToken = $tokenBody->refresh_token ?? null;
            $this->assertIsString($accessToken);
            $this->assertNotSame('', $accessToken);
            $this->assertIsString($refreshToken);
            $this->assertNotSame('', $refreshToken);

            return [
                'accessToken' => $accessToken,
                'refreshToken' => $refreshToken,
            ];
        };

        $countAuthCodes = function () use ($clientId): int {
            return $this->getEntityManager()
                ->getRDBRepositoryByClass(AuthorizationCode::class)
                ->where(['clientId' => $clientId])
                ->count();
        };

        $countAccessTokens = function (?string $forClientId = null) use ($clientId): int {
            return $this->getEntityManager()
                ->getRDBRepositoryByClass(AccessToken::class)
                ->where(['clientId' => $forClientId ?? $clientId])
                ->count();
        };

        // 1. Expired OAuthAccessToken (`expiresAt <= now`) MUST fail Bearer auth with HTTP 401 `access_denied`.
        $token1 = $mintTokenPair('qa-guard-state-exp')['accessToken'];

        // Positive control: active unexpired token authenticates cleanly.
        $this->reCreateApplication(reuse: true, noUser: true);
        $posResp1 = $this->createResponse();
        $posRes1 = $this->buildApiAuth()->process(
            $this->createRequest(
                method: Method::GET,
                headers: ['Authorization' => 'Bearer ' . $token1],
            ),
            $posResp1,
        );
        $this->assertTrue($posRes1->isResolved(), 'Positive control: active unexpired Bearer token must authenticate.');

        // Backdate OAuthAccessToken.expiresAt to -60 seconds in MariaDB while keeping status = Active.
        $this->authenticate();
        $atRepo = $this->getInjectableFactory()->create(AccessTokenRepository::class);
        $token1Entity = $atRepo->getActiveByIdentifier($token1);
        $this->assertNotNull($token1Entity);
        $token1DbId = $token1Entity->getId();
        $token1Entity->setExpiresAt(DateTime::createNow()->modify('-60 seconds'));
        $this->getEntityManager()->saveEntity($token1Entity);

        $this->reCreateApplication(reuse: true, noUser: true);
        $expResp = $this->createResponse();
        $expRes = $this->buildApiAuth()->process(
            $this->createRequest(
                method: Method::GET,
                headers: ['Authorization' => 'Bearer ' . $token1],
            ),
            $expResp,
        );
        $this->assertFalse($expRes->isResolved(), 'Expired OAuthAccessToken must fail Bearer authentication.');
        $this->assertSame(401, $expResp->getStatusCode());
        $expBody = $this->decodeJsonObject((string) $expResp->getBody());
        $this->assertSame('access_denied', $expBody->error ?? null);
        $this->assertSame('The access token expired.', $expBody->error_description ?? null);
        $this->assertFalse($this->getContainer()->getByClass(ApplicationState::class)->hasUser());

        // 2. Deactivating OAuthClient MUST invalidate existing Bearer tokens AND block /oauth/authorize & /oauth/token.
        $pair2 = $mintTokenPair('qa-guard-state-client');
        $token2 = $pair2['accessToken'];
        $refresh2 = $pair2['refreshToken'];
        $pendingInactiveCode = $issueAuthCode('qa-guard-inactive-code');

        // Positive control before client deactivation.
        $this->reCreateApplication(reuse: true, noUser: true);
        $posResp2 = $this->createResponse();
        $posRes2 = $this->buildApiAuth()->process(
            $this->createRequest(
                method: Method::GET,
                headers: ['Authorization' => 'Bearer ' . $token2],
            ),
            $posResp2,
        );
        $this->assertTrue($posRes2->isResolved(), 'Positive control: active client Bearer token must authenticate.');

        $this->authenticate();
        $loadedClient = $this->getEntityManager()->getRDBRepositoryByClass(Client::class)->getById($clientId);
        $this->assertNotNull($loadedClient);
        $loadedClient->set(Client::FIELD_STATUS, Client::STATUS_INACTIVE);
        $this->getEntityManager()->saveEntity($loadedClient);

        $accessCountBeforeInactiveClient = $countAccessTokens();

        // 2a. Existing active Bearer token rejected with HTTP 401 `access_denied` ('The client is not active.').
        $this->reCreateApplication(reuse: true, noUser: true);
        $inactiveBearerResp = $this->createResponse();
        $inactiveBearerRes = $this->buildApiAuth()->process(
            $this->createRequest(
                method: Method::GET,
                headers: ['Authorization' => 'Bearer ' . $token2],
            ),
            $inactiveBearerResp,
        );
        $this->assertFalse($inactiveBearerRes->isResolved(), 'Deactivated OAuthClient must reject existing active Bearer tokens.');
        $this->assertSame(401, $inactiveBearerResp->getStatusCode());
        $inactiveBearerBody = $this->decodeJsonObject((string) $inactiveBearerResp->getBody());
        $this->assertSame('access_denied', $inactiveBearerBody->error ?? null);
        $this->assertSame('The client is not active.', $inactiveBearerBody->error_description ?? null);
        $this->assertFalse($this->getContainer()->getByClass(ApplicationState::class)->hasUser());

        // 2b. New GET /oauth/authorize for inactive client rejected with HTTP 401 `invalid_client` and 0 session entries.
        $this->reCreateApplication(reuse: true, noUser: true, binding: $bindSession);
        $inactiveAuthResp = $this->createResponse();
        $inactiveVerifier = PkceUtil::generateCodeVerifier();
        $this->getInjectableFactory()->create(Authorize::class)->run(
            $this->createRequest(
                method: Method::GET,
                queryParams: [
                    'response_type' => 'code',
                    'client_id' => $clientIdentifier,
                    'redirect_uri' => self::OAUTH_REDIRECT_URI,
                    'scope' => Account::ENTITY_TYPE,
                    'code_challenge' => PkceUtil::hashAndEncodeCodeVerifier($inactiveVerifier),
                    'code_challenge_method' => 'S256',
                    'state' => 'qa-guard-inactive',
                ],
                resourcePath: '/oauth/authorize',
            ),
            $inactiveAuthResp,
        );
        $this->assertSame(401, $inactiveAuthResp->getStatusCode());
        $inactiveAuthBody = $this->decodeJsonObject((string) $inactiveAuthResp->getBody());
        $this->assertSame('invalid_client', $inactiveAuthBody->error ?? null);
        $this->assertSame(0, $session->countKeys());

        // 2c. Inactive OAuthClient MUST also be rejected at POST /oauth/token for both refresh_token and authorization_code.
        $inactiveRefreshResp = $this->callOAuthTokenEndpoint([
            'grant_type' => 'refresh_token',
            'refresh_token' => $refresh2,
            'client_id' => $clientIdentifier,
            'client_secret' => $secretValue,
            'redirect_uri' => self::OAUTH_REDIRECT_URI,
        ]);
        $this->assertSame(401, $inactiveRefreshResp->getStatusCode());
        $this->assertSame('invalid_client', $this->decodeJsonObject((string) $inactiveRefreshResp->getBody())->error ?? null);

        $inactiveCodeResp = $this->callOAuthTokenEndpoint([
            'grant_type' => 'authorization_code',
            'code' => $pendingInactiveCode['code'],
            'client_id' => $clientIdentifier,
            'client_secret' => $secretValue,
            'redirect_uri' => self::OAUTH_REDIRECT_URI,
            'code_verifier' => $pendingInactiveCode['verifier'],
        ]);
        $this->assertSame(401, $inactiveCodeResp->getStatusCode());
        $this->assertSame('invalid_client', $this->decodeJsonObject((string) $inactiveCodeResp->getBody())->error ?? null);
        $this->assertSame(
            $accessCountBeforeInactiveClient,
            $countAccessTokens(),
            'Inactive OAuthClient must not mint any OAuthAccessToken rows at POST /oauth/token.'
        );

        // Inactive OAuthClient MUST also be rejected at POST /oauth/token/revoke with HTTP 401 `invalid_client`
        // while preserving the target token's status in MariaDB.
        $inactiveRevokeResp = $this->createResponse();
        $this->getInjectableFactory()->create(TokenRevoke::class)->run(
            $this->createRequest(
                method: Method::POST,
                headers: ['Content-Type' => 'application/x-www-form-urlencoded'],
                body: http_build_query([
                    'token' => $token2,
                    'token_type_hint' => 'access_token',
                    'client_id' => $clientIdentifier,
                    'client_secret' => $secretValue,
                ]),
                resourcePath: '/oauth/token/revoke',
            ),
            $inactiveRevokeResp,
        );
        $this->assertSame(401, $inactiveRevokeResp->getStatusCode());
        $this->assertSame('invalid_client', $this->decodeJsonObject((string) $inactiveRevokeResp->getBody())->error ?? null);
        $token2AfterInactiveRevoke = $this->getInjectableFactory()
            ->create(AccessTokenRepository::class)
            ->getActiveByIdentifier($token2);
        $this->assertNotNull(
            $token2AfterInactiveRevoke,
            'Rejected TokenRevoke for an inactive OAuthClient must leave the target access token active in MariaDB.'
        );

        // Re-activate client for OAuthClientSecret, expired code/refresh, AuthorizeComplete, and scoped-admin guards.
        $this->authenticate();
        $reactivatedClient = $this->getEntityManager()->getRDBRepositoryByClass(Client::class)->getById($clientId);
        $this->assertNotNull($reactivatedClient);
        $reactivatedClient->setActive();
        $this->getEntityManager()->saveEntity($reactivatedClient);

        // 2d. Expired (`expirationDate <= today`, exact boundary) and revoked (`STATUS_REVOKED`) OAuthClientSecret
        // MUST fail both POST /oauth/token AND POST /oauth/token/revoke with HTTP 401 `invalid_client`.
        $secretEntity = $this->getEntityManager()->getRDBRepositoryByClass(ClientSecret::class)->getById($secretId);
        $this->assertInstanceOf(ClientSecret::class, $secretEntity);
        $secretEntity->setExpirationDate(Date::createToday());
        $this->getEntityManager()->saveEntity($secretEntity);

        $accessCountBeforeSecretGuards = $countAccessTokens();
        $expSecretTokenResp = $this->callOAuthTokenEndpoint([
            'grant_type' => 'refresh_token',
            'refresh_token' => $refresh2,
            'client_id' => $clientIdentifier,
            'client_secret' => $secretValue,
            'redirect_uri' => self::OAUTH_REDIRECT_URI,
        ]);
        $this->assertSame(401, $expSecretTokenResp->getStatusCode());
        $this->assertSame('invalid_client', $this->decodeJsonObject((string) $expSecretTokenResp->getBody())->error ?? null);

        $expSecretRevokeResp = $this->createResponse();
        $this->getInjectableFactory()->create(TokenRevoke::class)->run(
            $this->createRequest(
                method: Method::POST,
                headers: ['Content-Type' => 'application/x-www-form-urlencoded'],
                body: http_build_query([
                    'token' => $token2,
                    'token_type_hint' => 'access_token',
                    'client_id' => $clientIdentifier,
                    'client_secret' => $secretValue,
                ]),
                resourcePath: '/oauth/token/revoke',
            ),
            $expSecretRevokeResp,
        );
        $this->assertSame(401, $expSecretRevokeResp->getStatusCode());
        $this->assertSame('invalid_client', $this->decodeJsonObject((string) $expSecretRevokeResp->getBody())->error ?? null);

        $secretEntity = $this->getEntityManager()->getRDBRepositoryByClass(ClientSecret::class)->getById($secretId);
        $this->assertInstanceOf(ClientSecret::class, $secretEntity);
        $secretEntity
            ->setExpirationDate(Date::createToday()->addYears(1))
            ->set(ClientSecret::FIELD_STATUS, ClientSecret::STATUS_REVOKED);
        $this->getEntityManager()->saveEntity($secretEntity);

        $revokedSecretTokenResp = $this->callOAuthTokenEndpoint([
            'grant_type' => 'refresh_token',
            'refresh_token' => $refresh2,
            'client_id' => $clientIdentifier,
            'client_secret' => $secretValue,
            'redirect_uri' => self::OAUTH_REDIRECT_URI,
        ]);
        $this->assertSame(401, $revokedSecretTokenResp->getStatusCode());
        $this->assertSame('invalid_client', $this->decodeJsonObject((string) $revokedSecretTokenResp->getBody())->error ?? null);

        $revokedSecretRevokeResp = $this->createResponse();
        $this->getInjectableFactory()->create(TokenRevoke::class)->run(
            $this->createRequest(
                method: Method::POST,
                headers: ['Content-Type' => 'application/x-www-form-urlencoded'],
                body: http_build_query([
                    'token' => $token2,
                    'token_type_hint' => 'access_token',
                    'client_id' => $clientIdentifier,
                    'client_secret' => $secretValue,
                ]),
                resourcePath: '/oauth/token/revoke',
            ),
            $revokedSecretRevokeResp,
        );
        $this->assertSame(401, $revokedSecretRevokeResp->getStatusCode());
        $this->assertSame('invalid_client', $this->decodeJsonObject((string) $revokedSecretRevokeResp->getBody())->error ?? null);

        $this->assertSame(
            $accessCountBeforeSecretGuards,
            $countAccessTokens(),
            'Expired or revoked OAuthClientSecret must not mint any OAuthAccessToken rows.'
        );
        $token2AfterFailedRevokes = $this->getInjectableFactory()
            ->create(AccessTokenRepository::class)
            ->getActiveByIdentifier($token2);
        $this->assertNotNull(
            $token2AfterFailedRevokes,
            'Failed TokenRevoke with expired/revoked client secret must leave target access token active in MariaDB.'
        );

        // Restore active secret with future expiration date.
        $secretEntity = $this->getEntityManager()->getRDBRepositoryByClass(ClientSecret::class)->getById($secretId);
        $this->assertInstanceOf(ClientSecret::class, $secretEntity);
        $secretEntity
            ->setExpirationDate(Date::createToday()->addYears(1))
            ->set(ClientSecret::FIELD_STATUS, ClientSecret::STATUS_ACTIVE);
        $this->getEntityManager()->saveEntity($secretEntity);

        // 2e. Real OAuthServerControl::run() job MUST transition ALL 4 expired entity types (`ClientSecret`,
        // `AccessToken`, `AuthorizationCode`, `RefreshToken`) from Active -> Expired in MariaDB (while leaving
        // unexpired active secrets/tokens untouched), and expired codes/refresh tokens MUST fail POST /oauth/token
        // with HTTP 400 `invalid_grant`.
        $expCodeBundle = $issueAuthCode('qa-guard-exp-auth-code');
        $expRefreshPair = $mintTokenPair('qa-guard-exp-refresh-token');

        $this->authenticate();
        $clientForJob = $this->getEntityManager()->getRDBRepositoryByClass(Client::class)->getById($clientId);
        $this->assertInstanceOf(Client::class, $clientForJob);
        $expSecretForJob = $this->getEntityManager()->getRDBRepositoryByClass(ClientSecret::class)->getNew();
        $expSecretForJob
            ->setClient($clientForJob)
            ->setExpirationDate(Date::createToday());
        $this->getEntityManager()->saveEntity($expSecretForJob);
        $expSecretForJobId = $expSecretForJob->getId();
        $this->assertTrue($expSecretForJob->isActive(), 'Pre-check: newly seeded today-expiring secret starts Active.');

        $token1BeforeJob = $this->getEntityManager()
            ->getRDBRepositoryByClass(AccessToken::class)
            ->getById($token1DbId);
        $this->assertInstanceOf(AccessToken::class, $token1BeforeJob);
        $this->assertTrue($token1BeforeJob->isActive(), 'Pre-check: backdated $token1 starts Active before OAuthServerControl::run().');

        $oauthCrypt = $this->getInjectableFactory()->create(Crypt::class);
        $decodedCodePayload = Json::decode($oauthCrypt->decrypt($expCodeBundle['code']), true);
        $this->assertIsArray($decodedCodePayload);
        $expAuthCodeId = $decodedCodePayload['auth_code_id'] ?? null;
        $this->assertIsString($expAuthCodeId);
        $this->assertNotSame('', $expAuthCodeId);

        $authCodeRepo = $this->getInjectableFactory()->create(AuthorizationCodeRepository::class);
        $expAuthCodeEntity = $authCodeRepo->getActiveByIdentifier($expAuthCodeId);
        $this->assertInstanceOf(AuthorizationCode::class, $expAuthCodeEntity);
        $expAuthCodeDbId = $expAuthCodeEntity->getId();
        $expAuthCodeEntity->setExpiresAt(DateTime::createNow()->modify('-60 seconds'));
        $this->getEntityManager()->saveEntity($expAuthCodeEntity);

        $expRefreshId = $this->getInjectableFactory()
            ->create(RefreshTokenDataExtractor::class)
            ->extractIdentifier($expRefreshPair['refreshToken']);
        $refreshRepo = $this->getInjectableFactory()->create(RefreshTokenRepository::class);
        $expRefreshEntity = $refreshRepo->getActiveByIdentifier($expRefreshId);
        $this->assertInstanceOf(RefreshToken::class, $expRefreshEntity);
        $expRefreshDbId = $expRefreshEntity->getId();
        $expRefreshEntity->setExpiresAt(DateTime::createNow()->modify('-60 seconds'));
        $this->getEntityManager()->saveEntity($expRefreshEntity);

        $this->getInjectableFactory()->create(OAuthServerControl::class)->run();

        $reloadedExpSecret = $this->getEntityManager()
            ->getRDBRepositoryByClass(ClientSecret::class)
            ->getById($expSecretForJobId);
        $this->assertInstanceOf(ClientSecret::class, $reloadedExpSecret);
        $this->assertTrue($reloadedExpSecret->isExpired(), 'OAuthServerControl must transition expired ClientSecret to Expired.');

        $reloadedActiveSecret = $this->getEntityManager()
            ->getRDBRepositoryByClass(ClientSecret::class)
            ->getById($secretId);
        $this->assertInstanceOf(ClientSecret::class, $reloadedActiveSecret);
        $this->assertTrue($reloadedActiveSecret->isActive(), 'Positive control: future-expiring ClientSecret must stay Active.');

        $reloadedExpAccess = $this->getEntityManager()
            ->getRDBRepositoryByClass(AccessToken::class)
            ->getById($token1DbId);
        $this->assertInstanceOf(AccessToken::class, $reloadedExpAccess);
        $this->assertTrue($reloadedExpAccess->isExpired(), 'OAuthServerControl must transition expired AccessToken to Expired.');

        $reloadedExpAuthCode = $this->getEntityManager()
            ->getRDBRepositoryByClass(AuthorizationCode::class)
            ->getById($expAuthCodeDbId);
        $this->assertInstanceOf(AuthorizationCode::class, $reloadedExpAuthCode);
        $this->assertTrue($reloadedExpAuthCode->isExpired());
        $this->assertNull($authCodeRepo->getActiveByIdentifier($expAuthCodeId));

        $reloadedExpRefresh = $this->getEntityManager()
            ->getRDBRepositoryByClass(RefreshToken::class)
            ->getById($expRefreshDbId);
        $this->assertInstanceOf(RefreshToken::class, $reloadedExpRefresh);
        $this->assertTrue($reloadedExpRefresh->isExpired());
        $this->assertNull($refreshRepo->getActiveByIdentifier($expRefreshId));

        $accessCountBeforeExpGrant = $countAccessTokens();
        $expAuthCodeResp = $this->callOAuthTokenEndpoint([
            'grant_type' => 'authorization_code',
            'code' => $expCodeBundle['code'],
            'client_id' => $clientIdentifier,
            'client_secret' => $secretValue,
            'redirect_uri' => self::OAUTH_REDIRECT_URI,
            'code_verifier' => $expCodeBundle['verifier'],
        ]);
        $this->assertSame(400, $expAuthCodeResp->getStatusCode());
        $this->assertSame('invalid_grant', $this->decodeJsonObject((string) $expAuthCodeResp->getBody())->error ?? null);

        $expRefreshTokenResp = $this->callOAuthTokenEndpoint([
            'grant_type' => 'refresh_token',
            'refresh_token' => $expRefreshPair['refreshToken'],
            'client_id' => $clientIdentifier,
            'client_secret' => $secretValue,
            'redirect_uri' => self::OAUTH_REDIRECT_URI,
        ]);
        $this->assertSame(400, $expRefreshTokenResp->getStatusCode());
        $this->assertSame('invalid_grant', $this->decodeJsonObject((string) $expRefreshTokenResp->getBody())->error ?? null);
        $this->assertSame(
            $accessCountBeforeExpGrant,
            $countAccessTokens(),
            'Expired authorization_code and refresh_token must not mint any OAuthAccessToken rows.'
        );

        // Positive control: unexpired $token2 remains Active after OAuthServerControl::run().
        $this->assertNotNull(
            $this->getInjectableFactory()->create(AccessTokenRepository::class)->getActiveByIdentifier($token2)
        );

        $codesBeforeGuards = $countAuthCodes();

        // 3a. Anti-escalation: OAuth-scoped Bearer user (`getScopes() !== null`) MUST NOT mint new codes via AuthorizeComplete.
        $startAuthorize('qa-guard-scoped-bearer');
        $this->reCreateApplication(reuse: true, noUser: true, binding: $bindSession);
        $bearerInitResp = $this->createResponse();
        $bearerInitRes = $this->buildApiAuth()->process(
            $this->createRequest(
                method: Method::GET,
                headers: ['Authorization' => 'Bearer ' . $token2],
            ),
            $bearerInitResp,
        );
        $this->assertTrue($bearerInitRes->isResolved());
        $this->assertSame([Account::ENTITY_TYPE], $this->getContainer()->getByClass(ApplicationState::class)->getUser()->getScopes());

        $scopedCompleteResp = $this->createResponse();
        $this->getInjectableFactory()->create(AuthorizeComplete::class)->run(
            $this->createRequest(
                method: Method::POST,
                headers: ['Content-Type' => 'application/x-www-form-urlencoded'],
                body: http_build_query([
                    'clientId' => $clientIdentifier,
                    'approved' => 'true',
                    'scopes' => Account::ENTITY_TYPE,
                ]),
                resourcePath: '?entryPoint=oAuthAuthorizeComplete',
            ),
            $scopedCompleteResp,
        );
        $this->assertSame(302, $scopedCompleteResp->getStatusCode());
        $scopedLoc = $scopedCompleteResp->getHeader('Location');
        $this->assertIsString($scopedLoc);
        $this->assertStringContainsString('error=access_denied', $scopedLoc);
        $this->assertStringContainsString('state=qa-guard-scoped-bearer', $scopedLoc);
        $this->assertStringNotContainsString('code=', $scopedLoc);
        $this->assertSame(0, $session->countKeys());
        $this->assertSame($codesBeforeGuards, $countAuthCodes(), 'OAuth-scoped Bearer user must not mint authorization codes.');

        // 3b. Anti-escalation: API user (`User::TYPE_API` via real X-Api-Key auth) MUST NOT mint codes via AuthorizeComplete.
        $startAuthorize('qa-guard-api-user');
        $this->reCreateApplication(reuse: true, noUser: true, binding: $bindSession);
        $apiInitResp = $this->createResponse();
        $apiInitRes = $this->buildApiAuth()->process(
            $this->createRequest(
                method: Method::GET,
                headers: ['X-Api-Key' => $apiKeyValue],
            ),
            $apiInitResp,
        );
        $this->assertTrue($apiInitRes->isResolved(), 'API user must authenticate cleanly via X-Api-Key.');
        $this->assertTrue($this->getContainer()->getByClass(ApplicationState::class)->getUser()->isApi());
        $apiCompleteResp = $this->createResponse();
        $this->getInjectableFactory()->create(AuthorizeComplete::class)->run(
            $this->createRequest(
                method: Method::POST,
                headers: ['Content-Type' => 'application/x-www-form-urlencoded'],
                body: http_build_query([
                    'clientId' => $clientIdentifier,
                    'approved' => 'true',
                    'scopes' => Account::ENTITY_TYPE,
                ]),
                resourcePath: '?entryPoint=oAuthAuthorizeComplete',
            ),
            $apiCompleteResp,
        );
        $this->assertSame(302, $apiCompleteResp->getStatusCode());
        $apiLoc = $apiCompleteResp->getHeader('Location');
        $this->assertIsString($apiLoc);
        $this->assertStringContainsString('error=access_denied', $apiLoc);
        $this->assertStringContainsString('state=qa-guard-api-user', $apiLoc);
        $this->assertStringNotContainsString('code=', $apiLoc);
        $this->assertSame(0, $session->countKeys());
        $this->assertSame($codesBeforeGuards, $countAuthCodes(), 'API user must not mint authorization codes.');

        // 3c. Anti-escalation: Portal user (`User::TYPE_PORTAL`) MUST NOT mint codes via AuthorizeComplete.
        $startAuthorize('qa-guard-portal-user');
        $this->auth(userName: 'qa-oauth-guard-portal', portalId: $portal->getId());
        $this->setApplication($this->createApplication(clearCache: false, portalId: $portal->getId(), reuse: true, binding: $bindSession));
        $this->assertTrue($this->getContainer()->getByClass(ApplicationState::class)->getUser()->isPortal());
        $portalCompleteResp = $this->createResponse();
        $this->getInjectableFactory()->create(AuthorizeComplete::class)->run(
            $this->createRequest(
                method: Method::POST,
                headers: ['Content-Type' => 'application/x-www-form-urlencoded'],
                body: http_build_query([
                    'clientId' => $clientIdentifier,
                    'approved' => 'true',
                    'scopes' => Account::ENTITY_TYPE,
                ]),
                resourcePath: '?entryPoint=oAuthAuthorizeComplete',
            ),
            $portalCompleteResp,
        );
        $this->assertSame(302, $portalCompleteResp->getStatusCode());
        $portalLoc = $portalCompleteResp->getHeader('Location');
        $this->assertIsString($portalLoc);
        $this->assertStringContainsString('error=access_denied', $portalLoc);
        $this->assertStringContainsString('state=qa-guard-portal-user', $portalLoc);
        $this->assertStringNotContainsString('code=', $portalLoc);
        $this->assertSame(0, $session->countKeys());
        $this->assertSame($codesBeforeGuards, $countAuthCodes(), 'Portal user must not mint authorization codes.');

        // 4. Duplicate scopes (`'Account Account'`) on AuthorizeComplete MUST throw BadRequest (400) & mint 0 codes.
        $this->auth(null);
        $startAuthorize('qa-guard-dup-scope');
        $this->auth('qa-oauth-guard-user');
        $this->reCreateApplication(reuse: true, binding: $bindSession);
        $dupEx = $this->assertThrows(
            BadRequest::class,
            400,
            function () use ($clientIdentifier): void {
                $this->getInjectableFactory()->create(AuthorizeComplete::class)->run(
                    $this->createRequest(
                        method: Method::POST,
                        headers: ['Content-Type' => 'application/x-www-form-urlencoded'],
                        body: http_build_query([
                            'clientId' => $clientIdentifier,
                            'approved' => 'true',
                            'scopes' => Account::ENTITY_TYPE . ' ' . Account::ENTITY_TYPE,
                        ]),
                        resourcePath: '?entryPoint=oAuthAuthorizeComplete',
                    ),
                    $this->createResponse(),
                );
            },
            'Duplicate scopes on AuthorizeComplete must throw BadRequest (400).'
        );
        $this->assertSame('Duplicate scopes.', $dupEx->getMessage());
        $this->assertSame(0, $session->countKeys());
        $this->assertSame($codesBeforeGuards, $countAuthCodes(), 'Rejected duplicate scopes must not mint authorization codes.');

        // 5. Real Bearer-authenticated [Account]-scoped User::TYPE_ADMIN MUST have Acl::checkAdmin() === false,
        // read Account cleanly (positive control), and be denied Contact with Forbidden (403).
        $this->auth(null);
        $adminScopedPair = $mintTokenPair('qa-guard-scoped-admin', 'qa-oauth-guard-admin');

        $this->reCreateApplication(reuse: true, noUser: true);
        $adminBearerResp = $this->createResponse();
        $adminBearerRes = $this->buildApiAuth()->process(
            $this->createRequest(
                method: Method::GET,
                headers: ['Authorization' => 'Bearer ' . $adminScopedPair['accessToken']],
            ),
            $adminBearerResp,
        );
        $this->assertTrue($adminBearerRes->isResolved(), 'Scoped admin Bearer token must authenticate cleanly.');
        $scopedAdminUser = $this->getContainer()->getByClass(ApplicationState::class)->getUser();
        $this->assertSame(User::TYPE_ADMIN, $scopedAdminUser->getType());
        $this->assertSame([Account::ENTITY_TYPE], $scopedAdminUser->getScopes());
        $this->assertFalse(
            $this->getContainer()->getByClass(Acl::class)->checkAdmin(),
            'OAuth-scoped admin without Scope::ADMIN must NOT pass Acl::checkAdmin().'
        );

        /** @var ServiceContainer $scopedAdminServices */
        $scopedAdminServices = $this->getContainer()->getByClass(ServiceContainer::class);
        $readAccount = $scopedAdminServices
            ->get(Account::ENTITY_TYPE)
            ->read($scopedAllowedAccountId, ReadParams::create())
            ->getEntity();
        $this->assertSame($scopedAllowedAccountId, $readAccount->getId());

        $this->assertThrows(
            Forbidden::class,
            403,
            static function () use ($scopedAdminServices, $scopedDeniedContactId): void {
                $scopedAdminServices
                    ->get(Contact::ENTITY_TYPE)
                    ->read($scopedDeniedContactId, ReadParams::create());
            },
            'OAuth [Account]-scoped admin must be denied Contact read with Forbidden (403).'
        );

        // 6. ClientType::Public (secretless PKCE): mandatory code_challenge, secretless token exchange + Bearer auth
        // + secretless refresh_token rotation, bogus client_secret rejection (401 invalid_client), and secretless revoke.
        $this->auth(null);
        $this->authenticate();
        $publicClient = $this->getEntityManager()->getRDBRepositoryByClass(Client::class)->getNew();
        $publicClient
            ->setName('QA OAuth2 Public PKCE Client')
            ->setScopes([Account::ENTITY_TYPE])
            ->setClientType(ClientType::Public)
            ->setRedirectUris([self::OAUTH_REDIRECT_URI])
            ->setActive();
        $this->getEntityManager()->saveEntity($publicClient);
        $publicClientIdentifier = $publicClient->getIdentifier();
        $this->assertIsString($publicClientIdentifier);

        // 6a. Public client omitting code_challenge at GET /oauth/authorize MUST be rejected with 0 session entries.
        $session->clearAll();
        $this->reCreateApplication(reuse: true, noUser: true, binding: $bindSession);
        $pubNoPkceResp = $this->createResponse();
        $this->getInjectableFactory()->create(Authorize::class)->run(
            $this->createRequest(
                method: Method::GET,
                queryParams: [
                    'response_type' => 'code',
                    'client_id' => $publicClientIdentifier,
                    'redirect_uri' => self::OAUTH_REDIRECT_URI,
                    'scope' => Account::ENTITY_TYPE,
                    'state' => 'qa-pub-no-pkce',
                ],
                resourcePath: '/oauth/authorize',
            ),
            $pubNoPkceResp,
        );
        $this->assertSame(400, $pubNoPkceResp->getStatusCode());
        $pubNoPkceBody = $this->decodeJsonObject((string) $pubNoPkceResp->getBody());
        $this->assertSame('invalid_request', $pubNoPkceBody->error ?? null);
        $this->assertStringContainsStringIgnoringCase('code challenge', (string) ($pubNoPkceBody->hint ?? $pubNoPkceBody->error_description ?? ''));
        $this->assertSame(0, $session->countKeys());

        // 6b. Public client secretless PKCE Authorize -> AuthorizeComplete -> POST /oauth/token (NO client_secret).
        $pubVerifier = PkceUtil::generateCodeVerifier();
        $this->reCreateApplication(reuse: true, noUser: true, binding: $bindSession);
        $pubAuthResp = $this->createResponse();
        $this->getInjectableFactory()->create(Authorize::class)->run(
            $this->createRequest(
                method: Method::GET,
                queryParams: [
                    'response_type' => 'code',
                    'client_id' => $publicClientIdentifier,
                    'redirect_uri' => self::OAUTH_REDIRECT_URI,
                    'scope' => Account::ENTITY_TYPE,
                    'code_challenge' => PkceUtil::hashAndEncodeCodeVerifier($pubVerifier),
                    'code_challenge_method' => 'S256',
                    'state' => 'qa-pub-pkce-ok',
                ],
                resourcePath: '/oauth/authorize',
            ),
            $pubAuthResp,
        );
        $this->assertSame(200, $pubAuthResp->getStatusCode());

        $this->auth('qa-oauth-guard-user');
        $this->reCreateApplication(reuse: true, binding: $bindSession);
        $pubCompleteResp = $this->createResponse();
        $this->getInjectableFactory()->create(AuthorizeComplete::class)->run(
            $this->createRequest(
                method: Method::POST,
                headers: ['Content-Type' => 'application/x-www-form-urlencoded'],
                body: http_build_query([
                    'clientId' => $publicClientIdentifier,
                    'approved' => 'true',
                    'scopes' => Account::ENTITY_TYPE,
                ]),
                resourcePath: '?entryPoint=oAuthAuthorizeComplete',
            ),
            $pubCompleteResp,
        );
        $this->assertSame(302, $pubCompleteResp->getStatusCode());
        $pubLoc = $pubCompleteResp->getHeader('Location');
        $this->assertIsString($pubLoc);
        parse_str((string) parse_url($pubLoc, PHP_URL_QUERY), $pubQuery);
        $pubCode = $pubQuery['code'] ?? null;
        $this->assertIsString($pubCode);
        $this->assertNotSame('', $pubCode);

        $this->auth(null);
        $this->reCreateApplication(reuse: true, noUser: true);

        // 6c. Public client omitting or supplying a wrong PKCE code_verifier at POST /oauth/token MUST fail with
        // 400 `invalid_request` / `invalid_grant` and mint 0 tokens for $publicClient (PKCE is the Public client's
        // redemption guard).
        $publicClientDbId = $publicClient->getId();
        $this->assertSame(0, $countAccessTokens($publicClientDbId));
        $pubMissingVerifierResp = $this->callOAuthTokenEndpoint([
            'grant_type' => 'authorization_code',
            'code' => $pubCode,
            'client_id' => $publicClientIdentifier,
            'redirect_uri' => self::OAUTH_REDIRECT_URI,
        ]);
        $this->assertSame(400, $pubMissingVerifierResp->getStatusCode());
        $this->assertSame('invalid_request', $this->decodeJsonObject((string) $pubMissingVerifierResp->getBody())->error ?? null);

        $pubWrongVerifierResp = $this->callOAuthTokenEndpoint([
            'grant_type' => 'authorization_code',
            'code' => $pubCode,
            'client_id' => $publicClientIdentifier,
            'redirect_uri' => self::OAUTH_REDIRECT_URI,
            'code_verifier' => PkceUtil::generateCodeVerifier(),
        ]);
        $this->assertSame(400, $pubWrongVerifierResp->getStatusCode());
        $this->assertSame('invalid_grant', $this->decodeJsonObject((string) $pubWrongVerifierResp->getBody())->error ?? null);
        $this->assertSame(
            0,
            $countAccessTokens($publicClientDbId),
            'Public client missing or wrong PKCE code_verifier must mint 0 OAuthAccessToken rows for $publicClient.'
        );

        // 6d. Public client omitting client_secret succeeds (200), authenticates via Bearer, and rotates refresh_token secretlessly.
        $pubTokenResp = $this->callOAuthTokenEndpoint([
            'grant_type' => 'authorization_code',
            'code' => $pubCode,
            'client_id' => $publicClientIdentifier,
            'redirect_uri' => self::OAUTH_REDIRECT_URI,
            'code_verifier' => $pubVerifier,
        ]);
        $this->assertSame(200, $pubTokenResp->getStatusCode());
        $pubTokenBody = $this->decodeJsonObject((string) $pubTokenResp->getBody());
        $pubAccessToken = $pubTokenBody->access_token ?? null;
        $pubRefreshToken = $pubTokenBody->refresh_token ?? null;
        $this->assertIsString($pubAccessToken);
        $this->assertNotSame('', $pubAccessToken);
        $this->assertIsString($pubRefreshToken);
        $this->assertNotSame('', $pubRefreshToken);
        $this->assertSame(1, $countAccessTokens($publicClientDbId));

        $this->reCreateApplication(reuse: true, noUser: true);
        $pubBearerResp = $this->createResponse();
        $pubBearerRes = $this->buildApiAuth()->process(
            $this->createRequest(
                method: Method::GET,
                headers: ['Authorization' => 'Bearer ' . $pubAccessToken],
            ),
            $pubBearerResp,
        );
        $this->assertTrue($pubBearerRes->isResolved(), 'Public PKCE access token must authenticate via Bearer.');

        $this->reCreateApplication(reuse: true, noUser: true);
        $pubRefreshResp = $this->callOAuthTokenEndpoint([
            'grant_type' => 'refresh_token',
            'refresh_token' => $pubRefreshToken,
            'client_id' => $publicClientIdentifier,
        ]);
        $this->assertSame(200, $pubRefreshResp->getStatusCode());
        $pubRefreshBody = $this->decodeJsonObject((string) $pubRefreshResp->getBody());
        $pubRotatedAccess = $pubRefreshBody->access_token ?? null;
        $this->assertIsString($pubRotatedAccess);
        $this->assertNotSame('', $pubRotatedAccess);
        $this->assertSame(2, $countAccessTokens($publicClientDbId));

        // 6e. Public client bogus client_secret on TokenRevoke -> 401 `invalid_client` (leaves token active);
        // secretless TokenRevoke -> 200 and persists revoked in MariaDB.
        $pubBogusRevokeResp = $this->createResponse();
        $this->getInjectableFactory()->create(TokenRevoke::class)->run(
            $this->createRequest(
                method: Method::POST,
                headers: ['Content-Type' => 'application/x-www-form-urlencoded'],
                body: http_build_query([
                    'token' => $pubRotatedAccess,
                    'token_type_hint' => 'access_token',
                    'client_id' => $publicClientIdentifier,
                    'client_secret' => 'qa-bogus-public-secret',
                ]),
                resourcePath: '/oauth/token/revoke',
            ),
            $pubBogusRevokeResp,
        );
        $this->assertSame(401, $pubBogusRevokeResp->getStatusCode());
        $this->assertSame('invalid_client', $this->decodeJsonObject((string) $pubBogusRevokeResp->getBody())->error ?? null);
        $this->assertNotNull(
            $this->getInjectableFactory()->create(AccessTokenRepository::class)->getActiveByIdentifier($pubRotatedAccess)
        );

        $pubSecretlessRevokeResp = $this->createResponse();
        $this->getInjectableFactory()->create(TokenRevoke::class)->run(
            $this->createRequest(
                method: Method::POST,
                headers: ['Content-Type' => 'application/x-www-form-urlencoded'],
                body: http_build_query([
                    'token' => $pubRotatedAccess,
                    'token_type_hint' => 'access_token',
                    'client_id' => $publicClientIdentifier,
                ]),
                resourcePath: '/oauth/token/revoke',
            ),
            $pubSecretlessRevokeResp,
        );
        $this->assertSame(200, $pubSecretlessRevokeResp->getStatusCode());
        $revokedPubAccess = $this->getInjectableFactory()
            ->create(AccessTokenRepository::class)
            ->getByIdentifier($pubRotatedAccess);
        $this->assertNotNull($revokedPubAccess);
        $this->assertTrue($revokedPubAccess->isRevoked(), 'Secretless TokenRevoke for Public client must revoke its own token.');

        // 7. Confidential client omitted or empty client_secret MUST fail closed on BOTH
        // POST /oauth/token (400 `invalid_request` from League AbstractGrant::validateClient) AND
        // POST /oauth/token/revoke (401 `invalid_client` from ClientValidator::validate).
        $omitSecretCode = $issueAuthCode('qa-guard-omit-secret');
        $this->reCreateApplication(reuse: true, noUser: true);
        $accessCountBeforeOmitSecret = $countAccessTokens();

        $omittedSecretTokenResp = $this->callOAuthTokenEndpoint([
            'grant_type' => 'authorization_code',
            'code' => $omitSecretCode['code'],
            'client_id' => $clientIdentifier,
            'redirect_uri' => self::OAUTH_REDIRECT_URI,
            'code_verifier' => $omitSecretCode['verifier'],
        ]);
        $this->assertSame(400, $omittedSecretTokenResp->getStatusCode());
        $this->assertSame('invalid_request', $this->decodeJsonObject((string) $omittedSecretTokenResp->getBody())->error ?? null);

        $emptySecretTokenResp = $this->callOAuthTokenEndpoint([
            'grant_type' => 'refresh_token',
            'refresh_token' => $refresh2,
            'client_id' => $clientIdentifier,
            'client_secret' => '',
        ]);
        $this->assertSame(400, $emptySecretTokenResp->getStatusCode());
        $this->assertSame('invalid_request', $this->decodeJsonObject((string) $emptySecretTokenResp->getBody())->error ?? null);
        $this->assertSame($accessCountBeforeOmitSecret, $countAccessTokens());

        $omittedSecretRevokeResp = $this->createResponse();
        $this->getInjectableFactory()->create(TokenRevoke::class)->run(
            $this->createRequest(
                method: Method::POST,
                headers: ['Content-Type' => 'application/x-www-form-urlencoded'],
                body: http_build_query([
                    'token' => $token2,
                    'token_type_hint' => 'access_token',
                    'client_id' => $clientIdentifier,
                ]),
                resourcePath: '/oauth/token/revoke',
            ),
            $omittedSecretRevokeResp,
        );
        $this->assertSame(401, $omittedSecretRevokeResp->getStatusCode());
        $this->assertSame('invalid_client', $this->decodeJsonObject((string) $omittedSecretRevokeResp->getBody())->error ?? null);

        $emptySecretRevokeResp = $this->createResponse();
        $this->getInjectableFactory()->create(TokenRevoke::class)->run(
            $this->createRequest(
                method: Method::POST,
                headers: ['Content-Type' => 'application/x-www-form-urlencoded'],
                body: http_build_query([
                    'token' => $token2,
                    'token_type_hint' => 'access_token',
                    'client_id' => $clientIdentifier,
                    'client_secret' => '',
                ]),
                resourcePath: '/oauth/token/revoke',
            ),
            $emptySecretRevokeResp,
        );
        $this->assertSame(401, $emptySecretRevokeResp->getStatusCode());
        $this->assertSame('invalid_client', $this->decodeJsonObject((string) $emptySecretRevokeResp->getBody())->error ?? null);
        $this->assertNotNull(
            $this->getInjectableFactory()->create(AccessTokenRepository::class)->getActiveByIdentifier($token2),
            'Omitted/empty secret TokenRevoke on Confidential client must leave target token active.'
        );

        // 8. Cross-client authorization_code (HTTP 400 `invalid_request`) & refresh_token (HTTP 400 `invalid_grant`)
        // theft at POST /oauth/token MUST mint 0 tokens for BOTH Client B and Client A and leave Client A's
        // authorization_code and refresh_token active in MariaDB.
        $this->authenticate();
        $crossClientB = $this->getEntityManager()->getRDBRepositoryByClass(Client::class)->getNew();
        $crossClientB
            ->setName('QA Cross-Client Token Theft Guard')
            ->setScopes([Account::ENTITY_TYPE])
            ->setClientType(ClientType::Confidential)
            ->setRedirectUris([self::OAUTH_REDIRECT_URI])
            ->setActive();
        $this->getEntityManager()->saveEntity($crossClientB);
        $crossClientBDbId = $crossClientB->getId();
        $crossClientBId = $crossClientB->getIdentifier();
        $this->assertIsString($crossClientBId);

        $crossSecretB = $this->getEntityManager()->getRDBRepositoryByClass(ClientSecret::class)->getNew();
        $crossSecretB
            ->setClient($crossClientB)
            ->setExpirationDate(Date::createToday()->addYears(1));
        $this->getEntityManager()->saveEntity($crossSecretB);
        $crossSecretBVal = $crossSecretB->getValue();
        $this->assertNotSame('', $crossSecretBVal);

        $this->reCreateApplication(reuse: true, noUser: true);
        $accessCountBeforeCrossToken = $countAccessTokens($clientId);
        $this->assertSame(0, $countAccessTokens($crossClientBDbId));

        $crossCodeResp = $this->callOAuthTokenEndpoint([
            'grant_type' => 'authorization_code',
            'code' => $omitSecretCode['code'],
            'client_id' => $crossClientBId,
            'client_secret' => $crossSecretBVal,
            'redirect_uri' => self::OAUTH_REDIRECT_URI,
            'code_verifier' => $omitSecretCode['verifier'],
        ]);
        $this->assertSame(400, $crossCodeResp->getStatusCode());
        $crossCodeBody = $this->decodeJsonObject((string) $crossCodeResp->getBody());
        $this->assertSame('invalid_request', $crossCodeBody->error ?? null);
        $this->assertSame('Authorization code was not issued to this client', $crossCodeBody->hint ?? null);

        $crossRefreshResp = $this->callOAuthTokenEndpoint([
            'grant_type' => 'refresh_token',
            'refresh_token' => $refresh2,
            'client_id' => $crossClientBId,
            'client_secret' => $crossSecretBVal,
        ]);
        $this->assertSame(400, $crossRefreshResp->getStatusCode());
        $crossRefreshBody = $this->decodeJsonObject((string) $crossRefreshResp->getBody());
        $this->assertSame('invalid_grant', $crossRefreshBody->error ?? null);
        $this->assertSame('Token is not linked to client', $crossRefreshBody->hint ?? null);
        $this->assertSame(
            0,
            $countAccessTokens($crossClientBDbId),
            'Cross-client authorization_code / refresh_token theft at POST /oauth/token must mint 0 tokens for Client B.'
        );
        $this->assertSame(
            $accessCountBeforeCrossToken,
            $countAccessTokens($clientId),
            'Cross-client authorization_code / refresh_token theft at POST /oauth/token must mint 0 tokens for Client A.'
        );

        $decodedOmitSecretCode = Json::decode(
            $this->getInjectableFactory()->create(Crypt::class)->decrypt($omitSecretCode['code']),
            true
        );
        $this->assertIsArray($decodedOmitSecretCode);
        $omitSecretCodeId = $decodedOmitSecretCode['auth_code_id'] ?? null;
        $this->assertIsString($omitSecretCodeId);
        $this->assertNotSame('', $omitSecretCodeId);
        $this->assertNotNull(
            $this->getInjectableFactory()->create(AuthorizationCodeRepository::class)->getActiveByIdentifier($omitSecretCodeId),
            'Failed cross-client authorization_code theft must leave Client A authorization_code active in MariaDB.'
        );

        $refresh2Id = $this->getInjectableFactory()
            ->create(RefreshTokenDataExtractor::class)
            ->extractIdentifier($refresh2);
        $this->assertNotNull(
            $this->getInjectableFactory()->create(RefreshTokenRepository::class)->getActiveByIdentifier($refresh2Id),
            'Failed cross-client refresh_token theft must leave Client A refresh_token active in MariaDB.'
        );
    }

    /**
     * End-to-end real-MariaDB regression test for DataPrivacy erasure:
     * - Enforces `dataPrivacyPermission`, record-level edit ACL, and atomic field-level edit ACL
     *   (denying partial erasure when any requested field is edit-forbidden).
     * - Validates controller request boundaries (`BadRequest` 400 on missing/empty/non-array
     *   `fieldList` or missing `entityType`/`id`, `NotFound` 404 on missing record, safe no-op on
     *   unknown field name).
     * - Verifies authorized erasure on both `Contact` and `Lead` clears `description`, preserves
     *   `firstName`/`lastName`, rewrites `EmailAddress` & `PhoneNumber` rows to `'ERASED:' . $id`
     *   with `optOut = true`, and removes original email/phone lookups.
     *
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testDataPrivacyEraserPersistsClearedPiiAndEnforcesPermissionsAndFieldAcl(): void
    {
        $em = $this->getEntityManager();

        $this->createUser([
            User::FIELD_USER_NAME => 'qa-dp-officer',
            'lastName' => 'DpOfficer',
        ], [
            'dataPrivacyPermission' => Table::LEVEL_YES,
            Role::FIELD_DATA => [
                Contact::ENTITY_TYPE => [
                    Table::ACTION_CREATE => Table::LEVEL_YES,
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_EDIT => Table::LEVEL_ALL,
                ],
                Lead::ENTITY_TYPE => [
                    Table::ACTION_CREATE => Table::LEVEL_YES,
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_EDIT => Table::LEVEL_ALL,
                ],
                Document::ENTITY_TYPE => [
                    Table::ACTION_CREATE => Table::LEVEL_YES,
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_EDIT => Table::LEVEL_ALL,
                ],
                Account::ENTITY_TYPE => [
                    Table::ACTION_CREATE => Table::LEVEL_NO,
                    Table::ACTION_READ => Table::LEVEL_NO,
                    Table::ACTION_EDIT => Table::LEVEL_NO,
                    Table::ACTION_DELETE => Table::LEVEL_NO,
                ],
            ],
        ]);

        $this->createUser([
            User::FIELD_USER_NAME => 'qa-dp-no-perm',
            'lastName' => 'DpNoPerm',
        ], [
            'dataPrivacyPermission' => Table::LEVEL_NO,
            Role::FIELD_DATA => [
                Contact::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_EDIT => Table::LEVEL_ALL,
                ],
                Lead::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_EDIT => Table::LEVEL_ALL,
                ],
            ],
        ]);

        $this->createUser([
            User::FIELD_USER_NAME => 'qa-dp-readonly',
            'lastName' => 'DpReadOnly',
        ], [
            'dataPrivacyPermission' => Table::LEVEL_YES,
            Role::FIELD_DATA => [
                Contact::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_EDIT => Table::LEVEL_NO,
                ],
            ],
        ]);

        $this->createUser([
            User::FIELD_USER_NAME => 'qa-dp-field-denied',
            'lastName' => 'DpFieldDenied',
        ], [
            'dataPrivacyPermission' => Table::LEVEL_YES,
            Role::FIELD_DATA => [
                Contact::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_EDIT => Table::LEVEL_ALL,
                ],
            ],
            Role::FIELD_FIELD_DATA => [
                Contact::ENTITY_TYPE => [
                    Field::DESCRIPTION => [
                        Table::ACTION_READ => Table::LEVEL_YES,
                        Table::ACTION_EDIT => Table::LEVEL_NO,
                    ],
                ],
            ],
        ]);

        $contactEmail = 'qa-dp-contact-901@privacy.example';
        $contactPhone = '+15550199011';
        $contactDescription = 'Sensitive Contact PII description';

        $contact = $em->createEntity(Contact::ENTITY_TYPE, [
            'firstName' => 'Alice',
            'lastName' => 'PrivacyContact',
            Field::EMAIL_ADDRESS => $contactEmail,
            Field::PHONE_NUMBER => $contactPhone,
            Field::DESCRIPTION => $contactDescription,
        ]);

        $leadEmail = 'qa-dp-lead-902@privacy.example';
        $leadPhone = '+15550199022';
        $leadDescription = 'Sensitive Lead PII description';

        $lead = $em->createEntity(Lead::ENTITY_TYPE, [
            'firstName' => 'Bob',
            'lastName' => 'PrivacyLead',
            Field::EMAIL_ADDRESS => $leadEmail,
            Field::PHONE_NUMBER => $leadPhone,
            Field::DESCRIPTION => $leadDescription,
        ]);

        $contactId = $contact->getId();
        $leadId = $lead->getId();

        /** @var ?EmailAddress $contactEmailRow */
        $contactEmailRow = $em->getRelation($contact, Link::EMAIL_ADDRESSES)->findOne();
        /** @var ?PhoneNumber $contactPhoneRow */
        $contactPhoneRow = $em->getRelation($contact, Link::PHONE_NUMBERS)->findOne();
        /** @var ?EmailAddress $leadEmailRow */
        $leadEmailRow = $em->getRelation($lead, Link::EMAIL_ADDRESSES)->findOne();
        /** @var ?PhoneNumber $leadPhoneRow */
        $leadPhoneRow = $em->getRelation($lead, Link::PHONE_NUMBERS)->findOne();

        $this->assertInstanceOf(EmailAddress::class, $contactEmailRow);
        $this->assertInstanceOf(PhoneNumber::class, $contactPhoneRow);
        $this->assertInstanceOf(EmailAddress::class, $leadEmailRow);
        $this->assertInstanceOf(PhoneNumber::class, $leadPhoneRow);

        $this->assertSame($contactEmail, $contactEmailRow->getAddress());
        $this->assertSame($contactPhone, $contactPhoneRow->getNumber());
        $this->assertSame($leadEmail, $leadEmailRow->getAddress());
        $this->assertSame($leadPhone, $leadPhoneRow->getNumber());

        $contactEmailId = $contactEmailRow->getId();
        $contactPhoneId = $contactPhoneRow->getId();
        $leadEmailId = $leadEmailRow->getId();
        $leadPhoneId = $leadPhoneRow->getId();

        // 1. User without dataPrivacyPermission -> Forbidden (403) via controller AND direct Erasor::erase().
        $this->authenticate('qa-dp-no-perm');

        $this->assertThrows(
            Forbidden::class,
            403,
            function () use ($contactId): void {
                $this->invokeControllerJson(
                    controller: 'DataPrivacy',
                    action: 'erase',
                    method: Method::POST,
                    payload: [
                        'entityType' => Contact::ENTITY_TYPE,
                        'id' => $contactId,
                        'fieldList' => [Field::EMAIL_ADDRESS, Field::DESCRIPTION],
                    ],
                    resourcePath: '/DataPrivacy/action/erase',
                );
            },
            'User with dataPrivacyPermission=no must be blocked by DataPrivacy controller.'
        );

        $erasorNoPerm = $this->getInjectableFactory()->create(Erasor::class);
        $this->assertThrows(
            Forbidden::class,
            403,
            static function () use ($erasorNoPerm, $contactId): void {
                $erasorNoPerm->erase(Contact::ENTITY_TYPE, $contactId, [Field::EMAIL_ADDRESS, Field::DESCRIPTION]);
            },
            'User with dataPrivacyPermission=no must be blocked by direct Erasor::erase().'
        );

        // 2. User with dataPrivacyPermission=yes but Contact edit=no -> Forbidden (403).
        $this->authenticate('qa-dp-readonly');

        $this->assertThrows(
            Forbidden::class,
            403,
            function () use ($contactId): void {
                $this->invokeControllerJson(
                    controller: 'DataPrivacy',
                    action: 'erase',
                    method: Method::POST,
                    payload: [
                        'entityType' => Contact::ENTITY_TYPE,
                        'id' => $contactId,
                        'fieldList' => [Field::DESCRIPTION],
                    ],
                    resourcePath: '/DataPrivacy/action/erase',
                );
            },
            'Read-only user without Contact edit access must be blocked from erasing Contact.'
        );

        // 3. Field-level edit denial on `description` must reject ['emailAddress', 'description'] atomically.
        $this->authenticate('qa-dp-field-denied');

        $this->assertThrows(
            Forbidden::class,
            403,
            function () use ($contactId): void {
                $this->invokeControllerJson(
                    controller: 'DataPrivacy',
                    action: 'erase',
                    method: Method::POST,
                    payload: [
                        'entityType' => Contact::ENTITY_TYPE,
                        'id' => $contactId,
                        'fieldList' => [Field::EMAIL_ADDRESS, Field::DESCRIPTION],
                    ],
                    resourcePath: '/DataPrivacy/action/erase',
                );
            },
            'Erasure including an edit-forbidden field must fail atomically with Forbidden (403).'
        );

        $em = $this->getEntityManager();
        $untouchedContact = $em->getRDBRepositoryByClass(Contact::class)->getById($contactId);
        $this->assertNotNull($untouchedContact);
        $this->assertSame($contactDescription, $untouchedContact->get(Field::DESCRIPTION));

        $untouchedEmail = $em->getRDBRepositoryByClass(EmailAddress::class)->getById($contactEmailId);
        $this->assertNotNull($untouchedEmail);
        $this->assertSame($contactEmail, $untouchedEmail->getAddress());
        $this->assertFalse($untouchedEmail->isOptedOut());

        // 4. Officer validation boundaries: BadRequest (400), NotFound (404), and unknown field no-op.
        $this->authenticate('qa-dp-officer');

        $badRequestPayloads = [
            'missing fieldList' => ['entityType' => Contact::ENTITY_TYPE, 'id' => $contactId],
            'empty fieldList' => ['entityType' => Contact::ENTITY_TYPE, 'id' => $contactId, 'fieldList' => []],
            'non-array fieldList' => ['entityType' => Contact::ENTITY_TYPE, 'id' => $contactId, 'fieldList' => Field::DESCRIPTION],
            'missing entityType' => ['id' => $contactId, 'fieldList' => [Field::DESCRIPTION]],
            'missing id' => ['entityType' => Contact::ENTITY_TYPE, 'fieldList' => [Field::DESCRIPTION]],
        ];

        foreach ($badRequestPayloads as $label => $payload) {
            $this->assertThrows(
                BadRequest::class,
                400,
                function () use ($payload): void {
                    $this->invokeControllerJson(
                        controller: 'DataPrivacy',
                        action: 'erase',
                        method: Method::POST,
                        payload: $payload,
                        resourcePath: '/DataPrivacy/action/erase',
                    );
                },
                "Invalid DataPrivacy erase payload ($label) must throw BadRequest (400)."
            );
        }

        $this->assertThrows(
            NotFound::class,
            404,
            function (): void {
                $this->invokeControllerJson(
                    controller: 'DataPrivacy',
                    action: 'erase',
                    method: Method::POST,
                    payload: [
                        'entityType' => Contact::ENTITY_TYPE,
                        'id' => 'nonexistent-qa-dp-contact-999',
                        'fieldList' => [Field::DESCRIPTION],
                    ],
                    resourcePath: '/DataPrivacy/action/erase',
                );
            },
            'DataPrivacy erase on missing record ID must throw NotFound (404).'
        );

        // EspoCRM 10.1.4 silently ignores unknown field names (200 'true'), whereas hardened builds
        // (3fe0b6fc6b+) reject unknown fields fail-closed with 403 Forbidden("Invalid field ...").
        // Either outcome is valid as long as all existing PII rows remain completely unchanged in MariaDB.
        try {
            $noOpResponse = $this->invokeControllerJson(
                controller: 'DataPrivacy',
                action: 'erase',
                method: Method::POST,
                payload: [
                    'entityType' => Contact::ENTITY_TYPE,
                    'id' => $contactId,
                    'fieldList' => ['nonExistentPiiField'],
                ],
                resourcePath: '/DataPrivacy/action/erase',
            );
            $this->assertSame(200, $noOpResponse->getStatusCode());
            $this->assertSame('true', (string) $noOpResponse->getBody());
        } catch (Forbidden $e) {
            $this->assertSame(403, $e->getCode());
            $this->assertStringContainsString('Invalid field', $e->getMessage());
        }

        $em = $this->getEntityManager();
        $contactAfterNoOp = $em->getRDBRepositoryByClass(Contact::class)->getById($contactId);
        $this->assertNotNull($contactAfterNoOp);
        $this->assertSame($contactDescription, $contactAfterNoOp->get(Field::DESCRIPTION));
        $emailAfterNoOp = $em->getRDBRepositoryByClass(EmailAddress::class)->getById($contactEmailId);
        $this->assertNotNull($emailAfterNoOp);
        $this->assertSame($contactEmail, $emailAfterNoOp->getAddress());
        $this->assertFalse($emailAfterNoOp->isOptedOut());
        $phoneAfterNoOp = $em->getRDBRepositoryByClass(PhoneNumber::class)->getById($contactPhoneId);
        $this->assertNotNull($phoneAfterNoOp);
        $this->assertSame($contactPhone, $phoneAfterNoOp->getNumber());
        $this->assertFalse($phoneAfterNoOp->isOptedOut());

        // 5. Authorized erasure on BOTH Contact and Lead.
        $contactEraseResponse = $this->invokeControllerJson(
            controller: 'DataPrivacy',
            action: 'erase',
            method: Method::POST,
            payload: [
                'entityType' => Contact::ENTITY_TYPE,
                'id' => $contactId,
                'fieldList' => [Field::EMAIL_ADDRESS, Field::PHONE_NUMBER, Field::DESCRIPTION],
            ],
            resourcePath: '/DataPrivacy/action/erase',
        );
        $this->assertSame(200, $contactEraseResponse->getStatusCode());
        $this->assertSame('true', (string) $contactEraseResponse->getBody());

        $leadEraseResponse = $this->invokeControllerJson(
            controller: 'DataPrivacy',
            action: 'erase',
            method: Method::POST,
            payload: [
                'entityType' => Lead::ENTITY_TYPE,
                'id' => $leadId,
                'fieldList' => [Field::EMAIL_ADDRESS, Field::PHONE_NUMBER, Field::DESCRIPTION],
            ],
            resourcePath: '/DataPrivacy/action/erase',
        );
        $this->assertSame(200, $leadEraseResponse->getStatusCode());
        $this->assertSame('true', (string) $leadEraseResponse->getBody());

        $em = $this->getEntityManager();

        $erasedContact = $em->getRDBRepositoryByClass(Contact::class)->getById($contactId);
        $this->assertNotNull($erasedContact);
        $this->assertNull($erasedContact->get(Field::DESCRIPTION));
        $this->assertSame('Alice', $erasedContact->get('firstName'));
        $this->assertSame('PrivacyContact', $erasedContact->get('lastName'));

        $erasedLead = $em->getRDBRepositoryByClass(Lead::class)->getById($leadId);
        $this->assertNotNull($erasedLead);
        $this->assertNull($erasedLead->get(Field::DESCRIPTION));
        $this->assertSame('Bob', $erasedLead->get('firstName'));
        $this->assertSame('PrivacyLead', $erasedLead->get('lastName'));

        foreach ([$contactEmailId, $leadEmailId] as $emailId) {
            $erasedEmail = $em->getRDBRepositoryByClass(EmailAddress::class)->getById($emailId);
            $this->assertNotNull($erasedEmail);
            $this->assertSame('ERASED:' . $emailId, $erasedEmail->getAddress());
            $this->assertTrue($erasedEmail->isOptedOut());
        }

        foreach ([$contactPhoneId, $leadPhoneId] as $phoneId) {
            $erasedPhone = $em->getRDBRepositoryByClass(PhoneNumber::class)->getById($phoneId);
            $this->assertNotNull($erasedPhone);
            $this->assertSame('ERASED:' . $phoneId, $erasedPhone->getNumber());
            $this->assertTrue($erasedPhone->isOptedOut());
        }

        $this->assertNull(
            $em->getRDBRepositoryByClass(EmailAddress::class)
                ->where(['lower' => strtolower($contactEmail)])
                ->findOne()
        );
        $this->assertNull(
            $em->getRDBRepositoryByClass(EmailAddress::class)
                ->where(['lower' => strtolower($leadEmail)])
                ->findOne()
        );
        $this->assertNull(
            $em->getRDBRepositoryByClass(PhoneNumber::class)
                ->where([Field::NAME => $contactPhone])
                ->findOne()
        );
        $this->assertNull(
            $em->getRDBRepositoryByClass(PhoneNumber::class)
                ->where([Field::NAME => $leadPhone])
                ->findOne()
        );

        // 5. Shared EmailAddress/PhoneNumber ACL protection & FieldType::FILE attachment erasure:
        //    Officer cannot edit Account, so erasing Contact clears its own description WITHOUT rewriting
        //    the shared EmailAddress/PhoneNumber rows to `ERASED:*`; erasing Document.file clears `fileId`
        //    and soft-deletes the underlying Attachment row in MariaDB.
        $this->authenticate();
        $emShared = $this->getEntityManager();
        $sharedEmail = 'qa-dp-shared-903@privacy.example';
        $sharedPhone = '+15550199033';

        $vipAccount = $emShared->createEntity(Account::ENTITY_TYPE, [
            Field::NAME => 'QA DP Uneditable VIP Account',
            Field::EMAIL_ADDRESS => $sharedEmail,
            Field::PHONE_NUMBER => $sharedPhone,
        ]);
        $sharedContact = $emShared->createEntity(Contact::ENTITY_TYPE, [
            'firstName' => 'Shared',
            'lastName' => 'PrivacyContact',
            Field::EMAIL_ADDRESS => $sharedEmail,
            Field::PHONE_NUMBER => $sharedPhone,
            Field::DESCRIPTION => 'Shared Contact Sensitive Bio',
        ]);

        /** @var ?EmailAddress $sharedEmailRow */
        $sharedEmailRow = $emShared->getRelation($sharedContact, Link::EMAIL_ADDRESSES)->findOne();
        /** @var ?PhoneNumber $sharedPhoneRow */
        $sharedPhoneRow = $emShared->getRelation($sharedContact, Link::PHONE_NUMBERS)->findOne();
        $this->assertInstanceOf(EmailAddress::class, $sharedEmailRow);
        $this->assertInstanceOf(PhoneNumber::class, $sharedPhoneRow);
        $sharedEmailId = $sharedEmailRow->getId();
        $sharedPhoneId = $sharedPhoneRow->getId();
        $vipAccountId = $vipAccount->getId();
        $sharedContactId = $sharedContact->getId();

        $dpAttachment = $emShared->createEntity(Attachment::ENTITY_TYPE, [
            Field::NAME => 'qa-dp-pii-scan.txt',
            'type' => 'text/plain',
            'size' => 12,
            Attachment::FIELD_ROLE => Attachment::ROLE_ATTACHMENT,
            'relatedType' => Document::ENTITY_TYPE,
            'field' => 'file',
            'isBeingUploaded' => false,
        ]);
        $dpAttachmentId = $dpAttachment->getId();
        $dpDocument = $emShared->createEntity(Document::ENTITY_TYPE, [
            Field::NAME => 'QA DP File Erase Document',
            'fileId' => $dpAttachmentId,
            'publishDate' => '2026-01-01',
        ]);
        $dpDocumentId = $dpDocument->getId();

        $this->authenticate('qa-dp-officer');
        $sharedEraseResp = $this->invokeControllerJson(
            controller: 'DataPrivacy',
            action: 'erase',
            method: Method::POST,
            payload: [
                'entityType' => Contact::ENTITY_TYPE,
                'id' => $sharedContactId,
                'fieldList' => [Field::EMAIL_ADDRESS, Field::PHONE_NUMBER, Field::DESCRIPTION],
            ],
            resourcePath: '/DataPrivacy/action/erase',
        );
        $this->assertSame(200, $sharedEraseResp->getStatusCode());
        $this->assertSame('true', (string) $sharedEraseResp->getBody());

        $attEraseResp = $this->invokeControllerJson(
            controller: 'DataPrivacy',
            action: 'erase',
            method: Method::POST,
            payload: [
                'entityType' => Document::ENTITY_TYPE,
                'id' => $dpDocumentId,
                'fieldList' => ['file'],
            ],
            resourcePath: '/DataPrivacy/action/erase',
        );
        $this->assertSame(200, $attEraseResp->getStatusCode());
        $this->assertSame('true', (string) $attEraseResp->getBody());

        $emCheck = $this->getEntityManager();
        $reloadedSharedContact = $emCheck->getRDBRepositoryByClass(Contact::class)->getById($sharedContactId);
        $this->assertNotNull($reloadedSharedContact);
        $this->assertNull(
            $reloadedSharedContact->get(Field::DESCRIPTION),
            'Erasing shared Contact must still clear its own scalar description field.'
        );

        $persistedSharedEmail = $emCheck->getRDBRepositoryByClass(EmailAddress::class)->getById($sharedEmailId);
        $this->assertNotNull($persistedSharedEmail);
        $this->assertSame(
            $sharedEmail,
            $persistedSharedEmail->getAddress(),
            'Shared EmailAddress linked to uneditable VIP Account must NOT be rewritten to ERASED:*.'
        );
        $this->assertFalse($persistedSharedEmail->isOptedOut());

        $persistedSharedPhone = $emCheck->getRDBRepositoryByClass(PhoneNumber::class)->getById($sharedPhoneId);
        $this->assertNotNull($persistedSharedPhone);
        $this->assertSame(
            $sharedPhone,
            $persistedSharedPhone->getNumber(),
            'Shared PhoneNumber linked to uneditable VIP Account must NOT be rewritten to ERASED:*.'
        );
        $this->assertFalse($persistedSharedPhone->isOptedOut());

        $reloadedVipAccount = $emCheck->getRDBRepositoryByClass(Account::class)->getById($vipAccountId);
        $this->assertNotNull($reloadedVipAccount);
        $this->assertSame($sharedEmail, $reloadedVipAccount->get(Field::EMAIL_ADDRESS));
        $this->assertSame($sharedPhone, $reloadedVipAccount->get(Field::PHONE_NUMBER));

        $reloadedDoc = $emCheck->getRDBRepositoryByClass(Document::class)->getById($dpDocumentId);
        $this->assertNotNull($reloadedDoc);
        $this->assertNull(
            $reloadedDoc->get('fileId'),
            'Erasing Document.file via DataPrivacy must clear Document.fileId in MariaDB.'
        );
        $this->assertSame(
            1,
            $this->fetchRawDeletedFlag(Attachment::ENTITY_TYPE, $dpAttachmentId),
            'Erasing FieldType::FILE field via DataPrivacy must soft-delete Attachment in MariaDB.'
        );

        // 6. FieldType::IMAGE erasure (`User.avatar`):
        //    Non-admin officer without User edit access MUST be denied (403) leaving avatarId & Attachment intact;
        //    authorized admin erasure clears User.avatarId and soft-deletes the underlying Attachment in MariaDB.
        //    (Note: FieldType::ATTACHMENT_MULTIPLE on 10.1.4 calls `$entity->get($field)` at Erasor.php:170 which
        //    evaluates to null before hardening's `lockRelatedAttachmentsForErase()` fix, so it is not asserted green on 10.1.4.)
        $this->authenticate();
        $emImg = $this->getEntityManager();
        $avatarAtt = $emImg->createEntity(Attachment::ENTITY_TYPE, [
            Field::NAME => 'qa-dp-avatar.png',
            'type' => 'image/png',
            'size' => 16,
            Attachment::FIELD_ROLE => Attachment::ROLE_ATTACHMENT,
            'relatedType' => User::ENTITY_TYPE,
            'field' => 'avatar',
            'isBeingUploaded' => false,
        ]);
        $avatarAttId = $avatarAtt->getId();
        $avatarTargetUser = $this->createUser([
            User::FIELD_USER_NAME => 'qa-dp-avatar-target',
            'lastName' => 'AvatarTarget',
            'avatarId' => $avatarAttId,
        ], []);
        $avatarTargetUserId = $avatarTargetUser->getId();
        $this->assertSame(
            $avatarAttId,
            $emImg->getRDBRepositoryByClass(User::class)->getById($avatarTargetUserId)?->get('avatarId')
        );

        $this->authenticate('qa-dp-officer');
        $scopeDenyEx = $this->assertThrows(
            Forbidden::class,
            403,
            function () use ($avatarTargetUserId): void {
                $this->invokeControllerJson(
                    controller: 'DataPrivacy',
                    action: 'erase',
                    method: Method::POST,
                    payload: [
                        'entityType' => User::ENTITY_TYPE,
                        'id' => $avatarTargetUserId,
                        'fieldList' => ['avatar'],
                    ],
                    resourcePath: '/DataPrivacy/action/erase',
                );
            },
            'Regular DataPrivacy officer without User edit access must be denied erasing another user avatar.'
        );
        $this->assertStringContainsString(
            'No edit access.',
            $scopeDenyEx->getMessage(),
            'Scope-level denial on another user must hit Erasor entity edit ACL.'
        );
        $this->assertSame(0, $this->fetchRawDeletedFlag(Attachment::ENTITY_TYPE, $avatarAttId));
        $this->assertSame(
            $avatarAttId,
            $this->getEntityManager()->getRDBRepositoryByClass(User::class)->getById($avatarTargetUserId)?->get('avatarId'),
            'Denied DataPrivacy scope erasure must leave User.avatarId intact in MariaDB.'
        );

        // 6b. Field-level FieldType::IMAGE ACL (`User edit=own` WITH `User.avatar edit=no`):
        //     User editing their OWN record passes User\AccessChecker::checkEntityEdit() (Erasor.php:92)
        //     and MUST hit field-level Erasor ACL (Erasor.php:100: "Field 'avatar' is forbidden to edit."),
        //     leaving both own User.avatarId and Attachment.deleted=0 intact in MariaDB.
        $this->authenticate();
        $ownAvatarAtt = $this->getEntityManager()->createEntity(Attachment::ENTITY_TYPE, [
            Field::NAME => 'qa-dp-own-avatar.png',
            'type' => 'image/png',
            'size' => 16,
            Attachment::FIELD_ROLE => Attachment::ROLE_ATTACHMENT,
            'relatedType' => User::ENTITY_TYPE,
            'field' => 'avatar',
            'isBeingUploaded' => false,
        ]);
        $ownAvatarAttId = $ownAvatarAtt->getId();
        $avatarFieldDeniedUser = $this->createUser([
            User::FIELD_USER_NAME => 'qa-dp-avatar-field-denied',
            'lastName' => 'DpAvatarFieldDenied',
            'avatarId' => $ownAvatarAttId,
        ], [
            'dataPrivacyPermission' => Table::LEVEL_YES,
            Role::FIELD_DATA => [
                User::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_EDIT => Table::LEVEL_OWN,
                ],
            ],
            Role::FIELD_FIELD_DATA => [
                User::ENTITY_TYPE => [
                    'avatar' => [
                        Table::ACTION_READ => Table::LEVEL_YES,
                        Table::ACTION_EDIT => Table::LEVEL_NO,
                    ],
                ],
            ],
        ]);
        $avatarFieldDeniedUserId = $avatarFieldDeniedUser->getId();
        $this->assertSame(
            $ownAvatarAttId,
            $this->getEntityManager()->getRDBRepositoryByClass(User::class)->getById($avatarFieldDeniedUserId)?->get('avatarId')
        );
        $this->authenticate('qa-dp-avatar-field-denied');
        $fieldDenyEx = $this->assertThrows(
            Forbidden::class,
            403,
            function () use ($avatarFieldDeniedUserId): void {
                $this->invokeControllerJson(
                    controller: 'DataPrivacy',
                    action: 'erase',
                    method: Method::POST,
                    payload: [
                        'entityType' => User::ENTITY_TYPE,
                        'id' => $avatarFieldDeniedUserId,
                        'fieldList' => ['avatar'],
                    ],
                    resourcePath: '/DataPrivacy/action/erase',
                );
            },
            'DataPrivacy officer with User edit=own but User.avatar edit=no must be denied erasing own avatar.'
        );
        $this->assertStringContainsString(
            "Field 'avatar' is forbidden to edit.",
            $fieldDenyEx->getMessage(),
            'User editing own avatar with User.avatar edit=no must pass entity edit=own and hit field-level Erasor ACL.'
        );
        $this->assertSame(0, $this->fetchRawDeletedFlag(Attachment::ENTITY_TYPE, $ownAvatarAttId));
        $this->assertSame(
            $ownAvatarAttId,
            $this->getEntityManager()->getRDBRepositoryByClass(User::class)->getById($avatarFieldDeniedUserId)?->get('avatarId'),
            'Field-level User.avatar edit=no denial must leave own User.avatarId intact in MariaDB.'
        );

        $this->authenticate();
        $imgEraseResp = $this->invokeControllerJson(
            controller: 'DataPrivacy',
            action: 'erase',
            method: Method::POST,
            payload: [
                'entityType' => User::ENTITY_TYPE,
                'id' => $avatarTargetUserId,
                'fieldList' => ['avatar'],
            ],
            resourcePath: '/DataPrivacy/action/erase',
        );
        $this->assertSame(200, $imgEraseResp->getStatusCode());
        $this->assertSame('true', (string) $imgEraseResp->getBody());

        $reloadedAvatarUser = $this->getEntityManager()->getRDBRepositoryByClass(User::class)->getById($avatarTargetUserId);
        $this->assertNotNull($reloadedAvatarUser);
        $this->assertNull(
            $reloadedAvatarUser->get('avatarId'),
            'Erasing FieldType::IMAGE (User.avatar) via DataPrivacy must clear User.avatarId in MariaDB.'
        );
        $this->assertSame(
            1,
            $this->fetchRawDeletedFlag(Attachment::ENTITY_TYPE, $avatarAttId),
            'Erasing FieldType::IMAGE (User.avatar) via DataPrivacy must soft-delete Attachment in MariaDB.'
        );

        // 7. Composite fields (`personName` Contact.name & `address` Contact.address):
        //    Direct field-level edit=no MUST be rejected with 403 ("Field '<field>' is forbidden to edit.")
        //    leaving sub-attributes intact in MariaDB; authorized erasure clears all composite sub-attributes.
        //    (Note: sub-attribute edit=no bypass `firstName`/`addressStreet` is tracked live in BUG-52.)
        $this->authenticate();
        $compositeContact = $this->getEntityManager()->createEntity(Contact::ENTITY_TYPE, [
            'firstName' => 'QaCompFirst',
            'lastName' => 'QaCompLast',
            'addressStreet' => '123 QA Privacy St',
            'addressCity' => 'Zurich',
            'addressPostalCode' => '8001',
        ]);
        $compositeContactId = $compositeContact->getId();

        $this->createUser([
            User::FIELD_USER_NAME => 'qa-dp-composite-denied',
            'lastName' => 'DpCompositeDenied',
        ], [
            'dataPrivacyPermission' => Table::LEVEL_YES,
            Role::FIELD_DATA => [
                Contact::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_EDIT => Table::LEVEL_ALL,
                ],
            ],
            Role::FIELD_FIELD_DATA => [
                Contact::ENTITY_TYPE => [
                    'name' => [
                        Table::ACTION_READ => Table::LEVEL_YES,
                        Table::ACTION_EDIT => Table::LEVEL_NO,
                    ],
                    'address' => [
                        Table::ACTION_READ => Table::LEVEL_YES,
                        Table::ACTION_EDIT => Table::LEVEL_NO,
                    ],
                ],
            ],
        ]);

        $this->authenticate('qa-dp-composite-denied');
        $denyNameEx = $this->assertThrows(
            Forbidden::class,
            403,
            function () use ($compositeContactId): void {
                $this->invokeControllerJson(
                    controller: 'DataPrivacy',
                    action: 'erase',
                    method: Method::POST,
                    payload: [
                        'entityType' => Contact::ENTITY_TYPE,
                        'id' => $compositeContactId,
                        'fieldList' => ['name'],
                    ],
                    resourcePath: '/DataPrivacy/action/erase',
                );
            },
            'DataPrivacy officer with Contact.name edit=no must be denied erasing composite personName field.'
        );
        $this->assertStringContainsString("Field 'name' is forbidden to edit.", $denyNameEx->getMessage());

        $denyAddressEx = $this->assertThrows(
            Forbidden::class,
            403,
            function () use ($compositeContactId): void {
                $this->invokeControllerJson(
                    controller: 'DataPrivacy',
                    action: 'erase',
                    method: Method::POST,
                    payload: [
                        'entityType' => Contact::ENTITY_TYPE,
                        'id' => $compositeContactId,
                        'fieldList' => ['address'],
                    ],
                    resourcePath: '/DataPrivacy/action/erase',
                );
            },
            'DataPrivacy officer with Contact.address edit=no must be denied erasing composite address field.'
        );
        $this->assertStringContainsString("Field 'address' is forbidden to edit.", $denyAddressEx->getMessage());

        $this->authenticate();
        $intactComposite = $this->getEntityManager()->getRDBRepositoryByClass(Contact::class)->getById($compositeContactId);
        $this->assertNotNull($intactComposite);
        $this->assertSame('QaCompFirst', $intactComposite->get('firstName'));
        $this->assertSame('QaCompLast', $intactComposite->get('lastName'));
        $this->assertSame('123 QA Privacy St', $intactComposite->get('addressStreet'));
        $this->assertSame('Zurich', $intactComposite->get('addressCity'));
        $this->assertSame('8001', $intactComposite->get('addressPostalCode'));

        $compEraseResp = $this->invokeControllerJson(
            controller: 'DataPrivacy',
            action: 'erase',
            method: Method::POST,
            payload: [
                'entityType' => Contact::ENTITY_TYPE,
                'id' => $compositeContactId,
                'fieldList' => ['name', 'address'],
            ],
            resourcePath: '/DataPrivacy/action/erase',
        );
        $this->assertSame(200, $compEraseResp->getStatusCode());
        $this->assertSame('true', (string) $compEraseResp->getBody());

        $erasedComposite = $this->getEntityManager()->getRDBRepositoryByClass(Contact::class)->getById($compositeContactId);
        $this->assertNotNull($erasedComposite);
        $this->assertNull($erasedComposite->get('firstName'), 'Authorized DataPrivacy erasure of name must clear firstName.');
        $this->assertNull($erasedComposite->get('lastName'), 'Authorized DataPrivacy erasure of name must clear lastName.');
        $this->assertNull($erasedComposite->get('addressStreet'), 'Authorized DataPrivacy erasure of address must clear addressStreet.');
        $this->assertNull($erasedComposite->get('addressCity'), 'Authorized DataPrivacy erasure of address must clear addressCity.');
        $this->assertNull($erasedComposite->get('addressPostalCode'), 'Authorized DataPrivacy erasure of address must clear addressPostalCode.');
    }

    /**
     * End-to-end real-MariaDB regression test for Preferences lifecycle/isolation and
     * DashboardTemplate controller ACL:
     * - Own Preferences PUT without `id` and with matching `id`, verifying raw MariaDB
     *   `preferences.data` and `autofollow` persistence.
     * - Own `resetDashboard` preserving `signature` + `BadRequest` (400) on missing `id`.
     * - Own `DELETE /Preferences/{ownId}` deleting MariaDB row (`COUNT(*) === 0`) and returning
     *   default valueMap.
     * - Cross-user `GET`/`PUT`/`DELETE` & `resetDashboard` all blocked with `Forbidden` (403)
     *   while keeping the other user's MariaDB `preferences.data` intact.
     * - Admin `DashboardTemplate` CRUD + `deployToUsers` (updating regular user's MariaDB
     *   `preferences.data`, rejecting portal user with 403) + `deployToTeam` (`append => true`
     *   merge preserving existing tabs/dashlets, `append => false` replace, missing-team `400`,
     *   unknown `teamId` `404`) + regular user denied all 7 REST actions (`index`, `read`,
     *   `create`, `update`, `delete`, `deployToUsers`, `deployToTeam`) with `Forbidden` (403)
     *   + admin soft-delete (`deleted = 1`).
     *
     * @noinspection PhpUnhandledExceptionInspection
     */
    #[NoTransaction] // @phpstan-ignore attribute.notFound
    public function testPreferencesOwnLifecycleResetAndDashboardTemplateControllerAcl(): void
    {
        $em = $this->getEntityManager();

        $owner = $this->createUser([
            User::FIELD_USER_NAME => 'qa-pref-owner',
            'lastName' => 'PrefOwner',
        ]);
        $other = $this->createUser([
            User::FIELD_USER_NAME => 'qa-pref-other',
            'lastName' => 'PrefOther',
        ]);
        $prefAdmin = $this->createUser([
            User::FIELD_USER_NAME => 'qa-pref-admin',
            'lastName' => 'PrefAdmin',
            User::FIELD_TYPE => User::TYPE_ADMIN,
        ]);

        $portalContact = $em->createEntity(Contact::ENTITY_TYPE, [
            'firstName' => 'QA',
            'lastName' => 'PrefPortalContact',
        ]);
        $portal = $em->createEntity(Portal::ENTITY_TYPE, [
            Field::NAME => 'QA Preferences Portal',
            'isActive' => true,
        ]);
        $portalUser = $this->createUser([
            User::FIELD_USER_NAME => 'qa-pref-portal',
            'lastName' => 'PrefPortal',
            'portalsIds' => [$portal->getId()],
            'contactId' => $portalContact->getId(),
        ], [], true);

        $team = $em->createEntity(Team::ENTITY_TYPE, [
            Field::NAME => 'QA Dashboard Team',
        ]);

        $ownerId = $owner->getId();
        $otherId = $other->getId();
        $portalUserId = $portalUser->getId();
        $teamId = $team->getId();

        // Relate `qa-pref-other` to `$team` so admin `deployToTeam` (append & replace) updates persisted MariaDB state.
        $em->getRDBRepository(User::ENTITY_TYPE)->getRelation($other, Field::TEAMS)->relateById($teamId);

        // Seed distinct Preferences (including custom tab + dashlet) on `qa-pref-other`.
        $otherPrefs = $em->getEntityById(Preferences::ENTITY_TYPE, $otherId);
        $this->assertInstanceOf(Preferences::class, $otherPrefs);
        $otherPrefs->set([
            'signature' => 'other-user-untouched-sig',
            'timeZone' => 'Asia/Tokyo',
            'dashboardLayout' => [
                (object) [
                    'id' => 'qaOtherTab1',
                    'name' => 'Other Preserved Tab',
                    'layout' => [
                        (object) [
                            'id' => 'otherPreservedDashlet',
                            'name' => 'Stream',
                            'x' => 0,
                            'y' => 0,
                            'width' => 2,
                            'height' => 4,
                        ],
                    ],
                ],
            ],
            'dashletsOptions' => (object) [
                'otherPreservedDashlet' => (object) [
                    'title' => 'Other Preserved Stream',
                ],
            ],
        ]);
        $em->saveEntity($otherPrefs);

        $otherRawBefore = $this->fetchRawPreferencesData($otherId);
        $this->assertNotNull($otherRawBefore);
        $this->assertSame('other-user-untouched-sig', $otherRawBefore->signature ?? null);
        $this->assertSame('Asia/Tokyo', $otherRawBefore->timeZone ?? null);

        // 1. As `qa-pref-owner`: PUT /Preferences/{ownId} WITHOUT `id`.
        $this->authenticate('qa-pref-owner');

        $putNoIdResponse = $this->invokeControllerJson(
            controller: Preferences::ENTITY_TYPE,
            action: 'update',
            method: Method::PUT,
            payload: [
                'timeZone' => 'Europe/Berlin',
                'signature' => 'qa-own-sig-no-id',
                'autoFollowEntityTypeList' => [Account::ENTITY_TYPE],
            ],
            routeParams: ['id' => $ownerId],
            resourcePath: '/Preferences/' . $ownerId,
        );
        $this->assertSame(200, $putNoIdResponse->getStatusCode());
        $putNoIdBody = $this->decodeJsonObject((string) $putNoIdResponse->getBody());
        $this->assertSame($ownerId, $putNoIdBody->id ?? null);
        $this->assertSame('Europe/Berlin', $putNoIdBody->timeZone ?? null);
        $this->assertSame('qa-own-sig-no-id', $putNoIdBody->signature ?? null);
        $this->assertSame([Account::ENTITY_TYPE], $putNoIdBody->autoFollowEntityTypeList ?? null);

        $ownerRawAfterNoId = $this->fetchRawPreferencesData($ownerId);
        $this->assertNotNull($ownerRawAfterNoId);
        $this->assertSame('Europe/Berlin', $ownerRawAfterNoId->timeZone ?? null);
        $this->assertSame('qa-own-sig-no-id', $ownerRawAfterNoId->signature ?? null);

        $autofollowCount = $this->getEntityManager()
            ->getRDBRepositoryByClass(Autofollow::class)
            ->where([
                'userId' => $ownerId,
                'entityType' => Account::ENTITY_TYPE,
            ])
            ->count();
        $this->assertSame(1, $autofollowCount, 'PUT Preferences autoFollowEntityTypeList must persist autofollow row.');

        // 2. PUT /Preferences/{ownId} WITH matching `id === $ownerId` and custom dashboard.
        $customDashboardLayout = [
            (object) [
                'name' => 'QA Custom Tab',
                'layout' => [
                    (object) [
                        'id' => 'qaCustomDashlet',
                        'name' => 'Stream',
                        'x' => 0,
                        'y' => 0,
                        'width' => 2,
                        'height' => 4,
                    ],
                ],
            ],
        ];
        $customDashletsOptions = (object) [
            'qaCustomDashlet' => (object) [
                'title' => 'QA Custom Stream',
            ],
        ];

        $putWithIdResponse = $this->invokeControllerJson(
            controller: Preferences::ENTITY_TYPE,
            action: 'update',
            method: Method::PUT,
            payload: [
                'id' => $ownerId,
                'signature' => 'qa-own-sig-with-id',
                'dateFormat' => 'YYYY-MM-DD',
                'dashboardLayout' => $customDashboardLayout,
                'dashletsOptions' => $customDashletsOptions,
            ],
            routeParams: ['id' => $ownerId],
            resourcePath: '/Preferences/' . $ownerId,
        );
        $this->assertSame(200, $putWithIdResponse->getStatusCode());
        $putWithIdBody = $this->decodeJsonObject((string) $putWithIdResponse->getBody());
        $this->assertSame($ownerId, $putWithIdBody->id ?? null);
        $this->assertSame('qa-own-sig-with-id', $putWithIdBody->signature ?? null);
        $this->assertSame('YYYY-MM-DD', $putWithIdBody->dateFormat ?? null);
        $this->assertSame('Europe/Berlin', $putWithIdBody->timeZone ?? null);
        $this->assertIsArray($putWithIdBody->dashboardLayout ?? null);
        $this->assertSame('QA Custom Tab', $putWithIdBody->dashboardLayout[0]->name ?? null);
        $this->assertInstanceOf(stdClass::class, $putWithIdBody->dashletsOptions ?? null);
        $this->assertSame('QA Custom Stream', $putWithIdBody->dashletsOptions->qaCustomDashlet->title ?? null);

        $ownerRawAfterWithId = $this->fetchRawPreferencesData($ownerId);
        $this->assertNotNull($ownerRawAfterWithId);
        $this->assertSame('qa-own-sig-with-id', $ownerRawAfterWithId->signature ?? null);
        $this->assertSame('YYYY-MM-DD', $ownerRawAfterWithId->dateFormat ?? null);
        $this->assertSame('Europe/Berlin', $ownerRawAfterWithId->timeZone ?? null);
        $this->assertIsArray($ownerRawAfterWithId->dashboardLayout ?? null);
        $this->assertSame('QA Custom Tab', $ownerRawAfterWithId->dashboardLayout[0]->name ?? null);

        // 3. POST /Preferences/action/resetDashboard (`{"id": $ownerId}`) + missing `id` (`{}`).
        $resetDashResponse = $this->invokeControllerJson(
            controller: Preferences::ENTITY_TYPE,
            action: 'resetDashboard',
            method: Method::POST,
            payload: ['id' => $ownerId],
            resourcePath: '/Preferences/action/resetDashboard',
        );
        $this->assertSame(200, $resetDashResponse->getStatusCode());
        $resetDashBody = $this->decodeJsonObject((string) $resetDashResponse->getBody());
        $this->assertObjectHasProperty('dashboardLayout', $resetDashBody);
        $this->assertObjectHasProperty('dashletsOptions', $resetDashBody);
        $expectedDefaultLayout = $this->getConfig()->get('dashboardLayout')
            ?: $this->getMetadata()->get(['app', 'defaultDashboardLayouts', 'Standard']);
        $this->assertIsArray($expectedDefaultLayout);
        $this->assertNotEmpty($expectedDefaultLayout, 'Default dashboardLayout metadata/config must be non-empty.');
        $expectedDefaultTabNames = array_map(
            static fn (mixed $tab): mixed => is_object($tab) ? ($tab->name ?? null) : (is_array($tab) ? ($tab['name'] ?? null) : null),
            $expectedDefaultLayout
        );

        $assertMatchesDefaultLayout = function (mixed $layout, string $context) use ($expectedDefaultTabNames): void {
            $this->assertIsArray($layout, "{$context}: dashboardLayout must be an array.");
            $this->assertNotEmpty($layout, "{$context}: resetDashboard must restore a non-empty default dashboardLayout (not []).");
            $actualTabNames = array_map(
                static fn (mixed $tab): mixed => is_object($tab) ? ($tab->name ?? null) : (is_array($tab) ? ($tab['name'] ?? null) : null),
                $layout
            );
            $this->assertSame(
                $expectedDefaultTabNames,
                $actualTabNames,
                "{$context}: resetDashboard must restore exact default dashboard tab names."
            );
            $this->assertNotContains(
                'QA Custom Tab',
                $actualTabNames,
                "{$context}: QA Custom Tab must not survive at any index after resetDashboard."
            );
        };

        $assertMatchesDefaultLayout($resetDashBody->dashboardLayout, 'HTTP resetDashboard response');

        $assertDashletCleared = function (mixed $dashletsOptions, string $context): void {
            $this->assertTrue(
                $dashletsOptions === null || $dashletsOptions instanceof stdClass || is_array($dashletsOptions),
                "{$context}: dashletsOptions must be null, stdClass, or array."
            );
            if ($dashletsOptions instanceof stdClass) {
                $this->assertObjectNotHasProperty(
                    'qaCustomDashlet',
                    $dashletsOptions,
                    "{$context}: resetDashboard must remove qaCustomDashlet."
                );
            } elseif (is_array($dashletsOptions)) {
                $this->assertArrayNotHasKey(
                    'qaCustomDashlet',
                    $dashletsOptions,
                    "{$context}: resetDashboard must remove qaCustomDashlet."
                );
            }
        };
        $assertDashletCleared($resetDashBody->dashletsOptions, 'HTTP resetDashboard response');

        $ownerRawAfterResetDash = $this->fetchRawPreferencesData($ownerId);
        $this->assertNotNull($ownerRawAfterResetDash);
        $this->assertSame(
            'qa-own-sig-with-id',
            $ownerRawAfterResetDash->signature ?? null,
            'resetDashboard must preserve non-dashboard preference fields such as signature.'
        );
        $this->assertSame('Europe/Berlin', $ownerRawAfterResetDash->timeZone ?? null);
        $assertMatchesDefaultLayout($ownerRawAfterResetDash->dashboardLayout ?? null, 'MariaDB preferences.data');
        $assertDashletCleared($ownerRawAfterResetDash->dashletsOptions ?? null, 'MariaDB preferences.data');

        $this->assertThrows(
            BadRequest::class,
            400,
            function (): void {
                $this->invokeControllerJson(
                    controller: Preferences::ENTITY_TYPE,
                    action: 'resetDashboard',
                    method: Method::POST,
                    payload: (object) [],
                    resourcePath: '/Preferences/action/resetDashboard',
                );
            },
            'resetDashboard with empty object body {} must throw BadRequest (400).'
        );

        // 4. DELETE /Preferences/{ownId} deletes MariaDB row and returns default valueMap.
        $deleteOwnResponse = $this->invokeControllerJson(
            controller: Preferences::ENTITY_TYPE,
            action: 'delete',
            method: Method::DELETE,
            routeParams: ['id' => $ownerId],
            resourcePath: '/Preferences/' . $ownerId,
        );
        $this->assertSame(200, $deleteOwnResponse->getStatusCode());
        $deleteOwnBody = $this->decodeJsonObject((string) $deleteOwnResponse->getBody());
        $this->assertSame($ownerId, $deleteOwnBody->id ?? null);
        $this->assertNull($deleteOwnBody->signature ?? null);
        $this->assertSame(
            0,
            $this->countPreferencesRows($ownerId),
            'DELETE /Preferences/{ownId} must delete the row from MariaDB preferences table.'
        );

        // 5. Cross-user GET/PUT/DELETE /Preferences/{otherId} & resetDashboard -> ALL Forbidden (403).
        $this->assertThrows(
            Forbidden::class,
            403,
            function () use ($otherId): void {
                $this->invokeControllerJson(
                    controller: Preferences::ENTITY_TYPE,
                    action: 'read',
                    method: Method::GET,
                    routeParams: ['id' => $otherId],
                    resourcePath: '/Preferences/' . $otherId,
                );
            },
            'Cross-user GET /Preferences/{otherId} must throw Forbidden (403).'
        );

        $this->assertThrows(
            Forbidden::class,
            403,
            function () use ($otherId): void {
                $this->invokeControllerJson(
                    controller: Preferences::ENTITY_TYPE,
                    action: 'update',
                    method: Method::PUT,
                    payload: [
                        'signature' => 'hijacked-signature',
                        'timeZone' => 'UTC',
                    ],
                    routeParams: ['id' => $otherId],
                    resourcePath: '/Preferences/' . $otherId,
                );
            },
            'Cross-user PUT /Preferences/{otherId} must throw Forbidden (403).'
        );

        $this->assertThrows(
            Forbidden::class,
            403,
            function () use ($otherId): void {
                $this->invokeControllerJson(
                    controller: Preferences::ENTITY_TYPE,
                    action: 'delete',
                    method: Method::DELETE,
                    routeParams: ['id' => $otherId],
                    resourcePath: '/Preferences/' . $otherId,
                );
            },
            'Cross-user DELETE /Preferences/{otherId} must throw Forbidden (403).'
        );

        $this->assertThrows(
            Forbidden::class,
            403,
            function () use ($otherId): void {
                $this->invokeControllerJson(
                    controller: Preferences::ENTITY_TYPE,
                    action: 'resetDashboard',
                    method: Method::POST,
                    payload: ['id' => $otherId],
                    resourcePath: '/Preferences/action/resetDashboard',
                );
            },
            'Cross-user POST /Preferences/action/resetDashboard must throw Forbidden (403).'
        );

        $otherRawAfterAttacks = $this->fetchRawPreferencesData($otherId);
        $this->assertNotNull($otherRawAfterAttacks);
        $this->assertSame('other-user-untouched-sig', $otherRawAfterAttacks->signature ?? null);
        $this->assertSame('Asia/Tokyo', $otherRawAfterAttacks->timeZone ?? null);

        // 5b. resetDashboard security boundaries: real `entityAcl/Preferences.json` `dashboardLayout.nonAdminReadOnly` (403)
        //     and Portal user (403) — zero ACL mocking.
        $this->authenticate();
        $customPrefAclRelPath = 'custom/Espo/Custom/Resources/metadata/entityAcl/Preferences.json';
        try {
            $metadata = $this->getMetadata();
            $metadata->set('entityAcl', Preferences::ENTITY_TYPE, [
                'fields' => [
                    'dashboardLayout' => [
                        'nonAdminReadOnly' => true,
                    ],
                ],
            ]);
            $metadata->save();
            $this->getDataManager()->clearCache();

            $this->authenticate('qa-pref-owner');
            $this->assertThrows(
                Forbidden::class,
                403,
                function () use ($ownerId): void {
                    $this->invokeControllerJson(
                        controller: Preferences::ENTITY_TYPE,
                        action: 'resetDashboard',
                        method: Method::POST,
                        payload: ['id' => $ownerId],
                        resourcePath: '/Preferences/action/resetDashboard',
                    );
                },
                'Regular user with entityAcl Preferences.dashboardLayout nonAdminReadOnly must be denied resetDashboard with Forbidden (403).'
            );
        } finally {
            $this->authenticate();
            $cleanupMeta = $this->getMetadata();
            $cleanupMeta->clearChanges();
            $cleanupMeta->delete('entityAcl', Preferences::ENTITY_TYPE, ['fields.dashboardLayout']);
            $cleanupMeta->save();
            $this->getDataManager()->clearCache();
        }
        $this->assertFalse(
            $this->getFileManager()->isFile($customPrefAclRelPath),
            'Temporary custom entityAcl/Preferences.json override must be cleanly removed after resetDashboard test.'
        );

        $this->auth(userName: 'qa-pref-portal', portalId: $portal->getId());
        $this->setApplication($this->createApplication(clearCache: false, portalId: $portal->getId(), reuse: true));
        $this->assertThrows(
            Forbidden::class,
            403,
            function () use ($portalUserId): void {
                $this->invokeControllerJson(
                    controller: Preferences::ENTITY_TYPE,
                    action: 'resetDashboard',
                    method: Method::POST,
                    payload: ['id' => $portalUserId],
                    resourcePath: '/Preferences/action/resetDashboard',
                );
            },
            'Portal user must be denied resetDashboard with Forbidden (403).'
        );

        // Switch back from Portal Application to main non-portal Application before admin DashboardTemplate checks.
        $this->auth(userName: 'qa-pref-admin');
        $this->reCreateApplication(reuse: true);
        $this->assertSame(
            $this->getEntityManager()->getDefs(),
            $this->getContainer()->get('ormDefs'),
            'Container ormDefs service must stay identical to the fresh container-local EntityManager::getDefs() after reCreateApplication(reuse: true).'
        );

        // 6. DashboardTemplate as admin: POST, GET, PUT, deployToUsers (regular OK, portal 403).
        $this->authenticate('qa-pref-admin');

        $initialLayout = [
            (object) [
                'name' => 'QA Admin Template Tab',
                'layout' => [
                    (object) [
                        'id' => 'qaTplDashlet',
                        'name' => 'Stream',
                        'x' => 0,
                        'y' => 0,
                        'width' => 2,
                        'height' => 4,
                    ],
                ],
            ],
        ];
        $initialDashletsOptions = (object) [
            'qaTplDashlet' => (object) [
                'title' => 'Initial Admin Template Stream',
            ],
        ];

        $createTplResponse = $this->invokeControllerJson(
            controller: DashboardTemplate::ENTITY_TYPE,
            action: 'create',
            method: Method::POST,
            payload: [
                Field::NAME => 'QA Ops Dashboard Template',
                DashboardTemplate::FIELD_LAYOUT => $initialLayout,
                DashboardTemplate::FIELD_DASHLETS_OPTIONS => $initialDashletsOptions,
            ],
            resourcePath: '/DashboardTemplate',
        );
        $this->assertSame(200, $createTplResponse->getStatusCode());
        $createdTplBody = $this->decodeJsonObject((string) $createTplResponse->getBody());
        $this->assertIsString($createdTplBody->id ?? null);
        $this->assertNotSame('', $createdTplBody->id);
        $this->assertSame('QA Ops Dashboard Template', $createdTplBody->name ?? null);
        $this->assertSame(
            $prefAdmin->getId(),
            $createdTplBody->createdById ?? null,
            'DashboardTemplate created after switching from Portal Application via reCreateApplication(reuse: true) must stamp createdById = qa-pref-admin (active container user, not stale prior container user).'
        );

        $templateId = $createdTplBody->id;

        $readTplResponse = $this->invokeControllerJson(
            controller: DashboardTemplate::ENTITY_TYPE,
            action: 'read',
            method: Method::GET,
            routeParams: ['id' => $templateId],
            resourcePath: '/DashboardTemplate/' . $templateId,
        );
        $this->assertSame(200, $readTplResponse->getStatusCode());
        $readTplBody = $this->decodeJsonObject((string) $readTplResponse->getBody());
        $this->assertSame($templateId, $readTplBody->id ?? null);
        $this->assertSame('QA Ops Dashboard Template', $readTplBody->name ?? null);

        $updatedLayout = [
            (object) [
                'id' => 'qaTplTabV2',
                'name' => 'QA Deployed Template Tab v2',
                'layout' => [
                    (object) [
                        'id' => 'qaTplDashletV2',
                        'name' => 'Stream',
                        'x' => 0,
                        'y' => 0,
                        'width' => 2,
                        'height' => 4,
                    ],
                ],
            ],
        ];
        $updatedDashletsOptions = (object) [
            'qaTplDashletV2' => (object) [
                'title' => 'Deployed Template Stream v2',
            ],
        ];

        $updateTplResponse = $this->invokeControllerJson(
            controller: DashboardTemplate::ENTITY_TYPE,
            action: 'update',
            method: Method::PUT,
            payload: [
                Field::NAME => 'QA Ops Dashboard Template v2',
                DashboardTemplate::FIELD_LAYOUT => $updatedLayout,
                DashboardTemplate::FIELD_DASHLETS_OPTIONS => $updatedDashletsOptions,
            ],
            routeParams: ['id' => $templateId],
            resourcePath: '/DashboardTemplate/' . $templateId,
        );
        $this->assertSame(200, $updateTplResponse->getStatusCode());
        $updateTplBody = $this->decodeJsonObject((string) $updateTplResponse->getBody());
        $this->assertSame('QA Ops Dashboard Template v2', $updateTplBody->name ?? null);

        $deployOwnerResponse = $this->invokeControllerJson(
            controller: DashboardTemplate::ENTITY_TYPE,
            action: 'deployToUsers',
            method: Method::POST,
            payload: [
                'id' => $templateId,
                'userIdList' => [$ownerId],
            ],
            resourcePath: '/DashboardTemplate/action/deployToUsers',
        );
        $this->assertSame(200, $deployOwnerResponse->getStatusCode());
        $this->assertSame('true', (string) $deployOwnerResponse->getBody());

        $ownerRawAfterDeploy = $this->fetchRawPreferencesData($ownerId);
        $this->assertNotNull(
            $ownerRawAfterDeploy,
            'Deploying DashboardTemplate to regular user must persist updated preferences.data in MariaDB.'
        );
        $this->assertIsArray($ownerRawAfterDeploy->dashboardLayout ?? null);
        $this->assertSame('QA Deployed Template Tab v2', $ownerRawAfterDeploy->dashboardLayout[0]->name ?? null);
        $this->assertInstanceOf(stdClass::class, $ownerRawAfterDeploy->dashletsOptions ?? null);
        $this->assertSame(
            'Deployed Template Stream v2',
            $ownerRawAfterDeploy->dashletsOptions->qaTplDashletV2->title ?? null
        );

        $this->assertThrows(
            Forbidden::class,
            403,
            function () use ($templateId, $portalUserId): void {
                $this->invokeControllerJson(
                    controller: DashboardTemplate::ENTITY_TYPE,
                    action: 'deployToUsers',
                    method: Method::POST,
                    payload: [
                        'id' => $templateId,
                        'userIdList' => [$portalUserId],
                    ],
                    resourcePath: '/DashboardTemplate/action/deployToUsers',
                );
            },
            'Deploying DashboardTemplate to a Portal user must throw Forbidden (403).'
        );

        // 6b. Admin deployToTeam with `append => true` merges template onto team member's existing layout/dashlets,
        // followed by `append => false` replace mode and 400/404 validation boundaries.
        $deployTeamAppendResp = $this->invokeControllerJson(
            controller: DashboardTemplate::ENTITY_TYPE,
            action: 'deployToTeam',
            method: Method::POST,
            payload: [
                'id' => $templateId,
                'teamId' => $teamId,
                'append' => true,
            ],
            resourcePath: '/DashboardTemplate/action/deployToTeam',
        );
        $this->assertSame(200, $deployTeamAppendResp->getStatusCode());
        $this->assertSame('true', (string) $deployTeamAppendResp->getBody());

        $otherRawAfterAppend = $this->fetchRawPreferencesData($otherId);
        $this->assertNotNull($otherRawAfterAppend);
        $this->assertIsArray($otherRawAfterAppend->dashboardLayout ?? null);
        $appendTabNames = array_map(
            static fn (mixed $tab): ?string => $tab instanceof stdClass && is_string($tab->name ?? null) ? $tab->name : null,
            $otherRawAfterAppend->dashboardLayout
        );
        $this->assertContains('Other Preserved Tab', $appendTabNames, 'deployToTeam(append=true) must preserve existing tabs.');
        $this->assertContains('QA Deployed Template Tab v2', $appendTabNames, 'deployToTeam(append=true) must append template tab.');
        $this->assertInstanceOf(stdClass::class, $otherRawAfterAppend->dashletsOptions ?? null);
        $this->assertSame('Other Preserved Stream', $otherRawAfterAppend->dashletsOptions->otherPreservedDashlet->title ?? null);
        $this->assertSame('Deployed Template Stream v2', $otherRawAfterAppend->dashletsOptions->qaTplDashletV2->title ?? null);

        $deployTeamReplaceResp = $this->invokeControllerJson(
            controller: DashboardTemplate::ENTITY_TYPE,
            action: 'deployToTeam',
            method: Method::POST,
            payload: [
                'id' => $templateId,
                'teamId' => $teamId,
                'append' => false,
            ],
            resourcePath: '/DashboardTemplate/action/deployToTeam',
        );
        $this->assertSame(200, $deployTeamReplaceResp->getStatusCode());
        $this->assertSame('true', (string) $deployTeamReplaceResp->getBody());

        $otherRawAfterReplace = $this->fetchRawPreferencesData($otherId);
        $this->assertNotNull($otherRawAfterReplace);
        $this->assertIsArray($otherRawAfterReplace->dashboardLayout ?? null);
        $this->assertCount(1, $otherRawAfterReplace->dashboardLayout);
        $this->assertSame('QA Deployed Template Tab v2', $otherRawAfterReplace->dashboardLayout[0]->name ?? null);
        $this->assertInstanceOf(stdClass::class, $otherRawAfterReplace->dashletsOptions ?? null);
        $this->assertObjectNotHasProperty('otherPreservedDashlet', $otherRawAfterReplace->dashletsOptions);
        $this->assertSame('Deployed Template Stream v2', $otherRawAfterReplace->dashletsOptions->qaTplDashletV2->title ?? null);

        $this->assertThrows(
            BadRequest::class,
            400,
            function () use ($templateId): void {
                $this->invokeControllerJson(
                    controller: DashboardTemplate::ENTITY_TYPE,
                    action: 'deployToUsers',
                    method: Method::POST,
                    payload: ['id' => $templateId],
                    resourcePath: '/DashboardTemplate/action/deployToUsers',
                );
            },
            'deployToUsers without userIdList must throw BadRequest (400).'
        );

        $this->assertThrows(
            BadRequest::class,
            400,
            function () use ($templateId): void {
                $this->invokeControllerJson(
                    controller: DashboardTemplate::ENTITY_TYPE,
                    action: 'deployToTeam',
                    method: Method::POST,
                    payload: ['id' => $templateId],
                    resourcePath: '/DashboardTemplate/action/deployToTeam',
                );
            },
            'deployToTeam without teamId must throw BadRequest (400).'
        );

        $this->assertThrows(
            NotFound::class,
            404,
            function () use ($templateId): void {
                $this->invokeControllerJson(
                    controller: DashboardTemplate::ENTITY_TYPE,
                    action: 'deployToTeam',
                    method: Method::POST,
                    payload: ['id' => $templateId, 'teamId' => 'nonexistent-qa-team-id'],
                    resourcePath: '/DashboardTemplate/action/deployToTeam',
                );
            },
            'deployToTeam with unknown teamId must throw NotFound (404).'
        );

        // 7. As regular `qa-pref-owner`: ALL 7 DashboardTemplate REST actions throw Forbidden (403).
        $this->authenticate('qa-pref-owner');

        $regularDeniedActions = [
            'index' => [Method::GET, null, [], '/DashboardTemplate'],
            'read' => [Method::GET, null, ['id' => $templateId], '/DashboardTemplate/' . $templateId],
            'create' => [
                Method::POST,
                [
                    Field::NAME => 'Unauthorized Template',
                    DashboardTemplate::FIELD_LAYOUT => $initialLayout,
                    DashboardTemplate::FIELD_DASHLETS_OPTIONS => (object) [],
                ],
                [],
                '/DashboardTemplate',
            ],
            'update' => [
                Method::PUT,
                [Field::NAME => 'Tampered Template Name'],
                ['id' => $templateId],
                '/DashboardTemplate/' . $templateId,
            ],
            'delete' => [Method::DELETE, null, ['id' => $templateId], '/DashboardTemplate/' . $templateId],
            'deployToUsers' => [
                Method::POST,
                ['id' => $templateId, 'userIdList' => [$otherId]],
                [],
                '/DashboardTemplate/action/deployToUsers',
            ],
            'deployToTeam' => [
                Method::POST,
                ['id' => $templateId, 'teamId' => $teamId],
                [],
                '/DashboardTemplate/action/deployToTeam',
            ],
        ];

        foreach ($regularDeniedActions as $actionName => [$method, $payload, $routeParams, $resourcePath]) {
            $this->assertThrows(
                Forbidden::class,
                403,
                function () use ($actionName, $method, $payload, $routeParams, $resourcePath): void {
                    $this->invokeControllerJson(
                        controller: DashboardTemplate::ENTITY_TYPE,
                        action: $actionName,
                        method: $method,
                        payload: $payload,
                        routeParams: $routeParams,
                        resourcePath: $resourcePath,
                    );
                },
                "Regular user must be denied DashboardTemplate action '$actionName' with Forbidden (403)."
            );
        }

        $reloadedTpl = $this->getEntityManager()
            ->getRDBRepositoryByClass(DashboardTemplate::class)
            ->getById($templateId);
        $this->assertNotNull($reloadedTpl);
        $this->assertSame('QA Ops Dashboard Template v2', $reloadedTpl->get(Field::NAME));
        $this->assertSame(0, $this->fetchRawDeletedFlag(DashboardTemplate::ENTITY_TYPE, $templateId));

        // 8. As admin: DELETE /DashboardTemplate/{id} soft-deletes (`deleted = 1`).
        $this->authenticate('qa-pref-admin');

        $deleteTplResponse = $this->invokeControllerJson(
            controller: DashboardTemplate::ENTITY_TYPE,
            action: 'delete',
            method: Method::DELETE,
            routeParams: ['id' => $templateId],
            resourcePath: '/DashboardTemplate/' . $templateId,
        );
        $this->assertSame(200, $deleteTplResponse->getStatusCode());
        $this->assertSame('true', (string) $deleteTplResponse->getBody());

        $this->assertNull(
            $this->getEntityManager()
                ->getRDBRepositoryByClass(DashboardTemplate::class)
                ->getById($templateId)
        );
        $this->assertSame(1, $this->fetchRawDeletedFlag(DashboardTemplate::ENTITY_TYPE, $templateId));
    }

    /**
     * Dedicated real-MariaDB & real-filesystem `#[NoTransaction]` regression test proving that
     * `DataPrivacy\Erasor` physically unlinks underlying `EspoUploadDir` files on commit for BOTH
     * `FieldType::FILE` (`Document.file`) and `FieldType::IMAGE` (`User.avatar`), rather than only
     * soft-deleting DB rows inside a rolled-back outer transaction.
     *
     * @noinspection PhpUnhandledExceptionInspection
     */
    /** @phpstan-ignore attribute.notFound */
    #[NoTransaction]
    public function testDataPrivacyEraserPhysicallyUnlinksFileAndImageAttachmentsOnCommit(): void
    {
        $this->authenticate();

        $em = $this->getEntityManager();
        /** @var FileStorageManager $fileStorageManager */
        $fileStorageManager = $this->getContainer()->get('fileStorageManager');

        $createdDocumentId = null;
        $createdUserId = null;
        /** @var list<string> $createdAttachmentIds */
        $createdAttachmentIds = [];
        /** @var list<string> $createdUploadPaths */
        $createdUploadPaths = [];

        try {
            $filePayload = "QA DataPrivacy physical disk unlink FILE payload 2026\n";
            $pngBytes = base64_decode(
                'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO7Z0ioAAAAASUVORK5CYII=',
                true
            );
            $this->assertIsString($pngBytes);

            /** @var Attachment $fileAttachment */
            $fileAttachment = $em->createEntity(Attachment::ENTITY_TYPE, [
                Field::NAME => 'qa-dp-disk-file.txt',
                'type' => 'text/plain',
                Attachment::FIELD_ROLE => Attachment::ROLE_ATTACHMENT,
                Attachment::FIELD_CONTENTS => $filePayload,
                'relatedType' => Document::ENTITY_TYPE,
                'field' => 'file',
                'isBeingUploaded' => false,
            ]);
            $fileAttachmentId = $fileAttachment->getId();
            $createdAttachmentIds[] = $fileAttachmentId;

            $fileDiskPath = $fileStorageManager->getLocalFilePath($fileAttachment);
            $createdUploadPaths[] = $fileDiskPath;

            $document = $em->createEntity(Document::ENTITY_TYPE, [
                Field::NAME => 'QA DP Physical Unlink Document',
                'fileId' => $fileAttachmentId,
                'publishDate' => '2026-01-01',
            ]);
            $createdDocumentId = $document->getId();

            /** @var Attachment $avatarAttachment */
            $avatarAttachment = $em->createEntity(Attachment::ENTITY_TYPE, [
                Field::NAME => 'qa-dp-disk-avatar.png',
                'type' => 'image/png',
                Attachment::FIELD_ROLE => Attachment::ROLE_ATTACHMENT,
                Attachment::FIELD_CONTENTS => $pngBytes,
                'relatedType' => User::ENTITY_TYPE,
                'field' => 'avatar',
                'isBeingUploaded' => false,
            ]);
            $avatarAttachmentId = $avatarAttachment->getId();
            $createdAttachmentIds[] = $avatarAttachmentId;

            $avatarDiskPath = $fileStorageManager->getLocalFilePath($avatarAttachment);
            $createdUploadPaths[] = $avatarDiskPath;

            $avatarUser = $em->createEntity(User::ENTITY_TYPE, [
                User::FIELD_USER_NAME => 'qa-dp-disk-avatar-' . substr(bin2hex(random_bytes(4)), 0, 8),
                'lastName' => 'DpDiskAvatar',
                User::FIELD_TYPE => User::TYPE_REGULAR,
                'avatarId' => $avatarAttachmentId,
            ]);
            $createdUserId = $avatarUser->getId();

            // Pre-condition: BOTH files genuinely exist on disk and via FileStorageManager BEFORE erasure.
            $this->assertTrue(
                $fileStorageManager->exists($fileAttachment),
                'Pre-condition: Document.file attachment must exist in FileStorageManager before erasure.'
            );
            clearstatcache(true, $fileDiskPath);
            $this->assertTrue(
                is_file($fileDiskPath),
                'Pre-condition: Document.file physical file must exist on disk before erasure.'
            );

            $this->assertTrue(
                $fileStorageManager->exists($avatarAttachment),
                'Pre-condition: User.avatar attachment must exist in FileStorageManager before erasure.'
            );
            clearstatcache(true, $avatarDiskPath);
            $this->assertTrue(
                is_file($avatarDiskPath),
                'Pre-condition: User.avatar physical file must exist on disk before erasure.'
            );

            // Erase Document.file (FieldType::FILE) and User.avatar (FieldType::IMAGE) via real DataPrivacy endpoint.
            $docEraseResp = $this->invokeControllerJson(
                controller: 'DataPrivacy',
                action: 'erase',
                method: Method::POST,
                payload: [
                    'entityType' => Document::ENTITY_TYPE,
                    'id' => $createdDocumentId,
                    'fieldList' => ['file'],
                ],
                resourcePath: '/DataPrivacy/action/erase',
            );
            $this->assertSame(200, $docEraseResp->getStatusCode());
            $this->assertSame('true', (string) $docEraseResp->getBody());

            $avatarEraseResp = $this->invokeControllerJson(
                controller: 'DataPrivacy',
                action: 'erase',
                method: Method::POST,
                payload: [
                    'entityType' => User::ENTITY_TYPE,
                    'id' => $createdUserId,
                    'fieldList' => ['avatar'],
                ],
                resourcePath: '/DataPrivacy/action/erase',
            );
            $this->assertSame(200, $avatarEraseResp->getStatusCode());
            $this->assertSame('true', (string) $avatarEraseResp->getBody());

            // Post-condition: DB pointers cleared, Attachment rows soft-deleted, AND physical files unlinked from disk.
            $reloadedDoc = $em->getRDBRepositoryByClass(Document::class)->getById($createdDocumentId);
            $this->assertNotNull($reloadedDoc);
            $this->assertNull($reloadedDoc->get('fileId'));
            $this->assertSame(1, $this->fetchRawDeletedFlag(Attachment::ENTITY_TYPE, $fileAttachmentId));

            clearstatcache(true, $fileDiskPath);
            $this->assertFalse(
                is_file($fileDiskPath),
                'DataPrivacy erasure of FieldType::FILE must physically unlink the file from disk on commit.'
            );
            $this->assertFalse(
                $fileStorageManager->exists($fileAttachment),
                'FileStorageManager::exists() must return false after DataPrivacy FILE erasure commits.'
            );

            $reloadedUser = $em->getRDBRepositoryByClass(User::class)->getById($createdUserId);
            $this->assertNotNull($reloadedUser);
            $this->assertNull($reloadedUser->get('avatarId'));
            $this->assertSame(1, $this->fetchRawDeletedFlag(Attachment::ENTITY_TYPE, $avatarAttachmentId));

            clearstatcache(true, $avatarDiskPath);
            $this->assertFalse(
                is_file($avatarDiskPath),
                'DataPrivacy erasure of FieldType::IMAGE must physically unlink the avatar file from disk on commit.'
            );
            $this->assertFalse(
                $fileStorageManager->exists($avatarAttachment),
                'FileStorageManager::exists() must return false after DataPrivacy IMAGE erasure commits.'
            );
        } finally {
            foreach ($createdUploadPaths as $path) {
                if ($path !== '' && is_file($path)) {
                    @unlink($path);
                }
            }

            $cleanupEm = $this->getEntityManager();
            $qb = $cleanupEm->getQueryBuilder();
            $exec = $cleanupEm->getQueryExecutor();

            if ($createdDocumentId !== null) {
                $exec->execute(
                    $qb->delete()->from('Note')->where(['parentType' => Document::ENTITY_TYPE, 'parentId' => $createdDocumentId])->build()
                );
                $exec->execute(
                    $qb->delete()->from(Document::ENTITY_TYPE)->where([Attribute::ID => $createdDocumentId])->build()
                );
            }

            if ($createdUserId !== null) {
                $exec->execute(
                    $qb->delete()->from(Preferences::ENTITY_TYPE)->where([Attribute::ID => $createdUserId])->build()
                );
                $exec->execute(
                    $qb->delete()->from(User::ENTITY_TYPE)->where([Attribute::ID => $createdUserId])->build()
                );
            }

            foreach ($createdAttachmentIds as $attId) {
                $exec->execute(
                    $qb->delete()->from(Attachment::ENTITY_TYPE)->where([Attribute::ID => $attId])->build()
                );
            }
        }
    }

    private function createChunkRequest(string $attachmentId, string $body): RequestWrapper
    {
        return $this->createRequest(
            method: Method::POST,
            body: $body,
            routeParams: ['id' => $attachmentId],
            resourcePath: '/Attachment/chunk/' . $attachmentId,
        );
    }

    private function encodeBase64DataUri(string $mimeType, string $rawBytes): string
    {
        return 'data:' . $mimeType . ';base64,' . base64_encode($rawBytes);
    }

    /**
     * @param array<string, string> $formParams
     * @noinspection PhpUnhandledExceptionInspection
     */
    private function callOAuthTokenEndpoint(array $formParams): ResponseWrapper
    {
        $request = $this->createRequest(
            method: Method::POST,
            headers: ['Content-Type' => 'application/x-www-form-urlencoded'],
            body: http_build_query($formParams),
            resourcePath: '/oauth/token',
        );
        $response = $this->createResponse();

        if (!$this->getContainer()->getByClass(ApplicationState::class)->hasUser()) {
            // Match Core\EntryPoint\Starter::processRequestInternal() for NoAuth entry points (`oAuthToken`):
            // bind system user so Token::run() ORM hooks see a valid ApplicationState user.
            $this->getApplication()->setupSystemUser();
        }

        $this->getInjectableFactory()->create(Token::class)->run($request, $response);

        return $response;
    }

    private function buildApiAuth(): Auth
    {
        $authentication = $this->getInjectableFactory()->create(Authentication::class);

        return $this->getInjectableFactory()
            ->create(AuthBuilderFactory::class)
            ->create()
            ->setAuthentication($authentication)
            ->setAuthRequired(true)
            ->build();
    }

    /**
     * @param array<string, mixed>|stdClass|null $payload
     * @param array<string, string> $routeParams
     * @noinspection PhpUnhandledExceptionInspection
     */
    private function invokeControllerJson(
        string $controller,
        string $action,
        string $method,
        array|stdClass|null $payload = null,
        array $routeParams = [],
        string $resourcePath = '',
    ): ResponseWrapper {
        $headers = [];
        $body = null;

        if ($payload !== null) {
            $headers['Content-Type'] = 'application/json';
            $body = Json::encode($payload);
        }

        $request = $this->createRequest(
            method: $method,
            headers: $headers,
            body: $body,
            routeParams: $routeParams,
            resourcePath: $resourcePath,
        );

        $response = $this->createResponse();

        return $this->getInjectableFactory()
            ->create(ControllerActionProcessor::class)
            ->process($controller, $action, $request, $response);
    }

    private function decodeJsonObject(string $rawJson): stdClass
    {
        $decoded = Json::decode($rawJson);
        $this->assertInstanceOf(stdClass::class, $decoded);

        return $decoded;
    }

    private function fetchRawPreferencesData(string $userId): ?stdClass
    {
        $select = $this->getEntityManager()->getQueryBuilder()
            ->select()
            ->from(Preferences::ENTITY_TYPE)
            ->select([Attribute::ID, 'data'])
            ->where([Attribute::ID => $userId])
            ->limit(0, 1)
            ->build();

        $row = $this->getEntityManager()->getQueryExecutor()->execute($select)->fetch();

        if (!is_array($row) || !is_string($row['data'] ?? null)) {
            return null;
        }

        $decoded = Json::decode($row['data']);

        return $decoded instanceof stdClass ? $decoded : null;
    }

    private function countPreferencesRows(string $userId): int
    {
        $select = $this->getEntityManager()->getQueryBuilder()
            ->select()
            ->from(Preferences::ENTITY_TYPE)
            ->select('COUNT:(id)', 'cnt')
            ->where([Attribute::ID => $userId])
            ->build();

        $row = $this->getEntityManager()->getQueryExecutor()->execute($select)->fetch();

        if (!is_array($row) || !isset($row['cnt']) || !is_numeric($row['cnt'])) {
            return 0;
        }

        return (int) $row['cnt'];
    }

    private function fetchRawDeletedFlag(string $entityType, string $id): int
    {
        $select = $this->getEntityManager()->getQueryBuilder()
            ->select()
            ->from($entityType)
            ->select([Attribute::ID, Attribute::DELETED])
            ->where([Attribute::ID => $id])
            ->withDeleted()
            ->limit(0, 1)
            ->build();

        $row = $this->getEntityManager()->getQueryExecutor()->execute($select)->fetch();

        $this->assertIsArray($row, "Expected raw MariaDB row for $entityType/$id.");
        $this->assertArrayHasKey(Attribute::DELETED, $row);
        $rawDeleted = $row[Attribute::DELETED];
        $this->assertTrue(is_numeric($rawDeleted), "Expected numeric deleted flag for $entityType/$id.");

        return (int) $rawDeleted;
    }

    /**
     * @template T of Throwable
     * @param class-string<T> $expectedClass
     * @param callable(): void $callback
     * @return T
     */
    private function assertThrows(
        string $expectedClass,
        int $expectedCode,
        callable $callback,
        string $message = '',
    ): Throwable {
        $caught = null;

        try {
            $callback();
        } catch (Throwable $e) {
            $caught = $e;
        }

        $this->assertInstanceOf(
            $expectedClass,
            $caught,
            $message !== '' ? $message : "Expected $expectedClass to be thrown."
        );
        $this->assertSame(
            $expectedCode,
            $caught->getCode(),
            $message !== '' ? $message : "Expected HTTP status code $expectedCode on $expectedClass."
        );

        return $caught;
    }
}
