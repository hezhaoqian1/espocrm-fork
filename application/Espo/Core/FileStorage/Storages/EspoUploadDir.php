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

namespace Espo\Core\FileStorage\Storages;

use Espo\Core\Exceptions\Conflict;
use Espo\Core\FileStorage\Attachment;
use Espo\Core\FileStorage\Local;
use Espo\Core\FileStorage\Storage;
use Espo\Core\Utils\File\Manager as FileManager;
use Espo\Core\Utils\File\Exceptions\FileError;

use Psr\Http\Message\StreamInterface;
use GuzzleHttp\Psr7\Stream;
use Throwable;

class EspoUploadDir implements Storage, Local
{

    public const NAME = 'EspoUploadDir';

    public function __construct(protected FileManager $fileManager)
    {}

    public function unlink(Attachment $attachment): void
    {
        $this->fileManager->unlink(
            $this->getFilePath($attachment)
        );
    }

    public function exists(Attachment $attachment): bool
    {
        $filePath = $this->getFilePath($attachment);

        return $this->fileManager->isFile($filePath);
    }

    public function getSize(Attachment $attachment): int
    {
        $filePath = $this->getFilePath($attachment);

        if (!$this->exists($attachment)) {
            throw new FileError("Could not get size for non-existing file '$filePath'.");
        }

        return $this->fileManager->getSize($filePath);
    }

    public function getStream(Attachment $attachment): StreamInterface
    {
        $filePath = $this->getFilePath($attachment);

        if (!$this->exists($attachment)) {
            throw new FileError("Could not get stream for non-existing '$filePath'.");
        }

        $resource = fopen($filePath, 'r');

        if ($resource === false) {
            throw new FileError("Could not open '$filePath'.");
        }

        return new Stream($resource);
    }

    public function putStream(Attachment $attachment, StreamInterface $stream): void
    {
        $this->putStreamInternal($attachment, $stream, false);
    }

    /**
     * Atomically store stream contents without overwriting an existing destination file.
     *
     * @throws Conflict
     * @throws FileError
     */
    public function putStreamExclusive(Attachment $attachment, StreamInterface $stream): void
    {
        $this->putStreamInternal($attachment, $stream, true);
    }

    /**
     * @throws Conflict
     * @throws FileError
     */
    private function putStreamInternal(Attachment $attachment, StreamInterface $stream, bool $exclusive): void
    {
        $filePath = $this->getFilePath($attachment);

        if ($stream->isSeekable()) {
            $stream->rewind();
        }

        $dir = dirname($filePath);

        if (!$this->fileManager->isDir($dir) && !$this->fileManager->mkdir($dir)) {
            throw new FileError("Could not create upload directory '$dir'.");
        }

        $tmpPath = tempnam($dir, '.upload-');

        if ($tmpPath === false) {
            throw new FileError("Could not create temp upload file in '$dir'.");
        }

        $fp = fopen($tmpPath, 'wb');

        if ($fp === false) {
            @unlink($tmpPath);

            throw new FileError("Could not open temp upload file '$tmpPath'.");
        }

        $closeAttempted = false;

        try {
            while (!$stream->eof()) {
                $chunk = $stream->read(65536);

                if ($chunk === '') {
                    break;
                }

                $written = fwrite($fp, $chunk);

                if ($written === false || $written !== strlen($chunk)) {
                    throw new FileError("Could not write to temp upload file '$tmpPath'.");
                }
            }

            $closeAttempted = true;

            if (!fclose($fp)) {
                throw new FileError("Could not close temp upload file '$tmpPath'.");
            }

            $this->fileManager->getPermissionUtils()->setDefaultPermissions($tmpPath);

            if ($exclusive) {
                $this->publishExclusive($tmpPath, $filePath);
            } elseif (!@rename($tmpPath, $filePath)) {
                throw new FileError("Could not store a file '$filePath'.");
            }
        } catch (Throwable $e) {
            if (!$closeAttempted) {
                @fclose($fp);
            }

            @unlink($tmpPath);

            if ($e instanceof Conflict || $e instanceof FileError) {
                throw $e;
            }

            throw new FileError("Could not store a file '$filePath': " . $e->getMessage(), 0, $e);
        }
    }

    /**
     * @throws Conflict
     * @throws FileError
     */
    private function publishExclusive(string $tmpPath, string $filePath): void
    {
        if ($this->createHardLink($tmpPath, $filePath)) {
            @unlink($tmpPath);

            return;
        }

        clearstatcache(true, $filePath);

        if (file_exists($filePath) || is_link($filePath)) {
            throw new Conflict("Attachment with this ID already exists.");
        }

        // Fallback for filesystems that do not support hard links: atomic O_CREAT|O_EXCL open.
        $destFp = @fopen($filePath, 'xb');

        if ($destFp === false) {
            clearstatcache(true, $filePath);

            if (file_exists($filePath) || is_link($filePath)) {
                throw new Conflict("Attachment with this ID already exists.");
            }

            throw new FileError("Could not store a file '$filePath'.");
        }

        $srcFp = @fopen($tmpPath, 'rb');

        if ($srcFp === false) {
            @fclose($destFp);
            @unlink($filePath);

            throw new FileError("Could not read temp upload file '$tmpPath'.");
        }

        try {
            if (stream_copy_to_stream($srcFp, $destFp) === false) {
                throw new FileError("Could not copy upload file to '$filePath'.");
            }
        } catch (Throwable $e) {
            @fclose($srcFp);
            @fclose($destFp);
            @unlink($filePath);

            throw $e;
        }

        @fclose($srcFp);

        if (!fclose($destFp)) {
            @unlink($filePath);

            throw new FileError("Could not close stored file '$filePath'.");
        }

        $this->fileManager->getPermissionUtils()->setDefaultPermissions($filePath);
        @unlink($tmpPath);
    }

    protected function createHardLink(string $tmpPath, string $filePath): bool
    {
        return @link($tmpPath, $filePath);
    }

    public function getLocalFilePath(Attachment $attachment): string
    {
        return $this->getFilePath($attachment);
    }

    /**
     * @return string
     * @throws FileError
     */
    protected function getFilePath(Attachment $attachment)
    {
        $sourceId = $attachment->getSourceId();

        if (
            $sourceId === '' ||
            $sourceId === '.' ||
            $sourceId === '..' ||
            str_contains($sourceId, '/') ||
            str_contains($sourceId, '\\') ||
            str_contains($sourceId, "\0")
        ) {
            throw new FileError("Invalid attachment source ID.");
        }

        $file = basename($sourceId);

        return 'data/upload/' . $file;
    }
}
