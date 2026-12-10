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

use Espo\Core\FileStorage\Attachment;
use Espo\Core\FileStorage\Local;
use Espo\Core\FileStorage\Storage;
use Espo\Core\Utils\File\Manager as FileManager;
use Espo\Core\Utils\File\Exceptions\FileError;

use Psr\Http\Message\StreamInterface;
use GuzzleHttp\Psr7\Stream;

class EspoUploadDir implements Storage, Local
{
    public const NAME = 'EspoUploadDir';

    private const int STREAM_CHUNK_SIZE = 65536;
    private const int MAX_CONSECUTIVE_EMPTY_READS = 8;
    private const int WINDOWS_RENAME_RETRIES = 5;
    private const int WINDOWS_RENAME_RETRY_USLEEP = 10000;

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
        $filePath = $this->getFilePath($attachment);
        $tmpPath = dirname($filePath) . '/.tmp_' . bin2hex(random_bytes(16));

        $resource = null;
        $succeeded = false;

        try {
            if ($this->fileManager->checkCreateFile($tmpPath) === false) {
                throw new FileError("Could not store a file '$filePath'.");
            }

            if ($stream->isSeekable()) {
                $stream->rewind();
            }

            $resource = @fopen($tmpPath, 'wb');

            if ($resource === false) {
                $resource = null;

                throw new FileError("Could not open '$filePath' for writing.");
            }

            $emptyReads = 0;

            while (!$stream->eof()) {
                $chunk = $stream->read(self::STREAM_CHUNK_SIZE);

                if ($chunk === '') {
                    $emptyReads++;

                    if ($emptyReads >= self::MAX_CONSECUTIVE_EMPTY_READS) {
                        throw new FileError("Stream returned empty chunks without reaching EOF for '$filePath'.");
                    }

                    continue;
                }

                $emptyReads = 0;

                $written = fwrite($resource, $chunk);

                if ($written === false || $written !== strlen($chunk)) {
                    throw new FileError("Could not store a file '$filePath'.");
                }
            }

            if (!fflush($resource)) {
                throw new FileError("Could not flush file '$filePath'.");
            }

            $closed = fclose($resource);
            $resource = null;

            if (!$closed) {
                throw new FileError("Could not close file '$filePath'.");
            }

            $renamed = @rename($tmpPath, $filePath);

            if (!$renamed && PHP_OS_FAMILY === 'Windows') {
                for ($attempt = 0; $attempt < self::WINDOWS_RENAME_RETRIES; $attempt++) {
                    usleep(self::WINDOWS_RENAME_RETRY_USLEEP);

                    $renamed = @rename($tmpPath, $filePath);

                    if ($renamed) {
                        break;
                    }
                }
            }

            if (!$renamed) {
                throw new FileError("Could not store a file '$filePath'.");
            }

            $succeeded = true;
        } finally {
            if ($resource !== null) {
                fclose($resource);
            }

            if (!$succeeded && is_file($tmpPath)) {
                @unlink($tmpPath);
            }
        }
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
            preg_match('/\A\s|\s\z|\.\z/', $sourceId) !== 0 ||
            preg_match('/[\/\\\\\x00-\x1F\x7F<>:"|?*]/', $sourceId) !== 0 ||
            preg_match('/\A(?:CON|PRN|AUX|NUL|COM[1-9]|LPT[1-9]|CONIN\$|CONOUT\$)(?:\.|\z)/i', $sourceId) !== 0
        ) {
            throw new FileError("Invalid attachment source ID.");
        }

        return 'data/upload/' . $sourceId;
    }
}
