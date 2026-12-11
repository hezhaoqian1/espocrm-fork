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

namespace Espo\Tools\Notification;

use Espo\Core\Acl\Exceptions\NotAvailable;
use Espo\Core\Acl\Exceptions\NotImplemented as AclNotImplemented;
use Espo\Core\Acl\Table;
use Espo\Core\AclManager;
use Espo\Core\Di\InjectableFactoryAware;
use Espo\Core\Field\LinkParent;
use Espo\Core\InjectableFactory;
use Espo\Core\Portal\AclManagerContainer as PortalAclManagerContainer;
use Espo\Core\Name\Field;
use Espo\Core\Utils\Acl\UserAclManagerProvider;
use Espo\Core\Utils\Id\RecordIdGenerator;
use Espo\Entities\Note;
use Espo\Entities\Notification;
use Espo\Entities\Portal;
use Espo\Entities\User;
use Espo\Entities\Email;
use Espo\Core\WebSocket\Submission;
use Espo\Core\Utils\DateTime as DateTimeUtil;
use Espo\Modules\Crm\Entities\CaseObj;
use Espo\ORM\Entity;
use Espo\ORM\EntityManager;
use Espo\ORM\Name\Attribute;
use Espo\Tools\Notification\HookProcessor\Params;
use stdClass;

class Service implements InjectableFactoryAware
{
    private ?InjectableFactory $injectableFactory = null;
    private ?PortalAclManagerContainer $portalAclManagerContainer = null;

    public function __construct(
        private EntityManager $entityManager,
        private AclManager $aclManager,
        private Submission $webSocketSubmission,
        private RecordIdGenerator $idGenerator,
        private ?UserAclManagerProvider $userAclManagerProvider = null,
    ) {}

    public function setInjectableFactory(InjectableFactory $injectableFactory): void
    {
        $this->injectableFactory = $injectableFactory;
    }

    public function notifyAboutMentionInPost(string $userId, Note $note): void
    {
        $notification = $this->entityManager->getRDBRepositoryByClass(Notification::class)->getNew();

        $notification
            ->setType(Notification::TYPE_MENTION_IN_POST)
            ->setData(['noteId' => $note->getId()])
            ->setUserId($userId)
            ->setRelated(LinkParent::fromEntity($note));

        $this->entityManager->saveEntity($notification);
    }

    /**
     * @param string[] $userIdList
     * @param ?Params $params Hook parameters. As of v9.2.0.
     * @param ?NoteNotifyParams $notifyParams Parameters. As of v10.0.1.
     */
    public function notifyAboutNote(
        array $userIdList,
        Note $note,
        ?Params $params = null,
        ?NoteNotifyParams $notifyParams = null,
    ): void {
        if ($userIdList === []) {
            return;
        }

        $related = null;
        $relatedType = $note->getRelatedType();
        $relatedId = $note->getRelatedId();

        if ($relatedType && $relatedId && $this->entityManager->hasRepository($relatedType)) {
            $related = $this->entityManager->getEntityById($relatedType, $relatedId);
        }

        $parent = null;
        $parentType = $note->getParentType();
        $parentId = $note->getParentId();

        if ($parentType && $parentId && $this->entityManager->hasRepository($parentType)) {
            $parent = $this->entityManager->getEntityById($parentType, $parentId);
        }

        $superParent = null;
        $isSuper = (bool) $notifyParams?->isSuper;

        if ($isSuper) {
            $superParentType = $note->getSuperParentType();
            $superParentId = $note->getSuperParentId();

            if ($superParentType && $superParentId && $this->entityManager->hasRepository($superParentType)) {
                $superParent = $this->entityManager->getEntityById($superParentType, $superParentId);
            }
        }

        $now = date(DateTimeUtil::SYSTEM_DATE_TIME_FORMAT);

        $collection = $this->entityManager->getCollectionFactory()->create();
        /** @var string[] $notifiedUserIdList */
        $notifiedUserIdList = [];

        $users = $this->entityManager
            ->getRDBRepositoryByClass(User::class)
            ->where([
                User::ATTR_IS_ACTIVE => true,
                Attribute::ID => $userIdList,
            ])
            ->find();

        foreach ($users as $user) {
            if (!$this->checkUserNoteAccess($user, $note, $parent, $related, $isSuper, $superParent)) {
                continue;
            }

            if ($note->getCreatedById() === $user->getId()) {
                continue;
            }

            if (
                $related instanceof Email &&
                $related->getSentBy()?->getId() === $user->getId()
            ) {
                continue;
            }

            if ($related instanceof Email && $related->get('createdById') === $user->getId()) {
                continue;
            }

            $actionId = $params?->actionId;

            $isFeatured = false;

            if ($this->isUserTargetAssignee($note, $user)) {
                $isFeatured = true;

                // Do not group notifications about assignment.
                $actionId = null;
            }

            $relatedParent = $parentType && $parentId ?
                LinkParent::create($parentType, $parentId) : null;

            if ($notifyParams?->isSuper) {
                $relatedParent = $note->getSuperParentType() && $note->getSuperParentId() ?
                    LinkParent::create($note->getSuperParentType(), $note->getSuperParentId()) : null;
            }

            $notification = $this->entityManager->getRDBRepositoryByClass(Notification::class)->getNew();

            $notification
                ->set(Attribute::ID, $this->idGenerator->generate())
                ->set(Field::CREATED_AT, $now)
                ->setData([Notification::DATE_ATTR_NOTE_ID => $note->getId()])
                ->setType(Notification::TYPE_NOTE)
                ->setUserId($user->getId())
                ->setRelated(LinkParent::fromEntity($note))
                ->setRelatedParent($relatedParent)
                ->setActionId($actionId)
                ->setIsFeatured($isFeatured);

            $collection[] = $notification;
            $notifiedUserIdList[] = $user->getId();
        }

        if (!count($collection)) {
            return;
        }

        $this->entityManager->getMapper()->massInsert($collection);

        foreach ($notifiedUserIdList as $userId) {
            $this->webSocketSubmission->submit('newNotification', $userId);
        }
    }

    /**
     * @throws NotAvailable
     */
    private function resolveUserAclManager(User $user): AclManager
    {
        if ($this->userAclManagerProvider === null && $this->injectableFactory !== null) {
            $this->userAclManagerProvider = $this->injectableFactory->create(UserAclManagerProvider::class);
        }

        if ($this->userAclManagerProvider !== null) {
            return $this->userAclManagerProvider->get($user);
        }

        if ($user->isPortal()) {
            throw new NotAvailable('UserAclManagerProvider is not available for portal user.');
        }

        return $this->aclManager;
    }

    private function checkPortalUserNoteAccess(
        User $user,
        Note $note,
        ?Entity $parent,
        ?Entity $related,
        bool $isSuper,
        ?Entity $superParent,
    ): bool {
        if ($note->isInternal()) {
            return false;
        }

        if ($isSuper && !$superParent) {
            return false;
        }

        $parentType = $note->getParentType();
        $parentId = $note->getParentId();
        $relatedType = $note->getRelatedType();
        $relatedId = $note->getRelatedId();

        if ($relatedType) {
            if (
                $relatedType !== Email::ENTITY_TYPE ||
                $parentType !== CaseObj::ENTITY_TYPE ||
                !$relatedId ||
                !$related
            ) {
                return false;
            }
        }

        if ($parentType && $parentId && !$parent) {
            return false;
        }

        if ($this->portalAclManagerContainer === null && $this->injectableFactory !== null) {
            $this->portalAclManagerContainer = $this->injectableFactory->create(PortalAclManagerContainer::class);
        }

        /** @var iterable<Portal> $activePortalList */
        $activePortalList = $this->entityManager
            ->getRDBRepositoryByClass(User::class)
            ->getRelation($user, 'portals')
            ->where(['isActive' => true])
            ->find();

        if ($this->portalAclManagerContainer !== null) {
            $notePortalIdList = (!$parentType || !$parentId) && $note->get('targetType') === Note::TARGET_PORTALS
                ? $note->getLinkMultipleIdList('portals')
                : [];

            foreach ($activePortalList as $portal) {
                $aclManager = $this->portalAclManagerContainer->get($portal);
                $portalUser = clone $user;
                $portalUser->set('portalId', $portal->getId());

                if (
                    $this->checkPortalUserNoteAccessWithAclManager(
                        $portalUser,
                        $aclManager,
                        $note,
                        $parent,
                        $related,
                        $isSuper,
                        $superParent,
                        $portal->getId(),
                        $notePortalIdList,
                    )
                ) {
                    return true;
                }
            }

            return false;
        }

        try {
            $aclManager = $this->resolveUserAclManager($user);
        } catch (NotAvailable) {
            return false;
        }

        $notePortalIdList = (!$parentType || !$parentId) && $note->get('targetType') === Note::TARGET_PORTALS
            ? $note->getLinkMultipleIdList('portals')
            : [];

        $hasActivePortal = false;
        $matchedPortalId = null;

        foreach ($activePortalList as $portal) {
            $hasActivePortal = true;

            if (in_array($portal->getId(), $notePortalIdList, true)) {
                $matchedPortalId = $portal->getId();
            }
        }

        if (!$hasActivePortal) {
            return false;
        }

        return $this->checkPortalUserNoteAccessWithAclManager(
            $user,
            $aclManager,
            $note,
            $parent,
            $related,
            $isSuper,
            $superParent,
            $matchedPortalId,
            $notePortalIdList,
        );
    }

    /**
     * @param string[] $notePortalIdList
     */
    private function checkPortalUserNoteAccessWithAclManager(
        User $user,
        AclManager $aclManager,
        Note $note,
        ?Entity $parent,
        ?Entity $related,
        bool $isSuper,
        ?Entity $superParent,
        ?string $portalId,
        array $notePortalIdList,
    ): bool {
        if ($isSuper && $superParent) {
            try {
                if (
                    !$aclManager->checkEntityStream($user, $superParent) ||
                    !$aclManager->checkEntityRead($user, $superParent)
                ) {
                    return false;
                }
            } catch (AclNotImplemented) {
                return false;
            }
        }

        $parentType = $note->getParentType();
        $parentId = $note->getParentId();
        $relatedType = $note->getRelatedType();

        if ($relatedType && $related) {
            if (
                !$aclManager->checkScope($user, Email::ENTITY_TYPE, Table::ACTION_READ) ||
                !$aclManager->tryCheck($user, $related, Table::ACTION_READ)
            ) {
                return false;
            }
        }

        if ($parentType && $parentId && $parent) {
            try {
                return $aclManager->checkEntityStream($user, $parent) &&
                    $aclManager->checkEntityRead($user, $parent);
            } catch (AclNotImplemented) {
                return false;
            }
        }

        if ($note->get('targetType') !== Note::TARGET_PORTALS) {
            return false;
        }

        return $portalId !== null && in_array($portalId, $notePortalIdList, true);
    }

    private function checkUserNoteAccess(
        User $user,
        Note $note,
        ?Entity $parent,
        ?Entity $related,
        bool $isSuper = false,
        ?Entity $superParent = null,
    ): bool {
        if ($user->isPortal()) {
            return $this->checkPortalUserNoteAccess($user, $note, $parent, $related, $isSuper, $superParent);
        }

        try {
            $aclManager = $this->resolveUserAclManager($user);
        } catch (NotAvailable) {
            return false;
        }

        if ($isSuper) {
            if (!$superParent) {
                return false;
            }

            try {
                if (
                    !$aclManager->checkEntityStream($user, $superParent) ||
                    !$aclManager->checkEntityRead($user, $superParent)
                ) {
                    return false;
                }
            } catch (AclNotImplemented) {
                return false;
            }
        }

        $parentType = $note->getParentType();
        $parentId = $note->getParentId();
        $relatedType = $note->getRelatedType();
        $relatedId = $note->getRelatedId();

        if (!$parentType && !$relatedType) {
            return $aclManager->tryCheck($user, $note, Table::ACTION_READ);
        }

        if ($relatedType) {
            if (!$aclManager->tryCheck($user, $relatedType, Table::ACTION_READ)) {
                return false;
            }

            if (
                $relatedId &&
                $this->entityManager->hasRepository($relatedType) &&
                (!$related || !$aclManager->tryCheck($user, $related, Table::ACTION_READ))
            ) {
                return false;
            }
        }

        if ($parentType) {
            if (!$aclManager->tryCheck($user, $parentType, Table::ACTION_READ)) {
                return false;
            }

            if ($parentId && $this->entityManager->hasRepository($parentType)) {
                if (!$parent) {
                    return false;
                }

                try {
                    if (
                        !$aclManager->checkEntityStream($user, $parent) ||
                        !$aclManager->checkEntityRead($user, $parent)
                    ) {
                        return false;
                    }
                } catch (AclNotImplemented) {
                    return false;
                }
            }
        }

        return true;
    }


    private function isUserTargetAssignee(Note $note, User $user): bool
    {
        if (!in_array($note->getType(), [Note::TYPE_ASSIGN, Note::TYPE_CREATE])) {
            return false;
        }

        $noteData = $note->getData();

        if (($noteData->{Note::DATA_ATTR_ASSIGNED_USER_ID} ?? null) === $user->getId()) {
            return true;
        }

        $assignedUsers = $noteData->{Note::DATA_ATTR_ASSIGNED_USERS} ??
            $noteData->{Note::DATA_ATTR_ADDED_ASSIGNED_USERS} ?? null;

        if (!is_array($assignedUsers)) {
            return false;
        }

        foreach ($assignedUsers as $item) {
            if (!$item instanceof stdClass) {
                continue;
            }

            if (($item->{Attribute::ID} ?? null) === $user->getId()) {
                return true;
            }
        }

        return false;
    }
}
