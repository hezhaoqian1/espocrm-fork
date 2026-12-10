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

namespace tests\unit\Espo\Core\FileStorage;

use Espo\Core\FileStorage\Attachment;
use Espo\Core\FileStorage\Factory;
use Espo\Core\FileStorage\Manager as FileStorageManager;
use Espo\Core\FileStorage\Storage;
use Espo\Core\FileStorage\Storages\EspoUploadDir;
use Espo\Core\Utils\File\Exceptions\FileError;
use Espo\Core\Utils\File\Manager as FileManager;
use Espo\Entities\Attachment as AttachmentEntity;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\StreamInterface;
use RuntimeException;

class FileStorageSecurityTest extends TestCase
{
    /**
     * @return array<string, array{string}>
     */
    public static function unsafeSourceIdProvider(): array
    {
        return [
            'dot' => ['.'],
            'dot-dot' => ['..'],
            'slash-dot-dot' => ['/..'],
            'nested-traversal' => ['foo/../bar'],
            'forward-slash' => ['sub/file'],
            'backslash' => ['sub\\file'],
            'null-byte' => ["abc\0def"],
            'control-char' => ["abc\ndef"],
            'del-char' => ["abc\x7Fdef"],
            'empty' => [''],
            'triple-dot' => ['...'],
            'dot-space' => ['. '],
            'dot-dot-space' => ['.. '],
            'trailing-dot' => ['65a1b2c3d4e5f67890123456.'],
            'trailing-space' => ['65a1b2c3d4e5f67890123456 '],
            'leading-space' => [' 65a1b2c3d4e5f67890123456'],
            'ntfs-ads-data' => ['65a1b2c3d4e5f67890123456:$DATA'],
            'ntfs-ads-parent' => ['..:ads'],
            'ntfs-ads-dot' => ['.:ads'],
            'win-device-nul' => ['NUL'],
            'win-device-con' => ['CON'],
            'win-device-aux-ext' => ['aux.txt'],
            'win-device-com1' => ['COM1'],
            'win-device-lpt9-ext' => ['lpt9.dat'],
            'win-wildcard-star' => ['abc*def'],
            'win-angle-bracket' => ['abc<def'],
            'win-pipe' => ['abc|def'],
        ];
    }

    #[DataProvider('unsafeSourceIdProvider')]
    public function testEspoUploadDirRejectsUnsafeSourceIdAcrossOperations(string $unsafeSourceId): void
    {
        $fileManager = $this->createMock(FileManager::class);
        $fileManager->expects($this->never())->method('unlink');
        $fileManager->expects($this->never())->method('isFile');
        $fileManager->expects($this->never())->method('getSize');
        $fileManager->expects($this->never())->method('checkCreateFile');

        $storage = new EspoUploadDir($fileManager);

        $attachment = $this->createMock(Attachment::class);
        $attachment->method('getSourceId')->willReturn($unsafeSourceId);

        $thrown = 0;

        foreach (['exists', 'unlink', 'getSize', 'getStream', 'getLocalFilePath'] as $method) {
            try {
                $storage->$method($attachment);
            } catch (FileError) {
                $thrown++;
            }
        }

        $stream = $this->createMock(StreamInterface::class);
        $stream->expects($this->never())->method('read');
        $stream->expects($this->never())->method('getContents');

        try {
            $storage->putStream($attachment, $stream);
        } catch (FileError) {
            $thrown++;
        }

        $this->assertSame(6, $thrown, "All 6 EspoUploadDir operations must reject unsafe sourceId '$unsafeSourceId'.");
    }

    public function testEspoUploadDirAcceptsNormalSourceId(): void
    {
        $fileManager = $this->createMock(FileManager::class);
        $fileManager->expects($this->once())
            ->method('isFile')
            ->with('data/upload/65a1b2c3d4e5f67890123456')
            ->willReturn(true);

        $storage = new EspoUploadDir($fileManager);

        $attachment = $this->createMock(Attachment::class);
        $attachment->method('getSourceId')->willReturn('65a1b2c3d4e5f67890123456');

        $this->assertTrue($storage->exists($attachment));
        $this->assertSame('data/upload/65a1b2c3d4e5f67890123456', $storage->getLocalFilePath($attachment));
    }

    public function testEspoUploadDirPutStreamHandlesNonSeekableStreamAndStreamsInChunks(): void
    {
        $tmpDir = sys_get_temp_dir() . '/espo_fs_test_' . bin2hex(random_bytes(6));
        mkdir($tmpDir, 0777, true);
        $targetPath = $tmpDir . '/valid_source_123';

        $storage = new class (new FileManager(), $targetPath) extends EspoUploadDir {
            public function __construct(FileManager $fileManager, private string $overridePath)
            {
                parent::__construct($fileManager);
            }

            protected function getFilePath(Attachment $attachment): string
            {
                // Still exercise parent validation first!
                parent::getFilePath($attachment);

                return $this->overridePath;
            }
        };

        $chunks = ['hello ', '', 'chunked ', 'world!'];
        $state = (object) ['idx' => 0, 'readSizes' => []];

        $stream = $this->createMock(StreamInterface::class);
        $stream->method('isSeekable')->willReturn(false);
        $stream->expects($this->never())->method('rewind');
        $stream->expects($this->never())->method('getContents');
        $stream->method('eof')->willReturnCallback(static fn (): bool => $state->idx >= count($chunks));
        $stream->method('read')->willReturnCallback(static function (int $length) use ($chunks, $state): string {
            $state->readSizes[] = $length;

            if ($state->idx >= count($chunks)) {
                return '';
            }

            return $chunks[$state->idx++];
        });

        $attachment = $this->createMock(Attachment::class);
        $attachment->method('getSourceId')->willReturn('valid_source_123');

        try {
            $storage->putStream($attachment, $stream);

            $this->assertFileExists($targetPath);
            $this->assertSame('hello chunked world!', file_get_contents($targetPath));
            $this->assertNotEmpty($state->readSizes);
            $this->assertSame([65536], array_values(array_unique($state->readSizes)));
            $this->assertSame(['valid_source_123'], array_values(array_diff(scandir($tmpDir) ?: [], ['.', '..'])));
        } finally {
            foreach (glob($tmpDir . '/{,.}*', GLOB_BRACE) ?: [] as $f) {
                if (is_file($f)) {
                    @unlink($f);
                }
            }
            @rmdir($tmpDir);
        }
    }

    public function testEspoUploadDirPutStreamRewindsSeekableStreamAndSupportsEmptyStream(): void
    {
        $tmpDir = sys_get_temp_dir() . '/espo_fs_seek_' . bin2hex(random_bytes(6));
        mkdir($tmpDir, 0777, true);
        $targetPath = $tmpDir . '/empty_source_1';

        $storage = $this->createUploadDirWithOverridePath(new FileManager(), $targetPath);

        $stream = $this->createMock(StreamInterface::class);
        $stream->method('isSeekable')->willReturn(true);
        $stream->expects($this->once())->method('rewind');
        $stream->expects($this->never())->method('getContents');
        $stream->method('eof')->willReturn(true);

        $attachment = $this->createMock(Attachment::class);
        $attachment->method('getSourceId')->willReturn('empty_source_1');

        try {
            $storage->putStream($attachment, $stream);

            $this->assertFileExists($targetPath);
            $this->assertSame('', file_get_contents($targetPath));
        } finally {
            foreach (glob($tmpDir . '/{,.}*', GLOB_BRACE) ?: [] as $f) {
                if (is_file($f)) {
                    @unlink($f);
                }
            }
            @rmdir($tmpDir);
        }
    }

    public function testEspoUploadDirPutStreamThrowsWhenCheckCreateFileFails(): void
    {
        $fileManager = $this->createMock(FileManager::class);
        $fileManager->expects($this->once())
            ->method('checkCreateFile')
            ->with($this->matchesRegularExpression('#^data/upload/\.tmp_[0-9a-f]{32}$#'))
            ->willReturn(false);

        $storage = new EspoUploadDir($fileManager);

        $attachment = $this->createMock(Attachment::class);
        $attachment->method('getSourceId')->willReturn('valid_source_123');

        $stream = $this->createMock(StreamInterface::class);
        $stream->expects($this->never())->method('read');

        $this->expectException(FileError::class);

        $storage->putStream($attachment, $stream);
    }

    public function testEspoUploadDirPutStreamFailureCleansTempAndPreservesExistingTarget(): void
    {
        $tmpDir = sys_get_temp_dir() . '/espo_fs_atomic_' . bin2hex(random_bytes(6));
        mkdir($tmpDir, 0777, true);
        $targetPath = $tmpDir . '/existing_source_1';
        $newTargetPath = $tmpDir . '/new_source_1';

        file_put_contents($targetPath, 'original-precious-data');

        $makeFailingStream = function (): StreamInterface {
            $state = (object) ['calls' => 0];
            $stream = $this->createMock(StreamInterface::class);
            $stream->method('isSeekable')->willReturn(false);
            $stream->method('eof')->willReturn(false);
            $stream->method('read')->willReturnCallback(static function () use ($state): string {
                $state->calls++;
                if ($state->calls === 1) {
                    return 'partial-new-data';
                }

                throw new RuntimeException('Upstream stream broke');
            });

            return $stream;
        };

        try {
            // 1. Overwriting existing target fails -> original content preserved, no .tmp leftover.
            $existingStorage = $this->createUploadDirWithOverridePath(new FileManager(), $targetPath);
            $existingAttachment = $this->createMock(Attachment::class);
            $existingAttachment->method('getSourceId')->willReturn('existing_source_1');

            try {
                $existingStorage->putStream($existingAttachment, $makeFailingStream());
                $this->fail('Expected RuntimeException on mid-stream failure.');
            } catch (RuntimeException $e) {
                $this->assertSame('Upstream stream broke', $e->getMessage());
            }

            $this->assertSame('original-precious-data', file_get_contents($targetPath));
            $this->assertSame(['existing_source_1'], array_values(array_diff(scandir($tmpDir) ?: [], ['.', '..'])));

            // 2. Writing new target fails -> target does not exist and no .tmp leftover.
            $newStorage = $this->createUploadDirWithOverridePath(new FileManager(), $newTargetPath);
            $newAttachment = $this->createMock(Attachment::class);
            $newAttachment->method('getSourceId')->willReturn('new_source_1');

            try {
                $newStorage->putStream($newAttachment, $makeFailingStream());
                $this->fail('Expected RuntimeException on mid-stream failure.');
            } catch (RuntimeException $e) {
                $this->assertSame('Upstream stream broke', $e->getMessage());
            }

            $this->assertFileDoesNotExist($newTargetPath);
            $this->assertSame(['existing_source_1'], array_values(array_diff(scandir($tmpDir) ?: [], ['.', '..'])));
        } finally {
            foreach (glob($tmpDir . '/{,.}*', GLOB_BRACE) ?: [] as $f) {
                if (is_file($f)) {
                    @unlink($f);
                }
            }
            @rmdir($tmpDir);
        }
    }

    public function testEspoUploadDirPutStreamAbortsOnStuckEmptyReadsWithoutTruncatingExistingFile(): void
    {
        $tmpDir = sys_get_temp_dir() . '/espo_fs_stuck_' . bin2hex(random_bytes(6));
        mkdir($tmpDir, 0777, true);
        $targetPath = $tmpDir . '/stuck_source_1';
        file_put_contents($targetPath, 'keep-me');

        $storage = $this->createUploadDirWithOverridePath(new FileManager(), $targetPath);

        $stream = $this->createMock(StreamInterface::class);
        $stream->method('isSeekable')->willReturn(false);
        $stream->method('eof')->willReturn(false);
        $stream->method('read')->willReturn('');

        $attachment = $this->createMock(Attachment::class);
        $attachment->method('getSourceId')->willReturn('stuck_source_1');

        try {
            try {
                $storage->putStream($attachment, $stream);
                $this->fail('Expected FileError for stuck non-EOF stream returning empty chunks.');
            } catch (FileError $e) {
                $this->assertStringContainsString('empty chunks', $e->getMessage());
            }

            $this->assertSame('keep-me', file_get_contents($targetPath));
            $this->assertSame(['stuck_source_1'], array_values(array_diff(scandir($tmpDir) ?: [], ['.', '..'])));
        } finally {
            foreach (glob($tmpDir . '/{,.}*', GLOB_BRACE) ?: [] as $f) {
                if (is_file($f)) {
                    @unlink($f);
                }
            }
            @rmdir($tmpDir);
        }
    }

    public function testFileStorageManagerGetLocalFilePathStreamsChunksAndClosesRemoteStream(): void
    {
        $chunks = [str_repeat('A', 4096), '', str_repeat('B', 2048)];
        $state = (object) ['idx' => 0, 'readSizes' => []];

        $stream = $this->createMock(StreamInterface::class);
        $stream->expects($this->never())->method('getContents');
        $stream->method('eof')->willReturnCallback(static fn (): bool => $state->idx >= count($chunks));
        $stream->method('read')->willReturnCallback(static function (int $length) use ($chunks, $state): string {
            $state->readSizes[] = $length;

            if ($state->idx >= count($chunks)) {
                return '';
            }

            return $chunks[$state->idx++];
        });
        $stream->expects($this->once())->method('close');

        $remoteStorage = $this->createMock(Storage::class);
        $remoteStorage->expects($this->once())->method('getStream')->willReturn($stream);

        $factory = $this->createMock(Factory::class);
        $factory->method('create')->with('CustomS3')->willReturn($remoteStorage);

        $manager = new FileStorageManager($factory);

        $attachmentEntity = $this->createMock(AttachmentEntity::class);
        $attachmentEntity->method('getStorage')->willReturn('CustomS3');
        $attachmentEntity->method('getSourceId')->willReturn('remote-1');

        $localPath = $manager->getLocalFilePath($attachmentEntity);

        $this->assertFileExists($localPath);
        $this->assertSame(str_repeat('A', 4096) . str_repeat('B', 2048), file_get_contents($localPath));
        $this->assertSame([65536], array_values(array_unique($state->readSizes)));
    }

    public function testFileStorageManagerGetLocalFilePathClosesStreamAndDoesNotStoreResourceOnMidStreamError(): void
    {
        $state = (object) ['calls' => 0];

        $stream = $this->createMock(StreamInterface::class);
        $stream->method('eof')->willReturn(false);
        $stream->method('read')->willReturnCallback(static function () use ($state): string {
            $state->calls++;
            if ($state->calls === 1) {
                return 'partial-remote-chunk';
            }

            throw new RuntimeException('Remote S3 timeout');
        });
        $stream->expects($this->once())->method('close');

        $remoteStorage = $this->createMock(Storage::class);
        $remoteStorage->method('getStream')->willReturn($stream);

        $factory = $this->createMock(Factory::class);
        $factory->method('create')->with('CustomS3')->willReturn($remoteStorage);

        $manager = new FileStorageManager($factory);

        $attachmentEntity = $this->createMock(AttachmentEntity::class);
        $attachmentEntity->method('getStorage')->willReturn('CustomS3');
        $attachmentEntity->method('getSourceId')->willReturn('remote-fail-1');

        try {
            $manager->getLocalFilePath($attachmentEntity);
            $this->fail('Expected RuntimeException on mid-stream read failure.');
        } catch (RuntimeException $e) {
            $this->assertSame('Remote S3 timeout', $e->getMessage());
        }

        $prop = new \ReflectionProperty(FileStorageManager::class, 'resourceMap');
        $this->assertSame([], $prop->getValue($manager));
    }

    public function testFileStorageManagerGetLocalFilePathAbortsOnStuckEmptyReads(): void
    {
        $stream = $this->createMock(StreamInterface::class);
        $stream->method('eof')->willReturn(false);
        $stream->method('read')->willReturn('');
        $stream->expects($this->once())->method('close');

        $remoteStorage = $this->createMock(Storage::class);
        $remoteStorage->method('getStream')->willReturn($stream);

        $factory = $this->createMock(Factory::class);
        $factory->method('create')->with('CustomS3')->willReturn($remoteStorage);

        $manager = new FileStorageManager($factory);

        $attachmentEntity = $this->createMock(AttachmentEntity::class);
        $attachmentEntity->method('getStorage')->willReturn('CustomS3');
        $attachmentEntity->method('getSourceId')->willReturn('remote-stuck-1');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('empty chunks');

        $manager->getLocalFilePath($attachmentEntity);
    }

    public function testFileStorageManagerGetLocalFilePathPreservesOriginalErrorWhenStreamCloseAlsoThrows(): void
    {
        $stream = $this->createMock(StreamInterface::class);
        $stream->method('eof')->willReturn(false);
        $stream->method('read')->willThrowException(new RuntimeException('Primary read failure'));
        $stream->expects($this->once())
            ->method('close')
            ->willThrowException(new RuntimeException('Secondary close failure'));

        $remoteStorage = $this->createMock(Storage::class);
        $remoteStorage->method('getStream')->willReturn($stream);

        $factory = $this->createMock(Factory::class);
        $factory->method('create')->with('CustomS3')->willReturn($remoteStorage);

        $manager = new FileStorageManager($factory);

        $attachmentEntity = $this->createMock(AttachmentEntity::class);
        $attachmentEntity->method('getStorage')->willReturn('CustomS3');
        $attachmentEntity->method('getSourceId')->willReturn('remote-double-fail');

        try {
            $manager->getLocalFilePath($attachmentEntity);
            $this->fail('Expected primary RuntimeException.');
        } catch (RuntimeException $e) {
            $this->assertSame('Primary read failure', $e->getMessage());
        }

        $prop = new \ReflectionProperty(FileStorageManager::class, 'resourceMap');
        $this->assertSame([], $prop->getValue($manager));
    }

    private function createUploadDirWithOverridePath(FileManager $fileManager, string $overridePath): EspoUploadDir
    {
        return new class ($fileManager, $overridePath) extends EspoUploadDir {
            public function __construct(FileManager $fileManager, private string $overridePath)
            {
                parent::__construct($fileManager);
            }

            protected function getFilePath(Attachment $attachment): string
            {
                parent::getFilePath($attachment);

                return $this->overridePath;
            }
        };
    }

    public function testFileStorageManagerGetContentsClosesStreamOnSuccessAndFailure(): void
    {
        $okStream = $this->createMock(StreamInterface::class);
        $okStream->expects($this->once())->method('getContents')->willReturn('payload');
        $okStream->expects($this->once())->method('close');

        $failingStream = $this->createMock(StreamInterface::class);
        $failingStream->expects($this->once())
            ->method('getContents')
            ->willThrowException(new RuntimeException('Read interrupted'));
        $failingStream->expects($this->once())->method('close');

        $storage = $this->createMock(Storage::class);
        $storage->method('getStream')->willReturnOnConsecutiveCalls($okStream, $failingStream);

        $factory = $this->createMock(Factory::class);
        $factory->method('create')->with('CustomS3')->willReturn($storage);

        $manager = new FileStorageManager($factory);

        $attachmentEntity = $this->createMock(AttachmentEntity::class);
        $attachmentEntity->method('getStorage')->willReturn('CustomS3');
        $attachmentEntity->method('getSourceId')->willReturn('remote-2');

        $this->assertSame('payload', $manager->getContents($attachmentEntity));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Read interrupted');

        $manager->getContents($attachmentEntity);
    }
}
