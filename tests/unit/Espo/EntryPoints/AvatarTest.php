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
use Espo\Core\Acl\Table;
use Espo\Core\Api\Request;
use Espo\Core\Api\ResponseWrapper;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\FileStorage\Manager as FileStorageManager;
use Espo\Core\Name\Field;
use Espo\Core\ORM\EntityManager;
use Espo\Core\Utils\Config;
use Espo\Core\Utils\File\Manager as FileManager;
use Espo\Core\Utils\Metadata;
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
        ?string $cryptKey = 'test-crypt-key',
        ?string $passwordSalt = 'test-password-salt',
        bool $thumbImageCacheDisabled = false,
    ): Config {
        $config = $this->createMock(Config::class);

        $config->method('get')->willReturnCallback(
            static function (string $name, mixed $default = null) use (
                $cryptKey,
                $passwordSalt,
                $thumbImageCacheDisabled,
            ): mixed {
                return match ($name) {
                    'cryptKey' => $cryptKey,
                    'passwordSalt' => $passwordSalt,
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
        ?int $expectedAttachmentGetByIdCount = null,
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
            $attachmentGetById = $expectedAttachmentGetByIdCount !== null ?
                $attachmentRepo->expects($this->exactly($expectedAttachmentGetByIdCount))->method('getById') :
                $attachmentRepo->method('getById');
            $attachmentGetById->willReturnCallback(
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
        User $currentUser,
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
            $currentUser,
        );
    }

    private function assertPrivateSecurityHeaders(ResponseWrapper $response): void
    {
        $cacheControl = $response->getHeader('Cache-Control');

        $this->assertNotNull($cacheControl);
        $this->assertStringContainsString('private', $cacheControl);
        $this->assertSame(self::EXPECTED_CACHE_CONTROL, $cacheControl);
        $this->assertSame('nosniff', $response->getHeader('X-Content-Type-Options'));
    }

    private function assertBlankResponse(ResponseWrapper $response): string
    {
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('image/png', $response->getHeader('Content-Type'));
        $this->assertSame('blank', $response->getHeader('Etag'));
        $this->assertNull($response->getHeader('Content-Disposition'));
        $this->assertPrivateSecurityHeaders($response);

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
        $viewer = $this->createUser('viewer-1');
        $acl = $this->createMock(Acl::class);

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->expects($this->never())->method('getRDBRepositoryByClass');

        $entryPoint = $this->createEntryPoint(
            currentUser: $viewer,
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
        $viewer = $this->createUser('viewer-1');
        $acl = $this->createMock(Acl::class);

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->expects($this->never())->method('getRDBRepositoryByClass');

        $entryPoint = $this->createEntryPoint(
            currentUser: $viewer,
            acl: $acl,
            entityManager: $entityManager,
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
                $this->createRequest(['id' => 'target-1', 'size' => $invalidSize]),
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
        $viewer = $this->createUser('viewer-1');
        $acl = $this->createMock(Acl::class);
        $acl->expects($this->never())->method('checkEntityRead');

        $entryPoint = $this->createEntryPoint(
            currentUser: $viewer,
            acl: $acl,
            entityManager: $this->createEntityManager(forbidAttachmentRepoAccess: true),
            fileStorageManager: $this->createStrictNoTouchStorageManager(),
            fileManager: $this->createStrictNoTouchFileManager(),
        );

        $response = $this->createResponse();

        $entryPoint->run($this->createRequest(['id' => 'missing-user']), $response);

        $this->assertBlankResponse($response);
    }

    public function testInternalUserWithoutEntityReadRendersHomomorphicBlank(): void
    {
        $viewer = $this->createUser('viewer-own', User::TYPE_REGULAR);
        $target = $this->createUser(
            id: 'colleague-1',
            type: User::TYPE_REGULAR,
            name: 'Colleague Secret',
            userName: 'colleague.secret',
            avatarId: 'att-colleague-1',
            avatarColor: '#abcdef',
        );

        // Baseline: non-existent user response.
        $missingAcl = $this->createMock(Acl::class);
        $missingEntryPoint = $this->createEntryPoint(
            currentUser: $viewer,
            acl: $missingAcl,
            entityManager: $this->createEntityManager(forbidAttachmentRepoAccess: true),
            fileStorageManager: $this->createStrictNoTouchStorageManager(),
            fileManager: $this->createStrictNoTouchFileManager(),
        );
        $missingResponse = $this->createResponse();
        $missingEntryPoint->run($this->createRequest(['id' => 'does-not-exist']), $missingResponse);
        $missingBody = $this->assertBlankResponse($missingResponse);

        // Existing target denied by User.read=own/team (checkEntityRead === false).
        $deniedAcl = $this->createMock(Acl::class);
        $deniedAcl->expects($this->once())
            ->method('checkEntityRead')
            ->with($target)
            ->willReturn(false);
        $deniedAcl->expects($this->never())->method('getScopeForbiddenAttributeList');
        $deniedAcl->expects($this->never())->method('checkField');

        $deniedEntryPoint = $this->createEntryPoint(
            currentUser: $viewer,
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
        $this->assertSame(
            $missingResponse->getHeader('X-Content-Type-Options'),
            $deniedResponse->getHeader('X-Content-Type-Options')
        );
        $this->assertSame($missingBody, $deniedBody);
    }

    public function testSelfRequestAllowsCustomAvatarWithOpaqueEtagAndPrivateHeaders(): void
    {
        $avatarId = 'att-self-raw-secret-id';

        $self = $this->createUser(
            id: 'user-self-1',
            type: User::TYPE_REGULAR,
            name: 'Alice Self',
            userName: 'alice.self',
            firstName: 'Alice',
            lastName: 'Self',
            avatarId: $avatarId,
        );

        $attachment = $this->createAttachment(
            id: $avatarId,
            name: 'self.png',
            type: 'image/png',
            isBeingUploaded: false,
            relatedType: User::ENTITY_TYPE,
            relatedId: $self->getId(),
            targetField: 'avatar',
        );

        $acl = $this->createMock(Acl::class);
        $acl->expects($this->never())->method('checkEntityRead');
        $acl->expects($this->never())->method('getScopeForbiddenAttributeList');
        $acl->expects($this->never())->method('checkField');
        $acl->expects($this->never())->method('checkEntity');
        $acl->expects($this->once())
            ->method('checkScope')
            ->with(Attachment::ENTITY_TYPE, Table::ACTION_READ)
            ->willReturn(true);

        $rawBytes = self::PNG_SIGNATURE . 'custom-avatar-thumb-bytes';

        $fileManager = $this->createMock(FileManager::class);
        $fileManager->method('isFile')
            ->with("data/upload/thumbs/{$avatarId}_small")
            ->willReturn(true);
        $fileManager->method('getContents')
            ->with("data/upload/thumbs/{$avatarId}_small")
            ->willReturn($rawBytes);

        $entryPoint = $this->createEntryPoint(
            currentUser: $self,
            acl: $acl,
            entityManager: $this->createEntityManager(
                usersById: [$self->getId() => $self],
                attachmentsById: [$avatarId => $attachment],
                expectedUserGetByIdCount: 1,
                expectedAttachmentGetByIdCount: 1,
            ),
            fileManager: $fileManager,
        );

        $response = $this->createResponse();

        $entryPoint->run($this->createRequest(['id' => $self->getId()]), $response);

        $etag = $response->getHeader('Etag');

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('image/png', $response->getHeader('Content-Type'));
        $this->assertSame('inline;filename="small-self.png"', $response->getHeader('Content-Disposition'));
        $this->assertPrivateSecurityHeaders($response);
        $this->assertNotNull($etag);
        $this->assertNotSame('blank', $etag);
        $this->assertMatchesRegularExpression('/^[a-f0-9]{32}$/', $etag);
        $this->assertNotSame($avatarId, $etag);
        $this->assertStringNotContainsString($avatarId, $etag);
        $this->assertSame($rawBytes, (string) $response->getBody());
    }

    public function testSelfRequestAllowsInitialsAvatarWithKeyedEtagAndPrivateHeaders(): void
    {
        $self = $this->createUser(
            id: 'user-self-initials',
            type: User::TYPE_REGULAR,
            name: 'Alice Self',
            userName: 'alice.self',
            firstName: 'Alice',
            lastName: 'Self',
            avatarId: null,
            avatarColor: '#123456',
        );

        $acl = $this->createMock(Acl::class);
        $acl->expects($this->never())->method('checkEntityRead');
        $acl->expects($this->never())->method('getScopeForbiddenAttributeList');
        $acl->expects($this->never())->method('checkField');

        $entryPoint = $this->createEntryPoint(
            currentUser: $self,
            acl: $acl,
            entityManager: $this->createEntityManager(
                usersById: [$self->getId() => $self],
                forbidAttachmentRepoAccess: true,
            ),
            fileStorageManager: $this->createStrictNoTouchStorageManager(),
            fileManager: $this->createStrictNoTouchFileManager(),
        );

        $response = $this->createResponse();

        $entryPoint->run($this->createRequest(['id' => $self->getId()]), $response);

        $etag = $response->getHeader('Etag');

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('image/png', $response->getHeader('Content-Type'));
        $this->assertPrivateSecurityHeaders($response);
        $this->assertNotNull($etag);
        $this->assertNotSame('blank', $etag);
        $this->assertMatchesRegularExpression('/^[a-f0-9]{32}$/', $etag);
        $this->assertNotSame(md5('#123456' . 'Alice Self'), $etag);
        $this->assertNotSame(md5('#123456' . 'alice.self'), $etag);
        $this->assertValidPngBody($response);
    }

    public function testMissingAvatarAttachmentFallsBackToInitialsWithoutTouchingStorage(): void
    {
        $viewer = $this->createUser('viewer-1', User::TYPE_REGULAR);
        $target = $this->createUser(
            id: 'target-missing-att',
            type: User::TYPE_REGULAR,
            name: 'Missing Attachment',
            userName: 'missing.att',
            firstName: 'Missing',
            lastName: 'Attachment',
            avatarId: 'att-nonexistent',
        );

        $acl = $this->createMock(Acl::class);
        $acl->method('checkEntityRead')->with($target)->willReturn(true);
        $acl->method('getScopeForbiddenAttributeList')->with(User::ENTITY_TYPE)->willReturn([]);
        $acl->method('checkField')->willReturn(true);
        $acl->expects($this->never())->method('checkEntity');

        $entryPoint = $this->createEntryPoint(
            currentUser: $viewer,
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

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('image/png', $response->getHeader('Content-Type'));
        $this->assertNull($response->getHeader('Content-Disposition'));
        $this->assertNotSame('blank', $response->getHeader('Etag'));
        $this->assertPrivateSecurityHeaders($response);
        $this->assertValidPngBody($response);
    }

    /**
     * @return array<string, array{bool, ?string, ?string, ?string, ?string, ?string}>
     */
    public static function forgedAvatarAttachmentAttributesProvider(): array
    {
        return [
            'isBeingUploaded true' => [true, User::ENTITY_TYPE, 'target-1', 'avatar', null, null],
            'relatedType is Account' => [false, 'Account', 'target-1', 'avatar', null, null],
            'relatedType is null' => [false, null, 'target-1', 'avatar', null, null],
            'relatedId belongs to other user' => [false, User::ENTITY_TYPE, 'other-user-99', 'avatar', null, null],
            'relatedId is null' => [false, User::ENTITY_TYPE, null, 'avatar', null, null],
            'field is not avatar' => [false, User::ENTITY_TYPE, 'target-1', 'photo', null, null],
            'field is null' => [false, User::ENTITY_TYPE, 'target-1', null, null, null],
            'parentId set' => [false, User::ENTITY_TYPE, 'target-1', 'avatar', 'note-123', null],
            'parentType set' => [false, User::ENTITY_TYPE, 'target-1', 'avatar', null, 'Note'],
            'parentId and parentType set' => [false, User::ENTITY_TYPE, 'target-1', 'avatar', 'note-123', 'Note'],
        ];
    }

    #[DataProvider('forgedAvatarAttachmentAttributesProvider')]
    public function testForgedOrUploadingAvatarAttachmentRejectedWithoutTouchingStorage(
        bool $isBeingUploaded,
        ?string $relatedType,
        ?string $relatedId,
        ?string $targetField,
        ?string $parentId,
        ?string $parentType,
    ): void {
        $viewer = $this->createUser('viewer-1', User::TYPE_REGULAR);
        $target = $this->createUser(
            id: 'target-1',
            type: User::TYPE_REGULAR,
            name: 'Valid Target',
            userName: 'valid.target',
            firstName: 'Valid',
            lastName: 'Target',
            avatarId: 'att-forged-1',
        );

        $forgedAttachment = $this->createAttachment(
            id: 'att-forged-1',
            name: 'secret.png',
            type: 'image/png',
            isBeingUploaded: $isBeingUploaded,
            relatedType: $relatedType,
            relatedId: $relatedId,
            targetField: $targetField,
            parentId: $parentId,
            parentType: $parentType,
        );

        $acl = $this->createMock(Acl::class);
        $acl->method('checkEntityRead')->with($target)->willReturn(true);
        $acl->method('getScopeForbiddenAttributeList')->with(User::ENTITY_TYPE)->willReturn([]);
        $acl->method('checkField')->willReturn(true);
        $acl->expects($this->never())->method('checkEntity');

        $entryPoint = $this->createEntryPoint(
            currentUser: $viewer,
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

        // Falls back to initials avatar; attachment must never be served.
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('image/png', $response->getHeader('Content-Type'));
        $this->assertNull($response->getHeader('Content-Disposition'));
        $this->assertNotSame('blank', $response->getHeader('Etag'));
        $this->assertPrivateSecurityHeaders($response);
        $this->assertValidPngBody($response);
    }

    public function testForgedAvatarAttachmentFallsBackToBlankWhenNameUnreadableWithoutTouchingStorage(): void
    {
        $viewer = $this->createUser('viewer-1', User::TYPE_REGULAR);
        $target = $this->createUser(
            id: 'target-1',
            type: User::TYPE_REGULAR,
            name: 'Hidden Name',
            userName: 'hidden.user',
            avatarId: 'att-forged-2',
        );

        $forgedAttachment = $this->createAttachment(
            id: 'att-forged-2',
            relatedType: 'Account',
            relatedId: 'account-99',
            targetField: 'avatar',
        );

        $acl = $this->createMock(Acl::class);
        $acl->method('checkEntityRead')->with($target)->willReturn(true);
        $acl->method('getScopeForbiddenAttributeList')->with(User::ENTITY_TYPE)->willReturn([]);
        $acl->method('checkField')->willReturnCallback(
            static fn (string $scope, string $field): bool => $field === 'avatar'
        );
        $acl->expects($this->never())->method('checkEntity');

        $entryPoint = $this->createEntryPoint(
            currentUser: $viewer,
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

    /**
     * @return array<string, array{bool, list<string>}>
     */
    public static function avatarFieldDeniedProvider(): array
    {
        return [
            'User.avatar field check returns false' => [false, []],
            'avatarId in forbiddenAttributeList' => [true, ['avatarId']],
            'avatarName in forbiddenAttributeList' => [true, ['avatarName']],
            'avatar in forbiddenAttributeList' => [true, ['avatar']],
        ];
    }

    /**
     * @param list<string> $forbiddenAttributes
     */
    #[DataProvider('avatarFieldDeniedProvider')]
    public function testFieldAclAvatarDeniedSkipsCustomAvatarAndFallsBackToInitials(
        bool $avatarFieldAllowed,
        array $forbiddenAttributes,
    ): void {
        $viewer = $this->createUser('viewer-1', User::TYPE_REGULAR);
        $target = $this->createUser(
            id: 'target-avatar-acl',
            type: User::TYPE_REGULAR,
            name: 'Bob Staff',
            userName: 'bob.staff',
            firstName: 'Bob',
            lastName: 'Staff',
            avatarId: 'att-valid-avatar',
        );

        $acl = $this->createMock(Acl::class);
        $acl->method('checkEntityRead')->with($target)->willReturn(true);
        $acl->method('getScopeForbiddenAttributeList')
            ->with(User::ENTITY_TYPE)
            ->willReturn($forbiddenAttributes);
        $acl->method('checkField')->willReturnCallback(
            static fn (string $scope, string $field): bool => match ($field) {
                'avatar' => $avatarFieldAllowed,
                default => true,
            }
        );
        $acl->expects($this->never())->method('checkEntity');

        $entryPoint = $this->createEntryPoint(
            currentUser: $viewer,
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
        $this->assertNull($response->getHeader('Content-Disposition'));
        $this->assertNotSame('blank', $response->getHeader('Etag'));
        $this->assertPrivateSecurityHeaders($response);
        $this->assertValidPngBody($response);
    }

    public function testFieldAclNameAndUserNameDeniedRendersBlank(): void
    {
        $viewer = $this->createUser('viewer-1', User::TYPE_REGULAR);
        $target = $this->createUser(
            id: 'target-no-name',
            type: User::TYPE_REGULAR,
            name: 'Secret Name',
            userName: 'secret.login',
            firstName: 'Secret',
            lastName: 'Name',
        );

        $acl = $this->createMock(Acl::class);
        $acl->method('checkEntityRead')->with($target)->willReturn(true);
        $acl->method('getScopeForbiddenAttributeList')->with(User::ENTITY_TYPE)->willReturn([]);
        $acl->method('checkField')->willReturnCallback(
            static fn (string $scope, string $field): bool => match ($field) {
                Field::NAME, User::FIELD_USER_NAME => false,
                default => true,
            }
        );

        $entryPoint = $this->createEntryPoint(
            currentUser: $viewer,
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

    public function testFieldAclNameDeniedButUserNameAllowedUsesOnlyUserName(): void
    {
        $viewer = $this->createUser('viewer-1', User::TYPE_REGULAR);

        $targetA = $this->createUser(
            id: 'target-same-id',
            type: User::TYPE_REGULAR,
            name: 'Alice Wonder',
            userName: 'jdoe',
            firstName: 'Alice',
            lastName: 'Wonder',
        );

        $targetB = $this->createUser(
            id: 'target-same-id',
            type: User::TYPE_REGULAR,
            name: 'Zack Zebra',
            userName: 'jdoe',
            firstName: 'Zack',
            lastName: 'Zebra',
        );

        $runWithAcl = function (User $target, bool $nameAllowed) use ($viewer): ResponseWrapper {
            $acl = $this->createMock(Acl::class);
            $acl->method('checkEntityRead')->with($target)->willReturn(true);
            $acl->method('getScopeForbiddenAttributeList')->with(User::ENTITY_TYPE)->willReturn([]);
            $acl->method('checkField')->willReturnCallback(
                static fn (string $scope, string $field): bool => match ($field) {
                    Field::NAME => $nameAllowed,
                    User::FIELD_USER_NAME => true,
                    default => true,
                }
            );

            $entryPoint = $this->createEntryPoint(
                currentUser: $viewer,
                acl: $acl,
                entityManager: $this->createEntityManager(
                    usersById: [$target->getId() => $target],
                    forbidAttachmentRepoAccess: true,
                ),
            );

            $response = $this->createResponse();
            $entryPoint->run($this->createRequest(['id' => $target->getId()]), $response);

            return $response;
        };

        $responseA = $runWithAcl($targetA, false);
        $responseB = $runWithAcl($targetB, false);
        $responseAWithName = $runWithAcl($targetA, true);

        $this->assertSame(200, $responseA->getStatusCode());
        $this->assertNotSame('blank', $responseA->getHeader('Etag'));
        $this->assertPrivateSecurityHeaders($responseA);

        $bodyA = $this->assertValidPngBody($responseA);
        $bodyB = $this->assertValidPngBody($responseB);

        // When User.name=no and User.userName=yes, different person names with same userName yield identical output.
        $this->assertSame($responseA->getHeader('Etag'), $responseB->getHeader('Etag'));
        $this->assertSame($bodyA, $bodyB);

        // Positive control: enabling User.name changes Etag because person name is then used.
        $this->assertNotSame($responseA->getHeader('Etag'), $responseAWithName->getHeader('Etag'));
    }

    public function testFieldAclUserNameDeniedDoesNotLeakUserNameFallbackFromPersonName(): void
    {
        $viewer = $this->createUser('viewer-1', User::TYPE_REGULAR);

        // User has no firstName/lastName/middleName, so getName() returns userName.
        $target = $this->createUser(
            id: 'target-username-only',
            type: User::TYPE_REGULAR,
            name: 'secret.login',
            userName: 'secret.login',
            firstName: null,
            lastName: null,
            middleName: null,
        );

        $acl = $this->createMock(Acl::class);
        $acl->method('checkEntityRead')->with($target)->willReturn(true);
        $acl->method('getScopeForbiddenAttributeList')->with(User::ENTITY_TYPE)->willReturn([]);
        $acl->method('checkField')->willReturnCallback(
            static fn (string $scope, string $field): bool => match ($field) {
                Field::NAME => true,
                User::FIELD_USER_NAME => false,
                default => true,
            }
        );

        $entryPoint = $this->createEntryPoint(
            currentUser: $viewer,
            acl: $acl,
            entityManager: $this->createEntityManager(
                usersById: [$target->getId() => $target],
                forbidAttachmentRepoAccess: true,
            ),
        );

        $response = $this->createResponse();

        $entryPoint->run($this->createRequest(['id' => $target->getId()]), $response);

        $this->assertBlankResponse($response);
    }

    /**
     * @return array<string, array{bool, list<string>}>
     */
    public static function avatarColorDeniedProvider(): array
    {
        return [
            'User.avatarColor field check returns false' => [false, []],
            'avatarColor in forbiddenAttributeList' => [true, ['avatarColor']],
        ];
    }

    /**
     * @param list<string> $forbiddenAttributes
     */
    #[DataProvider('avatarColorDeniedProvider')]
    public function testFieldAclAvatarColorDeniedDoesNotLeakCustomColor(
        bool $avatarColorFieldAllowed,
        array $forbiddenAttributes,
    ): void {
        $viewer = $this->createUser('viewer-1', User::TYPE_REGULAR);

        $targetWithCustomColor = $this->createUser(
            id: 'target-color-1',
            type: User::TYPE_REGULAR,
            name: 'Color User',
            userName: 'color.user',
            firstName: 'Color',
            lastName: 'User',
            avatarColor: '#ff0000',
        );

        $targetWithoutCustomColor = $this->createUser(
            id: 'target-color-1',
            type: User::TYPE_REGULAR,
            name: 'Color User',
            userName: 'color.user',
            firstName: 'Color',
            lastName: 'User',
            avatarColor: null,
        );

        $run = function (User $target, bool $allowField, array $forbidden) use ($viewer): ResponseWrapper {
            $acl = $this->createMock(Acl::class);
            $acl->method('checkEntityRead')->with($target)->willReturn(true);
            $acl->method('getScopeForbiddenAttributeList')->with(User::ENTITY_TYPE)->willReturn($forbidden);
            $acl->method('checkField')->willReturnCallback(
                static fn (string $scope, string $field): bool => match ($field) {
                    'avatarColor' => $allowField,
                    default => true,
                }
            );

            $entryPoint = $this->createEntryPoint(
                currentUser: $viewer,
                acl: $acl,
                entityManager: $this->createEntityManager(
                    usersById: [$target->getId() => $target],
                    forbidAttachmentRepoAccess: true,
                ),
            );

            $response = $this->createResponse();
            $entryPoint->run($this->createRequest(['id' => $target->getId()]), $response);

            return $response;
        };

        $deniedWithColorResponse = $run($targetWithCustomColor, $avatarColorFieldAllowed, $forbiddenAttributes);
        $deniedWithoutColorResponse = $run($targetWithoutCustomColor, $avatarColorFieldAllowed, $forbiddenAttributes);
        $allowedWithColorResponse = $run($targetWithCustomColor, true, []);

        $deniedWithColorBody = $this->assertValidPngBody($deniedWithColorResponse);
        $deniedWithoutColorBody = $this->assertValidPngBody($deniedWithoutColorResponse);
        $allowedWithColorBody = $this->assertValidPngBody($allowedWithColorResponse);

        // Denied avatarColor produces identical Etag and PNG bytes regardless of custom color value.
        $this->assertSame(
            $deniedWithoutColorResponse->getHeader('Etag'),
            $deniedWithColorResponse->getHeader('Etag')
        );
        $this->assertSame($deniedWithoutColorBody, $deniedWithColorBody);

        // Positive control: when avatarColor is allowed, custom #ff0000 color actually changes Etag and pixel color.
        $this->assertNotSame(
            $deniedWithoutColorResponse->getHeader('Etag'),
            $allowedWithColorResponse->getHeader('Etag')
        );

        $img = imagecreatefromstring($allowedWithColorBody);
        $this->assertNotFalse($img);

        $rgb = imagecolorat($img, 0, 0);
        $this->assertIsInt($rgb);
        $this->assertSame(255, ($rgb >> 16) & 0xFF);
        $this->assertSame(0, ($rgb >> 8) & 0xFF);
        $this->assertSame(0, $rgb & 0xFF);
    }

    public function testPortalUserWithoutUserScopeReadRendersBlankForSelfAndSupportAgent(): void
    {
        $portalViewer = $this->createUser(
            id: 'portal-viewer-1',
            type: User::TYPE_PORTAL,
            name: 'Portal Viewer',
            userName: 'portal.viewer',
            portalId: 'portal-1',
        );

        $supportAgent = $this->createUser(
            id: 'agent-1',
            type: User::TYPE_REGULAR,
            isActive: true,
            name: 'Active Agent',
            userName: 'active.agent',
            avatarId: 'att-agent-1',
        );

        foreach ([$portalViewer, $supportAgent] as $target) {
            $acl = $this->createMock(Acl::class);
            $acl->expects($this->once())
                ->method('checkScope')
                ->with(User::ENTITY_TYPE, Table::ACTION_READ)
                ->willReturn(false);
            $acl->expects($this->never())->method('checkEntityRead');

            $entryPoint = $this->createEntryPoint(
                currentUser: $portalViewer,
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
    }

    /**
     * @return array<string, array{string, bool}>
     */
    public static function portalDisallowedTargetProvider(): array
    {
        return [
            'other portal user' => [User::TYPE_PORTAL, true],
            'inactive regular user' => [User::TYPE_REGULAR, false],
            'inactive admin user' => [User::TYPE_ADMIN, false],
            'system user' => [User::TYPE_SYSTEM, true],
            'api user' => [User::TYPE_API, true],
            'super-admin user' => [User::TYPE_SUPER_ADMIN, true],
        ];
    }

    #[DataProvider('portalDisallowedTargetProvider')]
    public function testPortalUserDisallowedTargetsRenderHomomorphicBlank(
        string $targetType,
        bool $targetIsActive,
    ): void {
        $portalViewer = $this->createUser(
            id: 'portal-viewer-1',
            type: User::TYPE_PORTAL,
            name: 'Portal Viewer',
            userName: 'portal.viewer',
            portalId: 'portal-1',
        );

        $target = $this->createUser(
            id: 'disallowed-target',
            type: $targetType,
            isActive: $targetIsActive,
            name: 'Disallowed Target',
            userName: 'disallowed.target',
            avatarId: 'att-disallowed',
        );

        // Baseline: non-existent user response for the same portal viewer.
        $missingAcl = $this->createMock(Acl::class);
        $missingEntryPoint = $this->createEntryPoint(
            currentUser: $portalViewer,
            acl: $missingAcl,
            entityManager: $this->createEntityManager(forbidAttachmentRepoAccess: true),
            fileStorageManager: $this->createStrictNoTouchStorageManager(),
            fileManager: $this->createStrictNoTouchFileManager(),
        );
        $missingResponse = $this->createResponse();
        $missingEntryPoint->run($this->createRequest(['id' => 'missing-id']), $missingResponse);
        $missingBody = $this->assertBlankResponse($missingResponse);

        // Disallowed target user response.
        $acl = $this->createMock(Acl::class);
        $acl->expects($this->once())
            ->method('checkScope')
            ->with(User::ENTITY_TYPE, Table::ACTION_READ)
            ->willReturn(true);
        $acl->expects($this->never())->method('getScopeForbiddenAttributeList');
        $acl->expects($this->never())->method('checkField');

        $entryPoint = $this->createEntryPoint(
            currentUser: $portalViewer,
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
        $body = $this->assertBlankResponse($response);

        // Strictly homomorphic with non-existent user.
        $this->assertSame($missingResponse->getStatusCode(), $response->getStatusCode());
        $this->assertSame($missingResponse->getHeader('Content-Type'), $response->getHeader('Content-Type'));
        $this->assertSame($missingResponse->getHeader('Etag'), $response->getHeader('Etag'));
        $this->assertSame($missingResponse->getHeader('Cache-Control'), $response->getHeader('Cache-Control'));
        $this->assertSame(
            $missingResponse->getHeader('X-Content-Type-Options'),
            $response->getHeader('X-Content-Type-Options')
        );
        $this->assertSame($missingBody, $body);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function activeSupportAgentTypeProvider(): array
    {
        return [
            'active regular support agent' => [User::TYPE_REGULAR],
            'active admin support agent' => [User::TYPE_ADMIN],
        ];
    }

    #[DataProvider('activeSupportAgentTypeProvider')]
    public function testPortalUserActiveSupportAgentRespectsNameFieldAcl(string $agentType): void
    {
        $portalViewer = $this->createUser(
            id: 'portal-viewer-1',
            type: User::TYPE_PORTAL,
            name: 'Portal Viewer',
            userName: 'portal.viewer',
            portalId: 'portal-1',
        );

        $agent = $this->createUser(
            id: 'support-agent-' . $agentType,
            type: $agentType,
            isActive: true,
            name: 'Support Agent',
            userName: 'support.agent',
            firstName: 'Support',
            lastName: 'Agent',
            avatarId: null,
        );

        // User.name=yes -> initials avatar allowed.
        $allowedAcl = $this->createMock(Acl::class);
        $allowedAcl->method('checkScope')
            ->with(User::ENTITY_TYPE, Table::ACTION_READ)
            ->willReturn(true);
        $allowedAcl->method('getScopeForbiddenAttributeList')->with(User::ENTITY_TYPE)->willReturn([]);
        $allowedAcl->method('checkField')->willReturn(true);

        $allowedEntryPoint = $this->createEntryPoint(
            currentUser: $portalViewer,
            acl: $allowedAcl,
            entityManager: $this->createEntityManager(
                usersById: [$agent->getId() => $agent],
                forbidAttachmentRepoAccess: true,
            ),
        );

        $allowedResponse = $this->createResponse();
        $allowedEntryPoint->run($this->createRequest(['id' => $agent->getId()]), $allowedResponse);

        $this->assertSame(200, $allowedResponse->getStatusCode());
        $this->assertSame('image/png', $allowedResponse->getHeader('Content-Type'));
        $this->assertNotSame('blank', $allowedResponse->getHeader('Etag'));
        $this->assertPrivateSecurityHeaders($allowedResponse);
        $this->assertValidPngBody($allowedResponse);

        // User.name=no (even if User.userName=yes) -> portal must render blank without leaking userName.
        $deniedAcl = $this->createMock(Acl::class);
        $deniedAcl->method('checkScope')
            ->with(User::ENTITY_TYPE, Table::ACTION_READ)
            ->willReturn(true);
        $deniedAcl->method('getScopeForbiddenAttributeList')->with(User::ENTITY_TYPE)->willReturn([]);
        $deniedAcl->method('checkField')->willReturnCallback(
            static fn (string $scope, string $field): bool => match ($field) {
                Field::NAME => false,
                User::FIELD_USER_NAME => true,
                default => true,
            }
        );

        $deniedEntryPoint = $this->createEntryPoint(
            currentUser: $portalViewer,
            acl: $deniedAcl,
            entityManager: $this->createEntityManager(
                usersById: [$agent->getId() => $agent],
                forbidAttachmentRepoAccess: true,
            ),
        );

        $deniedResponse = $this->createResponse();
        $deniedEntryPoint->run($this->createRequest(['id' => $agent->getId()]), $deniedResponse);

        $this->assertBlankResponse($deniedResponse);
    }

    #[DataProvider('activeSupportAgentTypeProvider')]
    public function testPortalUserActiveSupportAgentAvatarChecksAttachmentScopeRead(string $agentType): void
    {
        $portalViewer = $this->createUser(
            id: 'portal-viewer-1',
            type: User::TYPE_PORTAL,
            name: 'Portal Viewer',
            userName: 'portal.viewer',
            portalId: 'portal-1',
        );

        $avatarId = 'att-agent-' . $agentType;

        $agent = $this->createUser(
            id: 'support-agent-' . $agentType,
            type: $agentType,
            isActive: true,
            name: 'Support Agent',
            userName: 'support.agent',
            firstName: 'Support',
            lastName: 'Agent',
            avatarId: $avatarId,
        );

        $attachment = $this->createAttachment(
            id: $avatarId,
            name: 'agent.avif',
            type: 'image/avif',
            isBeingUploaded: false,
            relatedType: User::ENTITY_TYPE,
            relatedId: $agent->getId(),
            targetField: 'avatar',
        );

        // Case 1: Attachment scope read allowed -> serves avatar image via disableAccessCheck without checkEntity.
        $aclAllowed = $this->createMock(Acl::class);
        $aclAllowed->method('checkScope')->willReturnCallback(
            static fn (string $scope, ?string $action = null): bool =>
                ($scope === User::ENTITY_TYPE || $scope === Attachment::ENTITY_TYPE) &&
                $action === Table::ACTION_READ
        );
        $aclAllowed->method('getScopeForbiddenAttributeList')->with(User::ENTITY_TYPE)->willReturn([]);
        $aclAllowed->method('checkField')->willReturn(true);
        $aclAllowed->expects($this->never())->method('checkEntity');

        $fileStorageManager = $this->createMock(FileStorageManager::class);
        $fileStorageManager->expects($this->once())
            ->method('getStream')
            ->with($attachment)
            ->willReturn(Utils::streamFor('avif-avatar-bytes'));

        $allowedEntryPoint = $this->createEntryPoint(
            currentUser: $portalViewer,
            acl: $aclAllowed,
            entityManager: $this->createEntityManager(
                usersById: [$agent->getId() => $agent],
                attachmentsById: [$avatarId => $attachment],
                expectedUserGetByIdCount: 1,
                expectedAttachmentGetByIdCount: 1,
            ),
            fileStorageManager: $fileStorageManager,
        );

        $allowedResponse = $this->createResponse();
        $allowedEntryPoint->run($this->createRequest(['id' => $agent->getId()]), $allowedResponse);

        $etag = $allowedResponse->getHeader('Etag');

        $this->assertSame(200, $allowedResponse->getStatusCode());
        $this->assertSame('image/avif', $allowedResponse->getHeader('Content-Type'));
        $this->assertSame('inline;filename="agent.avif"', $allowedResponse->getHeader('Content-Disposition'));
        $this->assertPrivateSecurityHeaders($allowedResponse);
        $this->assertNotNull($etag);
        $this->assertNotSame('blank', $etag);
        $this->assertStringNotContainsString($avatarId, $etag);
        $this->assertSame('avif-avatar-bytes', (string) $allowedResponse->getBody());

        // Case 2: Attachment scope read denied -> never touches storage, falls back to initials avatar.
        $aclDeniedAttachment = $this->createMock(Acl::class);
        $aclDeniedAttachment->method('checkScope')->willReturnCallback(
            static fn (string $scope, ?string $action = null): bool =>
                $scope === User::ENTITY_TYPE && $action === Table::ACTION_READ
        );
        $aclDeniedAttachment->method('getScopeForbiddenAttributeList')->with(User::ENTITY_TYPE)->willReturn([]);
        $aclDeniedAttachment->method('checkField')->willReturn(true);
        $aclDeniedAttachment->expects($this->never())->method('checkEntity');

        $deniedAttachmentEntryPoint = $this->createEntryPoint(
            currentUser: $portalViewer,
            acl: $aclDeniedAttachment,
            entityManager: $this->createEntityManager(
                usersById: [$agent->getId() => $agent],
                attachmentsById: [$avatarId => $attachment],
            ),
            fileStorageManager: $this->createStrictNoTouchStorageManager(),
            fileManager: $this->createStrictNoTouchFileManager(),
        );

        $fallbackResponse = $this->createResponse();
        $deniedAttachmentEntryPoint->run($this->createRequest(['id' => $agent->getId()]), $fallbackResponse);

        $this->assertSame(200, $fallbackResponse->getStatusCode());
        $this->assertSame('image/png', $fallbackResponse->getHeader('Content-Type'));
        $this->assertNull($fallbackResponse->getHeader('Content-Disposition'));
        $this->assertNotSame('blank', $fallbackResponse->getHeader('Etag'));
        $this->assertPrivateSecurityHeaders($fallbackResponse);
        $this->assertValidPngBody($fallbackResponse);
    }

    public function testIfNoneMatchReturns304ForInitialsAvatar(): void
    {
        $self = $this->createUser(
            id: 'user-etag-1',
            type: User::TYPE_REGULAR,
            name: 'Etag Tester',
            userName: 'etag.tester',
            firstName: 'Etag',
            lastName: 'Tester',
        );

        $acl = $this->createMock(Acl::class);
        $entityManager = $this->createEntityManager(
            usersById: [$self->getId() => $self],
            forbidAttachmentRepoAccess: true,
        );

        $entryPoint = $this->createEntryPoint(
            currentUser: $self,
            acl: $acl,
            entityManager: $entityManager,
        );

        $firstResponse = $this->createResponse();
        $entryPoint->run($this->createRequest(['id' => $self->getId()]), $firstResponse);

        $etag = $firstResponse->getHeader('Etag');

        $this->assertSame(200, $firstResponse->getStatusCode());
        $this->assertNotNull($etag);
        $this->assertNotSame('blank', $etag);

        // Matching If-None-Match returns 304 with empty body.
        $notModifiedResponse = $this->createResponse();
        $entryPoint->run(
            $this->createRequest(['id' => $self->getId()], ['If-None-Match' => $etag]),
            $notModifiedResponse,
        );

        $this->assertSame(304, $notModifiedResponse->getStatusCode());
        $this->assertSame('', (string) $notModifiedResponse->getBody());
        $this->assertSame($etag, $notModifiedResponse->getHeader('Etag'));
        $this->assertSame('private, max-age=600, stale-while-revalidate=864000', $notModifiedResponse->getHeader('Cache-Control'));
        $this->assertNull($notModifiedResponse->getHeader('Vary'));

        // Mismatched If-None-Match still renders 200.
        $mismatchedResponse = $this->createResponse();
        $entryPoint->run(
            $this->createRequest(['id' => $self->getId()], ['If-None-Match' => 'different-etag']),
            $mismatchedResponse,
        );

        $this->assertSame(200, $mismatchedResponse->getStatusCode());
        $this->assertSame($etag, $mismatchedResponse->getHeader('Etag'));
    }

    public function testIfNoneMatchReturns304ForCustomAvatarWithoutTouchingStorage(): void
    {
        $avatarId = 'att-etag-img-1';
        $self = $this->createUser(
            id: 'user-etag-img',
            type: User::TYPE_REGULAR,
            name: 'Image Etag',
            userName: 'image.etag',
            avatarId: $avatarId,
        );

        $attachment = $this->createAttachment(
            id: $avatarId,
            name: 'photo.avif',
            type: 'image/avif',
            relatedType: User::ENTITY_TYPE,
            relatedId: $self->getId(),
            targetField: 'avatar',
        );

        $acl = $this->createMock(Acl::class);
        $acl->expects($this->never())->method('checkEntity');
        $acl->method('checkScope')
            ->with(Attachment::ENTITY_TYPE, Table::ACTION_READ)
            ->willReturn(true);

        $firstStorage = $this->createMock(FileStorageManager::class);
        $firstStorage->expects($this->once())
            ->method('getStream')
            ->with($attachment)
            ->willReturn(Utils::streamFor('avif-bytes'));

        $firstEntryPoint = $this->createEntryPoint(
            currentUser: $self,
            acl: $acl,
            entityManager: $this->createEntityManager(
                usersById: [$self->getId() => $self],
                attachmentsById: [$avatarId => $attachment],
                expectedUserGetByIdCount: 1,
                expectedAttachmentGetByIdCount: 1,
            ),
            fileStorageManager: $firstStorage,
        );

        $firstResponse = $this->createResponse();
        $firstEntryPoint->run($this->createRequest(['id' => $self->getId()]), $firstResponse);

        $etag = $firstResponse->getHeader('Etag');

        $this->assertSame(200, $firstResponse->getStatusCode());
        $this->assertNotNull($etag);

        // Second request with matching If-None-Match must return 304 without reading file storage.
        $secondEntryPoint = $this->createEntryPoint(
            currentUser: $self,
            acl: $acl,
            entityManager: $this->createEntityManager(
                usersById: [$self->getId() => $self],
                attachmentsById: [$avatarId => $attachment],
            ),
            fileStorageManager: $this->createStrictNoTouchStorageManager(),
            fileManager: $this->createStrictNoTouchFileManager(),
        );

        $notModifiedResponse = $this->createResponse();
        $secondEntryPoint->run(
            $this->createRequest(['id' => $self->getId()], ['If-None-Match' => $etag]),
            $notModifiedResponse,
        );

        $this->assertSame(304, $notModifiedResponse->getStatusCode());
        $this->assertSame('', (string) $notModifiedResponse->getBody());
        $this->assertSame($etag, $notModifiedResponse->getHeader('Etag'));
        $this->assertSame('private, max-age=600, stale-while-revalidate=864000', $notModifiedResponse->getHeader('Cache-Control'));
        $this->assertNull($notModifiedResponse->getHeader('Vary'));
    }

    public function testIfNoneMatchBlankReturns304(): void
    {
        $viewer = $this->createUser('viewer-1');
        $acl = $this->createMock(Acl::class);

        $entryPoint = $this->createEntryPoint(
            currentUser: $viewer,
            acl: $acl,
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
        $this->assertSame('blank', $response->getHeader('Etag'));
        $this->assertSame('private, max-age=600, stale-while-revalidate=864000', $response->getHeader('Cache-Control'));
        $this->assertNull($response->getHeader('Vary'));
    }

    public function testFieldAclUserNameDeniedDoesNotLeakUserNameViaNonLatinFallback(): void
    {
        $viewer = $this->createUser('viewer-1', User::TYPE_REGULAR);

        $targetA = $this->createUser(
            id: 'target-cjk-same-id',
            type: User::TYPE_REGULAR,
            name: '张三',
            userName: 'secret.alpha',
            firstName: '三',
            lastName: '张',
        );

        $targetB = $this->createUser(
            id: 'target-cjk-same-id',
            type: User::TYPE_REGULAR,
            name: '张三',
            userName: 'secret.beta',
            firstName: '三',
            lastName: '张',
        );

        $run = function (User $target) use ($viewer): ResponseWrapper {
            $acl = $this->createMock(Acl::class);
            $acl->method('checkEntityRead')->with($target)->willReturn(true);
            $acl->method('getScopeForbiddenAttributeList')->with(User::ENTITY_TYPE)->willReturn([]);
            $acl->method('checkField')->willReturnCallback(
                static fn (string $scope, string $field): bool => match ($field) {
                    Field::NAME => true,
                    User::FIELD_USER_NAME => false,
                    default => true,
                }
            );

            $entryPoint = $this->createEntryPoint(
                currentUser: $viewer,
                acl: $acl,
                entityManager: $this->createEntityManager(
                    usersById: [$target->getId() => $target],
                    forbidAttachmentRepoAccess: true,
                ),
            );

            $response = $this->createResponse();
            $entryPoint->run($this->createRequest(['id' => $target->getId()]), $response);

            return $response;
        };

        $responseA = $run($targetA);
        $responseB = $run($targetB);

        $this->assertSame(200, $responseA->getStatusCode());
        $this->assertNotSame('blank', $responseA->getHeader('Etag'));
        $this->assertPrivateSecurityHeaders($responseA);
        $this->assertSame($responseA->getHeader('Etag'), $responseB->getHeader('Etag'));
        $this->assertSame($this->assertValidPngBody($responseA), $this->assertValidPngBody($responseB));
    }

    public function testInternalAttachmentAclDeniedFallsBackToInitialsAndEtagIsViewerScoped(): void
    {
        $viewerA = $this->createUser('viewer-a', User::TYPE_REGULAR);
        $viewerB = $this->createUser('viewer-b', User::TYPE_REGULAR);

        $target = $this->createUser(
            id: 'target-shared',
            type: User::TYPE_REGULAR,
            name: 'Shared Target',
            userName: 'shared.target',
            firstName: 'Shared',
            lastName: 'Target',
            avatarId: 'att-restricted-1',
        );

        $attachment = $this->createAttachment(
            id: 'att-restricted-1',
            relatedType: User::ENTITY_TYPE,
            relatedId: $target->getId(),
            targetField: 'avatar',
        );

        $run = function (User $viewer) use ($target, $attachment): ResponseWrapper {
            $acl = $this->createMock(Acl::class);
            $acl->method('checkEntityRead')->with($target)->willReturn(true);
            $acl->method('getScopeForbiddenAttributeList')->with(User::ENTITY_TYPE)->willReturn([]);
            $acl->method('checkField')->willReturn(true);
            $acl->expects($this->once())->method('checkEntity')->with($attachment)->willReturn(false);

            $entryPoint = $this->createEntryPoint(
                currentUser: $viewer,
                acl: $acl,
                entityManager: $this->createEntityManager(
                    usersById: [$target->getId() => $target],
                    attachmentsById: [$attachment->getId() => $attachment],
                ),
                fileStorageManager: $this->createStrictNoTouchStorageManager(),
                fileManager: $this->createStrictNoTouchFileManager(),
            );

            $response = $this->createResponse();
            $entryPoint->run($this->createRequest(['id' => $target->getId()]), $response);

            return $response;
        };

        $responseA = $run($viewerA);
        $responseB = $run($viewerB);

        $this->assertSame(200, $responseA->getStatusCode());
        $this->assertNull($responseA->getHeader('Content-Disposition'));
        $this->assertNotSame('blank', $responseA->getHeader('Etag'));
        $this->assertPrivateSecurityHeaders($responseA);
        $this->assertValidPngBody($responseA);

        $this->assertSame(200, $responseB->getStatusCode());
        $this->assertNotSame('blank', $responseB->getHeader('Etag'));
        $this->assertNotSame($responseA->getHeader('Etag'), $responseB->getHeader('Etag'));
    }

    public function testSvgCustomAvatarSeparatesEtagsAcrossSecFetchDestAndSendsVaryOn200And304(): void
    {
        $avatarId = 'att-svg-avatar-1';
        $self = $this->createUser(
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
            relatedId: $self->getId(),
            targetField: 'avatar',
        );

        $acl = $this->createMock(Acl::class);
        $acl->expects($this->never())->method('checkEntity');
        $acl->method('checkScope')
            ->with(Attachment::ENTITY_TYPE, Table::ACTION_READ)
            ->willReturn(true);

        $makeEntryPoint = function (bool $expectStreamRead) use ($self, $acl, $avatarId, $attachment): \Espo\EntryPoints\Avatar {
            if ($expectStreamRead) {
                $storage = $this->createMock(FileStorageManager::class);
                $storage->expects($this->once())
                    ->method('getStream')
                    ->with($attachment)
                    ->willReturn(Utils::streamFor('<svg xmlns="http://www.w3.org/2000/svg"/>'));
            } else {
                $storage = $this->createStrictNoTouchStorageManager();
            }

            return $this->createEntryPoint(
                currentUser: $self,
                acl: $acl,
                entityManager: $this->createEntityManager(
                    usersById: [$self->getId() => $self],
                    attachmentsById: [$avatarId => $attachment],
                ),
                fileStorageManager: $storage,
                fileManager: $this->createStrictNoTouchFileManager(),
            );
        };

        // 1. Sec-Fetch-Dest: image -> 200 inline + Vary: Sec-Fetch-Dest.
        $img200 = $this->createResponse();
        $makeEntryPoint(true)->run(
            $this->createRequest(['id' => $self->getId()], ['Sec-Fetch-Dest' => 'image']),
            $img200,
        );

        $imgEtag = $img200->getHeader('Etag');
        $this->assertSame(200, $img200->getStatusCode());
        $this->assertNotNull($imgEtag);
        $this->assertSame('Sec-Fetch-Dest', $img200->getHeader('Vary'));
        $this->assertSame('inline;filename="avatar.svg"', $img200->getHeader('Content-Disposition'));

        // 2. Same Sec-Fetch-Dest: image with matching ETag -> 304 with Cache-Control, Etag, Vary.
        $img304 = $this->createResponse();
        $makeEntryPoint(false)->run(
            $this->createRequest(['id' => $self->getId()], ['Sec-Fetch-Dest' => 'image', 'If-None-Match' => $imgEtag]),
            $img304,
        );

        $this->assertSame(304, $img304->getStatusCode());
        $this->assertSame($imgEtag, $img304->getHeader('Etag'));
        $this->assertSame('private, max-age=600, stale-while-revalidate=864000', $img304->getHeader('Cache-Control'));
        $this->assertSame('Sec-Fetch-Dest', $img304->getHeader('Vary'));

        // 3. Cross-destination request (Sec-Fetch-Dest: document) with image ETag MUST NOT return 304!
        $doc200 = $this->createResponse();
        $makeEntryPoint(true)->run(
            $this->createRequest(['id' => $self->getId()], ['Sec-Fetch-Dest' => 'document', 'If-None-Match' => $imgEtag]),
            $doc200,
        );

        $docEtag = $doc200->getHeader('Etag');
        $this->assertSame(200, $doc200->getStatusCode());
        $this->assertNotNull($docEtag);
        $this->assertNotSame($imgEtag, $docEtag);
        $this->assertSame('Sec-Fetch-Dest', $doc200->getHeader('Vary'));
        $this->assertSame('attachment;filename="avatar.svg"', $doc200->getHeader('Content-Disposition'));

        // 4. Matching document ETag on Sec-Fetch-Dest: document -> 304 with Vary: Sec-Fetch-Dest.
        $doc304 = $this->createResponse();
        $makeEntryPoint(false)->run(
            $this->createRequest(['id' => $self->getId()], ['Sec-Fetch-Dest' => 'document', 'If-None-Match' => $docEtag]),
            $doc304,
        );

        $this->assertSame(304, $doc304->getStatusCode());
        $this->assertSame($docEtag, $doc304->getHeader('Etag'));
        $this->assertSame('Sec-Fetch-Dest', $doc304->getHeader('Vary'));
    }

    public function testDisallowedOrControlCharMimeTypeAvatarFallsBackToInitialsBeforeEtagMatch(): void
    {
        $self = $this->createUser(
            id: 'user-bad-mime',
            type: User::TYPE_REGULAR,
            name: 'Mime Fallback',
            userName: 'mime.fallback',
            firstName: 'Mime',
            lastName: 'Fallback',
            avatarId: 'att-bad-mime',
        );

        $validAttachment = $this->createAttachment(
            id: 'att-bad-mime',
            name: 'avatar.avif',
            type: 'image/avif',
            relatedType: User::ENTITY_TYPE,
            relatedId: $self->getId(),
            targetField: 'avatar',
        );

        $acl = $this->createMock(Acl::class);
        $acl->expects($this->never())->method('checkEntity');
        $acl->method('checkScope')
            ->with(Attachment::ENTITY_TYPE, Table::ACTION_READ)
            ->willReturn(true);

        $storage = $this->createMock(FileStorageManager::class);
        $storage->method('getStream')->willReturn(Utils::streamFor('png-bytes'));

        $validEntryPoint = $this->createEntryPoint(
            currentUser: $self,
            acl: $acl,
            entityManager: $this->createEntityManager(
                usersById: [$self->getId() => $self],
                attachmentsById: ['att-bad-mime' => $validAttachment],
            ),
            fileStorageManager: $storage,
        );

        $initialResponse = $this->createResponse();
        $validEntryPoint->run($this->createRequest(['id' => $self->getId()]), $initialResponse);
        $staleImageEtag = (string) $initialResponse->getHeader('Etag');

        foreach (['text/html', "image/png; a=\r\nX-Evil: 1"] as $badType) {
            $badAttachment = $this->createAttachment(
                id: 'att-bad-mime',
                name: 'avatar.png',
                type: $badType,
                relatedType: User::ENTITY_TYPE,
                relatedId: $self->getId(),
                targetField: 'avatar',
            );

            $badEntryPoint = $this->createEntryPoint(
                currentUser: $self,
                acl: $acl,
                entityManager: $this->createEntityManager(
                    usersById: [$self->getId() => $self],
                    attachmentsById: ['att-bad-mime' => $badAttachment],
                ),
                fileStorageManager: $this->createStrictNoTouchStorageManager(),
                fileManager: $this->createStrictNoTouchFileManager(),
            );

            $response = $this->createResponse();
            $badEntryPoint->run(
                $this->createRequest(['id' => $self->getId()], ['If-None-Match' => $staleImageEtag]),
                $response,
            );

            $this->assertSame(200, $response->getStatusCode(), "Disallowed MIME '$badType' must not 304 or 403.");
            $this->assertSame('image/png', $response->getHeader('Content-Type'));
            $this->assertNull($response->getHeader('Content-Disposition'));
            $this->assertNotSame($staleImageEtag, $response->getHeader('Etag'));
            $this->assertValidPngBody($response);
        }
    }

    public function testPortalViewerDoesNotLeakSupportAgentUserNameWhenNamePartsMissing(): void
    {
        $portalViewer = $this->createUser('portal-viewer-1', User::TYPE_PORTAL, portalId: 'portal-1');
        $agentNoNameParts = $this->createUser(
            id: 'agent-no-name-parts',
            type: User::TYPE_REGULAR,
            name: 'secret.staff.login',
            userName: 'secret.staff.login',
            firstName: null,
            lastName: null,
        );

        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')->with(User::ENTITY_TYPE, Table::ACTION_READ)->willReturn(true);
        $acl->method('getScopeForbiddenAttributeList')->with(User::ENTITY_TYPE)->willReturn([]);
        // Default aclPortal.json allows both name and userName; Avatar must still NOT leak userName to portal.
        $acl->method('checkField')->willReturn(true);

        $entryPoint = $this->createEntryPoint(
            currentUser: $portalViewer,
            acl: $acl,
            entityManager: $this->createEntityManager(
                usersById: [$agentNoNameParts->getId() => $agentNoNameParts],
                forbidAttachmentRepoAccess: true,
            ),
            fileStorageManager: $this->createStrictNoTouchStorageManager(),
            fileManager: $this->createStrictNoTouchFileManager(),
        );

        $response = $this->createResponse();
        $entryPoint->run($this->createRequest(['id' => $agentNoNameParts->getId()]), $response);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('blank', $response->getHeader('Etag'));
    }

    public function testSelfCustomAvatarServedWhenUserScopeOrAvatarFieldRestricted(): void
    {
        $avatarId = 'att-self-restricted-1';

        $self = $this->createUser(
            id: 'user-self-restricted',
            type: User::TYPE_REGULAR,
            name: 'Restricted Self',
            userName: 'restricted.self',
            firstName: 'Restricted',
            lastName: 'Self',
            avatarId: $avatarId,
        );

        $attachment = $this->createAttachment(
            id: $avatarId,
            name: 'self-restricted.avif',
            type: 'image/avif',
            isBeingUploaded: false,
            relatedType: User::ENTITY_TYPE,
            relatedId: $self->getId(),
            targetField: 'avatar',
        );

        $acl = $this->createMock(Acl::class);
        $acl->expects($this->never())->method('checkEntityRead');
        $acl->expects($this->never())->method('getScopeForbiddenAttributeList');
        $acl->expects($this->never())->method('checkField');
        // Simulate Attachment\AccessChecker returning false because User scope or User.avatar is restricted.
        $acl->method('checkEntity')->with($attachment)->willReturn(false);
        $acl->expects($this->once())
            ->method('checkScope')
            ->with(Attachment::ENTITY_TYPE, Table::ACTION_READ)
            ->willReturn(true);

        $fileStorageManager = $this->createMock(FileStorageManager::class);
        $fileStorageManager->expects($this->once())
            ->method('getStream')
            ->with($attachment)
            ->willReturn(Utils::streamFor('self-restricted-avif-bytes'));

        $entryPoint = $this->createEntryPoint(
            currentUser: $self,
            acl: $acl,
            entityManager: $this->createEntityManager(
                usersById: [$self->getId() => $self],
                attachmentsById: [$avatarId => $attachment],
                expectedUserGetByIdCount: 1,
                expectedAttachmentGetByIdCount: 1,
            ),
            fileStorageManager: $fileStorageManager,
            fileManager: $this->createStrictNoTouchFileManager(),
        );

        $response = $this->createResponse();
        $entryPoint->run($this->createRequest(['id' => $self->getId()]), $response);

        $etag = $response->getHeader('Etag');

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('image/avif', $response->getHeader('Content-Type'));
        $this->assertSame('inline;filename="self-restricted.avif"', $response->getHeader('Content-Disposition'));
        $this->assertPrivateSecurityHeaders($response);
        $this->assertNotNull($etag);
        $this->assertNotSame('blank', $etag);
        $this->assertMatchesRegularExpression('/^[a-f0-9]{32}$/', $etag);
        $this->assertStringNotContainsString($avatarId, $etag);
        $this->assertSame('self-restricted-avif-bytes', (string) $response->getBody());
    }

    public function testSelfCustomAvatarFallsBackToInitialsWhenAttachmentScopeReadDenied(): void
    {
        $avatarId = 'att-self-no-att-scope';

        $self = $this->createUser(
            id: 'user-self-no-att-scope',
            type: User::TYPE_REGULAR,
            name: 'No Attachment Scope',
            userName: 'no.att.scope',
            firstName: 'No',
            lastName: 'Scope',
            avatarId: $avatarId,
        );

        $attachment = $this->createAttachment(
            id: $avatarId,
            name: 'self.avif',
            type: 'image/avif',
            isBeingUploaded: false,
            relatedType: User::ENTITY_TYPE,
            relatedId: $self->getId(),
            targetField: 'avatar',
        );

        $acl = $this->createMock(Acl::class);
        $acl->expects($this->never())->method('checkEntity');
        $acl->expects($this->once())
            ->method('checkScope')
            ->with(Attachment::ENTITY_TYPE, Table::ACTION_READ)
            ->willReturn(false);

        $entryPoint = $this->createEntryPoint(
            currentUser: $self,
            acl: $acl,
            entityManager: $this->createEntityManager(
                usersById: [$self->getId() => $self],
                attachmentsById: [$avatarId => $attachment],
                expectedUserGetByIdCount: 1,
                expectedAttachmentGetByIdCount: 1,
            ),
            fileStorageManager: $this->createStrictNoTouchStorageManager(),
            fileManager: $this->createStrictNoTouchFileManager(),
        );

        $response = $this->createResponse();
        $entryPoint->run($this->createRequest(['id' => $self->getId()]), $response);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('image/png', $response->getHeader('Content-Type'));
        $this->assertNull($response->getHeader('Content-Disposition'));
        $this->assertNotSame('blank', $response->getHeader('Etag'));
        $this->assertPrivateSecurityHeaders($response);
        $this->assertValidPngBody($response);
    }

    public function testPortalSelfCustomAvatarChecksAttachmentScopeReadAndQueriesOnce(): void
    {
        $avatarId = 'att-portal-self-1';

        $portalSelf = $this->createUser(
            id: 'portal-self-1',
            type: User::TYPE_PORTAL,
            name: 'Portal Self',
            userName: 'portal.self',
            firstName: 'Portal',
            lastName: 'Self',
            avatarId: $avatarId,
            portalId: 'portal-1',
        );

        $attachment = $this->createAttachment(
            id: $avatarId,
            name: 'portal-self.avif',
            type: 'image/avif',
            isBeingUploaded: false,
            relatedType: User::ENTITY_TYPE,
            relatedId: $portalSelf->getId(),
            targetField: 'avatar',
        );

        $acl = $this->createMock(Acl::class);
        $acl->method('checkEntity')->with($attachment)->willReturn(false);
        $acl->method('checkScope')->willReturnCallback(
            static fn (string $scope, ?string $action = null): bool =>
                ($scope === User::ENTITY_TYPE || $scope === Attachment::ENTITY_TYPE) &&
                $action === Table::ACTION_READ
        );

        $fileStorageManager = $this->createMock(FileStorageManager::class);
        $fileStorageManager->expects($this->once())
            ->method('getStream')
            ->with($attachment)
            ->willReturn(Utils::streamFor('portal-self-avif-bytes'));

        $entryPoint = $this->createEntryPoint(
            currentUser: $portalSelf,
            acl: $acl,
            entityManager: $this->createEntityManager(
                usersById: [$portalSelf->getId() => $portalSelf],
                attachmentsById: [$avatarId => $attachment],
                expectedUserGetByIdCount: 1,
                expectedAttachmentGetByIdCount: 1,
            ),
            fileStorageManager: $fileStorageManager,
            fileManager: $this->createStrictNoTouchFileManager(),
        );

        $response = $this->createResponse();
        $entryPoint->run($this->createRequest(['id' => $portalSelf->getId()]), $response);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('image/avif', $response->getHeader('Content-Type'));
        $this->assertSame('inline;filename="portal-self.avif"', $response->getHeader('Content-Disposition'));
        $this->assertPrivateSecurityHeaders($response);
        $this->assertSame('portal-self-avif-bytes', (string) $response->getBody());
    }

    public function testCustomAvatar200PathQueriesAttachmentOnceAndChecksEntityOnceForNonSelfInternal(): void
    {
        $avatarId = 'att-colleague-once-1';

        $viewer = $this->createUser('viewer-internal-1', User::TYPE_REGULAR);
        $target = $this->createUser(
            id: 'colleague-once-1',
            type: User::TYPE_REGULAR,
            name: 'Colleague Once',
            userName: 'colleague.once',
            firstName: 'Colleague',
            lastName: 'Once',
            avatarId: $avatarId,
        );

        $attachment = $this->createAttachment(
            id: $avatarId,
            name: 'colleague.avif',
            type: 'image/avif',
            isBeingUploaded: false,
            relatedType: User::ENTITY_TYPE,
            relatedId: $target->getId(),
            targetField: 'avatar',
        );

        $acl = $this->createMock(Acl::class);
        $acl->expects($this->once())->method('checkEntityRead')->with($target)->willReturn(true);
        $acl->expects($this->once())->method('getScopeForbiddenAttributeList')->with(User::ENTITY_TYPE)->willReturn([]);
        $acl->expects($this->once())->method('checkField')->with(User::ENTITY_TYPE, 'avatar')->willReturn(true);
        $acl->expects($this->once())->method('checkEntity')->with($attachment)->willReturn(true);
        $acl->expects($this->never())->method('checkScope');

        $fileStorageManager = $this->createMock(FileStorageManager::class);
        $fileStorageManager->expects($this->once())
            ->method('getStream')
            ->with($attachment)
            ->willReturn(Utils::streamFor('colleague-avif-bytes'));

        $entryPoint = $this->createEntryPoint(
            currentUser: $viewer,
            acl: $acl,
            entityManager: $this->createEntityManager(
                usersById: [$target->getId() => $target],
                attachmentsById: [$avatarId => $attachment],
                expectedUserGetByIdCount: 1,
                expectedAttachmentGetByIdCount: 1,
            ),
            fileStorageManager: $fileStorageManager,
            fileManager: $this->createStrictNoTouchFileManager(),
        );

        $response = $this->createResponse();
        $entryPoint->run($this->createRequest(['id' => $target->getId()]), $response);

        $etag = $response->getHeader('Etag');

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('image/avif', $response->getHeader('Content-Type'));
        $this->assertSame('inline;filename="colleague.avif"', $response->getHeader('Content-Disposition'));
        $this->assertPrivateSecurityHeaders($response);
        $this->assertNotNull($etag);
        $this->assertNotSame('blank', $etag);
        $this->assertMatchesRegularExpression('/^[a-f0-9]{32}$/', $etag);
        $this->assertStringNotContainsString($avatarId, $etag);
        $this->assertSame('colleague-avif-bytes', (string) $response->getBody());
    }
}
