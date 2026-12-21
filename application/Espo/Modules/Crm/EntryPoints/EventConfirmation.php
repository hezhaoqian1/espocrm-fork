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

namespace Espo\Modules\Crm\EntryPoints;

use Espo\Core\Acl;
use Espo\Core\Acl\Exceptions\NotAvailable;
use Espo\Core\Acl\Exceptions\NotImplemented;
use Espo\Core\Acl\Table;
use Espo\Core\Api\Request;
use Espo\Core\Api\Response;
use Espo\Core\Di\InjectableFactoryAware;
use Espo\Core\Di\LogAware;
use Espo\Core\EntryPoint\EntryPoint;
use Espo\Core\EntryPoint\Traits\NoAuth;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\HookManager;
use Espo\Core\InjectableFactory;
use Espo\Core\Name\Field;
use Espo\Core\ORM\EntityManager;
use Espo\Core\ORM\Repository\Option\SaveOption;
use Espo\Core\Portal\Acl as PortalAcl;
use Espo\Core\Portal\AclManager as PortalAclManager;
use Espo\Core\Utils\Acl\UserAclManagerProvider;
use Espo\Core\Utils\Client\ActionRenderer;
use Espo\Core\Utils\Language;
use Espo\Core\Utils\Log;
use Espo\Core\Utils\Metadata;
use Espo\Entities\Note;
use Espo\Entities\UniqueId;
use Espo\Entities\User;
use Espo\Modules\Crm\Entities\Meeting;
use Espo\ORM\Entity;
use Espo\ORM\Repository\RDBRepository;

class EventConfirmation implements EntryPoint, InjectableFactoryAware, LogAware
{
    use NoAuth;

    private const NOTE_TYPE = 'EventConfirmation';

    private const ACTION_ACCEPT = 'accept';
    private const ACTION_DECLINE = 'decline';
    private const ACTION_TENTATIVE = 'tentative';

    private ?InjectableFactory $injectableFactory = null;
    private ?UserAclManagerProvider $userAclManagerProvider = null;
    private ?Log $log = null;

    public function __construct(
        private EntityManager $entityManager,
        private HookManager $hookManager,
        private ActionRenderer $actionRenderer,
        private Metadata $metadata,
        private Language $language
    ) {}

    public function setInjectableFactory(InjectableFactory $injectableFactory): void
    {
        $this->injectableFactory = $injectableFactory;
        $this->userAclManagerProvider = null;
    }

    public function setLog(Log $log): void
    {
        $this->log = $log;
    }

    /**
     * @throws BadRequest
     */
    public function run(Request $request, Response $response): void
    {
        $uid = $request->getQueryParam('uid') ?? null;
        $action = $request->getQueryParam('action') ?? null;

        if (!$uid) {
            throw new BadRequest("No uid.");
        }

        if (!in_array($action, [self::ACTION_ACCEPT, self::ACTION_DECLINE, self::ACTION_TENTATIVE], true)) {
            throw new BadRequest("Bad action.");
        }

        $this->setNoCacheHeaders($response);

        /** @var ?UniqueId $uniqueId */
        $uniqueId = $this->entityManager
            ->getRDBRepositoryByClass(UniqueId::class)
            ->where(['name' => $uid])
            ->findOne();

        if (!$uniqueId) {
            $this->renderNotFound($response);

            return;
        }

        $data = $uniqueId->getData();

        $eventType = $data->eventType ?? null;
        $eventId = $data->eventId ?? null;
        $inviteeType = $data->inviteeType ?? null;
        $inviteeId = $data->inviteeId ?? null;
        $link = $data->link ?? null;
        $sentDateStart = $data->dateStart ?? null;

        if (
            !self::isNonEmptyString($eventType) ||
            !self::isNonEmptyString($eventId) ||
            !self::isNonEmptyString($inviteeType) ||
            !self::isNonEmptyString($inviteeId) ||
            !self::isNonEmptyString($link) ||
            ($sentDateStart !== null && !is_string($sentDateStart))
        ) {
            $this->renderNotFound($response);

            return;
        }

        if (!$this->isValidConfirmationTarget($eventType, $inviteeType, $link)) {
            $this->renderNotFound($response);

            return;
        }

        $event = $this->entityManager->getEntityById($eventType, $eventId);
        $invitee = $this->entityManager->getEntityById($inviteeType, $inviteeId);

        if (!$event || !$invitee) {
            $this->renderNotFound($response);

            return;
        }

        $isRelated = $this->entityManager
            ->getRDBRepository($eventType)
            ->getRelation($event, $link)
            ->isRelated($invitee);

        if (!$isRelated) {
            $this->renderNotFound($response);

            return;
        }

        $inviteeAcl = null;

        if ($invitee instanceof User) {
            $inviteeAcl = $this->createInviteeAcl($invitee);

            if ($inviteeAcl === null || !$this->canReadEntityRecord($inviteeAcl, $event)) {
                $this->renderNotFound($response);

                return;
            }
        }

        $canReadEventName = $inviteeAcl === null ||
            $this->canReadEntityField($inviteeAcl, $eventType, Field::NAME);
        $canReadDateStart = $inviteeAcl === null ||
            $this->canReadEntityField($inviteeAcl, $eventType, 'dateStart');
        $canReadEventStatus = $inviteeAcl === null ||
            $this->canReadEntityField($inviteeAcl, $eventType, 'status');

        $eventStatus = $event->get('status');

        if (in_array($eventStatus, [Meeting::STATUS_HELD, Meeting::STATUS_NOT_HELD])) {
            $actionData = [
                'eventName' => $canReadEventName ? $event->get(Field::NAME) : null,
                'translatedEntityType' => $this->language->translateLabel($eventType, 'scopeNames'),
                'translatedStatus' => $canReadEventStatus
                    ? $this->language->translateOption($eventStatus, 'status', $eventType)
                    : null,
                'style' => $canReadEventStatus
                    ? $this->metadata->get(['entityDefs', $eventType, 'fields', 'status', 'style', $eventStatus])
                    : null,
            ];

            $this->actionRenderer->write(
                $response,
                ActionRenderer\Params
                    ::create('crm:controllers/event-confirmation', 'confirmEvent', $actionData)
            );

            return;
        }

        $status = match ($action) {
            self::ACTION_ACCEPT => Meeting::ATTENDEE_STATUS_ACCEPTED,
            self::ACTION_DECLINE => Meeting::ATTENDEE_STATUS_DECLINED,
            self::ACTION_TENTATIVE => Meeting::ATTENDEE_STATUS_TENTATIVE,
        };

        $actionData = [
            'eventName' => $event->get(Field::NAME),
            'eventType' => $event->getEntityType(),
            'eventId' => $event->getId(),
            'dateStart' => $event->get('dateStart'),
            'action' => $action,
            'status' => $status,
            'link' => $link,
            'inviteeType' => $invitee->getEntityType(),
            'inviteeId' => $invitee->getId(),
        ];

        $currentStatus = $this->entityManager
            ->getRDBRepository($eventType)
            ->getRelation($event, $link)
            ->getColumn($invitee, 'status');

        if ($currentStatus !== $status) {
            $this->entityManager
                ->getRDBRepository($eventType)
                ->getRelation($event, $link)
                ->updateColumns($invitee, ['status' => $status]);

            if ($this->metadata->get(['scopes', $eventType, 'stream'])) {
                $this->createNote($event, $invitee, $status);
            }

            $this->hookManager->process(
                $event->getEntityType(),
                'afterConfirmation',
                $event,
                [],
                $actionData
            );
        }

        $renderData = $actionData;
        $renderData['eventName'] = $canReadEventName ? $event->get(Field::NAME) : null;
        $renderData['dateStart'] = $canReadDateStart ? $event->get('dateStart') : null;
        $renderData['translatedEntityType'] = $this->language->translateLabel($eventType, 'scopeNames');
        $renderData['translatedStatus'] = $this->language->translateOption($status, 'acceptanceStatus', $eventType);
        $renderData['style'] = $this->metadata
            ->get(['entityDefs', $eventType, 'fields', 'acceptanceStatus', 'style', $status]);
        $renderData['sentDateStart'] = $canReadDateStart ? $sentDateStart : null;
        $renderData['statusTranslation'] = $this->language->get([Meeting::ENTITY_TYPE, 'options', 'acceptanceStatus']);

        $this->actionRenderer->write(
            $response,
            ActionRenderer\Params
                ::create('crm:controllers/event-confirmation', 'confirmEvent', $renderData)
        );
    }

    private function createInviteeAcl(User $invitee): ?Acl
    {
        if (
            !$invitee->isFetched() ||
            !$invitee->hasId() ||
            !$invitee->has(User::FIELD_TYPE) ||
            !$invitee->isActive()
        ) {
            return null;
        }

        if ($this->userAclManagerProvider === null && $this->injectableFactory !== null) {
            $this->userAclManagerProvider = $this->injectableFactory->create(UserAclManagerProvider::class);
        }

        if ($this->userAclManagerProvider === null) {
            $this->log?->warning(
                'EventConfirmation: InjectableFactory is not set; failing closed on User invitee ACL checks.'
            );

            return null;
        }

        try {
            $aclManager = $this->userAclManagerProvider->get($invitee);
        } catch (NotAvailable) {
            return null;
        }

        if ($invitee->isPortal() && !$aclManager instanceof PortalAclManager) {
            return null;
        }

        $acl = $aclManager->createUserAcl($invitee);

        if ($invitee->isPortal() && !$acl instanceof PortalAcl) {
            return null;
        }

        return $acl;
    }

    private function canReadEntityRecord(Acl $acl, Entity $entity): bool
    {
        try {
            return $acl->checkEntityRead($entity);
        } catch (NotImplemented) {
            return false;
        }
    }

    private function canReadEntityField(Acl $acl, string $entityType, string $field): bool
    {
        if (!$acl->checkField($entityType, $field, Table::ACTION_READ)) {
            return false;
        }

        if (in_array($field, $acl->getScopeForbiddenFieldList($entityType, Table::ACTION_READ), true)) {
            return false;
        }

        if (in_array($field, $acl->getScopeForbiddenAttributeList($entityType, Table::ACTION_READ), true)) {
            return false;
        }

        return true;
    }

    private function setNoCacheHeaders(Response $response): void
    {
        $response
            ->setHeader('Cache-Control', 'no-store')
            ->setHeader('Pragma', 'no-cache');
    }

    private function renderNotFound(Response $response): void
    {
        $this->actionRenderer->write($response, ActionRenderer\Params::create('controllers/base', 'error404'));
    }

    /**
     * @phpstan-assert-if-true non-empty-string $value
     */
    private static function isNonEmptyString(mixed $value): bool
    {
        return is_string($value) && trim($value) !== '';
    }

    private function isValidConfirmationTarget(string $eventType, string $inviteeType, string $link): bool
    {
        if (
            !$this->entityManager->hasRepository($eventType) ||
            !$this->entityManager->getRepository($eventType) instanceof RDBRepository ||
            !$this->entityManager->hasRepository($inviteeType)
        ) {
            return false;
        }

        if (
            !$this->metadata->get(['scopes', $eventType, 'activity']) &&
            !$this->metadata->get(['scopes', $eventType, 'calendar'])
        ) {
            return false;
        }

        if (!is_array($this->metadata->get(['entityDefs', $eventType, 'fields', 'status']))) {
            return false;
        }

        $linkDefs = $this->metadata->get(['entityDefs', $eventType, 'links', $link]);

        if (!is_array($linkDefs)) {
            return false;
        }

        if (($linkDefs['entity'] ?? null) !== $inviteeType) {
            return false;
        }

        if (($linkDefs['type'] ?? null) !== 'hasMany') {
            return false;
        }

        if (!is_array($linkDefs['additionalColumns']['status'] ?? null)) {
            return false;
        }

        return true;
    }

    private function createNote(Entity $entity, Entity $invitee, string $status): void
    {
        $options = $invitee->getEntityType() === User::ENTITY_TYPE ?
            [SaveOption::CREATED_BY_ID => $invitee->getId()] :
            [];

        $style = $this->metadata
            ->get(['entityDefs', $entity->getEntityType(), 'fields', 'acceptanceStatus', 'style', $status]);

        $this->entityManager->createEntity(Note::ENTITY_TYPE, [
            'type' => self::NOTE_TYPE,
            'parentId' => $entity->getId(),
            'parentType' => $entity->getEntityType(),
            'relatedId' => $invitee->getId(),
            'relatedType' => $invitee->getEntityType(),
            'data' => [
                'status' => $status,
                'style' => $style,
            ],
        ], $options);
    }
}
