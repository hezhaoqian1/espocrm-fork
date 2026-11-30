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
use Espo\Core\Acl\Exceptions\NotAvailable;
use Espo\Core\Acl\Exceptions\NotImplemented;
use Espo\Core\Acl\GlobalRestriction;
use Espo\Core\AclManager;
use Espo\Core\Di\InjectableFactoryAware;
use Espo\Core\InjectableFactory;
use Espo\Core\Record\ServiceContainer;
use Espo\Core\Utils\Acl\UserAclManagerProvider;
use Espo\Core\Utils\Config;
use Espo\Core\Utils\InlineAttachment\InlineAttachmentUtil;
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

        $parent = $entityHash[self::KEY_PARENT] ?? null;

        if ($parent && !$this->config->get('emailTemplateHtmlizerDisabled')) {
            $handlebarsInSubject = str_contains($subject, '{{') && str_contains($subject, '}}');
            $handlebarsInBody = str_contains($body, '{{') && str_contains($body, '}}');

            if ($handlebarsInSubject || $handlebarsInBody) {
                $htmlizer = $this->createHtmlizer($params, $user);

                if ($handlebarsInSubject) {
                    $subject = $htmlizer->render($parent, $subject, null, false, true);
                }

                if ($handlebarsInBody) {
                    $body = $htmlizer->render($parent, $body, null, false, true);
                }
            }
        }

        $pairs = [];

        foreach ($entityHash as $type => $entity) {
            $subject = $this->processText(
                type: $type,
                entity: $entity,
                text: $subject,
                pairs: $pairs,
                user: $user,
                skipAcl: !$params->applyAcl(),
                isHtml: $template->isHtml(),
            );
        }

        foreach ($entityHash as $type => $entity) {
            $body = $this->processText(
                type: $type,
                entity: $entity,
                text: $body,
                pairs: $pairs,
                user: $user,
                skipAcl: !$params->applyAcl(),
                isHtml: $template->isHtml(),
            );
        }

        $this->processPlaceholders($pairs, $data);
        $this->processCleanup($pairs);

        $subject = strtr($subject, $pairs);
        $body = strtr($body, $pairs);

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
            $this->copyAttachments($template) : [];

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
    private function processText(
        string $type,
        Entity $entity,
        string $text,
        array &$pairs,
        User $user,
        bool $skipLinks = false,
        ?string $prefixLink = null,
        bool $skipAcl = false,
        bool $isHtml = true
    ): string {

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
                return $text;
            }

            $forbiddenAttributeList = array_merge(
                $forbiddenAttributeList,
                $aclManager->getScopeForbiddenAttributeList($user, $entity->getEntityType()),
            );
        }

        foreach ($attributeList as $attribute) {
            if (in_array($attribute, $forbiddenAttributeList)) {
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
            $text = $this->processLinks(
                type: $type,
                entity: $entity,
                text: $text,
                pairs: $pairs,
                user: $user,
                skipAcl: $skipAcl,
                isHtml: $isHtml,
            );
        }

        return $text;
    }

    /**
     * @param array<string, string> $pairs
     */
    private function processLinks(
        string $type,
        Entity $entity,
        string $text,
        array &$pairs,
        User $user,
        bool $skipAcl,
        bool $isHtml,
    ): string {

        $entityDefs = $this->entityManager->getDefs()->getEntity($entity->getEntityType());

        $aclManager = $this->getUserAclManager($user);

        if (!$skipAcl && !$aclManager) {
            return $text;
        }

        $forbiddenLinkList = ($aclManager ?? $this->aclManager)->getScopeRestrictedLinkList(
            $entity->getEntityType(),
            [
                GlobalRestriction::TYPE_FORBIDDEN,
                GlobalRestriction::TYPE_INTERNAL,
                GlobalRestriction::TYPE_ONLY_ADMIN,
            ]
        );

        foreach ($entity->getRelationList() as $relation) {
            if (in_array($relation, $forbiddenLinkList)) {
                continue;
            }

            if (
                !in_array($entity->getRelationType($relation), [
                    Entity::BELONGS_TO,
                    Entity::BELONGS_TO_PARENT,
                    Entity::HAS_ONE,
                ])
            ) {
                continue;
            }

            if (
                !$skipAcl &&
                $aclManager &&
                $entityDefs->hasField($relation) &&
                !$aclManager->checkField($user, $entity->getEntityType(), $relation)
            ) {
                continue;
            }

            $relatedEntity = $this->entityManager
                ->getRelation($entity, $relation)
                ->findOne();

            if (!$relatedEntity) {
                continue;
            }

            if (!$skipAcl && $aclManager) {
                try {
                    $hasAccess = $aclManager->checkEntityRead($user, $relatedEntity);
                } catch (Exception) {
                    continue;
                }

                if (!$hasAccess) {
                    continue;
                }
            }

            $text = $this->processText(
                type: $type,
                entity: $relatedEntity,
                text: $text,
                pairs: $pairs,
                user: $user,
                skipLinks: true,
                prefixLink: $relation,
                skipAcl: $skipAcl,
                isHtml: $isHtml,
            );
        }

        return $text;
    }

    /**
     * @return Attachment[]
     */
    private function copyAttachments(EmailTemplate $template): array
    {
        $copiedAttachments = [];

        /** @var iterable<Attachment> $attachments */
        $attachments = $this->entityManager
            ->getRelation($template, 'attachments')
            ->find();

        foreach ($attachments as $attachment) {
            $clone = $this->entityManager->getRDBRepositoryByClass(Attachment::class)->getNew();

            $data = $attachment->getValueMap();

            unset($data->parentType);
            unset($data->parentId);
            unset($data->id);

            $clone->set($data);
            $clone->setSourceId($attachment->getSourceId());
            $clone->setStorage($attachment->getStorage());

            if (!$this->fileStorageManager->exists($attachment)) {
                continue;
            }

            $this->entityManager->saveEntity($clone);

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
        $entityHash = $data->getEntityHash();

        if ($params->applyAcl()) {
            foreach ($entityHash as $key => $hashEntity) {
                if ($hashEntity === $user) {
                    continue;
                }

                if (
                    $hashEntity instanceof \Espo\Entities\Integration ||
                    !$this->checkEntityRead($user, $hashEntity)
                ) {
                    unset($entityHash[$key]);
                }
            }
        }

        if (!isset($entityHash[User::ENTITY_TYPE])) {
            $entityHash[User::ENTITY_TYPE] = $user;
        }

        $foundByAddressEntity = null;

        if ($data->getEmailAddress()) {
            $foundByAddressEntity = $this->getEmailAddressRepository()->getEntityByAddress(
                $data->getEmailAddress(),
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

        if (
            !$data->getParent() &&
            $data->getParentId() &&
            $data->getParentType()
        ) {
            $parentType = $data->getParentType();

            if (
                !$params->applyAcl() ||
                (
                    $parentType !== \Espo\Entities\Integration::ENTITY_TYPE &&
                    $parentType !== \Espo\Entities\ExternalAccount::ENTITY_TYPE
                )
            ) {
                $parent = $this->entityManager->getEntityById($parentType, $data->getParentId());

                if ($parent) {
                    $service = $this->recordServiceContainer->get($parentType);

                    $service->loadAdditionalFields($parent);

                    if (
                        $params->applyAcl() &&
                        !$this->checkEntityRead($user, $parent)
                    ) {
                        $parent = null;
                    }

                    $data = $data->withParent($parent);
                }
            }
        }

        if ($data->getParent()) {
            $parent = $data->getParent();

            if (
                $params->applyAcl() &&
                (
                    $parent instanceof \Espo\Entities\Integration ||
                    !$this->checkEntityRead($user, $parent)
                )
            ) {
                $data = $data->withParent(null);
            } else {
                $entityHash[$parent->getEntityType()] = $parent;
                $entityHash[self::KEY_PARENT] = $parent;

                if (
                    !isset($entityHash[PersonTemplate::TEMPLATE_TYPE]) &&
                    $parent instanceof Person
                ) {
                    $entityHash[PersonTemplate::TEMPLATE_TYPE] = $parent;
                }
            }
        }

        if ($data->getParent()) {
            $entityHash = array_merge(
                $entityHash,
                $this->entityMapProvider->get($data->getParent(), $user, $params->applyAcl())
            );

            $entityHash[$data->getParent()->getEntityType()] = $data->getParent();
        }

        if ($data->getRelatedId() && $data->getRelatedType()) {
            $relatedType = $data->getRelatedType();

            if (
                !$params->applyAcl() ||
                (
                    $relatedType !== \Espo\Entities\Integration::ENTITY_TYPE &&
                    $relatedType !== \Espo\Entities\ExternalAccount::ENTITY_TYPE
                )
            ) {
                $related = $this->entityManager->getEntityById($relatedType, $data->getRelatedId());

                if (
                    $related &&
                    $params->applyAcl() &&
                    (
                        $related instanceof \Espo\Entities\Integration ||
                        !$this->checkEntityRead($user, $related)
                    )
                ) {
                    $related = null;
                }

                if ($related) {
                    $entityHash[$related->getEntityType()] = $related;
                }
            }
        }

        return [$entityHash, $data];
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
