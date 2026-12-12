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

namespace Espo\Tools\EmailTemplate;

use Espo\Core\Templates\Entities\Person as PersonTemplate;
use Espo\Modules\Crm\Entities\Account;
use Espo\Modules\Crm\Entities\Contact;
use Espo\Modules\Crm\Entities\Lead;
use Espo\ORM\EntityManager;
use Espo\ORM\Entity;
use Espo\ORM\Repository\RDBRepository;
use Espo\Core\Acl\Exceptions\NotAvailable;
use Espo\Core\Acl\Exceptions\NotImplemented;
use Espo\Core\Acl\GlobalRestriction;
use Espo\Core\Acl\Table;
use Espo\Core\AclManager;
use Espo\Core\Di\InjectableFactoryAware;
use Espo\Core\InjectableFactory;
use Espo\Core\ORM\Repository\Option\SaveOption;
use Espo\Core\Record\Service as RecordService;
use Espo\Core\Record\ServiceContainer;
use Espo\Core\Record\ServiceFactory;
use Espo\Core\Utils\Acl\UserAclManagerProvider;
use Espo\Core\Utils\Config;
use Espo\Core\Utils\InlineAttachment\InlineAttachmentUtil;
use Espo\Core\Utils\Metadata;
use Espo\Core\FileStorage\Manager as FileStorageManager;
use Espo\Core\Entities\Person;
use Espo\Core\Htmlizer\HtmlizerFactory as HtmlizerFactory;
use Espo\Core\Htmlizer\Htmlizer;
use Espo\Entities\EmailTemplate;
use Espo\Entities\User;
use Espo\Entities\Attachment;
use Espo\Entities\EmailAddress;
use Espo\Repositories\EmailAddress as EmailAddressRepository;

use Exception;

class Processor implements InjectableFactoryAware
{
    private const string KEY_PARENT = 'Parent';

    private ?InjectableFactory $injectableFactory = null;

    /** @var string[] */
    private array $stripPlaceholderList = [
        '{Person.firstName}',
        '{Person.lastName}',
        '{Person.name}',
        '{Person.salutationName}',
    ];

    public function __construct(
        private Formatter $formatter,
        private EntityManager $entityManager,
        private AclManager $aclManager,
        private ServiceContainer $recordServiceContainer,
        private Config $config,
        private FileStorageManager $fileStorageManager,
        private User $user,
        private HtmlizerFactory $htmlizerFactory,
        private PlaceholdersProvider $placeholdersProvider,
        private EntityMapProvider $entityMapProvider,
        private ?UserAclManagerProvider $userAclManagerProvider = null,
        private ?ServiceFactory $recordServiceFactory = null,
        private ?Metadata $metadata = null,
    ) {}

    public function setInjectableFactory(InjectableFactory $injectableFactory): void
    {
        $this->injectableFactory = $injectableFactory;
    }

    public function process(EmailTemplate $template, Params $params, Data $data): Result
    {
        $user = $data->getUser() ?? $this->user;

        [$entityHash, $data] = $this->prepare($data, $user, $params);

        $subject = $template->getSubject() ?? '';
        $body = $template->getBody() ?? '';
        $templateInlineIdMap = array_fill_keys(InlineAttachmentUtil::extractIds($body), true);

        $pairs = [];

        foreach ($entityHash as $type => $entity) {
            $this->processEntity(
                type: $type,
                entity: $entity,
                pairs: $pairs,
                user: $user,
                skipAcl: !$params->applyAcl(),
                isHtml: $template->isHtml(),
            );
        }

        $this->processPlaceholders($pairs, $data);
        $this->processCleanup($pairs);

        $parent = $entityHash[self::KEY_PARENT] ?? null;
        $htmlizerEnabled = $parent !== null && !$this->config->get('emailTemplateHtmlizerDisabled');

        $handlebarsInSubject = $htmlizerEnabled && str_contains($subject, '{{') && str_contains($subject, '}}');
        $handlebarsInBody = $htmlizerEnabled && str_contains($body, '{{') && str_contains($body, '}}');

        if ($handlebarsInSubject || $handlebarsInBody) {
            $placeholderToToken = [];
            $tokenToValue = [];

            if ($pairs !== []) {
                $nonce = bin2hex(random_bytes(16));
                $index = 0;

                foreach ($pairs as $placeholder => $value) {
                    $token = "__ESPO_PH_{$nonce}_{$index}__";
                    $placeholderToToken[$placeholder] = $token;
                    $tokenToValue[$token] = $value;
                    $index++;

                    if (str_starts_with($placeholder, '{')) {
                        $doubleOpenKey = '{' . $placeholder;
                        $placeholderToToken[$doubleOpenKey] = $doubleOpenKey;
                    }
                }
            }

            $htmlizer = $this->createHtmlizer($params, $user);

            if ($handlebarsInSubject) {
                if ($placeholderToToken !== []) {
                    $subject = strtr($subject, $placeholderToToken);
                }

                $subject = $htmlizer->render($parent, $subject, null, false, true);

                if ($tokenToValue !== []) {
                    $subject = strtr($subject, $tokenToValue);
                }
            } elseif ($pairs !== []) {
                $subject = strtr($subject, $pairs);
            }

            if ($handlebarsInBody) {
                if ($placeholderToToken !== []) {
                    $body = strtr($body, $placeholderToToken);
                }

                $body = $htmlizer->render($parent, $body, null, false, true);

                if ($tokenToValue !== []) {
                    $body = strtr($body, $tokenToValue);
                }
            } elseif ($pairs !== []) {
                $body = strtr($body, $pairs);
            }
        } elseif ($pairs !== []) {
            $subject = strtr($subject, $pairs);
            $body = strtr($body, $pairs);
        }

        if ($template->isHtml() && $body !== '') {
            $body = $this->neutralizeSubstitutedInlineAttachments(
                $body,
                $templateInlineIdMap,
                $params,
                $user,
                $entityHash
            );
        }

        $attachmentList = $params->copyAttachments() ?
            $this->copyAttachments($template, $user) : [];

        return new Result(
            subject: $subject,
            body: $body,
            isHtml: $template->isHtml(),
            attachmentList: $attachmentList,
        );
    }

    /**
     * @param array<string, true> $templateInlineIdMap
     * @param array<string, Entity> $entityHash
     */
    private function neutralizeSubstitutedInlineAttachments(
        string $body,
        array $templateInlineIdMap,
        Params $params,
        User $user,
        array $entityHash,
    ): string {
        $body = InlineAttachmentUtil::neutralizeEncoded($body);

        return InlineAttachmentUtil::replace(
            $body,
            function (string $id) use ($templateInlineIdMap, $params, $user, $entityHash): ?string {
                if (isset($templateInlineIdMap[$id])) {
                    return null;
                }

                if ($params->applyAcl()) {
                    $attachment = $this->entityManager
                        ->getRDBRepositoryByClass(Attachment::class)
                        ->getById($id);

                    if (
                        $attachment &&
                        $attachment->getId() === $id &&
                        !$attachment->isBeingUploaded() &&
                        $attachment->getRole() === Attachment::ROLE_INLINE_ATTACHMENT &&
                        $this->isAttachmentBoundToMergedEntity($attachment, $entityHash) &&
                        $this->checkEntityRead($user, $attachment)
                    ) {
                        return null;
                    }
                }

                /** @noinspection SpellCheckingInspection */
                return "?entryPoint=%61ttachment&id=$id";
            },
            onlyQuoted: false,
        );
    }

    /**
     * @param array<string, Entity> $entityHash
     */
    private function isAttachmentBoundToMergedEntity(Attachment $attachment, array $entityHash): bool
    {
        $parentType = $attachment->getParentType();
        $parentId = $attachment->getParentId();
        $relatedType = $attachment->getRelatedType();
        $relatedId = $attachment->getRelatedId();

        foreach ($entityHash as $mergedEntity) {
            $mergedType = $mergedEntity->getEntityType();

            if ($mergedType === User::ENTITY_TYPE || !$mergedEntity->hasId()) {
                continue;
            }

            $mergedId = $mergedEntity->getId();

            if (
                ($parentType === $mergedType && $parentId === $mergedId) ||
                ($relatedType === $mergedType && $relatedId === $mergedId)
            ) {
                return true;
            }
        }

        return false;
    }
    /**
     * @param array<string, string> $pairs
     */

    private function processPlaceholders(array &$pairs, Data $data): void
    {
        foreach ($this->placeholdersProvider->get() as [$key, $placeholder]) {
            $from = '{' . $key . '}';

            $pairs[$from] = $placeholder->get($data);
        }
    }

    /**
     * @param array<string, string> $pairs
     */
    private function processEntity(
        string $type,
        Entity $entity,
        array &$pairs,
        User $user,
        bool $skipLinks = false,
        ?string $prefixLink = null,
        bool $skipAcl = false,
        bool $isHtml = true
    ): void {

        $attributeList = $entity->getAttributeList();

        $aclManager = $this->getUserAclManager($user);

        $forbiddenAttributeList = ($aclManager ?? $this->aclManager)->getScopeRestrictedAttributeList(
            $entity->getEntityType(),
            [
                GlobalRestriction::TYPE_FORBIDDEN,
                GlobalRestriction::TYPE_INTERNAL,
                GlobalRestriction::TYPE_ONLY_ADMIN,
            ]
        );

        if (!$skipAcl) {
            if (!$aclManager) {
                return;
            }

            $forbiddenAttributeList = array_merge(
                $forbiddenAttributeList,
                $aclManager->getScopeForbiddenAttributeList($user, $entity->getEntityType()),
            );
        }

        foreach ($attributeList as $attribute) {
            if (in_array($attribute, $forbiddenAttributeList, true)) {
                continue;
            }

            if (is_object($entity->get($attribute))) {
                continue;
            }

            $attributeType = $entity->getAttributeType($attribute);

            if (!$attributeType || $attributeType === Entity::PASSWORD) {
                continue;
            }

            $value = $this->formatter->formatAttributeValue($entity, $attribute, !$isHtml);

            if (is_null($value)) {
                continue;
            }

            $variableName = $attribute;

            if (!is_null($prefixLink)) {
                $variableName = "$prefixLink.$attribute";
            }

            $placeholder = "{{$type}.$variableName}";

            if (array_key_exists($placeholder, $pairs)) {
                continue;
            }

            $pairs[$placeholder] = $value;
        }

        if (!$skipLinks && $entity->hasId()) {
            $this->processLinks(
                type: $type,
                entity: $entity,
                pairs: $pairs,
                user: $user,
                skipAcl: $skipAcl,
                isHtml: $isHtml,
            );
        }
    }

    /**
     * @param array<string, string> $pairs
     */
    private function processLinks(
        string $type,
        Entity $entity,
        array &$pairs,
        User $user,
        bool $skipAcl,
        bool $isHtml,
    ): void {

        $entityType = $entity->getEntityType();

        if (!$this->isValidEntityType($entityType)) {
            return;
        }

        $entityDefs = $this->entityManager->getDefs()->tryGetEntity($entityType);

        if (!$entityDefs) {
            return;
        }

        $aclManager = $this->getUserAclManager($user);

        if (!$skipAcl && !$aclManager) {
            return;
        }

        $forbiddenLinkList = ($aclManager ?? $this->aclManager)->getScopeRestrictedLinkList(
            $entityType,
            [
                GlobalRestriction::TYPE_FORBIDDEN,
                GlobalRestriction::TYPE_INTERNAL,
                GlobalRestriction::TYPE_ONLY_ADMIN,
            ]
        );

        if (!$skipAcl && $aclManager) {
            $forbiddenLinkList = array_merge(
                $forbiddenLinkList,
                $aclManager->getScopeForbiddenLinkList($user, $entityType, Table::ACTION_READ),
            );
        }

        foreach ($entity->getRelationList() as $relation) {
            if (!$entityDefs->hasRelation($relation)) {
                continue;
            }

            if (in_array($relation, $forbiddenLinkList, true)) {
                continue;
            }

            $relationType = $entity->getRelationType($relation);

            if (
                !in_array($relationType, [
                    Entity::BELONGS_TO,
                    Entity::BELONGS_TO_PARENT,
                    Entity::HAS_ONE,
                ], true)
            ) {
                continue;
            }

            if (
                !$skipAcl &&
                $aclManager &&
                $entityDefs->hasField($relation) &&
                !$aclManager->checkField($user, $entityType, $relation)
            ) {
                continue;
            }

            if ($relationType === Entity::BELONGS_TO_PARENT) {
                $foreignType = $entity->get($relation . 'Type');

                if (
                    !is_string($foreignType) ||
                    $foreignType === '' ||
                    trim($foreignType) !== $foreignType ||
                    !$this->isValidEntityType($foreignType)
                ) {
                    continue;
                }

                if (
                    !$skipAcl &&
                    $aclManager &&
                    !$aclManager->tryCheck($user, $foreignType, Table::ACTION_READ)
                ) {
                    continue;
                }
            }

            $relatedEntity = $this->entityManager
                ->getRelation($entity, $relation)
                ->findOne();

            if (!$relatedEntity) {
                continue;
            }

            if (!$skipAcl && $aclManager) {
                if ($relatedEntity instanceof \Espo\Entities\Integration) {
                    continue;
                }

                try {
                    $hasAccess = $aclManager->checkEntityRead($user, $relatedEntity);
                } catch (Exception) {
                    continue;
                }

                if (!$hasAccess) {
                    continue;
                }

                $relatedEntity = $this->prepareEntityForOutput($relatedEntity, $user, false);
            }

            $this->processEntity(
                type: $type,
                entity: $relatedEntity,
                pairs: $pairs,
                user: $user,
                skipLinks: true,
                prefixLink: $relation,
                skipAcl: $skipAcl,
                isHtml: $isHtml,
            );
        }
    }

    /**
     * @return Attachment[]
     */
    private function copyAttachments(EmailTemplate $template, User $user): array
    {
        $copiedAttachments = [];

        /** @var iterable<Attachment> $attachments */
        $attachments = $this->entityManager
            ->getRelation($template, 'attachments')
            ->find();

        foreach ($attachments as $attachment) {
            if ($attachment->isBeingUploaded()) {
                continue;
            }

            if (!$this->fileStorageManager->exists($attachment)) {
                continue;
            }

            $clone = $this->entityManager->getRDBRepositoryByClass(Attachment::class)->getNew();

            $data = $attachment->getValueMap();

            unset($data->parentType);
            unset($data->parentId);
            unset($data->parentName);
            unset($data->relatedType);
            unset($data->relatedId);
            unset($data->relatedName);
            unset($data->createdById);
            unset($data->createdByName);
            unset($data->createdAt);
            unset($data->modifiedById);
            unset($data->modifiedByName);
            unset($data->modifiedAt);
            unset($data->isBeingUploaded);
            unset($data->field);
            unset($data->global);
            unset($data->id);

            $clone->set($data);
            $clone->setSourceId($attachment->getSourceId());
            $clone->setStorage($attachment->getStorage());

            $saveOptions = $user->hasId() ?
                [SaveOption::CREATED_BY_ID => $user->getId()] :
                [];

            $this->entityManager->saveEntity($clone, $saveOptions);

            $copiedAttachments[] = $clone;
        }

        return $copiedAttachments;
    }

    private function createHtmlizer(Params $params, User $user): Htmlizer
    {
        if (!$params->applyAcl()) {
            return $this->htmlizerFactory->createNoAcl();
        }

        return $this->htmlizerFactory->createForUser($user);
    }

    private function getEmailAddressRepository(): EmailAddressRepository
    {
        /** @var EmailAddressRepository */
        return $this->entityManager->getRepository(EmailAddress::ENTITY_TYPE);
    }

    /**
     * @return array{array<string, Entity>, Data}
     */
    private function prepare(Data $data, User $user, Params $params): array
    {
        $entityHash = [];
        /** @var array<int, true> $preSuppliedObjectIds */
        $preSuppliedObjectIds = [];

        foreach ($data->getEntityHash() as $key => $hashEntity) {
            if (
                $params->applyAcl() &&
                !$this->isSameUser($hashEntity, $user) &&
                (
                    $hashEntity instanceof \Espo\Entities\Integration ||
                    !$this->checkEntityRead($user, $hashEntity)
                )
            ) {
                continue;
            }

            $preSuppliedObjectIds[spl_object_id($hashEntity)] = true;
            $entityHash[$key] = $hashEntity;
        }

        if (!isset($entityHash[User::ENTITY_TYPE])) {
            $preSuppliedObjectIds[spl_object_id($user)] = true;
            $entityHash[User::ENTITY_TYPE] = $user;
        }

        $foundByAddressEntity = null;
        $emailAddress = $data->getEmailAddress();

        if ($emailAddress !== null) {
            $emailAddress = trim($emailAddress);
        }

        if ($emailAddress !== null && $emailAddress !== '') {
            $foundByAddressEntity = $this->getEmailAddressRepository()->getEntityByAddress(
                $emailAddress,
                null,
                [
                    Contact::ENTITY_TYPE,
                    Lead::ENTITY_TYPE,
                    Account::ENTITY_TYPE,
                    User::ENTITY_TYPE,
                ]
            );

            if (
                $foundByAddressEntity &&
                $params->applyAcl() &&
                !$this->checkEntityRead($user, $foundByAddressEntity)
            ) {
                $foundByAddressEntity = null;
            }
        }

        if ($foundByAddressEntity) {
            if ($foundByAddressEntity instanceof Person) {
                $entityHash[PersonTemplate::TEMPLATE_TYPE] = $foundByAddressEntity;
            }

            if (!isset($entityHash[$foundByAddressEntity->getEntityType()])) {
                $entityHash[$foundByAddressEntity->getEntityType()] = $foundByAddressEntity;
            }
        }

        $preSuppliedParent = $data->getParent();

        if ($preSuppliedParent) {
            if (
                $params->applyAcl() &&
                !$this->isSameUser($preSuppliedParent, $user) &&
                (
                    $preSuppliedParent instanceof \Espo\Entities\Integration ||
                    !$this->checkEntityRead($user, $preSuppliedParent)
                )
            ) {
                $data = $data->withParent(null);
            } else {
                $preSuppliedObjectIds[spl_object_id($preSuppliedParent)] = true;
            }
        } elseif (
            $data->getParentId() !== null &&
            $data->getParentId() !== '' &&
            $data->getParentType() !== null &&
            $data->getParentType() !== ''
        ) {
            $parent = $this->fetchEntity(
                $data->getParentType(),
                $data->getParentId(),
                $user,
                $params->applyAcl()
            );

            if ($parent) {
                $service = $this->getRecordService($parent->getEntityType(), $user);

                $service->loadAdditionalFields($parent);

                $data = $data->withParent($parent);
            }
        }

        $parent = $data->getParent();

        if ($parent) {
            $entityHash[$parent->getEntityType()] = $parent;
            $entityHash[self::KEY_PARENT] = $parent;

            if (
                !isset($entityHash[PersonTemplate::TEMPLATE_TYPE]) &&
                $parent instanceof Person
            ) {
                $entityHash[PersonTemplate::TEMPLATE_TYPE] = $parent;
            }

            $entityHash = array_merge(
                $entityHash,
                $this->entityMapProvider->get($parent, $user, $params->applyAcl())
            );

            $entityHash[$parent->getEntityType()] = $parent;
        }

        if (
            $data->getRelatedId() !== null &&
            $data->getRelatedId() !== '' &&
            $data->getRelatedType() !== null &&
            $data->getRelatedType() !== ''
        ) {
            $related = $this->fetchEntity(
                $data->getRelatedType(),
                $data->getRelatedId(),
                $user,
                $params->applyAcl()
            );

            if ($related) {
                $entityHash[$related->getEntityType()] = $related;
            }
        }

        if ($params->applyAcl()) {
            /** @var array<int, Entity> $preparedMap */
            $preparedMap = [];

            foreach ($entityHash as $key => $entity) {
                $objectId = spl_object_id($entity);

                if (!array_key_exists($objectId, $preparedMap)) {
                    $preparedMap[$objectId] = $this->prepareEntityForOutput(
                        $entity,
                        $user,
                        isset($preSuppliedObjectIds[$objectId])
                    );
                }

                $entityHash[$key] = $preparedMap[$objectId];
            }

            $currentParent = $data->getParent();

            if ($currentParent) {
                $parentObjectId = spl_object_id($currentParent);

                if (array_key_exists($parentObjectId, $preparedMap)) {
                    $data = $data->withParent($preparedMap[$parentObjectId]);
                }
            }
        }

        $data = $data->withEntityHash($entityHash);

        return [$entityHash, $data];
    }

    /**
     * @return RecordService<Entity>
     */
    private function getRecordService(string $entityType, User $user): RecordService
    {
        if ($user !== $this->user) {
            if ($this->recordServiceFactory === null && $this->injectableFactory !== null) {
                $this->recordServiceFactory = $this->injectableFactory->create(ServiceFactory::class);
            }

            if ($this->recordServiceFactory !== null) {
                return $this->recordServiceFactory->createForUser($entityType, $user);
            }
        }

        return $this->recordServiceContainer->get($entityType);
    }

    private function prepareEntityForOutput(Entity $entity, User $user, bool $clone): Entity
    {
        $entityType = $entity->getEntityType();

        if (!$this->isValidEntityType($entityType)) {
            return $entity;
        }

        if ($clone) {
            $entity = clone $entity;
        }

        if ($user === $this->user) {
            $this->recordServiceContainer->get($entityType)->prepareEntityForOutput($entity);

            return $entity;
        }

        if ($this->recordServiceFactory === null && $this->injectableFactory !== null) {
            $this->recordServiceFactory = $this->injectableFactory->create(ServiceFactory::class);
        }

        if ($this->recordServiceFactory !== null) {
            $this->recordServiceFactory
                ->createForUser($entityType, $user)
                ->prepareEntityForOutput($entity);

            return $entity;
        }

        $aclManager = $this->getUserAclManager($user);

        if ($aclManager !== null) {
            foreach ($aclManager->getScopeForbiddenAttributeList($user, $entityType) as $attribute) {
                $entity->clear($attribute);
            }
        }

        return $entity;
    }

    private function fetchEntity(
        string $entityType,
        string $entityId,
        User $user,
        bool $applyAcl,
    ): ?Entity {
        if (
            $entityType === '' ||
            $entityId === '' ||
            trim($entityType) !== $entityType ||
            trim($entityId) !== $entityId
        ) {
            return null;
        }

        if (!$this->isValidEntityType($entityType)) {
            return null;
        }

        if ($applyAcl) {
            if (
                $entityType === \Espo\Entities\Integration::ENTITY_TYPE ||
                $entityType === \Espo\Entities\ExternalAccount::ENTITY_TYPE
            ) {
                return null;
            }

            $aclManager = $this->getUserAclManager($user);

            if (!$aclManager || !$aclManager->tryCheck($user, $entityType, Table::ACTION_READ)) {
                return null;
            }
        }

        $entity = $this->entityManager->getEntityById($entityType, $entityId);

        if (!$entity) {
            return null;
        }

        if (
            $applyAcl &&
            (
                $entity instanceof \Espo\Entities\Integration ||
                !$this->checkEntityRead($user, $entity)
            )
        ) {
            return null;
        }

        return $entity;
    }

    private function isValidEntityType(string $entityType): bool
    {
        if (!$this->entityManager->hasRepository($entityType)) {
            return false;
        }

        if ($this->entityManager->getDefs()->tryGetEntity($entityType)?->getParam('skipRebuild')) {
            return false;
        }

        if ($this->metadata !== null && !$this->metadata->get(['scopes', $entityType, 'entity'])) {
            return false;
        }

        return $this->entityManager->getRepository($entityType) instanceof RDBRepository;
    }

    private function isSameUser(Entity $entity, User $user): bool
    {
        return $entity === $user || (
            $entity instanceof User &&
            $entity->hasId() &&
            $user->hasId() &&
            $entity->getId() === $user->getId()
        );
    }

    private function getUserAclManager(User $user): ?AclManager
    {
        if ($this->userAclManagerProvider === null && $this->injectableFactory !== null) {
            $this->userAclManagerProvider = $this->injectableFactory->create(UserAclManagerProvider::class);
        }

        if ($this->userAclManagerProvider !== null) {
            try {
                return $this->userAclManagerProvider->get($user);
            } catch (NotAvailable) {
                return null;
            }
        }

        if ($user->isPortal()) {
            return null;
        }

        return $this->aclManager;
    }

    private function checkEntityRead(User $user, Entity $entity): bool
    {
        $aclManager = $this->getUserAclManager($user);

        if (!$aclManager) {
            return false;
        }

        try {
            return $aclManager->checkEntityRead($user, $entity);
        } catch (NotImplemented) {
            return false;
        }
    }

    /**
     * @param array<string, string> $pairs
     */
    private function processCleanup(array &$pairs): void
    {
        foreach ($this->stripPlaceholderList as $item) {
            if (array_key_exists($item, $pairs)) {
                continue;
            }

            $pairs[$item] = '';
        }
    }
}
