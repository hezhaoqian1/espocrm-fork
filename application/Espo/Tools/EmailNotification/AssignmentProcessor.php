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

namespace Espo\Tools\EmailNotification;

use Espo\Core\Acl\Exceptions\NotImplemented;
use Espo\Core\Acl\Table;
use Espo\Core\AclManager;
use Espo\Core\Binding\Attributes\Qualify;
use Espo\Core\Htmlizer\HtmlizerFactory as HtmlizerFactory;
use Espo\Core\Mail\EmailSender as EmailSender;
use Espo\Core\Name\Field;
use Espo\Core\ORM\Entity;
use Espo\Core\ORM\Type\FieldType;
use Espo\Core\Utils\Config;
use Espo\Core\Utils\Language;
use Espo\Core\Utils\Language\LanguageFactory;
use Espo\Core\Utils\Log;
use Espo\Core\Utils\Metadata;
use Espo\Core\Utils\TemplateFileManager;
use Espo\Core\Utils\Util;
use Espo\Entities\Email;
use Espo\Entities\Preferences;
use Espo\Entities\User;
use Espo\ORM\EntityManager;
use Espo\ORM\Repository\RDBRepository;

use Exception;
use LogicException;

class AssignmentProcessor
{
    public function __construct(
        private EntityManager $entityManager,
        private HtmlizerFactory $htmlizerFactory,
        private EmailSender $emailSender,
        private Config $config,
        private TemplateFileManager $templateFileManager,
        private Metadata $metadata,
        #[Qualify(Language::QUALIFIER_DEFAULT)]
        private Language $language,
        private Log $log,
        private AclManager $aclManager,
        private LanguageFactory $languageFactory,
    ) {}

    public function process(AssignmentProcessorData $data): void
    {
        $userId = $data->getUserId();
        $assignerUserId = $data->getAssignerUserId();
        $entityId = $data->getEntityId();
        $entityType = $data->getEntityType();

        if (
            !$userId ||
            !$assignerUserId ||
            !$entityId ||
            !$entityType
        ) {
            throw new LogicException();
        }

        $user = $this->entityManager->getRDBRepositoryByClass(User::class)->getById($userId);

        if (!$user || !$user->isActive() || $user->isPortal()) {
            return;
        }

        if (!$this->entityManager->hasRepository($entityType)) {
            return;
        }

        $preferences = $this->entityManager->getEntityById(Preferences::ENTITY_TYPE, $userId);

        if (!$preferences) {
            return;
        }

        if (!$preferences->get('receiveAssignmentEmailNotifications')) {
            return;
        }

        $ignoreList = $preferences->get('assignmentEmailNotificationsIgnoreEntityTypeList') ?? [];

        if (in_array($entityType, $ignoreList)) {
            return;
        }

        $assignerUser = $this->entityManager->getEntityById(User::ENTITY_TYPE, $assignerUserId);

        $entity = $this->entityManager->getEntityById($entityType, $entityId);

        if (!$entity) {
            return;
        }

        if (!$assignerUser) {
            return;
        }

        if (!$entity instanceof Entity) {
            return;
        }

        $isAssigned = $entity->get('assignedUserId') === $userId ||
            (
                $entity->hasLinkMultipleField(Field::ASSIGNED_USERS) &&
                $this->entityManager->getRelation($entity, Field::ASSIGNED_USERS)->isRelated($user)
            );

        if (!$isAssigned) {
            return;
        }

        try {
            $hasAccess = $this->aclManager->checkEntityRead($user, $entity);
        } catch (NotImplemented) {
            $hasAccess = false;
        }

        if (!$hasAccess) {
            return;
        }

        $this->loadParentNameFields($entity, $user);

        $emailAddress = $user->get('emailAddress');

        if (!$emailAddress) {
            return;
        }

        /** @var Email $email */
        $email = $this->entityManager->getNewEntity(Email::ENTITY_TYPE);

        $subjectTpl = $this->templateFileManager->getTemplate('assignment', 'subject', $entity->getEntityType());
        $bodyTpl = $this->templateFileManager->getTemplate('assignment', 'body', $entity->getEntityType());

        $subjectTpl = str_replace(["\n", "\r"], '', $subjectTpl);

        $siteUrl = $this->config->get('siteUrl');
        $baseUrl = is_string($siteUrl) ? rtrim($siteUrl, '/') : '';
        $recordUrl = $baseUrl .
            '/#' . $entity->getEntityType() . '/view/' . $entity->getId();

        $prefLang = $preferences->get('language');
        $userLanguage = is_string($prefLang) && $prefLang !== '' ?
            $this->languageFactory->create($prefLang) :
            $this->language;

        $canReadAssigner =
            $this->aclManager->tryCheck($user, $assignerUser, Table::ACTION_READ) &&
            $this->canReadEntityName($user, User::ENTITY_TYPE);

        $templateData = [
            'userName' => $user->get(Field::NAME),
            'assignerUserName' => $canReadAssigner ? $assignerUser->get(Field::NAME) : '',
            'recordUrl' => $recordUrl,
            'entityType' => $userLanguage->translateLabel($entity->getEntityType(), 'scopeNames'),
        ];

        $templateData['entityTypeLowerFirst'] = Util::mbLowerCaseFirst($templateData['entityType']);

        $htmlizer = $this->htmlizerFactory->createForUser($user);

        $subject = $htmlizer->render(
            entity: $entity,
            template: $subjectTpl,
            additionalData: $templateData,
            skipLinks: true,
            skipInlineAttachmentHandling: true,
        );

        $body = $htmlizer->render(
            entity: $entity,
            template: $bodyTpl,
            additionalData: $templateData,
            skipLinks: true,
            skipInlineAttachmentHandling: true,
        );

        $email->set([
            'subject' => $subject,
            'body' => $body,
            'isHtml' => true,
            'to' => $emailAddress,
            'isSystem' => true,
            'parentId' => $entity->getId(),
            'parentType' => $entity->getEntityType(),
        ]);

        try {
            $this->emailSender->send($email);
        } catch (Exception $e) {
            $this->log->error('EmailNotification: [' . $e->getCode() . '] ' . $e->getMessage());
        }
    }

    private function loadParentNameFields(Entity $entity, User $user): void
    {
        $entityType = $entity->getEntityType();
        $fieldDefs = $this->metadata->get(['entityDefs', $entityType, 'fields'], []);
        $forbiddenFields = $this->aclManager->getScopeForbiddenFieldList($user, $entityType);
        $forbiddenLinks = $this->aclManager->getScopeForbiddenLinkList($user, $entityType);
        $forbiddenAttrs = $this->aclManager->getScopeForbiddenAttributeList($user, $entityType);

        foreach ($fieldDefs as $field => $defs) {
            if (!isset($defs['type']) || $defs['type'] != FieldType::LINK_PARENT) {
                continue;
            }

            if (
                !$this->aclManager->checkField($user, $entityType, $field, Table::ACTION_READ) ||
                !$this->aclManager->checkLink($user, $entityType, $field, Table::ACTION_READ) ||
                in_array($field, $forbiddenFields, true) ||
                in_array($field, $forbiddenLinks, true)
            ) {
                $entity->clear($field . 'Name');
                $entity->clear($field . 'Id');
                $entity->clear($field . 'Type');

                continue;
            }

            $isIdForbidden = in_array($field . 'Id', $forbiddenAttrs, true);
            $isTypeForbidden = in_array($field . 'Type', $forbiddenAttrs, true);
            $isNameForbidden = in_array($field . 'Name', $forbiddenAttrs, true);

            $parentType = $entity->get($field . 'Type');
            $parentId = $entity->get($field . 'Id');

            $isValidParent = is_string($parentType) &&
                $parentType !== '' &&
                is_string($parentId) &&
                $parentId !== '' &&
                $this->isValidRdbEntityType($parentType);

            $parentEntity = $isValidParent
                ? $this->entityManager->getEntityById($parentType, $parentId)
                : null;

            if (
                !$parentEntity ||
                !$this->aclManager->tryCheck($user, $parentEntity, Table::ACTION_READ)
            ) {
                $entity->clear($field . 'Name');
                $entity->clear($field . 'Id');
                $entity->clear($field . 'Type');

                continue;
            }

            if ($isIdForbidden) {
                $entity->clear($field . 'Id');
            }

            if ($isTypeForbidden) {
                $entity->clear($field . 'Type');
            }

            if ($isNameForbidden || $isIdForbidden || $isTypeForbidden) {
                $entity->clear($field . 'Name');

                continue;
            }

            if (!$this->canReadEntityName($user, $parentType)) {
                $entity->clear($field . 'Name');

                continue;
            }

            $entity->loadParentNameField($field);
        }
    }

    private function isValidRdbEntityType(string $entityType): bool
    {
        if (
            !$this->entityManager->hasRepository($entityType) ||
            !$this->entityManager->getRepository($entityType) instanceof RDBRepository
        ) {
            return false;
        }

        $defs = $this->entityManager->getDefs();

        if ($defs->hasEntity($entityType) && $defs->getEntity($entityType)->getParam('skipRebuild')) {
            return false;
        }

        return true;
    }

    private function canReadEntityName(User $user, string $entityType): bool
    {
        $forbiddenFields = $this->aclManager->getScopeForbiddenFieldList($user, $entityType);
        $forbiddenAttrs = $this->aclManager->getScopeForbiddenAttributeList($user, $entityType);

        if (
            !$this->aclManager->checkField($user, $entityType, Field::NAME, Table::ACTION_READ) ||
            in_array(Field::NAME, $forbiddenFields, true) ||
            in_array(Field::NAME, $forbiddenAttrs, true)
        ) {
            return false;
        }

        if (
            $entityType === Email::ENTITY_TYPE &&
            (
                !$this->aclManager->checkField($user, $entityType, 'subject', Table::ACTION_READ) ||
                in_array('subject', $forbiddenFields, true) ||
                in_array('subject', $forbiddenAttrs, true)
            )
        ) {
            return false;
        }

        if ($this->metadata->get(['entityDefs', $entityType, 'fields', Field::NAME, 'type']) === FieldType::PERSON_NAME) {
            $rawFormat = $this->config->get('personNameFormat');
            $format = is_string($rawFormat) && $rawFormat !== '' ? $rawFormat : 'firstLast';
            $nameParts = ($format === 'firstLast' || $format === 'lastFirst')
                ? ['firstName', 'lastName']
                : ['firstName', 'middleName', 'lastName'];

            foreach ($nameParts as $part) {
                if (
                    !$this->aclManager->checkField($user, $entityType, $part, Table::ACTION_READ) ||
                    in_array($part, $forbiddenFields, true) ||
                    in_array($part, $forbiddenAttrs, true)
                ) {
                    return false;
                }
            }
        }

        return true;
    }
}
