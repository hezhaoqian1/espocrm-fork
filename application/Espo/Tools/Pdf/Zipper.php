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

namespace Espo\Tools\Pdf;

use Espo\Core\Utils\Util;
use LogicException;
use RuntimeException;
use Throwable;
use ZipArchive;

class Zipper
{
    private ?string $filePath = null;
    /** @var array{string, string}[] */
    private array $itemList = [];

    public function __construct() {}

    public function __destruct()
    {
        $this->cleanupItemFiles();
    }

    /**
     * @return array<string, mixed>
     */
    public function __serialize(): array
    {
        throw new LogicException("Zipper cannot be serialized.");
    }

    /**
     * @param array<string, mixed> $data
     */
    public function __unserialize(array $data): void
    {
        throw new LogicException("Zipper cannot be unserialized.");
    }

    public function add(Contents $contents, string $name): void
    {
        $tempPath = tempnam(sys_get_temp_dir(), 'espo-pdf-zip-item');

        if ($tempPath === false) {
            throw new RuntimeException("Could not create a temp file.");
        }

        $fp = fopen($tempPath, 'w');

        if ($fp === false) {
            @unlink($tempPath);

            throw new RuntimeException("Could not open a temp file {$tempPath}.");
        }

        try {
            $written = fwrite($fp, $contents->getString());

            if ($written === false) {
                throw new RuntimeException("Could not write to a temp file {$tempPath}.");
            }
        } catch (Throwable $e) {
            fclose($fp);
            @unlink($tempPath);

            throw $e;
        }

        fclose($fp);

        $this->itemList[] = [$tempPath, Util::sanitizeFileName($name) . '.pdf'];
    }

    public function archive(): void
    {
        if ($this->itemList === []) {
            throw new LogicException("Cannot create an empty zip archive.");
        }

        $tempPath = tempnam(sys_get_temp_dir(), 'espo-pdf-zip');

        if ($tempPath === false) {
            throw new RuntimeException("Could not create a temp file.");
        }

        $archive = new ZipArchive();
        $opened = $archive->open($tempPath, ZipArchive::CREATE | ZipArchive::OVERWRITE);

        if ($opened !== true) {
            @unlink($tempPath);
            $this->cleanupItemFiles();

            throw new RuntimeException("Could not open zip archive '{$tempPath}' (code: {$opened}).");
        }

        $closeAttempted = false;

        try {
            foreach ($this->itemList as $item) {
                if (!$archive->addFile($item[0], $item[1])) {
                    throw new RuntimeException("Could not add file '{$item[1]}' to zip archive.");
                }
            }

            $closeAttempted = true;

            if (!$archive->close()) {
                throw new RuntimeException("Could not finalize zip archive '{$tempPath}'.");
            }
        } catch (Throwable $e) {
            if (!$closeAttempted) {
                $archive->close();
            }

            @unlink($tempPath);

            throw $e;
        } finally {
            $this->cleanupItemFiles();
        }

        $this->filePath = $tempPath;
    }

    private function cleanupItemFiles(): void
    {
        foreach ($this->itemList as $item) {
            if (is_file($item[0])) {
                @unlink($item[0]);
            }
        }

        $this->itemList = [];
    }

    public function getFilePath(): string
    {
        if (!$this->filePath) {
            throw new LogicException();
        }

        return $this->filePath;
    }
}
