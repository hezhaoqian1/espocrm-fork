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

use Espo\Core\Acl\Exceptions\NotAvailable;
use Espo\Core\Acl\Exceptions\NotImplemented;
use Espo\Core\Acl\Table;
use Espo\Core\AclManager;
use Espo\Core\Binding\Attributes\Qualify;
use Espo\Core\Field\LinkParent;
use Espo\Core\Htmlizer\Htmlizer;
use Espo\Core\Htmlizer\HtmlizerFactory as HtmlizerFactory;
use Espo\Core\InjectableFactory;
use Espo\Core\Mail\EmailSender as EmailSender;
use Espo\Core\Mail\SenderParams;
use Espo\Core\Name\Field;
use Espo\Core\Name\Link;
use Espo\Core\Notification\EmailNotificationHandler;
use Espo\Core\Utils\Acl\UserAclManagerProvider;
use Espo\Core\Utils\Config;
use Espo\Core\Utils\Config\ApplicationConfig;
use Espo\Core\Utils\DateTime as DateTimeUtil;
use Espo\Core\Utils\Language;
use Espo\Core\Utils\Language\LanguageFactory;
use Espo\Core\Utils\Log;
use Espo\Core\Utils\Markdown\Markdown;
use Espo\Core\Utils\Metadata;
use Espo\Core\Utils\TemplateFileManager;
use Espo\Core\Utils\Util;
use Espo\Entities\Email;
use Espo\Entities\Note;
use Espo\Entities\Notification;
use Espo\Entities\Portal;
use Espo\Entities\Preferences;
use Espo\Entities\User;
use Espo\ORM\Collection;
use Espo\ORM\Entity;
use Espo\ORM\EntityManager;
use Espo\ORM\Query\SelectBuilder as SelectBuilder;
use Espo\Repositories\Portal as PortalRepository;
use Espo\Tools\Stream\NoteAccessControl;

use Exception;
use DateTime;
use Throwable;

class Processor
{
    private const HOURS_THRESHOLD = 5;
    private const PROCESS_MAX_COUNT = 200;

    private const TYPE_STATUS = 'Status';

    /** @var array<string,?EmailNotificationHandler>  */
    private $emailNotificationEntityHandlerHash = [];
    /** @var array<string,?Portal> */
    private $userIdPortalCacheMap = [];
    private UserAclManagerProvider $userAclManagerProvider;
    private LanguageFactory $languageFactory;

    public function __construct(
        private EntityManager $entityManager,
        private HtmlizerFactory $htmlizerFactory,
        private EmailSender $emailSender,
        private Config $config,
        private InjectableFactory $injectableFactory,
        private TemplateFileManager $templateFileManager,
        private Metadata $metadata,
        #[Qualify(Language::QUALIFIER_DEFAULT)]
        private Language $language,
        private Log $log,
        private NoteAccessControl $noteAccessControl,
        private ApplicationConfig $applicationConfig,
        ?UserAclManagerProvider $userAclManagerProvider = null,
        ?LanguageFactory $languageFactory = null,
    ) {
        $this->userAclManagerProvider = $userAclManagerProvider ??
            $this->injectableFactory->create(UserAclManagerProvider::class);
        $this->languageFactory = $languageFactory ??
            $this->injectableFactory->create(LanguageFactory::class);
    }

    public function process(): void
    {
        $mentionEmailNotifications = $this->config->get('mentionEmailNotifications');
        $streamEmailNotifications = $this->config->get('streamEmailNotifications');
        $portalStreamEmailNotifications = $this->config->get('portalStreamEmailNotifications');

        $typeList = [];

        if ($mentionEmailNotifications) {
            $typeList[] = Notification::TYPE_MENTION_IN_POST;
        }

        if ($streamEmailNotifications || $portalStreamEmailNotifications) {
            $typeList[] = Notification::TYPE_NOTE;
        }

        if (empty($typeList)) {
            return;
        }

        $fromDt = new DateTime();
        $fromDt->modify('-' . self::HOURS_THRESHOLD . ' hours');

        $where = [
            'createdAt>' => $fromDt->format(DateTimeUtil::SYSTEM_DATE_TIME_FORMAT),
            'read' => false,
            'emailIsProcessed' => false,
        ];

        $delay = $this->config->get('emailNotificationsDelay');

        if ($delay) {
            $delayDt = new DateTime();
            $delayDt->modify('-' . $delay . ' seconds');

            $where[] = ['createdAt<' => $delayDt->format(DateTimeUtil::SYSTEM_DATE_TIME_FORMAT)];
        }

        $queryList = [];

        foreach ($typeList as $type) {
            $itemBuilder = null;

            if ($type === Notification::TYPE_MENTION_IN_POST) {
                $itemBuilder = $this->getNotificationQueryBuilderMentionInPost();
            }

            if ($type === Notification::TYPE_NOTE) {
                $itemBuilder = $this->getNotificationQueryBuilderNote();
            }

            if (!$itemBuilder) {
                continue;
            }

            $itemBuilder->where($where);

            $queryList[] = $itemBuilder->build();
        }

        $builder = $this->entityManager
            ->getQueryBuilder()
            ->union()
            ->order('number')
            ->limit(0, self::PROCESS_MAX_COUNT);

        foreach ($queryList as $query) {
            $builder->query($query);
        }

        $unionQuery = $builder->build();

        $sql = $this->entityManager
            ->getQueryComposer()
            ->compose($unionQuery);

        /** @var Collection<Notification> $notifications */
        $notifications = $this->entityManager
            ->getRDBRepository(Notification::ENTITY_TYPE)
            ->findBySql($sql);

        foreach ($notifications as $notification) {
            $notification->set('emailIsProcessed', true);

            $type = $notification->getType();

            try {
                if ($type === Notification::TYPE_NOTE) {
                    $this->processNotificationNote($notification);
                } else if ($type === Notification::TYPE_MENTION_IN_POST) {
                    $this->processNotificationMentionInPost($notification);
                } else {
                    // For bc.
                    $methodName = 'processNotification' . ucfirst($type ?? 'Dummy');

                    if (method_exists($this, $methodName)) {
                        $this->$methodName($notification);
                    }
                }
            } catch (Throwable $e) {
                $this->log->error("Email notification: {$e->getMessage()}", ['exception' => $e]);
            }

            $this->entityManager->saveEntity($notification);
        }
    }

    protected function getNotificationQueryBuilderMentionInPost(): SelectBuilder
    {
        return $this->entityManager
            ->getQueryBuilder()
            ->select()
            ->from(Notification::ENTITY_TYPE)
            ->where([
                'type' => Notification::TYPE_MENTION_IN_POST,
            ]);
    }

    protected function getNotificationQueryBuilderNote(): SelectBuilder
    {
        $builder = $this->entityManager
            ->getQueryBuilder()
            ->select()
            ->from(Notification::ENTITY_TYPE)
            ->join(Note::ENTITY_TYPE, 'note', ['note.id:' => 'relatedId'])
            ->join('user')
            ->where([
                'type' => Notification::TYPE_NOTE,
                'relatedType' => Note::ENTITY_TYPE,
                'note.type' => $this->getNoteNotificationTypeList(),
            ]);

        $entityList = $this->config->get('streamEmailNotificationsEntityList');

        if (empty($entityList)) {
            $builder->where([
                'relatedParentType' => null,
            ]);
        } else {
            $builder->where([
                'OR' => [
                    [
                        'relatedParentType' => $entityList,
                    ],
                    [
                        'relatedParentType' => null,
                    ],
                ],
            ]);
        }

        $forInternal = $this->config->get('streamEmailNotifications');
        $forPortal = $this->config->get('portalStreamEmailNotifications');

        if ($forInternal && !$forPortal) {
            $builder->where([
                'user.type!=' => User::TYPE_PORTAL,
            ]);
        } else if (!$forInternal && $forPortal) {
            $builder->where([
                'user.type' => User::TYPE_PORTAL,
            ]);
        }

        return $builder;
    }

    protected function processNotificationMentionInPost(Notification $notification): void
    {
        if (!$notification->get('userId')) {
            return;
        }

        $userId = $notification->get('userId');

        /** @var ?User $user */
        $user = $this->entityManager->getEntityById(User::ENTITY_TYPE, $userId);

        if (!$user || !$user->isActive()) {
            return;
        }

        $emailAddress = $user->get('emailAddress');

        if (!$emailAddress) {
            return;
        }

        /** @var ?Preferences $preferences */
        $preferences = $this->entityManager->getEntityById(Preferences::ENTITY_TYPE, $userId);

        if (!$preferences) {
            return;
        }

        if (!$preferences->get('receiveMentionEmailNotifications')) {
            return;
        }

        if (!$notification->getRelated() || $notification->getRelated()->getEntityType() !== Note::ENTITY_TYPE) {
            return;
        }

        /** @var ?Note $note */
        $note = $this->entityManager->getEntityById(Note::ENTITY_TYPE, $notification->getRelated()->getId());

        if (!$note) {
            return;
        }

        if ($user->isPortal() && $note->isInternal()) {
            return;
        }

        $aclManager = $this->getUserAclManager($user);

        if (!$aclManager) {
            return;
        }

        $related = $note->getRelated();

        if ($related && !$aclManager->tryCheck($user, $related, Table::ACTION_READ)) {
            return;
        }

        $parent = null;

        $parentId = $note->getParentId();
        $parentType = $note->getParentType();

        $noteForUser = clone $note;
        $this->noteAccessControl->apply($noteForUser, $user);

        $data = [];

        if ($parentId && $parentType) {
            if (!$this->entityManager->hasRepository($parentType)) {
                return;
            }

            $parent = $this->entityManager->getEntityById($parentType, $parentId);

            if (!$parent || !$this->checkParentAccess($aclManager, $user, $parent)) {
                return;
            }

            $data['url'] = "{$this->getSiteUrl($user)}/#$parentType/view/$parentId";
            $data['parentName'] = $this->canReadEntityName($aclManager, $user, $parentType) ?
                $parent->get(Field::NAME) :
                '';
            $data['parentType'] = $parentType;
            $data['parentId'] = $parentId;
        } else {
            $matchedPortal = null;

            if (!$this->checkNoteAccessWithoutParent($aclManager, $user, $note, $matchedPortal)) {
                return;
            }

            $data['url'] = $this->getSiteUrl($user, $matchedPortal) . '/#Notification';
        }

        $createdByName = $noteForUser->get('createdByName');
        $data['userName'] = is_string($createdByName) ? $createdByName : '';

        $post = $noteForUser->getPost() ?? '';


        $data['post'] = Markdown::transform($post);

        $subjectTpl = $this->templateFileManager->getTemplate('mention', 'subject');
        $bodyTpl = $this->templateFileManager->getTemplate('mention', 'body');

        $subjectTpl = str_replace(["\n", "\r"], '', $subjectTpl);

        $htmlizer = $this->getHtmlizer($user);

        $subject = $htmlizer->render($noteForUser, $subjectTpl, $data, true, true);
        $body = $htmlizer->render($noteForUser, $bodyTpl, $data, true, true);

        $email = $this->entityManager->getRDBRepositoryByClass(Email::class)->getNew();

        $email
            ->setSubject($subject)
            ->setBody($body)
            ->setIsHtml()
            ->addToAddress($emailAddress);
        $email->set('isSystem', true);

        if ($parentId && $parentType) {
            $email->setParent(LinkParent::create($parentType, $parentId));
        }

        $senderParams = SenderParams::create();

        if ($parent && $parentType) {
            $handler = $this->getHandler('mention', $parentType);

            if ($handler) {
                $handler->prepareEmail($email, $parent, $user);

                $senderParams = $handler->getSenderParams($parent, $user) ?? $senderParams;
            }
        }

        $senderParams = $senderParams->withoutInlineAttachments();

        $sender = $this->emailSender
            ->withParams($senderParams);

        if ($note->getType() !== Note::TYPE_POST) {
            $sender = $sender->withAddedHeader('Auto-Submitted', 'auto-generated');
        }

        try {
            $sender->send($email);
        } catch (Exception $e) {
            $this->log->error("Email notification: {$e->getMessage()}", ['exception' => $e]);
        }
    }

    protected function processNotificationNote(Notification $notification): void
    {
        if (
            !$notification->getRelated() ||
            $notification->getRelated()->getEntityType() !== Note::ENTITY_TYPE
        ) {
            return;
        }

        $noteId = $notification->getRelated()->getId();

        $note = $this->entityManager->getRDBRepositoryByClass(Note::class)->getById($noteId);

        if (
            !$note ||
            !in_array($note->getType(), $this->getNoteNotificationTypeList()) ||
            !$notification->getUserId()
        ) {
            return;
        }

        $userId = $notification->getUserId();

        $user = $this->entityManager->getRDBRepositoryByClass(User::class)->getById($userId);

        if (!$user || !$user->isActive()) {
            return;
        }

        if ($user->isPortal() && $note->isInternal()) {
            return;
        }

        if (!$this->getUserAclManager($user)) {
            return;
        }

        if (!$user->getEmailAddress()) {
            return;
        }

        $preferences = $this->entityManager->getEntityById(Preferences::ENTITY_TYPE, $userId);

        if (!$preferences) {
            return;
        }

        if (!$preferences->get('receiveStreamEmailNotifications')) {
            return;
        }

        $type = $note->getType();

        if ($type === Note::TYPE_POST) {
            $this->processNotificationNotePost($note, $user);

            return;
        }

        if ($type === Note::TYPE_UPDATE && isset($note->getData()->value)) {
            $this->processNotificationNoteStatus($note, $user);

            return;
        }

        if ($type === Note::TYPE_EMAIL_RECEIVED) {
            $this->processNotificationNoteEmailReceived($note, $user);

            return;
        }

        /** For bc. */
        $methodName = 'processNotificationNote' . $type;

        if (method_exists($this, $methodName)) {
            $this->$methodName($note, $user);
        }
    }

    protected function getHandler(string $type, string $entityType): ?EmailNotificationHandler
    {
        $key = $type . '-' . $entityType;

        if (!array_key_exists($key, $this->emailNotificationEntityHandlerHash)) {
            $this->emailNotificationEntityHandlerHash[$key] = null;

            /** @var ?class-string<EmailNotificationHandler> $className */
            $className = $this->metadata
                ->get(['notificationDefs', $entityType, 'emailNotificationHandlerClassNameMap', $type]);

            if ($className && class_exists($className)) {
                $handler = $this->injectableFactory->create($className);

                $this->emailNotificationEntityHandlerHash[$key] = $handler;
            }
        }

        /** @noinspection PhpExpressionAlwaysNullInspection */
        return $this->emailNotificationEntityHandlerHash[$key];
    }

    protected function processNotificationNotePost(Note $note, User $user): void
    {
        if (!$user->isActive() || ($user->isPortal() && $note->isInternal())) {
            return;
        }

        $aclManager = $this->getUserAclManager($user);

        if (!$aclManager) {
            return;
        }

        $related = $note->getRelated();

        if ($related && !$aclManager->tryCheck($user, $related, Table::ACTION_READ)) {
            return;
        }

        $parentId = $note->getParentId();
        $parentType = $note->getParentType();

        $emailAddress = $user->getEmailAddress();

        if (!$emailAddress) {
            return;
        }

        $noteForUser = clone $note;
        $this->noteAccessControl->apply($noteForUser, $user);

        $data = [];

        $createdByName = $noteForUser->get('createdByName');
        $data['userName'] = is_string($createdByName) ? $createdByName : '';

        $data['post'] = Markdown::transform($noteForUser->getPost() ?? '');

        $parent = null;
        $userLanguage = $this->getUserLanguage($user);
        $htmlizer = $this->getHtmlizer($user);

        if ($parentId && $parentType) {
            if (!$this->entityManager->hasRepository($parentType)) {
                return;
            }

            $parent = $this->entityManager->getEntityById($parentType, $parentId);

            if (!$parent || !$this->checkParentAccess($aclManager, $user, $parent)) {
                return;
            }

            $data['url'] = "{$this->getSiteUrl($user)}/#$parentType/view/$parentId";
            $data['parentName'] = $this->canReadEntityName($aclManager, $user, $parentType) ?
                $parent->get(Field::NAME) :
                '';
            $data['parentType'] = $parentType;
            $data['parentId'] = $parentId;

            $data['name'] = $data['parentName'];

            $data['entityType'] = $userLanguage->translateLabel($parentType, 'scopeNames');
            $data['entityTypeLowerFirst'] = Util::mbLowerCaseFirst($data['entityType']);

            $subjectTpl = $this->templateFileManager->getTemplate('notePost', 'subject', $parentType);
            $bodyTpl = $this->templateFileManager->getTemplate('notePost', 'body', $parentType);

            $subjectTpl = str_replace(["\n", "\r"], '', $subjectTpl);

            $subject = $htmlizer->render(
                $noteForUser,
                $subjectTpl,
                $data,
                true,
                true
            );

            $body = $htmlizer->render(
                $noteForUser,
                $bodyTpl,
                $data,
                true,
                true
            );
        } else {
            $matchedPortal = null;

            if (!$this->checkNoteAccessWithoutParent($aclManager, $user, $note, $matchedPortal)) {
                return;
            }

            $data['url'] = "{$this->getSiteUrl($user, $matchedPortal)}/#Notification";

            $subjectTpl = $this->templateFileManager->getTemplate('notePostNoParent', 'subject');
            $bodyTpl = $this->templateFileManager->getTemplate('notePostNoParent', 'body');

            $subjectTpl = str_replace(["\n", "\r"], '', $subjectTpl);

            $subject = $htmlizer->render($noteForUser, $subjectTpl, $data, true, true);
            $body = $htmlizer->render($noteForUser, $bodyTpl, $data, true, true);
        }

        /** @var Email $email */
        $email = $this->entityManager->getNewEntity(Email::ENTITY_TYPE);

        $email
            ->setSubject($subject)
            ->setBody($body)
            ->setIsHtml()
            ->addToAddress($emailAddress);

        $email->set('isSystem', true);

        if ($parentId && $parentType) {
            $email->setParent(LinkParent::create($parentType, $parentId));
        }

        $senderParams = SenderParams::create();

        if ($parent) {
            $handler = $this->getHandler('notePost', $parent->getEntityType());

            if ($handler) {
                $handler->prepareEmail($email, $parent, $user);

                $senderParams = $handler->getSenderParams($parent, $user) ?? $senderParams;
            }
        }

        $senderParams = $senderParams->withoutInlineAttachments();

        try {
            $this->emailSender
                ->withParams($senderParams)
                ->send($email);
        } catch (Exception $e) {
            $this->log->error("Email notification: {$e->getMessage()}", ['exception' => $e]);
        }
    }

    private function getSiteUrl(User $user, ?Portal $preferredPortal = null): string
    {
        $portal = null;

        if (!$user->isPortal()) {
            return $this->applicationConfig->getSiteUrl();
        }

        if ($preferredPortal) {
            $this->getPortalRepository()->loadUrlField($preferredPortal);

            $preferredUrl = $preferredPortal->get('url');

            if (is_string($preferredUrl) && $preferredUrl !== '') {
                return rtrim($preferredUrl, '/');
            }
        }

        if (!array_key_exists($user->getId(), $this->userIdPortalCacheMap)) {
            $this->userIdPortalCacheMap[$user->getId()] = null;

            $portal = $this->userAclManagerProvider->resolveActivePortal($user);

            if ($portal) {
                $this->getPortalRepository()->loadUrlField($portal);

                $this->userIdPortalCacheMap[$user->getId()] = $portal;
            }
        } else {
            $portal = $this->userIdPortalCacheMap[$user->getId()];
        }

        if ($portal) {
            $portalUrl = $portal->get('url');

            if (is_string($portalUrl) && $portalUrl !== '') {
                return rtrim($portalUrl, '/');
            }
        }

        return $this->applicationConfig->getSiteUrl();
    }

    private function canReadEntityName(AclManager $aclManager, User $user, string $entityType): bool
    {
        $forbiddenFields = $aclManager->getScopeForbiddenFieldList($user, $entityType);
        $forbiddenAttrs = $aclManager->getScopeForbiddenAttributeList($user, $entityType);

        if (
            !$aclManager->checkField($user, $entityType, Field::NAME, Table::ACTION_READ) ||
            in_array(Field::NAME, $forbiddenFields, true) ||
            in_array(Field::NAME, $forbiddenAttrs, true)
        ) {
            return false;
        }

        if (
            $entityType === Email::ENTITY_TYPE &&
            (
                !$aclManager->checkField($user, $entityType, 'subject', Table::ACTION_READ) ||
                in_array('subject', $forbiddenFields, true) ||
                in_array('subject', $forbiddenAttrs, true)
            )
        ) {
            return false;
        }

        if ($this->metadata->get(['entityDefs', $entityType, 'fields', Field::NAME, 'type']) === 'personName') {
            $rawFormat = $this->config->get('personNameFormat');
            $format = is_string($rawFormat) && $rawFormat !== '' ? $rawFormat : 'firstLast';
            $nameParts = ($format === 'firstLast' || $format === 'lastFirst')
                ? ['firstName', 'lastName']
                : ['firstName', 'middleName', 'lastName'];

            foreach ($nameParts as $part) {
                if (
                    !$aclManager->checkField($user, $entityType, $part, Table::ACTION_READ) ||
                    in_array($part, $forbiddenFields, true) ||
                    in_array($part, $forbiddenAttrs, true)
                ) {
                    return false;
                }
            }
        }

        return true;
    }

    protected function processNotificationNoteStatus(Note $note, User $user): void
    {
        if (!$user->isActive() || ($user->isPortal() && $note->isInternal())) {
            return;
        }

        $aclManager = $this->getUserAclManager($user);

        if (!$aclManager) {
            return;
        }

        $noteForUser = clone $note;
        $this->noteAccessControl->apply($noteForUser, $user);

        $parentId = $noteForUser->getParentId();
        $parentType = $noteForUser->getParentType();

        $emailAddress = $user->getEmailAddress();

        if (!$emailAddress) {
            return;
        }

        $data = [];

        if (!$parentId || !$parentType || !$this->entityManager->hasRepository($parentType)) {
            return;
        }

        $parent = $this->entityManager->getEntityById($parentType, $parentId);

        if (!$parent || !$this->checkParentAccess($aclManager, $user, $parent)) {
            return;
        }

        $noteForbiddenFields = $aclManager->getScopeForbiddenFieldList($user, Note::ENTITY_TYPE);
        $noteForbiddenLinks = $aclManager->getScopeForbiddenLinkList($user, Note::ENTITY_TYPE);
        $noteForbiddenAttrs = $aclManager->getScopeForbiddenAttributeList($user, Note::ENTITY_TYPE);
        $canReadNoteSuperParentField =
            $aclManager->checkField($user, Note::ENTITY_TYPE, 'superParent', Table::ACTION_READ) &&
            !in_array('superParent', $noteForbiddenFields, true) &&
            !in_array('superParent', $noteForbiddenLinks, true) &&
            !in_array('superParentId', $noteForbiddenAttrs, true) &&
            !in_array('superParentType', $noteForbiddenAttrs, true);

        $superParent = $canReadNoteSuperParentField ? $noteForUser->getSuperParent() : null;
        $canReadSuperParent = $superParent !== null &&
            $aclManager->tryCheck($user, $superParent, Table::ACTION_READ);
        $canReadSuperParentName = $canReadSuperParent &&
            !in_array('superParentName', $noteForbiddenAttrs, true) &&
            $this->canReadEntityName($aclManager, $user, $superParent->getEntityType());

        if ($canReadSuperParentName) {
            $noteForUser->loadParentNameField('superParent');
        } else {
            $noteForUser->clear('superParentName');

            if (!$canReadSuperParent) {
                $noteForUser->clear('superParentId');
                $noteForUser->clear('superParentType');
            }
        }

        $userLanguage = $this->getUserLanguage($user);
        $htmlizer = $this->getHtmlizer($user);

        $data['url'] = "{$this->getSiteUrl($user)}/#$parentType/view/$parentId";
        $data['parentName'] = $this->canReadEntityName($aclManager, $user, $parentType) ?
            $parent->get(Field::NAME) :
            '';
        $data['parentType'] = $parentType;
        $data['parentId'] = $parentId;
        $data['superParentName'] = $canReadSuperParentName ?
            $noteForUser->get('superParentName') :
            null;
        $data['superParentType'] = $canReadSuperParent ? $noteForUser->getSuperParentType() : null;
        $data['superParentId'] = $canReadSuperParent ? $noteForUser->getSuperParentId() : null;
        $data['name'] = $data['parentName'];
        $data['entityType'] = $userLanguage->translateLabel($parentType, 'scopeNames');
        $data['entityTypeLowerFirst'] = Util::mbLowerCaseFirst($data['entityType']);

        $noteData = $noteForUser->getData();

        $value = $noteData->value ?? null;
        $field = $this->metadata->get("scopes.$parentType.statusField");

        if ($value === null || !$field || !is_string($field)) {
            return;
        }

        $data['value'] = $value;
        $data['field'] = $field;
        $data['valueTranslated'] = $userLanguage->translateOption($value, $field, $parentType);
        $data['fieldTranslated'] = $userLanguage->translateLabel($field, 'fields', $parentType);
        $data['fieldTranslatedLowerCase'] = Util::mbLowerCaseFirst($data['fieldTranslated']);

        $data['userName'] = $noteForUser->get('createdByName');

        $subjectTpl = $this->templateFileManager->getTemplate('noteStatus', 'subject', $parentType);
        $bodyTpl = $this->templateFileManager->getTemplate('noteStatus', 'body', $parentType);

        $subjectTpl = str_replace(["\n", "\r"], '', $subjectTpl);

        $subject = $htmlizer->render(
            entity: $noteForUser,
            template: $subjectTpl,
            additionalData: $data,
            skipLinks: true,
            skipInlineAttachmentHandling: true,
        );

        $body = $htmlizer->render(
            entity: $noteForUser,
            template: $bodyTpl,
            additionalData: $data,
            skipLinks: true,
            skipInlineAttachmentHandling: true,
        );

        $email = $this->entityManager->getRDBRepositoryByClass(Email::class)->getNew();

        $email
            ->setSubject($subject)
            ->setBody($body)
            ->setIsHtml()
            ->addToAddress($emailAddress)
            ->setParent(LinkParent::create($parentType, $parentId));

        $email->set('isSystem', true);

        $senderParams = SenderParams::create();

        $handler = $this->getHandler('status', $parentType);

        if ($handler) {
            $handler->prepareEmail($email, $parent, $user);

            $senderParams = $handler->getSenderParams($parent, $user) ?? $senderParams;
        }

        $senderParams = $senderParams->withoutInlineAttachments();

        $sender = $this->emailSender->withParams($senderParams);

        try {
            $sender->send($email);
        } catch (Exception $e) {
            $this->log->error("Email notification: {$e->getMessage()}", ['exception' => $e]);
        }
    }

    protected function processNotificationNoteEmailReceived(Note $note, User $user): void
    {
        if (!$user->isActive() || ($user->isPortal() && $note->isInternal())) {
            return;
        }

        $aclManager = $this->getUserAclManager($user);

        if (!$aclManager) {
            return;
        }

        $parentId = $note->get('parentId');
        $parentType = $note->getParentType();

        $allowedEntityTypeList = $this->config->get('streamEmailNotificationsEmailReceivedEntityTypeList');

        if (
            is_array($allowedEntityTypeList) &&
            !in_array($parentType, $allowedEntityTypeList)
        ) {
            return;
        }

        $emailAddress = $user->getEmailAddress();

        if (!$emailAddress) {
            return;
        }

        $noteData = $note->getData();

        if (!isset($noteData->emailId)) {
            return;
        }

        $emailSubject = $this->entityManager->getEntityById(Email::ENTITY_TYPE, $noteData->emailId);

        if (!$emailSubject || !$aclManager->tryCheck($user, $emailSubject, Table::ACTION_READ)) {
            return;
        }

        $emailAddresses = $this->entityManager
            ->getRelation($user, Link::EMAIL_ADDRESSES)
            ->find();

        foreach ($emailAddresses as $ea) {
            if (
                $this->entityManager->getRelation($emailSubject, 'toEmailAddresses')->isRelated($ea) ||
                $this->entityManager->getRelation($emailSubject, 'ccEmailAddresses')->isRelated($ea)
            ) {
                return;
            }
        }

        $noteForUser = clone $note;
        $this->noteAccessControl->apply($noteForUser, $user);
        $noteData = $noteForUser->getData();

        $data = [];

        $data['fromName'] = '';

        if ($aclManager->checkField($user, Email::ENTITY_TYPE, 'from')) {
            if (isset($noteData->personEntityName)) {
                $personType = $noteData->personEntityType ?? null;
                $personId = $noteData->personEntityId ?? null;

                if (
                    is_string($personType) &&
                    $personType !== '' &&
                    is_string($personId) &&
                    $personId !== '' &&
                    $this->entityManager->hasRepository($personType)
                ) {
                    $personEntity = $this->entityManager->getEntityById($personType, $personId);

                    if (
                        $personEntity &&
                        $aclManager->tryCheck($user, $personEntity, Table::ACTION_READ) &&
                        $this->canReadEntityName($aclManager, $user, $personType)
                    ) {
                        $data['fromName'] = $noteData->personEntityName;
                    } elseif (isset($noteData->fromString)) {
                        $data['fromName'] = $noteData->fromString;
                    }
                } elseif (isset($noteData->fromString)) {
                    $data['fromName'] = $noteData->fromString;
                }
            } elseif (isset($noteData->fromString)) {
                $data['fromName'] = $noteData->fromString;
            }
        }

        $data['subject'] = '';

        if (
            isset($noteData->emailName) &&
            $aclManager->checkField($user, Email::ENTITY_TYPE, Field::NAME) &&
            $aclManager->checkField($user, Email::ENTITY_TYPE, 'subject')
        ) {
            $data['subject'] = $noteData->emailName;
        }

        $canReadEmailBody =
            $aclManager->checkField($user, Email::ENTITY_TYPE, 'body') &&
            $aclManager->checkField($user, Email::ENTITY_TYPE, 'bodyPlain');

        $data['post'] = ($canReadEmailBody && $noteForUser->has('post')) ?
            Markdown::transform($noteForUser->getPost() ?? '') :
            '';

        if (!$parentId || !$parentType || !$this->entityManager->hasRepository($parentType)) {
            return;
        }

        $parent = $this->entityManager->getEntityById($parentType, $parentId);

        if (!$parent || !$this->checkParentAccess($aclManager, $user, $parent)) {
            return;
        }

        $userLanguage = $this->getUserLanguage($user);
        $htmlizer = $this->getHtmlizer($user);

        $data['url'] = "{$this->getSiteUrl($user)}/#$parentType/view/$parentId";
        $data['parentName'] = $this->canReadEntityName($aclManager, $user, $parentType) ?
            $parent->get(Field::NAME) :
            '';
        $data['parentType'] = $parentType;
        $data['parentId'] = $parentId;

        $data['name'] = $data['parentName'];

        $data['entityType'] = $userLanguage->translateLabel($parentType, 'scopeNames');
        $data['entityTypeLowerFirst'] = Util::mbLowerCaseFirst($data['entityType']);

        $subjectTpl = $this->templateFileManager->getTemplate('noteEmailReceived', 'subject', $parentType);
        $bodyTpl = $this->templateFileManager->getTemplate('noteEmailReceived', 'body', $parentType);

        $subjectTpl = str_replace(["\n", "\r"], '', $subjectTpl);

        $subject = $htmlizer->render(
            $noteForUser,
            $subjectTpl,
            $data,
            true,
            true
        );

        $body = $htmlizer->render(
            $noteForUser,
            $bodyTpl,
            $data,
            true,
            true
        );

        /** @var Email $email */
        $email = $this->entityManager->getNewEntity(Email::ENTITY_TYPE);

        $email
            ->setSubject($subject)
            ->setBody($body)
            ->setIsHtml()
            ->addToAddress($emailAddress)
            ->setParent(LinkParent::create($parentType, $parentId));

        $email->set('isSystem', true);

        $senderParams = SenderParams::create();

        $handler = $this->getHandler('emailReceived', $parentType);

        if ($handler) {
            $handler->prepareEmail($email, $parent, $user);

            $senderParams = $handler->getSenderParams($parent, $user) ?? $senderParams;
        }

        $senderParams = $senderParams->withoutInlineAttachments();

        try {
            $this->emailSender
                ->withParams($senderParams)
                ->send($email);
        } catch (Exception $e) {
            $this->log->error("Email notification: {$e->getMessage()}", ['exception' => $e]);
        }
    }

    private function getHtmlizer(User $user): Htmlizer
    {
        return $this->htmlizerFactory->createForUser($user);
    }

    private function getUserAclManager(User $user): ?AclManager
    {
        try {
            return $this->userAclManagerProvider->get($user);
        } catch (NotAvailable) {
            return null;
        }
    }

    private function getUserLanguage(User $user): Language
    {
        /** @var ?Preferences $preferences */
        $preferences = $user->hasId() ?
            $this->entityManager->getEntityById(Preferences::ENTITY_TYPE, $user->getId()) :
            null;

        $langName = $preferences?->get('language');

        if (is_string($langName) && $langName !== '') {
            return $this->languageFactory->create($langName);
        }

        if ($user->isPortal()) {
            $portalLang = $this->userAclManagerProvider->resolveActivePortal($user)?->get('language');

            if (is_string($portalLang) && $portalLang !== '') {
                return $this->languageFactory->create($portalLang);
            }
        }

        return $this->language;
    }

    private function checkParentAccess(AclManager $aclManager, User $user, Entity $parent): bool
    {
        try {
            return $aclManager->checkEntityStream($user, $parent) &&
                $aclManager->checkEntityRead($user, $parent);
        } catch (NotImplemented) {
            return false;
        }
    }

    private function checkNoteAccessWithoutParent(
        AclManager $aclManager,
        User $user,
        Note $note,
        ?Portal &$matchedPortal = null,
    ): bool {
        if ($user->isPortal()) {
            if ($note->isInternal()) {
                return false;
            }

            if ($note->getCreatedById() === $user->getId()) {
                $matchedPortal = $this->userAclManagerProvider->resolveActivePortal($user);

                return true;
            }

            if ($note->get('targetType') !== Note::TARGET_PORTALS) {
                return false;
            }

            $notePortalIdList = $note->getLinkMultipleIdList('portals');

            if ($notePortalIdList === []) {
                return false;
            }

            $primaryPortal = $this->userAclManagerProvider->resolveActivePortal($user);

            if ($primaryPortal && in_array($primaryPortal->getId(), $notePortalIdList, true)) {
                $matchedPortal = $primaryPortal;

                return true;
            }

            /** @var ?Portal $activePortal */
            $activePortal = $this->entityManager
                ->getRDBRepository(User::ENTITY_TYPE)
                ->getRelation($user, 'portals')
                ->where([
                    'id' => $notePortalIdList,
                    'isActive' => true,
                ])
                ->order('id')
                ->findOne();

            if (!$activePortal) {
                return false;
            }

            $matchedPortal = $activePortal;

            return true;
        }

        return $aclManager->tryCheck($user, $note, Table::ACTION_READ);
    }

    private function getPortalRepository(): PortalRepository
    {
        /** @var PortalRepository */
        return $this->entityManager->getRepository(Portal::ENTITY_TYPE);
    }

    /**
     * @return string[]
     */
    private function getNoteNotificationTypeList(): array
    {
        /** @var string[] $output */
        $output = $this->config->get('streamEmailNotificationsTypeList', []);

        if (in_array(self::TYPE_STATUS, $output)) {
            $output[] = Note::TYPE_UPDATE;

            $output = array_values(array_filter($output, fn ($v) => $v !== self::TYPE_STATUS));
        }

        return $output;
    }
}
