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

namespace Espo\Modules\Crm\Tools\KnowledgeBase;

use Espo\Core\Acl;
use Espo\Core\Acl\GlobalRestriction;
use Espo\Core\Acl\Table;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\Error;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Exceptions\NotFound;
use Espo\Core\Name\Field;
use Espo\Core\ORM\Repository\Option\SaveOption;
use Espo\Core\Record\ServiceContainer;
use Espo\Core\Select\SearchParams;
use Espo\Core\Select\SelectBuilderFactory;
use Espo\Entities\Attachment;
use Espo\Modules\Crm\Entities\KnowledgeBaseArticle;
use Espo\ORM\EntityManager;
use Espo\Repositories\Attachment as AttachmentRepository;
use Espo\Tools\Attachment\AccessChecker as AttachmentAccessChecker;
use Espo\Tools\Attachment\FieldData;
use stdClass;

class Service
{
    public function __construct(
        private EntityManager $entityManager,
        private AttachmentAccessChecker $attachmentAccessChecker,
        private ServiceContainer $serviceContainer,
        private SelectBuilderFactory $selectBuilderFactory,
        private Acl $acl,
    ) {}

    /**
     * Copy article attachments for re-using (e.g. in an email).
     *
     * @return Attachment[]
     * @throws NotFound
     * @throws Forbidden
     */
    public function copyAttachments(string $id, FieldData $fieldData): array
    {
        /** @var ?KnowledgeBaseArticle $entity */
        $entity = $this->serviceContainer
            ->get(KnowledgeBaseArticle::ENTITY_TYPE)
            ->getEntity($id);

        if (!$entity) {
            throw new NotFound();
        }

        if (!$this->acl->checkField(KnowledgeBaseArticle::ENTITY_TYPE, Field::ATTACHMENTS)) {
            return [];
        }

        $this->attachmentAccessChecker->check($fieldData);

        $list = [];

        foreach ($entity->getAttachmentIdList() as $attachmentId) {
            $attachment = $this->copyAttachment($attachmentId, $fieldData);

            if ($attachment) {
                $list[] = $attachment;
            }
        }

        return $list;
    }

    private function copyAttachment(string $attachmentId, FieldData $fieldData): ?Attachment
    {
        /** @var ?Attachment $attachment */
        $attachment = $this->entityManager
            ->getRDBRepositoryByClass(Attachment::class)
            ->getById($attachmentId);

        if (!$attachment || $attachment->isBeingUploaded()) {
            return null;
        }

        $copied = $this->getAttachmentRepository()->getCopiedAttachment($attachment);

        $copied->set('parentType', $fieldData->getParentType());
        $copied->set('relatedType', $fieldData->getRelatedType());
        $copied->setTargetField($fieldData->getField());
        $copied->setRole(Attachment::ROLE_ATTACHMENT);

        $this->getAttachmentRepository()->save($copied);

        return $copied;
    }

    private function getAttachmentRepository(): AttachmentRepository
    {
        /** @var AttachmentRepository */
        return $this->entityManager->getRepositoryByClass(Attachment::class);
    }

    /**
     * @throws NotFound
     * @throws Forbidden
     * @throws Error
     * @throws BadRequest
     */
    public function moveUp(string $id, SearchParams $params): void
    {
        /** @var ?KnowledgeBaseArticle $entity */
        $entity = $this->entityManager->getEntityById(KnowledgeBaseArticle::ENTITY_TYPE, $id);

        if (!$entity) {
            throw new NotFound();
        }

        if (!$this->acl->checkEntityEdit($entity)) {
            throw new Forbidden();
        }

        $this->checkOrderEditAccess();

        $currentIndex = $entity->getOrder();

        if (!is_int($currentIndex)) {
            throw new Error();
        }

        $query = $this->selectBuilderFactory
            ->create()
            ->from(KnowledgeBaseArticle::ENTITY_TYPE)
            ->withStrictAccessControl()
            ->withSearchParams($params)
            ->buildQueryBuilder()
            ->where([
                'order<' => $currentIndex,
            ])
            ->order([
                ['order', 'DESC'],
            ])
            ->limit()
            ->build();

        /** @var ?KnowledgeBaseArticle $previousEntity */
        $previousEntity = $this->entityManager
            ->getRDBRepositoryByClass(KnowledgeBaseArticle::class)
            ->clone($query)
            ->findOne();

        if (!$previousEntity) {
            return;
        }

        if (!$this->acl->checkEntityEdit($previousEntity)) {
            throw new Forbidden();
        }

        $previousOrder = $previousEntity->getOrder();

        if (!is_int($previousOrder)) {
            throw new Error();
        }

        $entity->set('order', $previousOrder);

        $previousEntity->set('order', $currentIndex);

        $this->entityManager->saveEntity($entity, [SaveOption::SILENT => true]);
        $this->entityManager->saveEntity($previousEntity, [SaveOption::SILENT => true]);
    }

    /**
     * @throws NotFound
     * @throws Forbidden
     * @throws Error
     * @throws BadRequest
     */
    public function moveDown(string $id, SearchParams $params): void
    {
        /** @var ?KnowledgeBaseArticle $entity */
        $entity = $this->entityManager->getEntityById(KnowledgeBaseArticle::ENTITY_TYPE, $id);

        if (!$entity) {
            throw new NotFound();
        }

        if (!$this->acl->checkEntityEdit($entity)) {
            throw new Forbidden();
        }

        $this->checkOrderEditAccess();

        $currentIndex = $entity->getOrder();

        if (!is_int($currentIndex)) {
            throw new Error();
        }

        $query = $this->selectBuilderFactory
            ->create()
            ->from(KnowledgeBaseArticle::ENTITY_TYPE)
            ->withStrictAccessControl()
            ->withSearchParams($params)
            ->buildQueryBuilder()
            ->where([
                'order>' => $currentIndex,
            ])
            ->order([
                ['order', 'ASC'],
            ])
            ->limit()
            ->build();

        /** @var ?KnowledgeBaseArticle $nextEntity */
        $nextEntity = $this->entityManager
            ->getRDBRepositoryByClass(KnowledgeBaseArticle::class)
            ->clone($query)
            ->findOne();

        if (!$nextEntity) {
            return;
        }

        if (!$this->acl->checkEntityEdit($nextEntity)) {
            throw new Forbidden();
        }

        $nextOrder = $nextEntity->getOrder();

        if (!is_int($nextOrder)) {
            throw new Error();
        }

        $entity->set('order', $nextOrder);

        $nextEntity->set('order', $currentIndex);

        $this->entityManager->saveEntity($entity, [SaveOption::SILENT => true]);
        $this->entityManager->saveEntity($nextEntity, [SaveOption::SILENT => true]);
    }

    /**
     * @throws NotFound
     * @throws Forbidden
     * @throws Error
     * @throws BadRequest
     */
    public function moveToTop(string $id, SearchParams $params): void
    {
        /** @var ?KnowledgeBaseArticle $entity */
        $entity = $this->entityManager->getEntityById(KnowledgeBaseArticle::ENTITY_TYPE, $id);

        if (!$entity) {
            throw new NotFound();
        }

        if (!$this->acl->checkEntityEdit($entity)) {
            throw new Forbidden();
        }

        $this->checkOrderEditAccess();

        $currentIndex = $entity->getOrder();

        if (!is_int($currentIndex)) {
            throw new Error();
        }

        $query = $this->selectBuilderFactory
            ->create()
            ->from(KnowledgeBaseArticle::ENTITY_TYPE)
            ->withStrictAccessControl()
            ->withSearchParams($params)
            ->buildQueryBuilder()
            ->where([
                'order<' => $currentIndex,
            ])
            ->order([
                ['order', 'ASC'],
            ])
            ->limit()
            ->build();

        /** @var ?KnowledgeBaseArticle $previousEntity */
        $previousEntity = $this->entityManager
            ->getRDBRepositoryByClass(KnowledgeBaseArticle::class)
            ->clone($query)
            ->findOne();

        if (!$previousEntity) {
            return;
        }

        $previousOrder = $previousEntity->getOrder();

        if (!is_int($previousOrder)) {
            throw new Error();
        }

        $entity->set('order', $previousOrder - 1);

        $this->entityManager->saveEntity($entity, [SaveOption::SILENT => true]);
    }

    /**
     * @throws NotFound
     * @throws Forbidden
     * @throws Error
     * @throws BadRequest
     */
    public function moveToBottom(string $id, SearchParams $params): void
    {
        /** @var ?KnowledgeBaseArticle $entity */
        $entity = $this->entityManager->getEntityById(KnowledgeBaseArticle::ENTITY_TYPE, $id);

        if (!$entity) {
            throw new NotFound();
        }

        if (!$this->acl->checkEntityEdit($entity)) {
            throw new Forbidden();
        }

        $this->checkOrderEditAccess();

        $currentIndex = $entity->getOrder();

        if (!is_int($currentIndex)) {
            throw new Error();
        }

        $query = $this->selectBuilderFactory
            ->create()
            ->from(KnowledgeBaseArticle::ENTITY_TYPE)
            ->withStrictAccessControl()
            ->withSearchParams($params)
            ->buildQueryBuilder()
            ->where([
                'order>' => $currentIndex,
            ])
            ->order([
                ['order', 'DESC'],
            ])
            ->limit()
            ->build();

        /** @var ?KnowledgeBaseArticle $nextEntity */
        $nextEntity = $this->entityManager
            ->getRDBRepositoryByClass(KnowledgeBaseArticle::class)
            ->clone($query)
            ->findOne();

        if (!$nextEntity) {
            return;
        }

        $nextOrder = $nextEntity->getOrder();

        if (!is_int($nextOrder)) {
            throw new Error();
        }

        $entity->set('order', $nextOrder + 1);

        $this->entityManager->saveEntity($entity, [SaveOption::SILENT => true]);
    }

    /**
     * @throws Forbidden
     */
    private function checkOrderEditAccess(): void
    {
        $scope = KnowledgeBaseArticle::ENTITY_TYPE;

        if (
            in_array('order', $this->acl->getScopeForbiddenFieldList($scope, Table::ACTION_READ), true) ||
            in_array('order', $this->acl->getScopeForbiddenAttributeList($scope, Table::ACTION_READ), true)
        ) {
            throw new Forbidden();
        }

        $isFieldEditForbidden = in_array(
            'order',
            $this->acl->getScopeForbiddenFieldList($scope, Table::ACTION_EDIT),
            true
        );
        $isAttributeEditForbidden = in_array(
            'order',
            $this->acl->getScopeForbiddenAttributeList($scope, Table::ACTION_EDIT),
            true
        );

        if (!$isFieldEditForbidden && !$isAttributeEditForbidden) {
            return;
        }

        // `entityAcl/KnowledgeBaseArticle.json` marks `order` as `readOnly: true` to block
        // direct generic record edits while still allowing dedicated reordering actions.
        // Reject unless the edit restriction originates solely from global `readOnly` metadata.
        $isFieldReadOnlyRestricted = !$isFieldEditForbidden || in_array(
            'order',
            $this->acl->getScopeRestrictedFieldList($scope, GlobalRestriction::TYPE_READ_ONLY),
            true
        );
        $isAttributeReadOnlyRestricted = !$isAttributeEditForbidden || in_array(
            'order',
            $this->acl->getScopeRestrictedAttributeList($scope, GlobalRestriction::TYPE_READ_ONLY),
            true
        );

        if (!$isFieldReadOnlyRestricted || !$isAttributeReadOnlyRestricted) {
            throw new Forbidden();
        }

        $strictTypeList = [GlobalRestriction::TYPE_FORBIDDEN];

        if (!$this->acl->checkAdmin()) {
            $strictTypeList[] = GlobalRestriction::TYPE_ONLY_ADMIN;
            $strictTypeList[] = GlobalRestriction::TYPE_NON_ADMIN_READ_ONLY;
        }

        if (
            in_array('order', $this->acl->getScopeRestrictedFieldList($scope, $strictTypeList), true) ||
            in_array('order', $this->acl->getScopeRestrictedAttributeList($scope, $strictTypeList), true)
        ) {
            throw new Forbidden();
        }

        $mapData = $this->acl->getMapData();

        $fieldTable = $mapData->fieldTable ?? null;
        $scopeFieldTable = $fieldTable instanceof stdClass ? ($fieldTable->$scope ?? null) : null;
        $orderFieldAccess = $scopeFieldTable instanceof stdClass ? ($scopeFieldTable->order ?? null) : null;

        if (
            $orderFieldAccess instanceof stdClass &&
            (
                ($orderFieldAccess->edit ?? null) === Table::LEVEL_NO ||
                ($orderFieldAccess->read ?? null) === Table::LEVEL_NO
            )
        ) {
            throw new Forbidden();
        }

        $quickAccess = $mapData->fieldTableQuickAccess ?? null;
        $scopeQuickAccess = $quickAccess instanceof stdClass ? ($quickAccess->$scope ?? null) : null;

        if ($scopeQuickAccess instanceof stdClass) {
            $quickFields = $scopeQuickAccess->fields ?? null;
            $quickFieldsEdit = $quickFields instanceof stdClass ? ($quickFields->edit ?? null) : null;
            $quickEditNoFields = $quickFieldsEdit instanceof stdClass ? ($quickFieldsEdit->no ?? []) : [];

            $quickAttributes = $scopeQuickAccess->attributes ?? null;
            $quickAttributesEdit = $quickAttributes instanceof stdClass ? ($quickAttributes->edit ?? null) : null;
            $quickEditNoAttributes = $quickAttributesEdit instanceof stdClass ? ($quickAttributesEdit->no ?? []) : [];

            if (
                (is_array($quickEditNoFields) && in_array('order', $quickEditNoFields, true)) ||
                (is_array($quickEditNoAttributes) && in_array('order', $quickEditNoAttributes, true))
            ) {
                throw new Forbidden();
            }
        }
    }
}
