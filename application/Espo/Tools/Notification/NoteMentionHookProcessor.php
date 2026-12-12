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

use Espo\Core\Acl;
use Espo\Core\Acl\Permission;
use Espo\Core\Acl\Table;
use Espo\Core\Name\Field;
use Espo\ORM\EntityManager;
use Espo\Entities\User;
use Espo\Entities\Note;

use stdClass;

class NoteMentionHookProcessor
{
    public function __construct(
        private Service $service,
        private EntityManager $entityManager,
        private User $user,
        private Acl $acl,
        private AccessChecker $accessChecker,
    ) {}

    public function beforeSave(Note $note): void
    {
        if ($note->getType() !== Note::TYPE_POST) {
            return;
        }

        $this->process($note);
    }

    private function process(Note $note): void
    {
        $mentionData = (object) [];

        /** @var array<string, mixed> $previousMentions */
        $previousMentions = [];

        if (!$note->isNew()) {
            $rawPrevious = $note->getData()->mentions ?? null;

            if (is_object($rawPrevious)) {
                $previousMentions = get_object_vars($rawPrevious);
            }
        }

        $matches = null;

        preg_match_all('/(@[\w@.-]+)/', $note->getPost() ?? '', $matches);

        $mentionCount = 0;

        if (!empty($matches[0]) && is_array($matches[0])) {
            $mentionCount = $this->processMatches($matches[0], $note, $mentionData, $previousMentions);
        }

        $data = $note->getData();

        if ($mentionCount) {
            $data->mentions = $mentionData;
        } else {
            unset($data->mentions);
        }

        $note->setData($data);
    }

    /**
     * @param string[] $matchList
     * @param array<string, mixed> $previousMentions
     */
    private function processMatches(
        array $matchList,
        Note $note,
        stdClass $mentionData,
        array $previousMentions
    ): int {

        $mentionCount = 0;
        /** @var array<string, true> $seen */
        $seen = [];
        /** @var string[] $newMatchList */
        $newMatchList = [];

        foreach ($matchList as $item) {
            if (isset($seen[$item])) {
                continue;
            }

            $seen[$item] = true;

            if (array_key_exists($item, $previousMentions)) {
                $mentionData->$item = $previousMentions[$item];
                $mentionCount++;

                continue;
            }

            $newMatchList[] = $item;
        }

        if ($newMatchList === []) {
            return $mentionCount;
        }

        $forbiddenUserAttrs = $this->acl->getScopeForbiddenAttributeList(User::ENTITY_TYPE);
        $canReadUserIdentity =
            $this->acl->checkField(User::ENTITY_TYPE, Field::NAME) &&
            !in_array(Field::NAME, $forbiddenUserAttrs, true) &&
            !in_array('firstName', $forbiddenUserAttrs, true) &&
            !in_array('lastName', $forbiddenUserAttrs, true) &&
            $this->acl->checkField(User::ENTITY_TYPE, User::FIELD_USER_NAME) &&
            !in_array(User::FIELD_USER_NAME, $forbiddenUserAttrs, true);

        if (!$canReadUserIdentity) {
            return $mentionCount;
        }

        try {
            foreach ($newMatchList as $item) {
                $userName = substr($item, 1);

                $user = $this->entityManager
                    ->getRDBRepositoryByClass(User::class)
                    ->where([
                        'userName' => $userName,
                        'isActive' => true,
                    ])
                    ->findOne();

                if (!$user) {
                    continue;
                }

                if ($user->isPortal() || $user->isSystem() || $user->isApi()) {
                    continue;
                }

                if (!$this->acl->checkUserPermission($user, Permission::MENTION)) {
                    continue;
                }

                if (!$this->acl->tryCheck($user, Table::ACTION_READ)) {
                    continue;
                }

                $mentionData->$item = (object) [
                    'id' => $user->getId(),
                    'name' => $user->getName(),
                    'userName' => $user->getUserName(),
                    '_scope' => $user->getEntityType(),
                ];

                $mentionCount++;

                if ($user->getId() === $this->user->getId()) {
                    continue;
                }

                if (!$this->accessChecker->checkNote($user, $note)) {
                    continue;
                }

                $note->addNotifiedUserId($user->getId());

                $this->service->notifyAboutMentionInPost($user->getId(), $note);
            }
        } finally {
            $this->accessChecker->clearCache();
        }

        return $mentionCount;
    }
}
