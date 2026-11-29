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

use Espo\Core\ApplicationState;
use Espo\Core\Hook\Hook\AfterRemove;
use Espo\Core\Hook\Hook\AfterSave;
use Espo\Core\ORM\Repository\Option\RemoveOption;
use Espo\Core\ORM\Repository\Option\SaveOption;
use Espo\Core\Utils\DateTime as DateTimeUtil;
use Espo\Core\Utils\SystemUser;
use Espo\Entities\Attachment;
use Espo\Entities\Email;
use Espo\ORM\Entity;
use Espo\ORM\EntityManager;
use Espo\ORM\Name\Attribute;
use Espo\ORM\Repository\Option\RemoveOptions;
use Espo\ORM\Repository\Option\SaveOptions;
use WeakMap;

/**
 * Stamps `Email.modifiedById` when an `Attachment` bound to an `Email` (via `parent`
 * or `related`) is updated or deleted, with a scoped WeakMap handoff from
 * `Classes\RecordHooks\Attachment\BeforeUpdate`/`BeforeDelete` so `ServiceFactory::createForUser()`
 * actor precedence is preserved.
 *
 * @implements AfterSave<Attachment>
 * @implements AfterRemove<Attachment>
 */
class EmailModifiedBy implements AfterSave, AfterRemove
{
    /** @var ?WeakMap<Entity, ?string> */
    private static ?WeakMap $preStampedAttachments = null;

    /** @var list<list<Entity>> */
    private static array $scopeStack = [];

    public function __construct(
        private EntityManager $entityManager,
        private ApplicationState $applicationState,
        private SystemUser $systemUser,
    ) {}

    /**
     * @internal
     */
    public static function beginHookScope(): void
    {
        self::$scopeStack[] = [];
    }

    /**
     * @internal
     */
    public static function endHookScope(): void
    {
        $frame = array_pop(self::$scopeStack);

        if ($frame === null || self::$preStampedAttachments === null) {
            return;
        }

        foreach ($frame as $entity) {
            unset(self::$preStampedAttachments[$entity]);
        }
    }

    /**
     * @internal
     */
    public static function markAttachmentHandled(Entity $entity, ?string $boundUserId): void
    {
        if (self::$preStampedAttachments === null) {
            /** @var WeakMap<Entity, ?string> $map */
            $map = new WeakMap();
            self::$preStampedAttachments = $map;
        }

        self::$preStampedAttachments[$entity] = $boundUserId;

        if (self::$scopeStack !== []) {
            $topIndex = count(self::$scopeStack) - 1;
            self::$scopeStack[$topIndex][] = $entity;
        }
    }

    /**
     * @return array{bool, ?string}
     */
    private static function consumeAttachmentHandled(Entity $entity): array
    {
        if (self::$preStampedAttachments === null || !self::$preStampedAttachments->offsetExists($entity)) {
            return [false, null];
        }

        $boundUserId = self::$preStampedAttachments[$entity];
        unset(self::$preStampedAttachments[$entity]);

        return [true, $boundUserId];
    }

    public function afterSave(Entity $entity, SaveOptions $options): void
    {
        if ($entity->isNew() || $options->get(SaveOption::IMPORT)) {
            return;
        }

        $emailIdList = self::extractLinkedEmailIds($entity);

        if ($emailIdList === []) {
            return;
        }

        [$handled, $boundUserId] = self::consumeAttachmentHandled($entity);

        if ($handled) {
            if ($boundUserId !== null) {
                $this->stampEmailIds($emailIdList, $boundUserId);
            }

            return;
        }

        if (
            $options->get(SaveOption::SILENT) ||
            $options->get(SaveOption::SKIP_MODIFIED_BY)
        ) {
            return;
        }

        $actorId = $this->resolveActorId($options->get(SaveOption::MODIFIED_BY_ID));

        if ($actorId !== null) {
            $this->stampEmailIds($emailIdList, $actorId);
        }
    }

    public function afterRemove(Entity $entity, RemoveOptions $options): void
    {
        $emailIdList = self::extractLinkedEmailIds($entity);

        if ($emailIdList === []) {
            return;
        }

        [$handled, $boundUserId] = self::consumeAttachmentHandled($entity);

        if ($handled) {
            if ($boundUserId !== null) {
                $this->stampEmailIds($emailIdList, $boundUserId);
            }

            return;
        }

        if (
            $options->get(RemoveOption::SILENT) ||
            $options->get(SaveOption::SKIP_MODIFIED_BY)
        ) {
            return;
        }

        $actorId = $this->resolveActorId($options->get(RemoveOption::MODIFIED_BY_ID));

        if ($actorId !== null) {
            $this->stampEmailIds($emailIdList, $actorId);
        }
    }

    /**
     * @return string[]
     */
    public static function extractLinkedEmailIds(Entity $attachment): array
    {
        $ids = [];

        foreach (['parent', 'related'] as $prefix) {
            $type = $attachment->get($prefix . 'Type');
            $id = $attachment->get($prefix . 'Id');

            if ($type === Email::ENTITY_TYPE && is_string($id) && $id !== '') {
                $ids[] = $id;
            }

            $fetchedType = $attachment->getFetched($prefix . 'Type');
            $fetchedId = $attachment->getFetched($prefix . 'Id');

            if ($fetchedType === Email::ENTITY_TYPE && is_string($fetchedId) && $fetchedId !== '') {
                $ids[] = $fetchedId;
            }
        }

        $ids = array_values(array_unique($ids));
        sort($ids);

        return $ids;
    }

    private function resolveActorId(mixed $explicitUserId): ?string
    {
        if (is_string($explicitUserId) && $explicitUserId !== '') {
            return $this->isSystemUserId($explicitUserId) ? null : $explicitUserId;
        }

        if (!$this->applicationState->hasUser()) {
            return null;
        }

        $user = $this->applicationState->getUser();

        if ($user->isSystem()) {
            return null;
        }

        return $user->getId();
    }

    /**
     * @param string[] $emailIdList
     */
    private function stampEmailIds(array $emailIdList, string $userId): void
    {
        $update = $this->entityManager
            ->getQueryBuilder()
            ->update()
            ->in(Email::ENTITY_TYPE)
            ->set([
                'modifiedById' => $userId,
                'modifiedAt' => DateTimeUtil::getSystemNowString(),
            ])
            ->where([
                Attribute::ID => $emailIdList,
                Attribute::DELETED => false,
                'OR' => [
                    ['status!=' => Email::STATUS_SENDING],
                    ['status' => null],
                ],
            ])
            ->build();

        $this->entityManager->getQueryExecutor()->execute($update);
    }

    private function isSystemUserId(string $id): bool
    {
        return $id === $this->systemUser->getId() || $id === SystemUser::NAME;
    }
}
