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

namespace Espo\Tools\Stream\Api;

use Espo\Core\Acl;
use Espo\Core\Acl\Table;
use Espo\Core\Api\Action;
use Espo\Core\Api\Request;
use Espo\Core\Api\Response;
use Espo\Core\Api\ResponseComposer;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Name\Field;
use Espo\Core\Record\EntityProvider;
use Espo\Core\Record\SearchParamsFetcher;
use Espo\Core\Select\SearchParams;
use Espo\Core\Select\SelectBuilderFactory;
use Espo\Entities\Note;
use Espo\Entities\User;
use Espo\Entities\UserReaction;
use Espo\ORM\EntityManager;
use Espo\ORM\Name\Attribute;
use Espo\ORM\Query\Part\Condition;
use Espo\ORM\Query\Part\Expression;
use Espo\ORM\Query\Part\Order;
use Espo\ORM\Query\SelectBuilder;

/**
 * @noinspection PhpUnused
 */
class GetNoteReactors implements Action
{
    public function __construct(
        private EntityProvider $entityProvider,
        private SearchParamsFetcher $searchParamsFetcher,
        private SelectBuilderFactory $selectBuilderFactory,
        private EntityManager $entityManager,
        private Acl $acl,
    ) {}

    public function process(Request $request): Response
    {
        $id = $request->getRouteParam('id') ?? throw new BadRequest();
        $type = $request->getRouteParam('type') ?? throw new BadRequest();

        if (!$this->acl->checkScope(User::ENTITY_TYPE, Table::ACTION_READ)) {
            throw new Forbidden("No read access.");
        }

        $note = $this->entityProvider->getByClass(Note::class, $id);
        $searchParams = $this->searchParamsFetcher->fetch($request)->withSelect(null);

        $forbiddenAttributeList = $this->acl->getScopeForbiddenAttributeList(User::ENTITY_TYPE);

        $canReadName =
            $this->acl->checkField(User::ENTITY_TYPE, Field::NAME) &&
            !in_array(Field::NAME, $forbiddenAttributeList, true);

        $canReadUserName =
            $this->acl->checkField(User::ENTITY_TYPE, User::FIELD_USER_NAME) &&
            !in_array(User::FIELD_USER_NAME, $forbiddenAttributeList, true);

        $selectAttributeList = [Attribute::ID];

        if ($canReadName) {
            $selectAttributeList[] = Field::NAME;
        }

        if ($canReadUserName) {
            $selectAttributeList[] = User::FIELD_USER_NAME;
        }

        $queryBuilder = $this->selectBuilderFactory
            ->create()
            ->from(User::ENTITY_TYPE)
            ->withSearchParams($searchParams)
            ->withStrictAccessControl()
            ->withDefaultOrder()
            ->buildQueryBuilder()
            ->select($selectAttributeList)
            ->where(
                Condition::in(
                    Expression::column(Attribute::ID),
                    SelectBuilder::create()
                        ->from(UserReaction::ENTITY_TYPE)
                        ->select('userId')
                        ->where([
                            'type' => $type,
                            'parentId' => $note->getId(),
                            'parentType' => $note->getEntityType(),
                        ])
                        ->build()
                )
            );

        if (!$canReadUserName) {
            $direction = $searchParams->getOrder() === SearchParams::ORDER_DESC ?
                Order::DESC :
                Order::ASC;

            $queryBuilder->order([[Attribute::ID, $direction]]);
        }

        $query = $queryBuilder->build();

        $repository = $this->entityManager->getRDBRepositoryByClass(User::class);

        $users = $repository->clone($query)->find();
        $count = $repository->clone($query)->count();

        $list = [];

        foreach ($users as $user) {
            if (!$canReadName) {
                $user->clear(Field::NAME);
            }

            if (!$canReadUserName) {
                $user->clear(User::FIELD_USER_NAME);
            }

            foreach ($forbiddenAttributeList as $attribute) {
                $user->clear($attribute);
            }

            $item = (object) [
                Attribute::ID => $user->getId(),
            ];

            if ($canReadName) {
                $item->name = $user->getName();
            }

            if ($canReadUserName) {
                $item->userName = $user->getUserName();
            }

            $list[] = $item;
        }

        return ResponseComposer::json([
            'list' => $list,
            'total' => $count,
        ]);
    }
}
