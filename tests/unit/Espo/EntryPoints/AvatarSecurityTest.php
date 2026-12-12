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
use Espo\Core\Exceptions\ForbiddenSilent;
use Espo\Core\FileStorage\Manager as FileStorageManager;
use Espo\Core\Name\Field;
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
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class AvatarSecurityTest extends TestCase
{
    private const string PNG_SIGNATURE = "\x89PNG\r\n\x1a\n";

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
        ?string $name = 'Secret Person',
        ?string $userName = 'jdoe',
        ?string $firstName = 'Secret',
        ?string $lastName = 'Person',
        ?string $middleName = null,
        ?string $avatarId = null,
        ?string $avatarColor = null,
    ): User {
        $user = $this->createMock(User::class);

        $user->method('getId')->willReturn($id);
        $user->method('getType')->willReturn($type);
        $user->method('isPortal')->willReturn($type === User::TYPE_PORTAL);
        $user->method('isSystem')->willReturn($type === User::TYPE_SYSTEM);
        $user->method('getName')->willReturn($name);
        $user->method('getUserName')->willReturn($userName);
        $user->method('getFirstName')->willReturn($firstName);
        $user->method('getLastName')->willReturn($lastName);
        $user->method('getMiddleName')->willReturn($middleName);
        $user->method('getAvatarId')->willReturn($avatarId);
        $user->method('getAvatarColor')->willReturn($avatarColor);

        return $user;
    }

    /**
     * @return Attachment&MockObject
     */
    private function createAttachment(
        string $id = 'att-uploading-1',
        ?string $name = 'avatar.png',
        ?string $type = 'image/png',
        bool $isBeingUploaded = false,
        ?string $relatedType = User::ENTITY_TYPE,
        ?string $relatedId = 'user-1',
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
     * @return Metadata&MockObject
     */
    private function createMetadata(): Metadata
    {
        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')->willReturnCallback(
            static fn (array|string $key): mixed => match ($key) {
                ['app', 'image', 'allowedFileTypeList'] => ['image/png', 'image/jpeg'],
                ['app', 'image', 'resizableFileTypeList'] => ['image/png', 'image/jpeg'],
                ['app', 'image', 'sizes'] => [
                    'x-small' => [64, 64],
                    'small' => [128, 128],
                    'medium' => [256, 256],
                ],
                default => null,
            }
        );

        return $metadata;
    }

    /**
     * @param array<string, User> $usersById
     * @param array<string, Attachment> $attachmentsById
     * @return EntityManager&MockObject
     */
    private function createEntityManager(array $usersById = [], array $attachmentsById = []): EntityManager
    {
        $userRepo = $this->createMock(RDBRepository::class);
        $userRepo->method('getById')
            ->willReturnCallback(static fn (string $id): ?User => $usersById[$id] ?? null);

        $attachmentRepo = $this->createMock(RDBRepository::class);
        $attachmentRepo->method('getById')
            ->willReturnCallback(static fn (string $id): ?Attachment => $attachmentsById[$id] ?? null);

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getRDBRepositoryByClass')
            ->willReturnCallback(
                static fn (string $className): RDBRepository => match ($className) {
                    User::class => $userRepo,
                    Attachment::class => $attachmentRepo,
                    default => throw new \RuntimeException("Unexpected repo {$className}"),
                }
            );

        return $entityManager;
    }

    /**
     * @param string[] $forbiddenFields
     * @param string[] $forbiddenAttributes
     * @return Acl&MockObject
     */
    private function createAcl(
        User $target,
        array $forbiddenFields = [],
        array $forbiddenAttributes = [],
        bool $canReadEntity = true,
        bool $canReadAvatar = true,
    ): Acl {
        $acl = $this->createMock(Acl::class);
        $acl->method('checkEntityRead')->with($target)->willReturn($canReadEntity);
        $acl->method('checkField')->with(User::ENTITY_TYPE, 'avatar')->willReturn($canReadAvatar);
        $acl->method('getScopeForbiddenFieldList')
            ->with(User::ENTITY_TYPE)
            ->willReturn($forbiddenFields);
        $acl->method('getScopeForbiddenAttributeList')
            ->with(User::ENTITY_TYPE)
            ->willReturn($forbiddenAttributes);

        return $acl;
    }

    private function createEntryPoint(Acl $acl, EntityManager $entityManager): Avatar
    {
        $storage = $this->createMock(FileStorageManager::class);
        $storage->expects($this->never())->method('getStream');
        $storage->expects($this->never())->method('getSize');
        $storage->expects($this->never())->method('getContents');

        $fileManager = $this->createMock(FileManager::class);
        $fileManager->expects($this->never())->method('isFile');
        $fileManager->expects($this->never())->method('getContents');

        return new Avatar(
            $storage,
            $fileManager,
            $acl,
            $entityManager,
            $this->createMock(Config::class),
            $this->createMetadata(),
        );
    }

    private function assertBlankWithNoSniff(ResponseWrapper $response): void
    {
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('image/png', $response->getHeader('Content-Type'));
        $this->assertSame('blank', $response->getHeader('Etag'));
        $this->assertSame('nosniff', $response->getHeader('X-Content-Type-Options'));

        $body = (string) $response->getBody();
        $this->assertStringStartsWith(self::PNG_SIGNATURE, $body);

        $info = getimagesizefromstring($body);
        $this->assertIsArray($info);
        $this->assertSame(14, $info[0]);
        $this->assertSame(14, $info[1]);
    }

    public function testUploadingOwnedAvatarBlocksIfNoneMatch304OracleAndThrowsForbiddenSilent(): void
    {
        $avatarId = 'att-uploading-owned';
        $target = $this->createUser(id: 'user-1', avatarId: $avatarId);
        $uploadingAttachment = $this->createAttachment(
            id: $avatarId,
            isBeingUploaded: true,
            relatedType: User::ENTITY_TYPE,
            relatedId: $target->getId(),
            targetField: 'avatar',
        );

        $entryPoint = $this->createEntryPoint(
            acl: $this->createAcl($target),
            entityManager: $this->createEntityManager(
                usersById: [$target->getId() => $target],
                attachmentsById: [$avatarId => $uploadingAttachment],
            ),
        );

        $response = $this->createResponse();

        $this->expectException(ForbiddenSilent::class);
        $this->expectExceptionMessage('Attachment is being uploaded.');

        $entryPoint->run(
            $this->createRequest(['id' => $target->getId()], ['If-None-Match' => $avatarId]),
            $response,
        );
    }

    /**
     * @return array<string, array{string[], string[]}>
     */
    public static function nameForbiddenAclProvider(): array
    {
        return [
            'forbidden field name' => [[Field::NAME], []],
            'forbidden attributes from personName' => [[], [Field::NAME, 'firstName', 'lastName', 'middleName', 'salutationName']],
        ];
    }

    /**
     * @param string[] $forbiddenFields
     * @param string[] $forbiddenAttributes
     */
    #[DataProvider('nameForbiddenAclProvider')]
    public function testInitialsAvatarWhenNameForbiddenDoesNotLeakRealNameOrEtag(
        array $forbiddenFields,
        array $forbiddenAttributes,
    ): void {
        $target = $this->createUser(
            id: 'user-name-restricted',
            name: 'Secret Person',
            userName: 'jdoe',
            firstName: 'Secret',
            lastName: 'Person',
            avatarColor: '#112233',
        );

        $entryPoint = $this->createEntryPoint(
            acl: $this->createAcl($target, $forbiddenFields, $forbiddenAttributes),
            entityManager: $this->createEntityManager(usersById: [$target->getId() => $target]),
        );

        $response = $this->createResponse();
        $entryPoint->run($this->createRequest(['id' => $target->getId()]), $response);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('image/png', $response->getHeader('Content-Type'));
        $this->assertSame('nosniff', $response->getHeader('X-Content-Type-Options'));
        $this->assertNotSame(md5('#112233' . 'Secret Person'), $response->getHeader('Etag'));
        $this->assertSame(md5('#112233' . 'jdoe'), $response->getHeader('Etag'));
        $this->assertStringStartsWith(self::PNG_SIGNATURE, (string) $response->getBody());
    }

    public function testInitialsAvatarWhenFirstNameOrLastNameForbiddenDoesNotLeakForbiddenComponent(): void
    {
        $target = $this->createUser(
            id: 'user-partial-name',
            name: 'Alice Secret',
            userName: 'alice.login',
            firstName: 'Alice',
            lastName: 'Secret',
            avatarColor: '#224466',
        );

        // 1. lastName forbidden -> only firstName may be used.
        $lastNameForbiddenEntry = $this->createEntryPoint(
            acl: $this->createAcl($target, forbiddenFields: ['lastName']),
            entityManager: $this->createEntityManager(usersById: [$target->getId() => $target]),
        );
        $lastNameResp = $this->createResponse();
        $lastNameForbiddenEntry->run($this->createRequest(['id' => $target->getId()]), $lastNameResp);

        $this->assertSame(200, $lastNameResp->getStatusCode());
        $this->assertSame('nosniff', $lastNameResp->getHeader('X-Content-Type-Options'));
        $this->assertNotSame(md5('#224466' . 'Alice Secret'), $lastNameResp->getHeader('Etag'));
        $this->assertSame(md5('#224466' . 'Alice'), $lastNameResp->getHeader('Etag'));

        // 2. firstName forbidden -> only lastName may be used.
        $firstNameForbiddenEntry = $this->createEntryPoint(
            acl: $this->createAcl($target, forbiddenAttributes: ['firstName']),
            entityManager: $this->createEntityManager(usersById: [$target->getId() => $target]),
        );
        $firstNameResp = $this->createResponse();
        $firstNameForbiddenEntry->run($this->createRequest(['id' => $target->getId()]), $firstNameResp);

        $this->assertSame(200, $firstNameResp->getStatusCode());
        $this->assertSame('nosniff', $firstNameResp->getHeader('X-Content-Type-Options'));
        $this->assertNotSame(md5('#224466' . 'Alice Secret'), $firstNameResp->getHeader('Etag'));
        $this->assertSame(md5('#224466' . 'Secret'), $firstNameResp->getHeader('Etag'));

        // 3. Both firstName and lastName forbidden -> falls back to readable userName.
        $bothForbiddenEntry = $this->createEntryPoint(
            acl: $this->createAcl($target, forbiddenFields: ['firstName', 'lastName']),
            entityManager: $this->createEntityManager(usersById: [$target->getId() => $target]),
        );
        $bothResp = $this->createResponse();
        $bothForbiddenEntry->run($this->createRequest(['id' => $target->getId()]), $bothResp);

        $this->assertSame(200, $bothResp->getStatusCode());
        $this->assertSame('nosniff', $bothResp->getHeader('X-Content-Type-Options'));
        $this->assertSame(md5('#224466' . 'alice.login'), $bothResp->getHeader('Etag'));
    }

    public function testInitialsAvatarWhenBothNameAndUserNameForbiddenRendersHomomorphicBlank(): void
    {
        $target = $this->createUser(
            id: 'user-all-name-forbidden',
            name: 'Top Secret',
            userName: 'top.secret',
            firstName: 'Top',
            lastName: 'Secret',
            avatarColor: '#334455',
        );

        $entryPoint = $this->createEntryPoint(
            acl: $this->createAcl($target, forbiddenFields: [Field::NAME, User::FIELD_USER_NAME]),
            entityManager: $this->createEntityManager(usersById: [$target->getId() => $target]),
        );

        $response = $this->createResponse();
        $entryPoint->run($this->createRequest(['id' => $target->getId()]), $response);

        $this->assertBlankWithNoSniff($response);
    }

    public function testInitialsAvatarWhenUserNameForbiddenDoesNotLeakUserNameViaNameOrLanguageFallback(): void
    {
        // Case 1: User has no personName parts so User::getName() internally falls back to userName.
        $userNameOnlyTarget = $this->createUser(
            id: 'user-only-username',
            name: 'secret.login',
            userName: 'secret.login',
            firstName: null,
            lastName: null,
            middleName: null,
            avatarColor: '#445566',
        );

        $entryPoint1 = $this->createEntryPoint(
            acl: $this->createAcl($userNameOnlyTarget, forbiddenFields: [User::FIELD_USER_NAME]),
            entityManager: $this->createEntityManager(usersById: [$userNameOnlyTarget->getId() => $userNameOnlyTarget]),
        );
        $resp1 = $this->createResponse();
        $entryPoint1->run($this->createRequest(['id' => $userNameOnlyTarget->getId()]), $resp1);

        $this->assertBlankWithNoSniff($resp1);

        // Case 2: Non-Latin real name with forbidden userName must fall back to userId, not secret userName.
        $cjkTarget = $this->createUser(
            id: 'id-fallback-77',
            name: '张三',
            userName: 'secret.login',
            firstName: '张',
            lastName: '三',
            avatarColor: '#445566',
        );

        $cjkControl = $this->createUser(
            id: 'id-fallback-77',
            name: '张三',
            userName: null,
            firstName: '张',
            lastName: '三',
            avatarColor: '#445566',
        );

        $restrictedEntry = $this->createEntryPoint(
            acl: $this->createAcl($cjkTarget, forbiddenAttributes: [User::FIELD_USER_NAME]),
            entityManager: $this->createEntityManager(usersById: [$cjkTarget->getId() => $cjkTarget]),
        );
        $restrictedResp = $this->createResponse();
        $restrictedEntry->run($this->createRequest(['id' => $cjkTarget->getId()]), $restrictedResp);

        $controlEntry = $this->createEntryPoint(
            acl: $this->createAcl($cjkControl),
            entityManager: $this->createEntityManager(usersById: [$cjkControl->getId() => $cjkControl]),
        );
        $controlResp = $this->createResponse();
        $controlEntry->run($this->createRequest(['id' => $cjkControl->getId()]), $controlResp);

        $this->assertSame(200, $restrictedResp->getStatusCode());
        $this->assertSame('nosniff', $restrictedResp->getHeader('X-Content-Type-Options'));
        $this->assertSame((string) $controlResp->getBody(), (string) $restrictedResp->getBody());
    }

    public function testInitialsAvatarWhenAvatarColorForbiddenIgnoresCustomColorAndUsesIdHashColor(): void
    {
        $targetWithCustomColor = $this->createUser(
            id: 'user-color-acl',
            name: 'Alice Color',
            userName: 'alice.color',
            firstName: 'Alice',
            lastName: 'Color',
            avatarColor: '#ff0000',
        );

        $targetWithoutCustomColor = $this->createUser(
            id: 'user-color-acl',
            name: 'Alice Color',
            userName: 'alice.color',
            firstName: 'Alice',
            lastName: 'Color',
            avatarColor: null,
        );

        $restrictedEntry = $this->createEntryPoint(
            acl: $this->createAcl($targetWithCustomColor, forbiddenFields: ['avatarColor']),
            entityManager: $this->createEntityManager(
                usersById: [$targetWithCustomColor->getId() => $targetWithCustomColor],
            ),
        );
        $restrictedResp = $this->createResponse();
        $restrictedEntry->run($this->createRequest(['id' => $targetWithCustomColor->getId()]), $restrictedResp);

        $baselineEntry = $this->createEntryPoint(
            acl: $this->createAcl($targetWithoutCustomColor),
            entityManager: $this->createEntityManager(
                usersById: [$targetWithoutCustomColor->getId() => $targetWithoutCustomColor],
            ),
        );
        $baselineResp = $this->createResponse();
        $baselineEntry->run($this->createRequest(['id' => $targetWithoutCustomColor->getId()]), $baselineResp);

        $this->assertSame(200, $restrictedResp->getStatusCode());
        $this->assertSame('nosniff', $restrictedResp->getHeader('X-Content-Type-Options'));
        $this->assertNotSame(md5('#ff0000' . 'Alice Color'), $restrictedResp->getHeader('Etag'));
        $this->assertSame($baselineResp->getHeader('Etag'), $restrictedResp->getHeader('Etag'));
        $this->assertSame((string) $baselineResp->getBody(), (string) $restrictedResp->getBody());
    }

    public function testSystemUserKeepsOriginalBehaviorWithoutAclCallsAndSetsNoSniff(): void
    {
        $systemUser = $this->createUser(
            id: 'system',
            type: User::TYPE_SYSTEM,
            name: 'System',
            userName: SystemUser::NAME,
            firstName: null,
            lastName: 'System',
        );

        $acl = $this->createMock(Acl::class);
        $acl->expects($this->never())->method('checkEntityRead');
        $acl->expects($this->never())->method('checkField');
        $acl->expects($this->never())->method('checkEntity');
        $acl->expects($this->never())->method('getScopeForbiddenFieldList');
        $acl->expects($this->never())->method('getScopeForbiddenAttributeList');

        $entryPoint = $this->createEntryPoint(
            acl: $acl,
            entityManager: $this->createEntityManager(usersById: [$systemUser->getId() => $systemUser]),
        );

        $response = $this->createResponse();
        $entryPoint->run($this->createRequest(['id' => $systemUser->getId()]), $response);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('image/png', $response->getHeader('Content-Type'));
        $this->assertSame('nosniff', $response->getHeader('X-Content-Type-Options'));
        $this->assertSame(md5('#a4b5bd' . SystemUser::NAME), $response->getHeader('Etag'));
        $this->assertStringStartsWith(self::PNG_SIGNATURE, (string) $response->getBody());
    }

    public function testRenderBlankSetsNoSniffAndPreservesOutputBufferLevel(): void
    {
        $entryPoint = $this->createEntryPoint(
            acl: $this->createMock(Acl::class),
            entityManager: $this->createEntityManager(),
        );

        $obLevelBefore = ob_get_level();
        $response = $this->createResponse();
        $entryPoint->run($this->createRequest(['id' => 'missing-user']), $response);
        $obLevelAfter = ob_get_level();

        $this->assertSame($obLevelBefore, $obLevelAfter);
        $this->assertBlankWithNoSniff($response);
    }

    public function testNormalUserInitialsAvatarHasNoRegressionAndSetsNoSniff(): void
    {
        $target = $this->createUser(
            id: 'user-normal-1',
            name: 'Normal User',
            userName: 'normal.user',
            firstName: 'Normal',
            lastName: 'User',
            avatarColor: '#00ff00',
        );

        $entryPoint = $this->createEntryPoint(
            acl: $this->createAcl($target),
            entityManager: $this->createEntityManager(usersById: [$target->getId() => $target]),
        );

        $response = $this->createResponse();
        $entryPoint->run($this->createRequest(['id' => $target->getId()]), $response);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('image/png', $response->getHeader('Content-Type'));
        $this->assertSame('nosniff', $response->getHeader('X-Content-Type-Options'));
        $this->assertSame(md5('#00ff00' . 'Normal User'), $response->getHeader('Etag'));

        $body = (string) $response->getBody();
        $this->assertStringStartsWith(self::PNG_SIGNATURE, $body);

        $img = imagecreatefromstring($body);
        $this->assertNotFalse($img);
        $rgb = imagecolorat($img, 0, 0);
        $this->assertIsInt($rgb);
        $this->assertSame(0, ($rgb >> 16) & 0xFF);
        $this->assertSame(255, ($rgb >> 8) & 0xFF);
        $this->assertSame(0, $rgb & 0xFF);
    }

    public function testInitialsAvatarNonLatinNameUsesEffectiveFallbackNameForEtagAndIfNoneMatch(): void
    {
        $target = $this->createUser(
            id: 'user-cjk-etag-1',
            name: '张三',
            userName: 'zhangsan',
            firstName: '张',
            lastName: '三',
            avatarColor: '#112233',
        );

        $entryPoint = $this->createEntryPoint(
            acl: $this->createAcl($target),
            entityManager: $this->createEntityManager(usersById: [$target->getId() => $target]),
        );

        $expectedEffectiveEtag = md5('#112233' . 'zhangsan');
        $staleRawNameEtag = md5('#112233' . '张三');

        $resp200 = $this->createResponse();
        $entryPoint->run($this->createRequest(['id' => $target->getId()]), $resp200);

        $this->assertSame(200, $resp200->getStatusCode());
        $this->assertSame($expectedEffectiveEtag, $resp200->getHeader('Etag'));
        $this->assertNotSame($staleRawNameEtag, $resp200->getHeader('Etag'));

        // Stale raw-name ETag must NOT trigger 304.
        $respStale = $this->createResponse();
        $entryPoint->run(
            $this->createRequest(['id' => $target->getId()], ['If-None-Match' => $staleRawNameEtag]),
            $respStale,
        );
        $this->assertSame(200, $respStale->getStatusCode());
        $this->assertSame($expectedEffectiveEtag, $respStale->getHeader('Etag'));

        // Effective fallback-name ETag MUST trigger 304.
        $resp304 = $this->createResponse();
        $entryPoint->run(
            $this->createRequest(['id' => $target->getId()], ['If-None-Match' => $expectedEffectiveEtag]),
            $resp304,
        );
        $this->assertSame(304, $resp304->getStatusCode());
        $this->assertSame('', (string) $resp304->getBody());
    }

    public function testInitialsAvatarNonLatinFallbackUserNameContinuesFallbackToUserId(): void
    {
        $target = $this->createUser(
            id: 'user-cjk-fallback-99',
            name: '张三',
            userName: '李四',
            firstName: '张',
            lastName: '三',
            avatarColor: '#336699',
        );

        $control = $this->createUser(
            id: 'user-cjk-fallback-99',
            name: '张三',
            userName: null,
            firstName: '张',
            lastName: '三',
            avatarColor: '#336699',
        );

        $entryPoint = $this->createEntryPoint(
            acl: $this->createAcl($target),
            entityManager: $this->createEntityManager(usersById: [$target->getId() => $target]),
        );
        $resp = $this->createResponse();
        $entryPoint->run($this->createRequest(['id' => $target->getId()]), $resp);

        $controlEntry = $this->createEntryPoint(
            acl: $this->createAcl($control),
            entityManager: $this->createEntityManager(usersById: [$control->getId() => $control]),
        );
        $controlResp = $this->createResponse();
        $controlEntry->run($this->createRequest(['id' => $control->getId()]), $controlResp);

        $expectedEtag = md5('#336699' . 'user-cjk-fallback-99');

        $this->assertSame(200, $resp->getStatusCode());
        $this->assertSame($expectedEtag, $resp->getHeader('Etag'));
        $this->assertSame($controlResp->getHeader('Etag'), $resp->getHeader('Etag'));
        $this->assertSame((string) $controlResp->getBody(), (string) $resp->getBody());
    }
}
