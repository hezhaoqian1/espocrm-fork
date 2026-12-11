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

namespace Espo\Core\Webhook;

use Espo\Core\AclManager;
use Espo\Core\Name\Field;
use Espo\Core\ORM\Entity;
use Espo\Core\ORM\EntityManager;
use Espo\Core\Utils\Cache\DataCacheAccess;
use Espo\Core\Utils\Config;
use Espo\Core\Utils\Event\Context;
use Espo\Core\Utils\Event\EventDispatcher;
use Espo\Core\Utils\FieldUtil;
use Espo\Core\Utils\Log;
use Espo\Core\Webhook\Events\UpdateGlobal;
use Espo\Entities\Webhook;
use Espo\Entities\WebhookEventQueueItem;
use Espo\ORM\Name\Attribute;
use stdClass;

/**
 * Processes events. Holds an information about existing events.
 */
class Manager
{
    private string $cacheKey = 'webhooks';

    private ?RestrictedAttributeProvider $restrictedAttributeProvider = null;

    /** @var string[] */
    protected $skipAttributeList = [
        Field::IS_FOLLOWED,
        Field::IS_STARRED,
        Field::FOLLOWERS . 'Ids',
        Field::FOLLOWERS . 'Names',
        Field::MODIFIED_AT,
        Field::MODIFIED_BY,
        Field::STREAM_UPDATED_AT,
        Field::VERSION_NUMBER,
    ];

    /**
     * @param DataCacheAccess<array<string, bool>> $dataCacheAccess
     */
    public function __construct(
        private Config $config,
        private EntityManager $entityManager,
        private FieldUtil $fieldUtil,
        private Log $log,
        private DataCacheAccess $dataCacheAccess,
        private EventDispatcher $eventDispatcher,
        private ?AclManager $aclManager = null,
    ) {

        $this->dataCacheAccess->init(
            key: $this->cacheKey,
            loader: fn () => $this->buildData(),
        );

        $this->eventDispatcher->subscribe(UpdateGlobal::class, function (UpdateGlobal $event, Context $context) {
            if ($context->isLocal) {
                return;
            }

            $this->dataCacheAccess->reset();
        });
    }

    /**
     * @return array<string, bool>
     */
    private function buildData(): array
    {
        $data = [];

        $list = $this->entityManager
            ->getRDBRepositoryByClass(Webhook::class)
            ->select(['event'])
            ->group(['event'])
            ->where([
                'isActive' => true,
                'event!=' => null,
            ])
            ->find();

        foreach ($list as $webhook) {
            $event = $webhook->getEvent();

            $data[$event] = true;
        }

        return $data;
    }

    /**
     * Add an event. To cache the information that at least one webhook for this event exists.
     */
    public function addEvent(string $event): void
    {
        $data = $this->dataCacheAccess->get();

        $data[$event] = true;

        $this->dataCacheAccess->set($data);
        $this->dataCacheAccess->store();

        $this->eventDispatcher->dispatch(new UpdateGlobal());
    }

    /**
     * Remove an event. If no webhooks with this event left, then it will be removed from the cache.
     */
    public function removeEvent(string $event): void
    {
        $one = !$this->entityManager
            ->getRDBRepositoryByClass(Webhook::class)
            ->select([Attribute::ID])
            ->where([
                'event' => $event,
                'isActive' => true,
            ])
            ->findOne();

        if (!$one) {
            return;
        }

        $data = $this->dataCacheAccess->get();

        unset($data[$event]);

        $this->dataCacheAccess->set($data);
        $this->dataCacheAccess->store();

        $this->eventDispatcher->dispatch(new UpdateGlobal());
    }

    private function eventExists(string $event): bool
    {
        $data = $this->dataCacheAccess->get();

        return isset($data[$event]);
    }

    private function hasUpdateEvent(string $entityType): bool
    {
        $data = $this->dataCacheAccess->get();

        if ($data === []) {
            return false;
        }

        if ($data["$entityType.update"] ?? false) {
            return true;
        }

        $fieldUpdatePrefix = "$entityType.fieldUpdate.";

        foreach ($data as $event => $exists) {
            if ($exists && str_starts_with($event, $fieldUpdatePrefix)) {
                return true;
            }
        }

        return false;
    }

    private function logDebugEvent(string $event, Entity $entity): void
    {
        $this->log->debug("Webhook: {event} on record {id}.", [
            'id' => $entity->getId(),
            'event' => $event,
        ]);
    }

    /**
     * Process 'create' event.
     */
    public function processCreate(Entity $entity, Options $options): void
    {
        $event = "{$entity->getEntityType()}.create";

        if (!$this->eventExists($event)) {
            return;
        }

        $data = clone $entity->getValueMap();

        foreach ($this->getRestrictedAttributeMap($entity->getEntityType()) as $attribute => $_) {
            unset($data->$attribute);
        }

        $item = $this->entityManager->getRDBRepositoryByClass(WebhookEventQueueItem::class)->getNew();

        $item
            ->setEvent($event)
            ->setTarget($entity)
            ->setData($data)
            ->setUserId($options->userId);

        $this->entityManager->saveEntity($item);

        $this->logDebugEvent($event, $entity);
    }

    /**
     * Process 'delete' event.
     */
    public function processDelete(Entity $entity, Options $options): void
    {
        $event = "{$entity->getEntityType()}.delete";

        if (!$this->eventExists($event)) {
            return;
        }

        $item = $this->entityManager->getRDBRepositoryByClass(WebhookEventQueueItem::class)->getNew();

        $item
            ->setEvent($event)
            ->setTarget($entity)
            ->setData(['id' => $entity->getId()])
            ->setUserId($options->userId);

        $this->entityManager->saveEntity($item);

        $this->logDebugEvent($event, $entity);
    }

    /**
     * Process 'update' event.
     */
    public function processUpdate(Entity $entity, Options $options): void
    {
        $entityType = $entity->getEntityType();

        if (!$this->hasUpdateEvent($entityType)) {
            return;
        }

        $event = "$entityType.update";

        $skipAttributeMap = array_fill_keys($this->skipAttributeList, true);
        $restrictedAttributeMap = null;

        $data = (object) [];

        foreach ($entity->getAttributeList() as $attribute) {
            if (!$entity->isAttributeChanged($attribute)) {
                continue;
            }

            if (isset($skipAttributeMap[$attribute])) {
                continue;
            }

            $restrictedAttributeMap ??= $this->getRestrictedAttributeMap($entityType);

            if (isset($restrictedAttributeMap[$attribute])) {
                continue;
            }

            $data->$attribute = $entity->get($attribute);
        }

        if (!count(get_object_vars($data))) {
            return;
        }

        $data->id = $entity->getId();

        if ($this->eventExists($event)) {
            $item = $this->entityManager->getRDBRepositoryByClass(WebhookEventQueueItem::class)->getNew();

            $item
                ->setEvent($event)
                ->setTarget($entity)
                ->setData($data)
                ->setUserId($options->userId);

            $this->entityManager->saveEntity($item);

            $this->logDebugEvent($event, $entity);
        }

        $this->processUpdateFields(
            $entity,
            $data,
            $options,
            $skipAttributeMap,
            $restrictedAttributeMap ?? $this->getRestrictedAttributeMap($entityType),
        );
    }

    /**
     * @param array<string, true> $skipAttributeMap
     * @param array<string, true> $restrictedAttributeMap
     */
    private function processUpdateFields(
        Entity $entity,
        stdClass $data,
        Options $options,
        array $skipAttributeMap,
        array $restrictedAttributeMap,
    ): void {
        $entityType = $entity->getEntityType();

        foreach ($this->fieldUtil->getEntityTypeFieldList($entityType) as $field) {
            $itemEvent = "$entityType.fieldUpdate.$field";

            if (
                !$this->eventExists($itemEvent) ||
                !$this->isFieldChanged($entity, $field, $data, $skipAttributeMap)
            ) {
                continue;
            }

            $this->processUpdateField($entity, $field, $itemEvent, $options, $skipAttributeMap, $restrictedAttributeMap);
        }
    }

    /**
     * @param array<string, true> $skipAttributeMap
     */
    private function isFieldChanged(Entity $entity, string $field, stdClass $data, array $skipAttributeMap): bool
    {
        $attributes = $this->fieldUtil->getActualAttributeList($entity->getEntityType(), $field);

        $isChanged = false;

        foreach ($attributes as $attribute) {
            if (isset($skipAttributeMap[$attribute])) {
                continue;
            }

            if (property_exists($data, $attribute)) {
                $isChanged = true;

                break;
            }
        }

        return $isChanged;
    }

    /**
     * @param array<string, true> $skipAttributeMap
     * @param array<string, true> $restrictedAttributeMap
     */
    private function processUpdateField(
        Entity $entity,
        string $field,
        string $itemEvent,
        Options $options,
        array $skipAttributeMap,
        array $restrictedAttributeMap,
    ): void {
        $itemData = (object) [];

        $itemData->id = $entity->getId();

        $attributeList = $this->fieldUtil->getAttributeList($entity->getEntityType(), $field);
        $hasNonIdAttribute = false;

        foreach ($attributeList as $attribute) {
            if (
                isset($skipAttributeMap[$attribute]) ||
                isset($restrictedAttributeMap[$attribute])
            ) {
                continue;
            }

            $itemData->$attribute = $entity->get($attribute);
            $hasNonIdAttribute = true;
        }

        if (!$hasNonIdAttribute) {
            return;
        }

        $item = $this->entityManager->getRDBRepositoryByClass(WebhookEventQueueItem::class)->getNew();

        $item
            ->setEvent($itemEvent)
            ->setTarget($entity)
            ->setData($itemData)
            ->setUserId($options->userId);

        $this->entityManager->saveEntity($item);

        $this->logDebugEvent($itemEvent, $entity);
    }

    /**
     * @return array<string, true>
     */
    private function getRestrictedAttributeMap(string $entityType): array
    {
        return $this->getRestrictedAttributeProvider()->getRestrictedAttributeMap($entityType);
    }

    private function getRestrictedAttributeProvider(): RestrictedAttributeProvider
    {
        return $this->restrictedAttributeProvider ??= new RestrictedAttributeProvider(
            $this->entityManager,
            $this->aclManager,
            $this->fieldUtil,
        );
    }
}
