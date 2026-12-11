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

namespace tests\unit\Espo\EntryPoints;

use Espo\Core\Acl;
use Espo\Core\Api\Request;
use Espo\Core\Api\ResponseWrapper;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\ForbiddenSilent;
use Espo\Core\FileStorage\Manager as FileStorageManager;
use Espo\Core\ORM\EntityManager;
use Espo\Core\Utils\Config;
use Espo\Core\Utils\File\Manager as FileManager;
use Espo\Core\Utils\Metadata;
use Espo\Core\Utils\SystemUser;
use Espo\Entities\Attachment;
use Espo\Entities\User;
use Espo\EntryPoints\Avatar;
use Espo\ORM\Repository\RDBRepository;
use GuzzleHttp\Psr7\Response as Psr7Response;
use GuzzleHttp\Psr7\Utils;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class AvatarTest extends TestCase
{
    private const string PNG_SIGNATURE = "\x89PNG\r\n\x1a\n";
    private const string EXPECTED_CACHE_CONTROL = 'private, max-age=600, stale-while-revalidate=864000';

    /**
     * @param array<string, ?string> $queryParams
     * @param array<string, ?string> $headers
     * @return Request&MockObject
     */
    private function createRequest(array $queryParams = [], array $headers = []): Request
    {
        $request = $this->createMock(Request::class);

        $request->method('getQueryParam')
            ->willReturnCallback(static fn (string $name): ?string => $queryParams[$name] ?? null);

        $request->method('getHeader')
            ->willReturnCallback(static fn (string $name): ?string => $headers[$name] ?? null);

        return $request;
    }

    private function createResponse(): ResponseWrapper
    {
        return new ResponseWrapper(new Psr7Response());
    }

    /**
     * @return User&MockObject
     */
    private function createUser(
        string $id,
        ?string $type = User::TYPE_REGULAR,
        bool $isActive = true,
        ?string $name = 'Target User',
        ?string $userName = 'target.user',
        ?string $firstName = 'Target',
        ?string $lastName = 'User',
        ?string $middleName = null,
        ?string $avatarId = null,
        ?string $avatarColor = null,
        ?string $portalId = null,
        bool $hasId = true,
    ): User {
        $user = $this->createMock(User::class);

        $user->method('hasId')->willReturn($hasId);
        $user->method('getId')->willReturn($id);
        $user->method('getType')->willReturn($type);
        $user->method('isActive')->willReturn($isActive);
        $user->method('isPortal')->willReturn($type === User::TYPE_PORTAL);
        $user->method('isSystem')->willReturn($type === User::TYPE_SYSTEM);
        $user->method('isAdmin')->willReturn(
            $type === User::TYPE_ADMIN ||
            $type === User::TYPE_SYSTEM ||
            $type === User::TYPE_SUPER_ADMIN
        );
        $user->method('isSuperAdmin')->willReturn($type === User::TYPE_SUPER_ADMIN);
        $user->method('isApi')->willReturn($type === User::TYPE_API);
        $user->method('isRegular')->willReturn($type === User::TYPE_REGULAR);
        $user->method('getName')->willReturn($name);
        $user->method('getUserName')->willReturn($userName);
        $user->method('getFirstName')->willReturn($firstName);
        $user->method('getLastName')->willReturn($lastName);
        $user->method('getMiddleName')->willReturn($middleName);
        $user->method('getAvatarId')->willReturn($avatarId);
        $user->method('getAvatarColor')->willReturn($avatarColor);
        $user->method('getPortalId')->willReturn($portalId);

        return $user;
    }

    /**
     * @return Attachment&MockObject
     */
    private function createAttachment(
        string $id = 'att-avatar-1',
        ?string $name = 'avatar.png',
        ?string $type = 'image/png',
        bool $isBeingUploaded = false,
        ?string $relatedType = User::ENTITY_TYPE,
        ?string $relatedId = 'target-1',
        ?string $targetField = 'avatar',
        ?string $parentId = null,
        ?string $parentType = null,
    ): Attachment {
        $attachment = $this->createMock(Attachment::class);

        $attachment->method('getId')->willReturn($id);
        $attachment->method('getSourceId')->willReturn($id);
        $attachment->method('getName')->willReturn($name);
        $attachment->method('getType')->willReturn($type);
        $attachment->method('isBeingUploaded')->willReturn($isBeingUploaded);
        $attachment->method('getRelatedType')->willReturn($relatedType);
        $attachment->method('getRelatedId')->willReturn($relatedId);
        $attachment->method('getTargetField')->willReturn($targetField);
        $attachment->method('getParentId')->willReturn($parentId);
        $attachment->method('getParentType')->willReturn($parentType);

        return $attachment;
    }

    /**
     * @param list<string> $allowedFileTypeList
     * @param list<string> $resizableFileTypeList
     * @return Metadata&MockObject
     */
    private function createAvatarMetadata(
        array $allowedFileTypeList = [
            'image/jpeg',
            'image/png',
            'image/gif',
            'image/webp',
            'image/svg+xml',
            'image/avif',
        ],
        array $resizableFileTypeList = [
            'image/jpeg',
            'image/png',
            'image/gif',
            'image/webp',
        ],
    ): Metadata {
        $metadata = $this->createMock(Metadata::class);

        $metadata->method('get')->willReturnCallback(
            static function (array|string $key) use ($allowedFileTypeList, $resizableFileTypeList): mixed {
                return match ($key) {
                    ['app', 'image', 'allowedFileTypeList'] => $allowedFileTypeList,
                    ['app', 'image', 'resizableFileTypeList'] => $resizableFileTypeList,
                    ['app', 'image', 'sizes'] => [
                        'x-small' => [64, 64],
                        'small' => [128, 128],
                        'medium' => [256, 256],
                    ],
                    default => null,
                };
            }
        );

        return $metadata;
    }

    /**
     * @return Config&MockObject
     */
    private function createConfig(
        bool $thumbImageCacheDisabled = false,
    ): Config {
        $config = $this->createMock(Config::class);

        $config->method('get')->willReturnCallback(
            static function (string $name, mixed $default = null) use ($thumbImageCacheDisabled): mixed {
                return match ($name) {
                    'thumbImageCacheDisabled' => $thumbImageCacheDisabled,
                    default => $default,
                };
            }
        );

        return $config;
    }

    /**
     * @param array<string, User> $usersById
     * @param array<string, Attachment> $attachmentsById
     * @return EntityManager&MockObject
     */
    private function createEntityManager(
        array $usersById = [],
        array $attachmentsById = [],
        bool $forbidAttachmentRepoAccess = false,
        ?int $expectedUserGetByIdCount = null,
    ): EntityManager {
        $userRepo = $this->createMock(RDBRepository::class);
        $userGetById = $expectedUserGetByIdCount !== null ?
            $userRepo->expects($this->exactly($expectedUserGetByIdCount))->method('getById') :
            $userRepo->method('getById');
        $userGetById->willReturnCallback(static fn (string $id): ?User => $usersById[$id] ?? null);

        $attachmentRepo = $this->createMock(RDBRepository::class);

        if ($forbidAttachmentRepoAccess) {
            $attachmentRepo->expects($this->never())->method('getById');
        } else {
            $attachmentRepo->method('getById')->willReturnCallback(
                static fn (string $id): ?Attachment => $attachmentsById[$id] ?? null
            );
        }

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getRDBRepositoryByClass')
            ->willReturnCallback(
                function (string $className) use (
                    $userRepo,
                    $attachmentRepo,
                    $forbidAttachmentRepoAccess,
                ): RDBRepository {
                    if ($className === User::class) {
                        return $userRepo;
                    }

                    if ($className === Attachment::class) {
                        if ($forbidAttachmentRepoAccess) {
                            $this->fail('Attachment repository must not be queried.');
                        }

                        return $attachmentRepo;
                    }

                    $this->fail("Unexpected repository class requested: {$className}");
                }
            );

        return $entityManager;
    }

    /**
     * @return FileStorageManager&MockObject
     */
    private function createStrictNoTouchStorageManager(): FileStorageManager
    {
        $fileStorageManager = $this->createMock(FileStorageManager::class);
        $fileStorageManager->expects($this->never())->method('getStream');
        $fileStorageManager->expects($this->never())->method('getSize');
        $fileStorageManager->expects($this->never())->method('getContents');
        $fileStorageManager->expects($this->never())->method('getLocalFilePath');

        return $fileStorageManager;
    }

    /**
     * @return FileManager&MockObject
     */
    private function createStrictNoTouchFileManager(): FileManager
    {
        $fileManager = $this->createMock(FileManager::class);
        $fileManager->expects($this->never())->method('isFile');
        $fileManager->expects($this->never())->method('getContents');
        $fileManager->expects($this->never())->method('putContents');

        return $fileManager;
    }

    private function createEntryPoint(
        Acl $acl,
        EntityManager $entityManager,
        ?FileStorageManager $fileStorageManager = null,
        ?FileManager $fileManager = null,
        ?Config $config = null,
        ?Metadata $metadata = null,
    ): Avatar {
        return new Avatar(
            $fileStorageManager ?? $this->createMock(FileStorageManager::class),
            $fileManager ?? $this->createMock(FileManager::class),
            $acl,
            $entityManager,
            $config ?? $this->createConfig(),
            $metadata ?? $this->createAvatarMetadata(),
        );
    }

    private function assertPrivateCacheControl(ResponseWrapper $response): void
    {
        $cacheControl = $response->getHeader('Cache-Control');

        $this->assertNotNull($cacheControl);
        $this->assertStringContainsString('private', $cacheControl);
        $this->assertSame(self::EXPECTED_CACHE_CONTROL, $cacheControl);
    }

    private function assertCustomImageSecurityHeaders(ResponseWrapper $response): void
    {
        $this->assertPrivateCacheControl($response);
        $this->assertSame('nosniff', $response->getHeader('X-Content-Type-Options'));

        $csp = $response->getHeader('Content-Security-Policy');
        $this->assertNotNull($csp);
        $this->assertStringContainsString("script-src 'none'", $csp);
        $this->assertStringContainsString('sandbox;', $csp);
    }

    private function assertBlankResponse(ResponseWrapper $response): string
    {
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('image/png', $response->getHeader('Content-Type'));
        $this->assertSame('blank', $response->getHeader('Etag'));
        $this->assertNull($response->getHeader('Content-Disposition'));
        $this->assertPrivateCacheControl($response);

        $body = (string) $response->getBody();

        $this->assertStringStartsWith(self::PNG_SIGNATURE, $body);

        $imageInfo = getimagesizefromstring($body);

        $this->assertIsArray($imageInfo);
        $this->assertSame(14, $imageInfo[0]);
        $this->assertSame(14, $imageInfo[1]);

        return $body;
    }

    private function assertValidPngBody(ResponseWrapper $response): string
    {
        $body = (string) $response->getBody();

        $this->assertStringStartsWith(self::PNG_SIGNATURE, $body);
        $this->assertIsArray(getimagesizefromstring($body));

        return $body;
    }

    /**
     * @return array<string, array{?string}>
     */
    public static function missingOrEmptyIdProvider(): array
    {
        return [
            'missing id' => [null],
            'empty id' => [''],
        ];
    }

    #[DataProvider('missingOrEmptyIdProvider')]
    public function testThrowsBadRequestWhenIdMissingOrEmpty(?string $id): void
    {
        $acl = $this->createMock(Acl::class);

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->expects($this->never())->method('getRDBRepositoryByClass');

        $entryPoint = $this->createEntryPoint(
            acl: $acl,
            entityManager: $entityManager,
            fileStorageManager: $this->createStrictNoTouchStorageManager(),
            fileManager: $this->createStrictNoTouchFileManager(),
        );

        $queryParams = $id !== null ? ['id' => $id] : [];

        $this->expectException(BadRequest::class);

        $entryPoint->run($this->createRequest($queryParams), $this->createResponse());
    }

    /**
     * @return array<string, array{string}>
     */
    public static function invalidSizeProvider(): array
    {
        return [
            'unknown large size' => ['huge-invalid'],
            'empty size' => [''],
            'path traversal size' => ['../small'],
        ];
    }

    #[DataProvider('invalidSizeProvider')]
    public function testInvalidSizeRendersBlankWithoutPhpWarning(string $invalidSize): void
    {
        $target = $this->createUser('target-1', avatarId: 'att-1');

        $acl = $this->createMock(Acl::class);
        $acl->method('checkEntityRead')->with($target)->willReturn(true);
        $acl->method('checkField')->with(User::ENTITY_TYPE, 'avatar')->willReturn(true);

        $entryPoint = $this->createEntryPoint(
            acl: $acl,
            entityManager: $this->createEntityManager(
                usersById: [$target->getId() => $target],
                forbidAttachmentRepoAccess: true,
            ),
            fileStorageManager: $this->createStrictNoTouchStorageManager(),
            fileManager: $this->createStrictNoTouchFileManager(),
        );

        $capturedWarnings = [];

        set_error_handler(
            static function (int $severity, string $message) use (&$capturedWarnings): bool {
                $capturedWarnings[] = "{$severity}: {$message}";

                return true;
            }
        );

        $response = $this->createResponse();

        try {
            $entryPoint->run(
                $this->createRequest(['id' => $target->getId(), 'size' => $invalidSize]),
                $response,
            );
        } finally {
            restore_error_handler();
        }

        $this->assertSame([], $capturedWarnings, 'Invalid size must not trigger PHP warnings.');
        $this->assertBlankResponse($response);
    }

    public function testNonExistentUserRendersBlank(): void
    {
        $acl = $this->createMock(Acl::class);
        $acl->expects($this->never())->method('checkEntityRead');

        $entryPoint = $this->createEntryPoint(
            acl: $acl,
            entityManager: $this->createEntityManager(forbidAttachmentRepoAccess: true),
            fileStorageManager: $this->createStrictNoTouchStorageManager(),
            fileManager: $this->createStrictNoTouchFileManager(),
        );

        $response = $this->createResponse();

        $entryPoint->run($this->createRequest(['id' => 'missing-user']), $response);

        $this->assertBlankResponse($response);
    }

    public function testUserWithoutEntityReadRendersHomomorphicBlank(): void
    {
        $target = $this->createUser(
            id: 'colleague-1',
            type: User::TYPE_REGULAR,
            name: 'Colleague Secret',
            userName: 'colleague.secret',
            avatarId: 'att-colleague-1',
            avatarColor: '#abcdef',
        );

        // Baseline: non-existent user response.
        $missingEntryPoint = $this->createEntryPoint(
            acl: $this->createMock(Acl::class),
            entityManager: $this->createEntityManager(forbidAttachmentRepoAccess: true),
            fileStorageManager: $this->createStrictNoTouchStorageManager(),
            fileManager: $this->createStrictNoTouchFileManager(),
        );
        $missingResponse = $this->createResponse();
        $missingEntryPoint->run($this->createRequest(['id' => 'does-not-exist']), $missingResponse);
        $missingBody = $this->assertBlankResponse($missingResponse);

        // Existing target denied by User.read (checkEntityRead === false).
        $deniedAcl = $this->createMock(Acl::class);
        $deniedAcl->expects($this->once())
            ->method('checkEntityRead')
            ->with($target)
            ->willReturn(false);
        $deniedAcl->expects($this->never())->method('checkField');

        $deniedEntryPoint = $this->createEntryPoint(
            acl: $deniedAcl,
            entityManager: $this->createEntityManager(
                usersById: [$target->getId() => $target],
                forbidAttachmentRepoAccess: true,
            ),
            fileStorageManager: $this->createStrictNoTouchStorageManager(),
            fileManager: $this->createStrictNoTouchFileManager(),
        );

        $deniedResponse = $this->createResponse();
        $deniedEntryPoint->run($this->createRequest(['id' => $target->getId()]), $deniedResponse);
        $deniedBody = $this->assertBlankResponse($deniedResponse);

        // Fully homomorphic: zero existence oracle.
        $this->assertSame($missingResponse->getStatusCode(), $deniedResponse->getStatusCode());
        $this->assertSame($missingResponse->getHeader('Content-Type'), $deniedResponse->getHeader('Content-Type'));
        $this->assertSame($missingResponse->getHeader('Etag'), $deniedResponse->getHeader('Etag'));
        $this->assertSame($missingResponse->getHeader('Cache-Control'), $deniedResponse->getHeader('Cache-Control'));
        $this->assertSame($missingBody, $deniedBody);
    }

    public function testFieldAclAvatarDeniedRendersHomomorphicBlankWithoutTouchingStorage(): void
    {
        $target = $this->createUser(
            id: 'target-avatar-acl',
            type: User::TYPE_REGULAR,
            name: 'Bob Staff',
            userName: 'bob.staff',
            avatarId: 'att-valid-avatar',
        );

        $acl = $this->createMock(Acl::class);
        $acl->expects($this->once())->method('checkEntityRead')->with($target)->willReturn(true);
        $acl->expects($this->once())->method('checkField')->with(User::ENTITY_TYPE, 'avatar')->willReturn(false);
        $acl->expects($this->never())->method('checkEntity');

        $entryPoint = $this->createEntryPoint(
            acl: $acl,
            entityManager: $this->createEntityManager(
                usersById: [$target->getId() => $target],
                forbidAttachmentRepoAccess: true,
            ),
            fileStorageManager: $this->createStrictNoTouchStorageManager(),
            fileManager: $this->createStrictNoTouchFileManager(),
        );

        $response = $this->createResponse();
        $entryPoint->run($this->createRequest(['id' => $target->getId()]), $response);

        $this->assertBlankResponse($response);
    }

    public function testSystemUserBypassesAclAndNeverLoadsCustomAttachment(): void
    {
        $systemUser = $this->createUser(
            id: 'system',
            type: User::TYPE_SYSTEM,
            name: 'System',
            userName: SystemUser::NAME,
            avatarId: 'att-ignored-for-system',
        );

        $acl = $this->createMock(Acl::class);
        $acl->expects($this->never())->method('checkEntityRead');
        $acl->expects($this->never())->method('checkField');
        $acl->expects($this->never())->method('checkEntity');

        $entryPoint = $this->createEntryPoint(
            acl: $acl,
            entityManager: $this->createEntityManager(
                usersById: [$systemUser->getId() => $systemUser],
                forbidAttachmentRepoAccess: true,
            ),
            fileStorageManager: $this->createStrictNoTouchStorageManager(),
            fileManager: $this->createStrictNoTouchFileManager(),
        );

        $response = $this->createResponse();
        $entryPoint->run($this->createRequest(['id' => $systemUser->getId()]), $response);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('image/png', $response->getHeader('Content-Type'));
        $this->assertPrivateCacheControl($response);
        $this->assertSame(md5('#a4b5bd' . SystemUser::NAME), $response->getHeader('Etag'));
        $this->assertValidPngBody($response);
    }

    public function testMissingAvatarAttachmentRendersBlankWithoutTouchingStorage(): void
    {
        $target = $this->createUser(
            id: 'target-missing-att',
            type: User::TYPE_REGULAR,
            name: 'Missing Attachment',
            userName: 'missing.att',
            avatarId: 'att-nonexistent',
        );

        $acl = $this->createMock(Acl::class);
        $acl->method('checkEntityRead')->with($target)->willReturn(true);
        $acl->method('checkField')->with(User::ENTITY_TYPE, 'avatar')->willReturn(true);
        $acl->expects($this->never())->method('checkEntity');

        $entryPoint = $this->createEntryPoint(
            acl: $acl,
            entityManager: $this->createEntityManager(
                usersById: [$target->getId() => $target],
                attachmentsById: [],
            ),
            fileStorageManager: $this->createStrictNoTouchStorageManager(),
            fileManager: $this->createStrictNoTouchFileManager(),
        );

        $response = $this->createResponse();
        $entryPoint->run($this->createRequest(['id' => $target->getId()]), $response);

        $this->assertBlankResponse($response);
    }

    /**
     * @return array<string, array{?string, ?string, ?string, ?string, ?string}>
     */
    public static function nonOwnedAvatarAttachmentAttributesProvider(): array
    {
        return [
            'relatedType is Account' => ['Account', 'target-1', 'avatar', null, null],
            'relatedType is null' => [null, 'target-1', 'avatar', null, null],
            'relatedId belongs to other user' => [User::ENTITY_TYPE, 'other-user-99', 'avatar', null, null],
            'relatedId is null' => [User::ENTITY_TYPE, null, 'avatar', null, null],
            'field is not avatar' => [User::ENTITY_TYPE, 'target-1', 'photo', null, null],
            'parentId set' => [User::ENTITY_TYPE, 'target-1', 'avatar', 'note-123', null],
            'parentType set' => [User::ENTITY_TYPE, 'target-1', 'avatar', null, 'Note'],
            'parentId and parentType set' => [User::ENTITY_TYPE, 'target-1', 'avatar', 'note-123', 'Note'],
        ];
    }

    #[DataProvider('nonOwnedAvatarAttachmentAttributesProvider')]
    public function testForgedAvatarAttachmentRequiresEntityAclAndRendersBlankWhenDenied(
        ?string $relatedType,
        ?string $relatedId,
        ?string $targetField,
        ?string $parentId,
        ?string $parentType,
    ): void {
        $target = $this->createUser(
            id: 'target-1',
            type: User::TYPE_REGULAR,
            name: 'Valid Target',
            userName: 'valid.target',
            avatarId: 'att-forged-1',
        );

        $forgedAttachment = $this->createAttachment(
            id: 'att-forged-1',
            name: 'secret.png',
            type: 'image/png',
            isBeingUploaded: false,
            relatedType: $relatedType,
            relatedId: $relatedId,
            targetField: $targetField,
            parentId: $parentId,
            parentType: $parentType,
        );

        $acl = $this->createMock(Acl::class);
        $acl->method('checkEntityRead')->with($target)->willReturn(true);
        $acl->method('checkField')->with(User::ENTITY_TYPE, 'avatar')->willReturn(true);
        $acl->expects($this->once())->method('checkEntity')->with($forgedAttachment)->willReturn(false);

        $entryPoint = $this->createEntryPoint(
            acl: $acl,
            entityManager: $this->createEntityManager(
                usersById: [$target->getId() => $target],
                attachmentsById: [$forgedAttachment->getId() => $forgedAttachment],
            ),
            fileStorageManager: $this->createStrictNoTouchStorageManager(),
            fileManager: $this->createStrictNoTouchFileManager(),
        );

        $response = $this->createResponse();
        $entryPoint->run($this->createRequest(['id' => $target->getId()]), $response);

        $this->assertBlankResponse($response);
    }

    public function testUploadingAvatarAttachmentRejectedWithForbiddenSilentWithoutTouchingStorage(): void
    {
        $target = $this->createUser(
            id: 'target-1',
            type: User::TYPE_REGULAR,
            avatarId: 'att-uploading-1',
        );

        $uploadingAttachment = $this->createAttachment(
            id: 'att-uploading-1',
            name: 'uploading.png',
            type: 'image/png',
            isBeingUploaded: true,
            relatedType: User::ENTITY_TYPE,
            relatedId: $target->getId(),
            targetField: 'avatar',
        );

        $acl = $this->createMock(Acl::class);
        $acl->method('checkEntityRead')->with($target)->willReturn(true);
        $acl->method('checkField')->with(User::ENTITY_TYPE, 'avatar')->willReturn(true);

        $entryPoint = $this->createEntryPoint(
            acl: $acl,
            entityManager: $this->createEntityManager(
                usersById: [$target->getId() => $target],
                attachmentsById: [$uploadingAttachment->getId() => $uploadingAttachment],
            ),
            fileStorageManager: $this->createStrictNoTouchStorageManager(),
            fileManager: $this->createStrictNoTouchFileManager(),
        );

        $this->expectException(ForbiddenSilent::class);
        $this->expectExceptionMessage('Attachment is being uploaded.');

        $entryPoint->run($this->createRequest(['id' => $target->getId()]), $this->createResponse());
    }

    public function testDisallowedOrControlCharMimeTypeAvatarRejectedWithForbiddenSilentWithoutTouchingStorage(): void
    {
        $target = $this->createUser(
            id: 'user-bad-mime',
            type: User::TYPE_REGULAR,
            avatarId: 'att-bad-mime',
        );

        $acl = $this->createMock(Acl::class);
        $acl->method('checkEntityRead')->with($target)->willReturn(true);
        $acl->method('checkField')->with(User::ENTITY_TYPE, 'avatar')->willReturn(true);

        foreach (['text/html', "image/png; a=\r\nX-Evil: 1"] as $badType) {
            $badAttachment = $this->createAttachment(
                id: 'att-bad-mime',
                name: 'avatar.png',
                type: $badType,
                relatedType: User::ENTITY_TYPE,
                relatedId: $target->getId(),
                targetField: 'avatar',
            );

            $entryPoint = $this->createEntryPoint(
                acl: $acl,
                entityManager: $this->createEntityManager(
                    usersById: [$target->getId() => $target],
                    attachmentsById: ['att-bad-mime' => $badAttachment],
                ),
                fileStorageManager: $this->createStrictNoTouchStorageManager(),
                fileManager: $this->createStrictNoTouchFileManager(),
            );

            try {
                $entryPoint->run($this->createRequest(['id' => $target->getId()]), $this->createResponse());
                $this->fail("Expected ForbiddenSilent for disallowed MIME '{$badType}'.");
            } catch (ForbiddenSilent) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testOwnedCustomAvatarServedWithThumbCacheAndSecurityHeaders(): void
    {
        $avatarId = 'att-owned-thumb-1';

        $target = $this->createUser(
            id: 'target-1',
            type: User::TYPE_REGULAR,
            name: 'Alice Owned',
            userName: 'alice.owned',
            avatarId: $avatarId,
        );

        $attachment = $this->createAttachment(
            id: $avatarId,
            name: 'self.png',
            type: 'image/png',
            isBeingUploaded: false,
            relatedType: User::ENTITY_TYPE,
            relatedId: $target->getId(),
            targetField: 'avatar',
        );

        $acl = $this->createMock(Acl::class);
        $acl->expects($this->once())->method('checkEntityRead')->with($target)->willReturn(true);
        $acl->expects($this->once())->method('checkField')->with(User::ENTITY_TYPE, 'avatar')->willReturn(true);
        $acl->expects($this->never())->method('checkEntity');

        $rawBytes = self::PNG_SIGNATURE . 'custom-avatar-thumb-bytes';

        $fileManager = $this->createMock(FileManager::class);
        $fileManager->method('isFile')
            ->with("data/upload/thumbs/{$avatarId}_small")
            ->willReturn(true);
        $fileManager->method('getContents')
            ->with("data/upload/thumbs/{$avatarId}_small")
            ->willReturn($rawBytes);

        $entryPoint = $this->createEntryPoint(
            acl: $acl,
            entityManager: $this->createEntityManager(
                usersById: [$target->getId() => $target],
                attachmentsById: [$avatarId => $attachment],
                expectedUserGetByIdCount: 1,
            ),
            fileManager: $fileManager,
        );

        $response = $this->createResponse();
        $entryPoint->run($this->createRequest(['id' => $target->getId()]), $response);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('image/png', $response->getHeader('Content-Type'));
        $this->assertSame('inline;filename="small-self.png"', $response->getHeader('Content-Disposition'));
        $this->assertCustomImageSecurityHeaders($response);
        $this->assertSame($avatarId, $response->getHeader('Etag'));
        $this->assertSame($rawBytes, (string) $response->getBody());
    }

    public function testOwnedCustomAvatarWithNullFieldServedViaDisableAccessCheck(): void
    {
        $avatarId = 'att-owned-null-field';

        $target = $this->createUser(
            id: 'target-null-field',
            type: User::TYPE_REGULAR,
            avatarId: $avatarId,
        );

        $attachment = $this->createAttachment(
            id: $avatarId,
            name: 'avatar.avif',
            type: 'image/avif',
            isBeingUploaded: false,
            relatedType: User::ENTITY_TYPE,
            relatedId: $target->getId(),
            targetField: null,
        );

        $acl = $this->createMock(Acl::class);
        $acl->method('checkEntityRead')->with($target)->willReturn(true);
        $acl->method('checkField')->with(User::ENTITY_TYPE, 'avatar')->willReturn(true);
        $acl->expects($this->never())->method('checkEntity');

        $storage = $this->createMock(FileStorageManager::class);
        $storage->expects($this->once())
            ->method('getStream')
            ->with($attachment)
            ->willReturn(Utils::streamFor('avif-avatar-bytes'));

        $entryPoint = $this->createEntryPoint(
            acl: $acl,
            entityManager: $this->createEntityManager(
                usersById: [$target->getId() => $target],
                attachmentsById: [$avatarId => $attachment],
            ),
            fileStorageManager: $storage,
            fileManager: $this->createStrictNoTouchFileManager(),
        );

        $response = $this->createResponse();
        $entryPoint->run($this->createRequest(['id' => $target->getId()]), $response);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('image/avif', $response->getHeader('Content-Type'));
        $this->assertSame('inline;filename="avatar.avif"', $response->getHeader('Content-Disposition'));
        $this->assertCustomImageSecurityHeaders($response);
        $this->assertSame('avif-avatar-bytes', (string) $response->getBody());
    }

    public function testSvgCustomAvatarEnforcesSecFetchDestDispositionVaryAndCspSandbox(): void
    {
        $avatarId = 'att-svg-avatar-1';
        $target = $this->createUser(
            id: 'user-svg-avatar',
            type: User::TYPE_REGULAR,
            name: 'Vector User',
            userName: 'vector.user',
            avatarId: $avatarId,
        );

        $attachment = $this->createAttachment(
            id: $avatarId,
            name: 'avatar.svg',
            type: 'IMAGE/SVG+XML; charset=utf-8',
            relatedType: User::ENTITY_TYPE,
            relatedId: $target->getId(),
            targetField: 'avatar',
        );

        $acl = $this->createMock(Acl::class);
        $acl->method('checkEntityRead')->with($target)->willReturn(true);
        $acl->method('checkField')->with(User::ENTITY_TYPE, 'avatar')->willReturn(true);

        $makeEntryPoint = function () use ($target, $acl, $avatarId, $attachment): Avatar {
            $storage = $this->createMock(FileStorageManager::class);
            $storage->expects($this->once())
                ->method('getStream')
                ->with($attachment)
                ->willReturn(Utils::streamFor('<svg xmlns="http://www.w3.org/2000/svg"/>'));

            return $this->createEntryPoint(
                acl: $acl,
                entityManager: $this->createEntityManager(
                    usersById: [$target->getId() => $target],
                    attachmentsById: [$avatarId => $attachment],
                ),
                fileStorageManager: $storage,
                fileManager: $this->createStrictNoTouchFileManager(),
            );
        };

        // 1. Sec-Fetch-Dest: image -> 200 inline + Vary: Sec-Fetch-Dest + sandbox CSP.
        $img200 = $this->createResponse();
        $makeEntryPoint()->run(
            $this->createRequest(['id' => $target->getId()], ['Sec-Fetch-Dest' => 'image']),
            $img200,
        );

        $this->assertSame(200, $img200->getStatusCode());
        $this->assertSame('image/svg+xml', $img200->getHeader('Content-Type'));
        $this->assertSame('Sec-Fetch-Dest', $img200->getHeader('Vary'));
        $this->assertSame('inline;filename="avatar.svg"', $img200->getHeader('Content-Disposition'));
        $this->assertCustomImageSecurityHeaders($img200);

        // 2. Sec-Fetch-Dest: document -> 200 attachment + Vary: Sec-Fetch-Dest + sandbox CSP.
        $doc200 = $this->createResponse();
        $makeEntryPoint()->run(
            $this->createRequest(['id' => $target->getId()], ['Sec-Fetch-Dest' => 'document']),
            $doc200,
        );

        $this->assertSame(200, $doc200->getStatusCode());
        $this->assertSame('image/svg+xml', $doc200->getHeader('Content-Type'));
        $this->assertSame('Sec-Fetch-Dest', $doc200->getHeader('Vary'));
        $this->assertSame('attachment;filename="avatar.svg"', $doc200->getHeader('Content-Disposition'));
        $this->assertCustomImageSecurityHeaders($doc200);
    }

    public function testInitialsAvatarRendersValidPngWithCustomColorAndPrivateHeaders(): void
    {
        $target = $this->createUser(
            id: 'user-initials-1',
            type: User::TYPE_REGULAR,
            name: 'Alice Color',
            userName: 'alice.color',
            avatarId: null,
            avatarColor: '#ff0000',
        );

        $acl = $this->createMock(Acl::class);
        $acl->method('checkEntityRead')->with($target)->willReturn(true);
        $acl->method('checkField')->with(User::ENTITY_TYPE, 'avatar')->willReturn(true);

        $entryPoint = $this->createEntryPoint(
            acl: $acl,
            entityManager: $this->createEntityManager(
                usersById: [$target->getId() => $target],
                forbidAttachmentRepoAccess: true,
            ),
            fileStorageManager: $this->createStrictNoTouchStorageManager(),
            fileManager: $this->createStrictNoTouchFileManager(),
        );

        $response = $this->createResponse();
        $entryPoint->run($this->createRequest(['id' => $target->getId()]), $response);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('image/png', $response->getHeader('Content-Type'));
        $this->assertPrivateCacheControl($response);
        $this->assertSame(md5('#ff0000' . 'Alice Color'), $response->getHeader('Etag'));

        $body = $this->assertValidPngBody($response);
        $img = imagecreatefromstring($body);
        $this->assertNotFalse($img);

        $rgb = imagecolorat($img, 0, 0);
        $this->assertIsInt($rgb);
        $this->assertSame(255, ($rgb >> 16) & 0xFF);
        $this->assertSame(0, ($rgb >> 8) & 0xFF);
        $this->assertSame(0, $rgb & 0xFF);
    }

    public function testIfNoneMatchReturns304ForInitialsAvatar(): void
    {
        $target = $this->createUser(
            id: 'user-etag-1',
            type: User::TYPE_REGULAR,
            name: 'Etag Tester',
            userName: 'etag.tester',
        );

        $acl = $this->createMock(Acl::class);
        $acl->method('checkEntityRead')->with($target)->willReturn(true);
        $acl->method('checkField')->with(User::ENTITY_TYPE, 'avatar')->willReturn(true);

        $entryPoint = $this->createEntryPoint(
            acl: $acl,
            entityManager: $this->createEntityManager(
                usersById: [$target->getId() => $target],
                forbidAttachmentRepoAccess: true,
            ),
        );

        $firstResponse = $this->createResponse();
        $entryPoint->run($this->createRequest(['id' => $target->getId()]), $firstResponse);

        $etag = $firstResponse->getHeader('Etag');

        $this->assertSame(200, $firstResponse->getStatusCode());
        $this->assertNotNull($etag);
        $this->assertNotSame('blank', $etag);

        // Matching If-None-Match returns 304 with empty body.
        $notModifiedResponse = $this->createResponse();
        $entryPoint->run(
            $this->createRequest(['id' => $target->getId()], ['If-None-Match' => $etag]),
            $notModifiedResponse,
        );

        $this->assertSame(304, $notModifiedResponse->getStatusCode());
        $this->assertSame('', (string) $notModifiedResponse->getBody());

        // Mismatched If-None-Match still renders 200.
        $mismatchedResponse = $this->createResponse();
        $entryPoint->run(
            $this->createRequest(['id' => $target->getId()], ['If-None-Match' => 'different-etag']),
            $mismatchedResponse,
        );

        $this->assertSame(200, $mismatchedResponse->getStatusCode());
        $this->assertSame($etag, $mismatchedResponse->getHeader('Etag'));
    }

    public function testIfNoneMatchReturns304ForCustomAvatarWithoutTouchingStorage(): void
    {
        $avatarId = 'att-etag-img-1';
        $target = $this->createUser(
            id: 'user-etag-img',
            type: User::TYPE_REGULAR,
            avatarId: $avatarId,
        );

        $attachment = $this->createAttachment(
            id: $avatarId,
            name: 'photo.avif',
            type: 'image/avif',
            relatedType: User::ENTITY_TYPE,
            relatedId: $target->getId(),
            targetField: 'avatar',
        );

        $acl = $this->createMock(Acl::class);
        $acl->method('checkEntityRead')->with($target)->willReturn(true);
        $acl->method('checkField')->with(User::ENTITY_TYPE, 'avatar')->willReturn(true);

        $firstStorage = $this->createMock(FileStorageManager::class);
        $firstStorage->expects($this->once())
            ->method('getStream')
            ->with($attachment)
            ->willReturn(Utils::streamFor('avif-bytes'));

        $firstEntryPoint = $this->createEntryPoint(
            acl: $acl,
            entityManager: $this->createEntityManager(
                usersById: [$target->getId() => $target],
                attachmentsById: [$avatarId => $attachment],
            ),
            fileStorageManager: $firstStorage,
        );

        $firstResponse = $this->createResponse();
        $firstEntryPoint->run($this->createRequest(['id' => $target->getId()]), $firstResponse);

        $etag = $firstResponse->getHeader('Etag');

        $this->assertSame(200, $firstResponse->getStatusCode());
        $this->assertSame($avatarId, $etag);

        // Second request with matching If-None-Match returns 304 without reading file storage.
        $secondEntryPoint = $this->createEntryPoint(
            acl: $acl,
            entityManager: $this->createEntityManager(
                usersById: [$target->getId() => $target],
                attachmentsById: [$avatarId => $attachment],
            ),
            fileStorageManager: $this->createStrictNoTouchStorageManager(),
            fileManager: $this->createStrictNoTouchFileManager(),
        );

        $notModifiedResponse = $this->createResponse();
        $secondEntryPoint->run(
            $this->createRequest(['id' => $target->getId()], ['If-None-Match' => $etag]),
            $notModifiedResponse,
        );

        $this->assertSame(304, $notModifiedResponse->getStatusCode());
        $this->assertSame('', (string) $notModifiedResponse->getBody());
    }

    public function testIfNoneMatchBlankReturns304(): void
    {
        $entryPoint = $this->createEntryPoint(
            acl: $this->createMock(Acl::class),
            entityManager: $this->createEntityManager(forbidAttachmentRepoAccess: true),
            fileStorageManager: $this->createStrictNoTouchStorageManager(),
            fileManager: $this->createStrictNoTouchFileManager(),
        );

        $response = $this->createResponse();
        $entryPoint->run(
            $this->createRequest(['id' => 'missing-user'], ['If-None-Match' => 'blank']),
            $response,
        );

        $this->assertSame(304, $response->getStatusCode());
        $this->assertSame('', (string) $response->getBody());
    }
}
