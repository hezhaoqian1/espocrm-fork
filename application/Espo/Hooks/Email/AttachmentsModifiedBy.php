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

namespace Espo\Hooks\Email;

use Espo\Core\ApplicationState;
use Espo\Core\Hook\Hook\AfterMassRelate;
use Espo\Core\Hook\Hook\AfterRelate;
use Espo\Core\Hook\Hook\AfterUnrelate;
use Espo\Core\Hook\Hook\BeforeSave;
use Espo\Core\Name\Field;
use Espo\Core\Utils\DateTime as DateTimeUtil;
use Espo\Core\Utils\SystemUser;
use Espo\Entities\Email;
use Espo\ORM\Entity;
use Espo\ORM\EntityManager;
use Espo\ORM\Name\Attribute;
use Espo\ORM\Query\Select;
use Espo\ORM\Repository\Option\MassRelateOptions;
use Espo\ORM\Repository\Option\RelateOptions;
use Espo\ORM\Repository\Option\SaveOptions;
use Espo\ORM\Repository\Option\UnrelateOptions;
use WeakMap;

/**
 * Stamps Email.modifiedById when outgoing content relations (attachments, recipients)
 * are mutated via relation endpoints, and prevents system saves from overwriting an
 * existing non-system modifiedById back to system (which could otherwise escalate to
 * an admin createdById during SendScheduledEmails execution).
 *
 * @implements BeforeSave<Email>
 * @implements AfterRelate<Email>
 * @implements AfterUnrelate<Email>
 * @implements AfterMassRelate<Email>
 */
class AttachmentsModifiedBy implements BeforeSave, AfterRelate, AfterUnrelate, AfterMassRelate
{
    /** @var string[] */
    private const array OUTGOING_CONTENT_LINK_LIST = [
        'attachments',
        'toEmailAddresses',
        'ccEmailAddresses',
        'bccEmailAddresses',
        'replyToEmailAddresses',
    ];

    /** @var ?WeakMap<Entity, array<string, true>> */
    private static ?WeakMap $preStampedLinks = null;

    public function __construct(
        private EntityManager $entityManager,
        private ApplicationState $applicationState,
        private SystemUser $systemUser,
    ) {}

    /**
     * Marks an entity+link mutation as already handled by `Classes\RecordHooks\Email\BeforeLink`
     * so `afterRelate()`/`afterUnrelate()` does not re-stamp using `ApplicationState`
     * (which differs from the bound `$user` under `ServiceFactory::createForUser()`).
     *
     * @internal
     */
    public static function markLinkHandledByBeforeLink(Entity $entity, string $relationName): void
    {
        if (self::$preStampedLinks === null) {
            /** @var WeakMap<Entity, array<string, true>> $map */
            $map = new WeakMap();
            self::$preStampedLinks = $map;
        }

        $links = self::$preStampedLinks[$entity] ?? [];
        $links[$relationName] = true;
        self::$preStampedLinks[$entity] = $links;
    }

    private static function consumeLinkHandledByBeforeLink(Entity $entity, string $relationName): bool
    {
        if (self::$preStampedLinks === null || !isset(self::$preStampedLinks[$entity][$relationName])) {
            return false;
        }

        $links = self::$preStampedLinks[$entity];
        unset($links[$relationName]);

        if ($links === []) {
            unset(self::$preStampedLinks[$entity]);
        } else {
            self::$preStampedLinks[$entity] = $links;
        }

        return true;
    }

    public function beforeSave(Entity $entity, SaveOptions $options): void
    {
        if ($entity->isNew()) {
            return;
        }

        $modifiedByIdAttr = Field::MODIFIED_BY . 'Id';
        $newModifiedById = $entity->get($modifiedByIdAttr);
        $fetchedModifiedById = $entity->getFetched($modifiedByIdAttr);

        if (
            $this->isSystemUserId($newModifiedById) &&
            is_string($fetchedModifiedById) &&
            $fetchedModifiedById !== '' &&
            !$this->isSystemUserId($fetchedModifiedById)
        ) {
            $entity->set($modifiedByIdAttr, $fetchedModifiedById);

            $modifiedByNameAttr = Field::MODIFIED_BY . 'Name';

            if ($entity->hasFetched($modifiedByNameAttr)) {
                $entity->set($modifiedByNameAttr, $entity->getFetched($modifiedByNameAttr));
            } else {
                $entity->clear($modifiedByNameAttr);
            }
        }
    }

    /**
     * @param array<string, mixed> $columnData
     */
    public function afterRelate(
        Entity $entity,
        string $relationName,
        Entity $relatedEntity,
        array $columnData,
        RelateOptions $options
    ): void {
        if ($options->get('linkMultiple')) {
            return;
        }

        if (!in_array($relationName, self::OUTGOING_CONTENT_LINK_LIST, true)) {
            return;
        }

        if (self::consumeLinkHandledByBeforeLink($entity, $relationName)) {
            return;
        }

        $this->stampModifiedBy($entity->getId());
    }

    public function afterUnrelate(
        Entity $entity,
        string $relationName,
        Entity $relatedEntity,
        UnrelateOptions $options
    ): void {
        if ($options->get('linkMultiple')) {
            return;
        }

        if (!in_array($relationName, self::OUTGOING_CONTENT_LINK_LIST, true)) {
            return;
        }

        if (self::consumeLinkHandledByBeforeLink($entity, $relationName)) {
            return;
        }

        $this->stampModifiedBy($entity->getId());
    }

    /**
     * @param array<string, mixed> $columnData
     */
    public function afterMassRelate(
        Entity $entity,
        string $relationName,
        Select $query,
        array $columnData,
        MassRelateOptions $options
    ): void {
        if (!in_array($relationName, self::OUTGOING_CONTENT_LINK_LIST, true)) {
            return;
        }

        $this->stampModifiedBy($entity->getId());
    }

    private function stampModifiedBy(string $emailId): void
    {
        if (!$this->applicationState->hasUser()) {
            return;
        }

        $user = $this->applicationState->getUser();

        if ($user->isSystem()) {
            return;
        }

        $update = $this->entityManager
            ->getQueryBuilder()
            ->update()
            ->in(Email::ENTITY_TYPE)
            ->set([
                'modifiedById' => $user->getId(),
                'modifiedAt' => DateTimeUtil::getSystemNowString(),
            ])
            ->where([
                Attribute::ID => $emailId,
                Attribute::DELETED => false,
            ])
            ->build();

        $this->entityManager->getQueryExecutor()->execute($update);
    }

    private function isSystemUserId(mixed $id): bool
    {
        return is_string($id) && ($id === $this->systemUser->getId() || $id === SystemUser::NAME);
    }
}
