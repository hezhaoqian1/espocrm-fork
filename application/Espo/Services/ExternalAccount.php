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

use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\Error;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Exceptions\NotFound;
use Espo\Core\Exceptions\NotFoundSilent;
use Espo\Core\Record\Collection as RecordCollection;
use Espo\Core\Record\CreateParams;
use Espo\Core\Record\CreateResult;
use Espo\Core\Record\DeleteParams;
use Espo\Core\Record\DeleteResult;
use Espo\Core\Record\FindParams;
use Espo\Core\Record\ReadParams;
use Espo\Core\Record\ReadResult;
use Espo\Core\Record\UpdateParams;
use Espo\Core\Record\UpdateResult;
use Espo\Core\Select\SearchParams;
use Espo\Entities\ExternalAccount as ExternalAccountEntity;
use Espo\Entities\Integration as IntegrationEntity;
use Espo\Entities\User;
use Espo\ORM\Entity;
use Espo\ORM\Name\Attribute;
use Espo\Tools\ExternalAccount\OAuthService;
use Exception;
use stdClass;

/**
 * @extends Record<ExternalAccountEntity>
 */
class ExternalAccount extends Record
{
    /**
     * @return bool
     * @deprecated As of v10.0. Use `Espo\Tools\OAuthService`.
     * @todo Fix all usages.
     * @todo Remove in v11.0.
     */
    public function ping(string $integration, string $userId)
    {
        return $this->injectableFactory->create(OAuthService::class)->ping($integration, $userId);
    }

    /**
     * @throws NotFound
     * @throws Error
     * @throws Exception
     * @deprecated As of v10.0. Use `Espo\Tools\OAuthService`.
     * @todo Fix all usages.
     * @todo Remove in v11.0.
     */
    public function authorizationCode(string $integration, string $userId, string $code): void
    {
        $this->injectableFactory->create(OAuthService::class)->authorizationCode($integration, $userId, $code);
    }

    /** @var list<string> */
    private const array DEFAULT_SECRET_ATTRIBUTES = [
        'accessToken',
        'refreshToken',
    ];

    /**
     * @throws BadRequest
     * @throws Forbidden
     * @throws NotFound
     */
    public function read(string $id, ReadParams $params = new ReadParams()): ReadResult
    {
        $parts = explode('__', $id);

        if (
            count($parts) !== 2 ||
            $parts[0] === '' ||
            $parts[1] === '' ||
            preg_match('/\A[A-Za-z0-9_-]+\z/', $parts[0]) !== 1 ||
            trim($parts[1]) !== $parts[1]
        ) {
            throw new BadRequest("Invalid ExternalAccount ID.");
        }

        [$integration, $userId] = $parts;

        if (!$this->acl->checkScope(ExternalAccountEntity::ENTITY_TYPE)) {
            throw new Forbidden();
        }

        if ($this->user->getId() !== $userId && !$this->acl->checkAdmin()) {
            throw new Forbidden();
        }

        /** @var ?User $targetUser */
        $targetUser = $this->entityManager->getEntityById(User::ENTITY_TYPE, $userId);

        if (!$targetUser || $targetUser->getId() !== $userId) {
            throw new NotFoundSilent();
        }

        if ($targetUser->isSystem() || $targetUser->isPortal() || $targetUser->isApi()) {
            throw new Forbidden();
        }

        if ($targetUser->isSuperAdmin() && !$this->user->isSuperAdmin()) {
            throw new Forbidden();
        }

        $allIntegrations = $this->metadata->get('integrations') ?? [];

        if (is_array($allIntegrations)) {
            foreach (array_keys($allIntegrations) as $metaIntegration) {
                if (
                    is_string($metaIntegration) &&
                    strcasecmp($metaIntegration, $integration) === 0 &&
                    $metaIntegration !== $integration
                ) {
                    throw new NotFoundSilent();
                }
            }
        }

        if ($this->metadata->get(['integrations', $integration]) !== null) {
            if (!$this->metadata->get(['integrations', $integration, 'allowUserAccounts'])) {
                throw new Forbidden();
            }

            $userAccountAclScope = $this->metadata->get(['integrations', $integration, 'userAccountAclScope']);

            if (is_string($userAccountAclScope) && $userAccountAclScope !== '' && !$this->acl->checkScope($userAccountAclScope)) {
                throw new Forbidden();
            }
        } else {
            $dbIntegration = $this->entityManager
                ->getRDBRepositoryByClass(IntegrationEntity::class)
                ->getById($integration);

            if ($dbIntegration instanceof IntegrationEntity && !$dbIntegration->isNew() && $dbIntegration->getId() !== $integration) {
                throw new NotFoundSilent();
            }
        }

        $entity = $this->entityManager->getRDBRepositoryByClass(ExternalAccountEntity::class)->getById($id);

        if (!$entity || (!$entity->isNew() && $entity->getId() !== $id)) {
            throw new NotFoundSilent();
        }

        $entity->set(Attribute::ID, $id);

        $this->clearSecretAttributes($entity, $integration);

        return new ReadResult($entity);
    }

    public function prepareEntityForOutput(Entity $entity): void
    {
        parent::prepareEntityForOutput($entity);

        if ($entity instanceof ExternalAccountEntity && $entity->hasId()) {
            $parts = explode('__', $entity->getId());
            $integration = count($parts) === 2 ? $parts[0] : '';

            $this->clearSecretAttributes($entity, $integration);
        }
    }

    /**
     * @return RecordCollection<ExternalAccountEntity>
     */
    public function find(SearchParams $searchParams, ?FindParams $params = null): RecordCollection
    {
        throw new Forbidden();
    }

    public function create(stdClass $data, CreateParams $params = new CreateParams()): CreateResult
    {
        throw new Forbidden();
    }

    public function update(string $id, stdClass $data, UpdateParams $params = new UpdateParams()): UpdateResult
    {
        throw new Forbidden();
    }

    public function delete(string $id, DeleteParams $params = new DeleteParams()): DeleteResult
    {
        throw new Forbidden();
    }

    public function getDuplicateAttributes(string $id): stdClass
    {
        throw new Forbidden();
    }

    public function restoreDeleted(string $id): void
    {
        throw new Forbidden();
    }

    private function clearSecretAttributes(ExternalAccountEntity $entity, string $integration): void
    {
        /** @var list<string> $secretAttributeList */
        $secretAttributeList = $integration !== '' ?
            ($this->metadata->get(['integrations', $integration, 'externalAccountSecretAttributeList']) ?? []) :
            [];

        foreach (array_unique([...self::DEFAULT_SECRET_ATTRIBUTES, ...$secretAttributeList]) as $a) {
            $entity->clear($a);
        }
    }
}
