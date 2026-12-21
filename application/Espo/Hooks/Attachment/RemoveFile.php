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

namespace Espo\Hooks\Attachment;

use Espo\Core\Di\LogAware;
use Espo\Core\FileStorage\Manager as FileStorageManager;
use Espo\Core\FileStorage\Storages\EspoUploadDir;
use Espo\Core\Hook\Hook\AfterRemove;
use Espo\Core\Utils\File\Manager as FileManager;
use Espo\Core\Utils\Log;
use Espo\Core\Utils\Metadata;
use Espo\Entities\Attachment;
use Espo\ORM\Entity;
use Espo\ORM\EntityManager;
use Espo\ORM\Repository\Option\RemoveOptions;
use Throwable;

/**
 * @implements AfterRemove<Attachment>
 */
class RemoveFile implements AfterRemove, LogAware
{
    /** @var list<list<callable(): void>> */
    private static array $deferredStack = [];

    private ?Log $log = null;

    public function __construct(
        private Metadata $metadata,
        private EntityManager $entityManager,
        private FileManager $fileManager,
        private FileStorageManager $fileStorageManager
    ) {}

    public function setLog(Log $log): void
    {
        $this->log = $log;
    }

    /**
     * @internal
     */
    public static function beginDeferredScope(): void
    {
        self::$deferredStack[] = [];
    }

    /**
     * Clears queued callbacks in the active top scope (e.g. before a deadlock retry).
     *
     * @internal
     */
    public static function resetTopDeferredScope(): void
    {
        if (self::$deferredStack !== []) {
            self::$deferredStack[count(self::$deferredStack) - 1] = [];
        }
    }

    /**
     * Flushes deferred file removals after a committed DB transaction.
     * When nested, promotes callbacks to the enclosing scope.
     *
     * @internal
     */
    public static function flushDeferredScope(): void
    {
        $callbacks = array_pop(self::$deferredStack);

        if ($callbacks === null) {
            return;
        }

        if (self::$deferredStack !== []) {
            $topIndex = count(self::$deferredStack) - 1;

            foreach ($callbacks as $callback) {
                self::$deferredStack[$topIndex][] = $callback;
            }

            return;
        }

        foreach ($callbacks as $callback) {
            $callback();
        }
    }

    /**
     * Discards deferred file removals when a DB transaction rolls back.
     *
     * @internal
     */
    public static function discardDeferredScope(): void
    {
        array_pop(self::$deferredStack);
    }

    /**
     * @param Attachment $entity
     */
    public function afterRemove(Entity $entity, RemoveOptions $options): void
    {
        $transactionManager = $this->entityManager->getTransactionManager();

        if ($transactionManager->isStarted()) {
            $transactionManager->addAfterCommitCallback(
                function () use ($entity): void {
                    $this->removeFileIfUnreferenced($entity);
                }
            );

            return;
        }

        if (self::$deferredStack !== []) {
            $topIndex = count(self::$deferredStack) - 1;
            self::$deferredStack[$topIndex][] = function () use ($entity): void {
                $this->removeFileIfUnreferenced($entity);
            };

            return;
        }

        $this->removeFileIfUnreferenced($entity);
    }

    private function removeFileIfUnreferenced(Attachment $entity): void
    {
        $sourceId = $entity->getSourceId();
        $storage = $entity->getStorage() ?: EspoUploadDir::NAME;
        $isUploadDir = $storage === EspoUploadDir::NAME;
        $sourceIdMatch = $sourceId;

        if ($isUploadDir && is_string($sourceId) && $sourceId !== '') {
            $base = basename(str_replace('\\', '/', $sourceId));

            if ($base !== '' && $base !== '.' && $base !== '..' && $base !== $sourceId) {
                $sourceIdMatch = [$sourceId, $base];
            }
        }

        $orClause = [
            'sourceId' => $sourceIdMatch,
            'id' => $sourceIdMatch,
        ];

        $storageFilePath = $entity->get('storageFilePath');

        if (is_string($storageFilePath) && $storageFilePath !== '') {
            $orClause['storageFilePath'] = $storageFilePath;
        }

        $whereClause = [
            'OR' => $orClause,
        ];

        if ($isUploadDir) {
            $whereClause[] = [
                'OR' => [
                    ['storage' => EspoUploadDir::NAME],
                    ['storage' => null],
                    ['storage' => ''],
                ],
            ];
        } else {
            $whereClause['storage'] = $storage;
        }

        try {
            $duplicateCount = $this->entityManager
                ->getRDBRepositoryByClass(Attachment::class)
                ->where($whereClause)
                ->count();
        } catch (Throwable $e) {
            $this->log?->warning('Attachment RemoveFile failed to count references: ' . $e->getMessage());

            return;
        }

        if ($duplicateCount) {
            return;
        }

        if ($isUploadDir && (!is_string($sourceId) || $this->isUnsafeUploadSourceId($sourceId))) {
            return;
        }

        try {
            if ($this->fileStorageManager->exists($entity)) {
                $this->fileStorageManager->unlink($entity);
            }
        } catch (Throwable $e) {
            $this->log?->warning('Attachment RemoveFile failed to unlink stored file: ' . $e->getMessage());

            return;
        }

        try {
            $this->removeThumbs($entity);
        } catch (Throwable $e) {
            // Never abort subsequent TransactionManager afterCommit callbacks after DB commit.
            $this->log?->warning('Attachment RemoveFile failed to remove thumbnails: ' . $e->getMessage());
        }
    }

    private function isUnsafeUploadSourceId(string $sourceId): bool
    {
        return $sourceId === '' ||
            $sourceId === '.' ||
            $sourceId === '..' ||
            str_contains($sourceId, '/') ||
            str_contains($sourceId, '\\') ||
            str_contains($sourceId, "\0");
    }

    private function removeThumbs(Attachment $entity): void
    {
        /** @var string[] $typeList */
        $typeList = $this->metadata->get(['app', 'image', 'resizableFileTypeList']) ?? [];

        if (!in_array($entity->getType(), $typeList)) {
            return;
        }

        $sourceId = $entity->getSourceId();

        if (!is_string($sourceId) || $sourceId === '') {
            return;
        }

        $base = basename(str_replace('\\', '/', $sourceId));

        if ($base === '' || $base === '.' || $base === '..') {
            return;
        }

        // Flat local thumbnails live under data/upload/thumbs/<basename>_<size>; verify no other
        // active attachment (e.g. another directory in AwsS3 or another storage) shares this basename.
        $escapedBase = strtr($base, ['\\' => '\\\\', '%' => '\\%', '_' => '\\_']);
        $thumbRefCount = $this->entityManager
            ->getRDBRepositoryByClass(Attachment::class)
            ->where([
                'OR' => [
                    'id' => $base,
                    ['id*' => '%/' . $escapedBase],
                    ['id*' => '%\\\\' . $escapedBase],
                    'sourceId' => $base,
                    ['sourceId*' => '%/' . $escapedBase],
                    ['sourceId*' => '%\\\\' . $escapedBase],
                ],
            ])
            ->count();

        if ($thumbRefCount > 0) {
            return;
        }

        /** @var string[] $sizeList */
        $sizeList = array_keys($this->metadata->get(['app', 'image', 'sizes']) ?? []);

        foreach ($sizeList as $size) {
            $file = basename("{$base}_$size");

            $filePath = "data/upload/thumbs/$file";

            if ($this->fileManager->isFile($filePath)) {
                $this->fileManager->removeFile($filePath);
            }
        }
    }
}
