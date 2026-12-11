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

namespace Espo\Modules\Crm\Hooks\TargetList;

use Espo\Core\ApplicationState;
use Espo\Core\Hook\Hook\AfterMassRelate;
use Espo\Core\Hook\Hook\AfterRelate;
use Espo\Core\Hook\Hook\AfterUnrelate;
use Espo\Core\Utils\DateTime as DateTimeUtil;
use Espo\Modules\Crm\Entities\MassEmail;
use Espo\Modules\Crm\Entities\TargetList;
use Espo\ORM\Entity;
use Espo\ORM\EntityManager;
use Espo\ORM\Name\Attribute;
use Espo\ORM\Query\Select;
use Espo\ORM\Repository\Option\MassRelateOptions;
use Espo\ORM\Repository\Option\RelateOptions;
use Espo\ORM\Repository\Option\UnrelateOptions;

/**
 * Stamps MassEmail.modifiedById when reverse relations (massEmails / massEmailsExcluding)
 * are mutated from TargetList endpoints.
 *
 * @implements AfterRelate<TargetList>
 * @implements AfterUnrelate<TargetList>
 * @implements AfterMassRelate<TargetList>
 */
class MassEmailsModifiedBy implements AfterRelate, AfterUnrelate, AfterMassRelate
{
    /** @var string[] */
    private const array MASS_EMAIL_LINK_LIST = [
        'massEmails',
        'massEmailsExcluding',
    ];

    public function __construct(
        private EntityManager $entityManager,
        private ApplicationState $applicationState,
    ) {}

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
        if (!in_array($relationName, self::MASS_EMAIL_LINK_LIST, true)) {
            return;
        }

        if (!$relatedEntity instanceof MassEmail) {
            return;
        }

        $this->stampModifiedByIds([$relatedEntity->getId()]);
    }

    public function afterUnrelate(
        Entity $entity,
        string $relationName,
        Entity $relatedEntity,
        UnrelateOptions $options
    ): void {
        if (!in_array($relationName, self::MASS_EMAIL_LINK_LIST, true)) {
            return;
        }

        if (!$relatedEntity instanceof MassEmail) {
            return;
        }

        $this->stampModifiedByIds([$relatedEntity->getId()]);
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
        if (!in_array($relationName, self::MASS_EMAIL_LINK_LIST, true)) {
            return;
        }

        $massEmailList = $this->entityManager
            ->getRDBRepositoryByClass(MassEmail::class)
            ->clone($query)
            ->select([Attribute::ID])
            ->find();

        $idList = [];

        foreach ($massEmailList as $massEmail) {
            $idList[] = $massEmail->getId();
        }

        $this->stampModifiedByIds($idList);
    }

    /**
     * @param string[] $massEmailIdList
     */
    private function stampModifiedByIds(array $massEmailIdList): void
    {
        if ($massEmailIdList === [] || !$this->applicationState->hasUser()) {
            return;
        }

        $user = $this->applicationState->getUser();

        if ($user->isSystem()) {
            return;
        }

        $update = $this->entityManager
            ->getQueryBuilder()
            ->update()
            ->in(MassEmail::ENTITY_TYPE)
            ->set([
                'modifiedById' => $user->getId(),
                'modifiedAt' => DateTimeUtil::getSystemNowString(),
            ])
            ->where([
                Attribute::ID => $massEmailIdList,
                Attribute::DELETED => false,
            ])
            ->build();

        $this->entityManager->getQueryExecutor()->execute($update);
    }
}
