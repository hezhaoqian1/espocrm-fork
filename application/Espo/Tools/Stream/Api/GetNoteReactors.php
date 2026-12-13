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
use Espo\Core\Di\ConfigAware;
use Espo\Core\Di\ConfigSetter;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Exceptions\NotFound;
use Espo\Core\Name\Field;
use Espo\Core\Record\EntityProvider;
use Espo\Core\Record\SearchParamsFetcher;
use Espo\Core\Select\SearchParams;
use Espo\Core\Select\SelectBuilderFactory;
use Espo\Core\Utils\Config;
use Espo\Core\Utils\Metadata;
use Espo\Entities\Note;
use Espo\Entities\User;
use Espo\Entities\UserReaction;
use Espo\ORM\EntityManager;
use Espo\ORM\Name\Attribute;
use Espo\ORM\Query\Part\Condition;
use Espo\ORM\Query\Part\Expression;
use Espo\ORM\Query\Part\Order;
use Espo\ORM\Query\Select as SelectQuery;
use Espo\ORM\Query\SelectBuilder;

/**
 * @noinspection PhpUnused
 */
class GetNoteReactors implements Action, ConfigAware
{
    use ConfigSetter;

    private const FIELD_REACTION_COUNTS = 'reactionCounts';

    public function __construct(
        private EntityProvider $entityProvider,
        private SearchParamsFetcher $searchParamsFetcher,
        private SelectBuilderFactory $selectBuilderFactory,
        private EntityManager $entityManager,
        private Acl $acl,
        private Metadata $metadata,
    ) {}

    public function process(Request $request): Response
    {
        $id = $request->getRouteParam('id');
        $type = $request->getRouteParam('type');

        if ($id === null || $id === '' || $type === null || $type === '') {
            throw new BadRequest();
        }

        if (
            !$this->acl->checkScope(User::ENTITY_TYPE, Table::ACTION_READ) ||
            !$this->acl->checkScope(Note::ENTITY_TYPE, Table::ACTION_READ)
        ) {
            throw new Forbidden("No read access.");
        }

        /** @var ?Config $config */
        $config = $this->config;

        if ($config !== null) {
            $rawAvailableReactions = $config->get('availableReactions', []);
            $availableReactions = is_array($rawAvailableReactions)
                ? array_values(array_filter(
                    $rawAvailableReactions,
                    static fn (mixed $item): bool => is_string($item) && $item !== ''
                ))
                : [];

            if (!in_array($type, $availableReactions, true)) {
                throw new Forbidden("Reaction type is not available.");
            }
        }

        $noteForbiddenAttributeList = $this->acl->getScopeForbiddenAttributeList(Note::ENTITY_TYPE);

        $canReadNoteReactions =
            $this->acl->checkField(Note::ENTITY_TYPE, Note::FIELD_POST) &&
            !in_array(Note::FIELD_POST, $noteForbiddenAttributeList, true) &&
            $this->acl->checkField(Note::ENTITY_TYPE, self::FIELD_REACTION_COUNTS) &&
            !in_array(self::FIELD_REACTION_COUNTS, $noteForbiddenAttributeList, true);

        if (!$canReadNoteReactions) {
            throw new Forbidden("No access to note reactions.");
        }

        try {
            $note = $this->entityProvider->getByClass(Note::class, $id);
        } catch (NotFound|Forbidden $e) {
            if (!$this->acl->checkAdmin()) {
                throw new Forbidden("No access to note reactions.");
            }

            throw $e;
        }

        if ($note->getType() !== Note::TYPE_POST) {
            throw new Forbidden("No access to note reactions.");
        }

        $searchParams = $this->searchParamsFetcher->fetch($request)->withSelect(null);

        $forbiddenAttributeList = $this->acl->getScopeForbiddenAttributeList(User::ENTITY_TYPE);

        $canReadName =
            $this->acl->checkField(User::ENTITY_TYPE, Field::NAME) &&
            !in_array(Field::NAME, $forbiddenAttributeList, true) &&
            $this->acl->checkField(User::ENTITY_TYPE, 'firstName') &&
            !in_array('firstName', $forbiddenAttributeList, true) &&
            $this->acl->checkField(User::ENTITY_TYPE, 'lastName') &&
            !in_array('lastName', $forbiddenAttributeList, true) &&
            $this->acl->checkField(User::ENTITY_TYPE, 'middleName') &&
            !in_array('middleName', $forbiddenAttributeList, true);

        $canReadUserName =
            $this->acl->checkField(User::ENTITY_TYPE, User::FIELD_USER_NAME) &&
            !in_array(User::FIELD_USER_NAME, $forbiddenAttributeList, true);

        $textFilter = $searchParams->getTextFilter();

        if ($textFilter !== null && $textFilter !== '') {
            $this->checkTextFilterAccess($forbiddenAttributeList, $canReadName, $canReadUserName);
        }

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

        $allowedOrderAttributes = [Attribute::ID];

        if ($canReadName) {
            $allowedOrderAttributes[] = Field::NAME;

            if (!in_array('firstName', $forbiddenAttributeList, true)) {
                $allowedOrderAttributes[] = 'firstName';
            }

            if (!in_array('lastName', $forbiddenAttributeList, true)) {
                $allowedOrderAttributes[] = 'lastName';
            }
        }

        if ($canReadUserName) {
            $allowedOrderAttributes[] = User::FIELD_USER_NAME;
        }

        $query = $queryBuilder->build();

        if ($this->hasDisallowedOrder($query, $allowedOrderAttributes)) {
            $direction = $searchParams->getOrder() === SearchParams::ORDER_DESC ?
                Order::DESC :
                Order::ASC;

            $queryBuilder->order([[Attribute::ID, $direction]]);

            $query = $queryBuilder->build();
        }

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

    /**
     * @param string[] $allowedOrderAttributes
     */
    private function hasDisallowedOrder(SelectQuery $query, array $allowedOrderAttributes): bool
    {
        foreach ($query->getOrder() as $order) {
            if (!in_array($order->getExpression()->getValue(), $allowedOrderAttributes, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param string[] $forbiddenAttributeList
     * @throws Forbidden
     */
    private function checkTextFilterAccess(
        array $forbiddenAttributeList,
        bool $canReadName,
        bool $canReadUserName,
    ): void {
        if (!$canReadName || !$canReadUserName) {
            throw new Forbidden("Text filter is not allowed.");
        }

        $textFilterFields = $this->metadata->get(
            ['entityDefs', User::ENTITY_TYPE, 'collection', 'textFilterFields']
        );

        if (!is_array($textFilterFields) || $textFilterFields === []) {
            $textFilterFields = [Field::NAME];
        }

        foreach ($textFilterFields as $field) {
            if (!is_string($field) || $field === '') {
                continue;
            }

            if (str_contains($field, '.')) {
                [$link, $foreignField] = explode('.', $field, 2);

                if (!$this->acl->checkLink(User::ENTITY_TYPE, $link)) {
                    throw new Forbidden("Text filter is not allowed.");
                }

                $foreignEntityType = $this->metadata->get(
                    ['entityDefs', User::ENTITY_TYPE, 'links', $link, 'entity']
                );

                if (
                    !is_string($foreignEntityType) ||
                    !$this->acl->tryCheck($foreignEntityType, Table::ACTION_READ) ||
                    !$this->acl->checkField($foreignEntityType, $foreignField) ||
                    in_array(
                        $foreignField,
                        $this->acl->getScopeForbiddenAttributeList($foreignEntityType),
                        true
                    )
                ) {
                    throw new Forbidden("Text filter is not allowed.");
                }

                continue;
            }

            if (
                !$this->acl->checkField(User::ENTITY_TYPE, $field) ||
                in_array($field, $forbiddenAttributeList, true)
            ) {
                throw new Forbidden("Text filter is not allowed.");
            }
        }
    }
}
