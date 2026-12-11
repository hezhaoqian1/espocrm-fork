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

namespace Espo\Tools\Dashboard;

use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Exceptions\NotFound;
use Espo\Core\Name\Field;
use Espo\Core\Utils\ObjectUtil;
use Espo\Entities\DashboardTemplate;
use Espo\Entities\Preferences;
use Espo\Entities\Team;
use Espo\Entities\User;
use Espo\ORM\Entity;
use Espo\Core\Acl;
use Espo\ORM\EntityManager;
use Espo\ORM\Name\Attribute;
use Espo\Repositories\Preferences as PreferencesRepository;
use stdClass;

class Service
{
    private const int BATCH_SIZE = 500;

    private EntityManager $entityManager;
    private ?User $user;
    private ?Acl $acl;

    public function __construct(
        EntityManager $entityManager,
        ?User $user = null,
        ?Acl $acl = null,
    ) {
        $this->entityManager = $entityManager;
        $this->user = $user;
        $this->acl = $acl;
    }

    /**
     * @param string[] $userIdList
     * @throws NotFound
     * @throws Forbidden
     */
    public function deployTemplateToUsers(string $id, array $userIdList, bool $append = false): void
    {
        $this->assertAdminAccess();

        /** @var ?DashboardTemplate $template */
        $template = $this->entityManager->getEntityById(DashboardTemplate::ENTITY_TYPE, $id);

        if (!$template || $template->getId() !== $id) {
            throw new NotFound();
        }

        if ($userIdList === []) {
            return;
        }

        $uniqueUserIdList = $this->getUniqueIdList($userIdList);
        $userMap = [];

        foreach (array_chunk($uniqueUserIdList, self::BATCH_SIZE) as $chunk) {
            $userList = $this->entityManager
                ->getRDBRepository(User::ENTITY_TYPE)
                ->select([Attribute::ID, User::ATTR_TYPE])
                ->where([
                    Attribute::ID => $chunk,
                ])
                ->find();

            foreach ($userList as $user) {
                $userMap["\0" . $user->getId()] = $user;
            }
        }

        foreach ($userIdList as $userId) {
            /** @var ?User $user */
            $user = $this->isValidId($userId) ? ($userMap["\0" . $userId] ?? null) : null;

            if (!$user || $user->getId() !== $userId) {
                throw new NotFound("User not found.");
            }

            if (!$this->isTargetUserAllowed($user)) {
                throw new Forbidden("Not allowed user type.");
            }
        }

        $sortedUserIdList = array_values(array_unique($userIdList));
        sort($sortedUserIdList, SORT_STRING);

        $this->entityManager->getTransactionManager()->run(
            function () use ($sortedUserIdList, $template, $append): void {
                $preferencesRepository = $this->entityManager->getRepository(Preferences::ENTITY_TYPE);

                foreach ($sortedUserIdList as $userId) {
                    if ($preferencesRepository instanceof PreferencesRepository) {
                        $preferencesRepository->clearCache($userId);
                        $preferences = $preferencesRepository->getByIdForUpdate($userId);
                    } else {
                        $preferences = $this->entityManager->getEntityById(Preferences::ENTITY_TYPE, $userId);
                    }

                    if (!$preferences) {
                        continue;
                    }

                    $this->applyTemplate($preferences, $template, $append);

                    $this->entityManager->saveEntity($preferences);
                }
            }
        );
    }

    /**
     * @throws Forbidden
     * @throws NotFound
     */
    public function deployTemplateToTeam(string $id, string $teamId, bool $append = false): void
    {
        $this->assertAdminAccess();

        /** @var ?DashboardTemplate $template */
        $template = $this->entityManager->getEntityById(DashboardTemplate::ENTITY_TYPE, $id);

        if (!$template || $template->getId() !== $id) {
            throw new NotFound();
        }

        $team = $this->entityManager->getEntityById(Team::ENTITY_TYPE, $teamId);

        if (!$team || $team->getId() !== $teamId) {
            throw new NotFound();
        }

        $userList = $this->entityManager
            ->getRDBRepository(User::ENTITY_TYPE)
            ->select([Attribute::ID, User::ATTR_TYPE])
            ->join(Field::TEAMS)
            ->distinct()
            ->where([
                Field::TEAMS . '.id' => $teamId,
            ])
            ->find();

        /** @var list<string> $targetUserIds */
        $targetUserIds = [];

        foreach ($userList as $user) {
            if (!$user instanceof User || !$this->isTargetUserAllowed($user)) {
                continue;
            }

            $targetUserIds[] = $user->getId();
        }

        $targetUserIds = array_values(array_unique($targetUserIds));
        sort($targetUserIds, SORT_STRING);

        if ($targetUserIds === []) {
            return;
        }

        $this->entityManager->getTransactionManager()->run(
            function () use ($targetUserIds, $template, $append): void {
                $preferencesRepository = $this->entityManager->getRepository(Preferences::ENTITY_TYPE);

                foreach ($targetUserIds as $userId) {
                    if ($preferencesRepository instanceof PreferencesRepository) {
                        $preferencesRepository->clearCache($userId);
                        $preferences = $preferencesRepository->getByIdForUpdate($userId);
                    } else {
                        $preferences = $this->entityManager->getEntityById(Preferences::ENTITY_TYPE, $userId);
                    }

                    if (!$preferences) {
                        continue;
                    }

                    $this->applyTemplate($preferences, $template, $append);

                    $this->entityManager->saveEntity($preferences);
                }
            }
        );
    }

    /**
     * @throws Forbidden
     */
    private function assertAdminAccess(): void
    {
        if ($this->acl !== null) {
            if (!$this->acl->checkAdmin()) {
                throw new Forbidden();
            }

            return;
        }

        if ($this->user !== null && !$this->user->isEffectiveAdmin()) {
            throw new Forbidden();
        }
    }

    private function isTargetUserAllowed(User $user): bool
    {
        if ($user->isPortal() || $user->isApi() || $user->isSystem()) {
            return false;
        }

        if ($user->isSuperAdmin() && $this->user !== null && !$this->user->isSuperAdmin()) {
            return false;
        }

        return true;
    }

    /**
     * @param array<mixed> $idList
     * @return string[]
     */
    private function getUniqueIdList(array $idList): array
    {
        $uniqueIdList = [];
        $seenMap = [];

        foreach ($idList as $id) {
            if (!is_string($id) || $id === '') {
                continue;
            }

            $key = "\0" . $id;

            if (isset($seenMap[$key])) {
                continue;
            }

            $seenMap[$key] = true;
            $uniqueIdList[] = $id;
        }

        return $uniqueIdList;
    }

    private function isValidId(mixed $id): bool
    {
        return is_string($id) && $id !== '';
    }

    private function applyTemplate(Entity $preferences, DashboardTemplate $template, bool $append): void
    {
        if (!$append) {
            $dashletsOptions = $template->get('dashletsOptions');

            if ($dashletsOptions instanceof stdClass) {
                $dashletsOptions = ObjectUtil::clone($dashletsOptions);
            }

            $preferences->setMultiple([
                'dashboardLayout' => $template->get('layout'),
                'dashletsOptions' => $dashletsOptions,
            ]);
        } else {
            $dashletsOptions = $preferences->get('dashletsOptions');

            if ($dashletsOptions instanceof stdClass) {
                $dashletsOptions = ObjectUtil::clone($dashletsOptions);
            } elseif (is_array($dashletsOptions)) {
                $dashletsOptions = ObjectUtil::clone((object) $dashletsOptions);
            } elseif (is_object($dashletsOptions)) {
                $dashletsOptions = clone $dashletsOptions;
            } else {
                $dashletsOptions = (object) [];
            }

            $dashboardLayout = $preferences->get('dashboardLayout');

            if (!is_array($dashboardLayout)) {
                $dashboardLayout = [];
            }

            $templateLayout = $template->get('layout');

            if (is_array($templateLayout)) {
                foreach ($templateLayout as $item) {
                    $exists = false;

                    foreach ($dashboardLayout as $k => $item2) {
                        if (isset($item->id) && isset($item2->id)) {
                            if ($item->id === $item2->id) {
                                $exists = true;
                                $dashboardLayout[$k] = $item;
                            }
                        }
                    }

                    if (!$exists) {
                        $dashboardLayout[] = $item;
                    }
                }
            }

            $templateDashletsOptions = $template->get('dashletsOptions');

            if (is_object($templateDashletsOptions)) {
                foreach (get_object_vars($templateDashletsOptions) as $id => $item) {
                    $dashletsOptions->$id = $item;
                }
            }

            $preferences->setMultiple([
                'dashboardLayout' => $dashboardLayout,
                'dashletsOptions' => $dashletsOptions,
            ]);
        }
    }
}
