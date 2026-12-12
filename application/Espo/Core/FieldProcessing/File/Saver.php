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

namespace Espo\Core\FieldProcessing\File;

use Espo\Entities\Attachment;
use Espo\ORM\Entity;

use Espo\Core\FieldProcessing\Saver as SaverInterface;
use Espo\Core\FieldProcessing\Saver\Params;
use Espo\Core\ORM\EntityManager;
use Espo\Core\ORM\Repository\Option\SaveOption;

/**
 * @implements SaverInterface<Entity>
 */
class Saver implements SaverInterface
{
    public const string SAVE_OPTION_SKIP_REMOVE_PREVIOUS = 'skipFileRemovePrevious';

    private EntityManager $entityManager;

    /** @var array<string, string[]>*/
    private $fieldListMapCache = [];

    public function __construct(EntityManager $entityManager)
    {
        $this->entityManager = $entityManager;
    }

    public function process(Entity $entity, Params $params): void
    {
        $skipRemovePrevious = (bool) $params->getOption(self::SAVE_OPTION_SKIP_REMOVE_PREVIOUS);

        foreach ($this->getFieldList($entity->getEntityType()) as $name) {
            $this->processItem($entity, $name, $skipRemovePrevious);
        }
    }

    private function processItem(Entity $entity, string $name, bool $skipRemovePrevious = false): void
    {
        $attribute = $name . 'Id';

        if (!$entity->isAttributeChanged($attribute)) {
            return;
        }

        $id = $entity->get($attribute);

        if (!$id) {
            if (!$skipRemovePrevious) {
                $this->removePrevious($entity, $name, $attribute);
            }

            return;
        }

        $attachment = $this->entityManager->getEntityById(Attachment::ENTITY_TYPE, $id);

        if (!$attachment instanceof Attachment) {
            return;
        }

        if (!$this->canBindAttachment($entity, $name, $attachment)) {
            return;
        }

        $attachment->set([
            'relatedId' => $entity->getId(),
            'relatedType' => $entity->getEntityType(),
        ]);

        $parentId = $attachment->getParentId();
        $parentType = $attachment->getParentType();

        if (
            ($parentId === null || $parentId === '') &&
            $parentType === $entity->getEntityType()
        ) {
            $attachment->set('parentType', null);
        }

        $this->entityManager->saveEntity($attachment, [SaveOption::SKIP_MODIFIED_BY => true]);

        if ($entity->isNew()) {
            return;
        }

        if (!$skipRemovePrevious) {
            $this->removePrevious($entity, $name, $attribute);
        }
    }

    private function canBindAttachment(Entity $entity, string $name, Attachment $attachment): bool
    {
        if ($attachment->isBeingUploaded()) {
            return false;
        }

        $role = $attachment->getRole();

        if ($role !== null && $role !== '' && $role !== Attachment::ROLE_ATTACHMENT) {
            return false;
        }

        $targetField = $attachment->getTargetField();

        if ($targetField !== null && $targetField !== '' && $targetField !== $name) {
            return false;
        }

        $relatedType = $attachment->getRelatedType();
        $relatedId = $attachment->getRelatedId();
        $parentType = $attachment->getParentType();
        $parentId = $attachment->getParentId();

        $hasParentType = $parentType !== null && $parentType !== '';
        $hasParentId = $parentId !== null && $parentId !== '';
        $hasRelatedType = $relatedType !== null && $relatedType !== '';
        $hasRelatedId = $relatedId !== null && $relatedId !== '';

        $entityType = $entity->getEntityType();
        $entityId = $entity->getId();

        if ($hasParentId && ($parentType !== $entityType || $parentId !== $entityId)) {
            return false;
        }

        if ($hasParentType && !$hasParentId && $parentType !== $entityType) {
            return false;
        }

        if ($hasRelatedId && ($relatedType !== $entityType || $relatedId !== $entityId)) {
            return false;
        }

        if ($hasRelatedType && !$hasRelatedId && $relatedType !== $entityType) {
            return false;
        }

        return true;
    }

    private function removePrevious(Entity $entity, string $name, string $attribute): void
    {
        $previousId = $entity->getFetched($attribute);

        if (!$previousId) {
            return;
        }

        $previousAttachment = $this->entityManager->getEntityById(Attachment::ENTITY_TYPE, $previousId);

        if (!$previousAttachment instanceof Attachment) {
            return;
        }

        $role = $previousAttachment->getRole();

        if ($role !== null && $role !== '' && $role !== Attachment::ROLE_ATTACHMENT) {
            return;
        }

        $targetField = $previousAttachment->getTargetField();

        if ($targetField !== null && $targetField !== '' && $targetField !== $name) {
            return;
        }

        $relatedType = $previousAttachment->getRelatedType();
        $relatedId = $previousAttachment->getRelatedId();
        $parentType = $previousAttachment->getParentType();
        $parentId = $previousAttachment->getParentId();

        $hasParentType = $parentType !== null && $parentType !== '';
        $hasParentId = $parentId !== null && $parentId !== '';
        $hasRelatedType = $relatedType !== null && $relatedType !== '';
        $hasRelatedId = $relatedId !== null && $relatedId !== '';

        if (!$hasParentId && !$hasRelatedId) {
            return;
        }

        $entityType = $entity->getEntityType();
        $entityId = $entity->getId();

        if ($hasParentId && ($parentType !== $entityType || $parentId !== $entityId)) {
            return;
        }

        if ($hasParentType && !$hasParentId && $parentType !== $entityType) {
            return;
        }

        if ($hasRelatedId && ($relatedType !== $entityType || $relatedId !== $entityId)) {
            return;
        }

        if ($hasRelatedType && !$hasRelatedId && $relatedType !== $entityType) {
            return;
        }

        $this->entityManager->removeEntity($previousAttachment, [SaveOption::SKIP_MODIFIED_BY => true]);
    }

    /**
     * @return string[]
     */
    private function getFieldList(string $entityType): array
    {
        if (array_key_exists($entityType, $this->fieldListMapCache)) {
            return $this->fieldListMapCache[$entityType];
        }

        $entityDefs = $this->entityManager
            ->getDefs()
            ->getEntity($entityType);

        $list = [];

        foreach ($entityDefs->getRelationNameList() as $name) {
            $defs = $entityDefs->getRelation($name);

            $type = $defs->getType();

            if (!$defs->hasForeignEntityType()) {
                continue;
            }

            $foreignEntityType = $defs->getForeignEntityType();

            if ($type !== Entity::BELONGS_TO || $foreignEntityType !== 'Attachment') {
                continue;
            }


            if (!$entityDefs->hasAttribute($name . 'Id')) {
                continue;
            }

            $list[] = $name;
        }

        $this->fieldListMapCache[$entityType] = $list;

        return $list;
    }
}
