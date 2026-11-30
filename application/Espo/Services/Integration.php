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

namespace Espo\Services;

use Closure;
use Espo\Core\Acl;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Exceptions\NotFound;
use Espo\Core\ORM\Type\FieldType;
use Espo\Core\Utils\Config;
use Espo\Core\Utils\Config\ConfigWriter;
use Espo\Core\Utils\Metadata;
use Espo\Entities\Integration as IntegrationEntity;
use Espo\Entities\User;
use Espo\ORM\Entity;
use Espo\ORM\EntityManager;
use Espo\ORM\Name\Attribute;
use PDOException;

use stdClass;

class Integration
{
    private const int MAX_DUPLICATE_KEY_ATTEMPTS = 4;
    public function __construct(
        private EntityManager $entityManager,
        private User $user,
        private Config $config,
        private ConfigWriter $configWriter,
        private Metadata $metadata,
        private ?Acl $acl = null,
    ) {}

    /**
     * @return void
     * @throws Forbidden
     */
    protected function processAccessCheck()
    {
        $isAdmin = $this->acl !== null ?
            $this->acl->checkAdmin() :
            $this->user->isEffectiveAdmin();

        if (!$isAdmin) {
            throw new Forbidden();
        }
    }

    /**
     * @throws Forbidden
     * @throws NotFound
     */
    public function read(string $id): Entity
    {
        $this->processAccessCheck();
        $this->assertCanonicalIntegrationId($id);

        /** @var ?IntegrationEntity $entity */
        $entity = $this->entityManager->getEntityById(IntegrationEntity::ENTITY_TYPE, $id);

        if (!$entity || $entity->getId() !== $id) {
            throw new NotFound();
        }

        $this->prepareEntity($entity);

        return $entity;
    }

    /**
     * @throws Forbidden
     * @throws NotFound
     */
    public function update(string $id, stdClass $data): Entity
    {
        $this->processAccessCheck();
        $this->assertCanonicalIntegrationId($id);

        $data = clone $data;

        if (property_exists($data, Attribute::ID)) {
            if (!is_string($data->id) || $data->id !== $id) {
                throw new Forbidden();
            }

            unset($data->id);
        }

        unset($data->deleted, $data->data);

        /** @var IntegrationEntity $entity */
        $entity = $this->runWithDuplicateKeyRetry(
            fn (): IntegrationEntity => $this->entityManager->getTransactionManager()->run(
                function () use ($id, $data): IntegrationEntity {
                    $repository = $this->entityManager->getRDBRepositoryByClass(IntegrationEntity::class);

                    $entity = $this->lockIntegrationWithDeleted($id);

                    if ($entity !== null && $entity->getId() !== $id) {
                        throw new NotFound();
                    }

                    if ($entity === null) {
                        $entity = $repository->getNew();
                        $entity->set(Attribute::ID, $id);
                    } else if ((bool) $entity->get(Attribute::DELETED)) {
                        $this->restoreDeletedIntegration($id);
                        $entity = $this->lockIntegrationWithDeleted($id);

                        if ($entity === null || $entity->getId() !== $id) {
                            throw new NotFound();
                        }
                    }

                    $entity->set($data);
                    $entity->set(Attribute::ID, $id);

                    $this->entityManager->saveEntity($entity);

                    $this->entityManager->getTransactionManager()->addAfterCommitCallback(
                        fn () => $this->syncIntegrationsConfig()
                    );

                    return $entity;
                }
            )
        );

        $this->prepareEntity($entity);

        return $entity;
    }

    private function syncIntegrationsConfig(): void
    {
        $lockDir = dirname($this->config->getConfigPath());

        if (!is_dir($lockDir)) {
            @mkdir($lockDir, 0775, true);
        }

        $lockPath = $lockDir . DIRECTORY_SEPARATOR . '.integration-config.lock';
        $lockHandle = @fopen($lockPath, 'c');

        if ($lockHandle !== false) {
            flock($lockHandle, LOCK_EX);
        }

        try {
            $this->config->update();

            $existingConfigData = $this->config->get('integrations');
            $configData = $existingConfigData instanceof stdClass ?
                clone $existingConfigData :
                (object) [];

            $canonicalMap = $this->metadata->get(['integrations']);
            $canonicalIds = is_array($canonicalMap) ? array_keys($canonicalMap) : [];

            $dbRows = $this->entityManager
                ->getRDBRepositoryByClass(IntegrationEntity::class)
                ->select([Attribute::ID, 'enabled'])
                ->where([Attribute::DELETED => false])
                ->find();

            $seenIds = [];

            foreach ($dbRows as $row) {
                $rowId = $row->getId();

                if ($canonicalIds !== [] && !in_array($rowId, $canonicalIds, true)) {
                    continue;
                }

                $configData->$rowId = (bool) $row->get('enabled');
                $seenIds[$rowId] = true;
            }

            foreach ($canonicalIds as $canonicalId) {
                if (!isset($seenIds[$canonicalId]) && property_exists($configData, $canonicalId)) {
                    $configData->$canonicalId = false;
                }
            }

            $this->configWriter->set('integrations', $configData);
            $this->configWriter->save();
        } finally {
            if ($lockHandle !== false) {
                flock($lockHandle, LOCK_UN);
                fclose($lockHandle);
            }
        }
    }

    private function lockIntegrationWithDeleted(string $id): ?IntegrationEntity
    {
        $query = $this->entityManager
            ->getQueryBuilder()
            ->select()
            ->from(IntegrationEntity::ENTITY_TYPE)
            ->where([Attribute::ID => $id])
            ->forUpdate()
            ->withDeleted()
            ->build();

        return $this->entityManager
            ->getRDBRepositoryByClass(IntegrationEntity::class)
            ->clone($query)
            ->findOne();
    }

    private function restoreDeletedIntegration(string $id): void
    {
        $update = $this->entityManager
            ->getQueryBuilder()
            ->update()
            ->in(IntegrationEntity::ENTITY_TYPE)
            ->set([
                Attribute::DELETED => false,
                'data' => null,
                'enabled' => false,
            ])
            ->where([Attribute::ID => $id])
            ->build();

        $this->entityManager->getQueryExecutor()->execute($update);
    }

    /**
     * @template T
     * @param Closure(): T $callback
     * @return T
     */
    private function runWithDuplicateKeyRetry(Closure $callback): mixed
    {
        $attempt = 0;

        while (true) {
            $attempt++;

            try {
                return $callback();
            } catch (PDOException $e) {
                if (
                    !$this->isDuplicateKeyException($e) ||
                    $attempt >= self::MAX_DUPLICATE_KEY_ATTEMPTS
                ) {
                    throw $e;
                }
            }
        }
    }

    private function isDuplicateKeyException(PDOException $e): bool
    {
        $sqlState = $e->errorInfo[0] ?? (string) $e->getCode();
        $driverCode = (int) ($e->errorInfo[1] ?? 0);

        return ($sqlState === '23000' && $driverCode === 1062) || $sqlState === '23505';
    }

    /**
     * Reject non-ASCII/padded/dot-path/unknown or case-variant IDs that would match
     * MariaDB/MySQL case-insensitively or PAD SPACE while missing case-sensitive
     * PHP metadata lookups (leaking FieldType::PASSWORD attributes or polluting config.php).
     *
     * @throws NotFound
     */
    private function assertCanonicalIntegrationId(string $id): void
    {
        if (preg_match('/\A[A-Za-z0-9_-]+\z/', $id) !== 1) {
            throw new NotFound();
        }

        $allIntegrations = $this->metadata->get('integrations') ?? [];

        if (!is_array($allIntegrations) || !array_key_exists($id, $allIntegrations)) {
            throw new NotFound();
        }
    }

    private function prepareEntity(IntegrationEntity $entity): void
    {
        /** @var array<string, array<string, mixed>> $fields */
        $fields = $this->metadata->get("integrations.{$entity->getId()}.fields") ?? [];

        foreach ($fields as $field => $fieldDefs) {
            $type = $fieldDefs['type'] ?? null;

            if ($type === FieldType::PASSWORD) {
                $entity->clear($field);
            }

            // @todo Clear readOnly.
        }
    }
}
