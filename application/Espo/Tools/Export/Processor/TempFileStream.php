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

namespace Espo\Tools\Export\Processor;

use GuzzleHttp\Psr7\Stream;
use GuzzleHttp\Psr7\StreamDecoratorTrait;
use LogicException;
use Psr\Http\Message\StreamInterface;
use RuntimeException;

/**
 * PSR-7 stream backed by a temporary file that is unlinked on close/destruction.
 */
class TempFileStream implements StreamInterface
{
    use StreamDecoratorTrait;

    private StreamInterface $stream;
    private bool $unlinkOnClose = true;

    public function __construct(private string $filePath)
    {
        $resource = fopen($this->filePath, 'rb');

        if ($resource === false) {
            throw new RuntimeException("Could not open temp file '{$this->filePath}'.");
        }

        $this->stream = new Stream($resource);
    }

    public function __destruct()
    {
        $this->close();
    }

    public function __clone(): void
    {
        throw new LogicException("TempFileStream cannot be cloned.");
    }

    /**
     * @return array<string, mixed>
     */
    public function __serialize(): array
    {
        throw new LogicException("TempFileStream cannot be serialized.");
    }

    /**
     * @param array<string, mixed> $data
     */
    public function __unserialize(array $data): void
    {
        throw new LogicException("TempFileStream cannot be unserialized.");
    }

    public function close(): void
    {
        $this->stream->close();

        if ($this->unlinkOnClose && is_file($this->filePath)) {
            $this->unlinkOnClose = false;
            @unlink($this->filePath);
        }
    }
}
