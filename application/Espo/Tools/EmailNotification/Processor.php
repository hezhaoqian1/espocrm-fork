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
use Espo\Core\Utils\ObjectUtil;
use Espo\Core\Utils\TemplateFileManager;
use Espo\Core\Utils\Util;
use Espo\Entities\Email;
use Espo\Entities\EmailAddress;
use Espo\Entities\Note;
use Espo\Entities\Notification;
use Espo\Entities\Portal;
use Espo\Entities\Preferences;
use Espo\Entities\User;
use Espo\ORM\Collection;
use Espo\ORM\Entity;
use Espo\ORM\EntityManager;
use Espo\ORM\Name\Attribute;
use Espo\ORM\Query\SelectBuilder as SelectBuilder;
use Espo\ORM\Repository\RDBRepository;
use Espo\Repositories\Portal as PortalRepository;
use Espo\Repositories\Preferences as PreferencesRepository;
use Espo\Tools\Stream\NoteAccessControl;

use Exception;
use DateTime;
use PDO;
use stdClass;
use Throwable;

class Processor
{
    private const HOURS_THRESHOLD = 5;
    private const PROCESS_MAX_COUNT = 200;
    private const int PRELOAD_BATCH_SIZE = 200;
    private const string RELATION_EMAIL_EMAIL_ADDRESS = 'EmailEmailAddress';

    private const TYPE_STATUS = 'Status';

    /** @var array<string,?EmailNotificationHandler>  */
    private $emailNotificationEntityHandlerHash = [];
    /** @var array<string,?Portal> */
    private $userIdPortalCacheMap = [];
    private UserAclManagerProvider $userAclManagerProvider;
    private LanguageFactory $languageFactory;

    private bool $isInProcessRun = false;
    /** @var array<string, User> */
    private array $preloadedUsers = [];
    /** @var array<string, true> */
    private array $preloadedUserIds = [];
    /** @var array<string, ?Preferences> */
    private array $preloadedPreferences = [];
    /** @var array<string, true> */
    private array $preloadedPreferenceIds = [];
    /** @var array<string, Note> */
    private array $preloadedNotes = [];
    /** @var array<string, true> */
    private array $preloadedNoteIds = [];
    /** @var array<string, array<string, Entity>> */
    private array $preloadedEntities = [];
    /** @var array<string, array<string, true>> */
    private array $preloadedEntityIds = [];
    /** @var array<string, Email> */
    private array $preloadedEmails = [];
    /** @var array<string, true> */
    private array $preloadedEmailIds = [];
    /** @var array<string, array<string, true>> */
    private array $preloadedUserEmailAddressIds = [];
    /** @var array<string, array<string, true>> */
    private array $preloadedEmailRecipientAddressIds = [];
    /** @var array<string, bool> */
    private array $hasRepositoryCache = [];
    /** @var array<string, string> */
    private array $templateCache = [];
    /** @var array<string, ?AclManager> */
    private array $userAclManagerCache = [];
    /** @var array<string, Htmlizer> */
    private array $userHtmlizerCache = [];
    /** @var array<string, Language> */
    private array $userLanguageCache = [];
    /** @var array<string, Language> */
    private array $languageByNameCache = [];
    /** @var array<string, ?Portal> */
    private array $userActivePortalCache = [];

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

        /** @var list<Notification> $notificationList */
        $notificationList = [];

        foreach ($notifications as $notification) {
            $notificationList[] = $notification;
        }

        if ($notificationList === []) {
            return;
        }

        try {
            $this->isInProcessRun = true;

            $this->preloadForNotifications($notificationList);

            foreach ($notificationList as $notification) {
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
        } finally {
            $this->clearRunCaches();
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
        $userId = $notification->get('userId');

        if (!is_string($userId) || $userId === '') {
            return;
        }

        $user = $this->getUserById($userId);

        if (!$user || !$user->isActive()) {
            return;
        }

        $emailAddress = $user->get('emailAddress');

        if (!$emailAddress) {
            return;
        }

        $preferences = $this->getPreferencesById($userId);

        if (!$preferences) {
            return;
        }

        if (!$preferences->get('receiveMentionEmailNotifications')) {
            return;
        }

        if (!$notification->getRelated() || $notification->getRelated()->getEntityType() !== Note::ENTITY_TYPE) {
            return;
        }

        $note = $this->getNoteById($notification->getRelated()->getId());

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

        $related = $this->getNoteRelatedEntity($note);

        if ($related && !$aclManager->tryCheck($user, $related, Table::ACTION_READ)) {
            return;
        }

        $parent = null;

        $parentId = $note->getParentId();
        $parentType = $note->getParentType();

        $data = [];

        if ($parentId && $parentType) {
            if (!$this->hasRepository($parentType)) {
                return;
            }

            $parent = $this->getEntityByTypeAndId($parentType, $parentId);

            if (!$parent || !$this->checkParentAccess($aclManager, $user, $parent)) {
                return;
            }

            $data['url'] = "{$this->getSiteUrl($user)}/#$parentType/view/$parentId";
            $data['parentName'] = $aclManager->checkField($user, $parentType, Field::NAME) ?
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

        $data['userName'] = $note->get('createdByName');

        $post = $note->getPost() ?? '';


        $data['post'] = Markdown::transform($post);

        $subjectTpl = $this->getTemplate('mention', 'subject');
        $bodyTpl = $this->getTemplate('mention', 'body');

        $subjectTpl = str_replace(["\n", "\r"], '', $subjectTpl);

        $htmlizer = $this->getHtmlizer($user);

        $subject = $htmlizer->render($note, $subjectTpl, $data, true, true);
        $body = $htmlizer->render($note, $bodyTpl, $data, true, true);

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
        $userId = $notification->getUserId();

        if (!is_string($userId) || $userId === '') {
            return;
        }

        if ($this->isInProcessRun) {
            $user = $this->getUserById($userId, true);

            if (!$user || !$user->isActive()) {
                return;
            }

            if (!$user->getEmailAddress()) {
                return;
            }

            $preferences = $this->getPreferencesById($userId);

            if (!$preferences || !$preferences->get('receiveStreamEmailNotifications')) {
                return;
            }

            $note = $this->getNoteById($noteId, true);

            if (
                !$note ||
                !in_array($note->getType(), $this->getNoteNotificationTypeList())
            ) {
                return;
            }
        } else {
            $note = $this->getNoteById($noteId, true);

            if (
                !$note ||
                !in_array($note->getType(), $this->getNoteNotificationTypeList())
            ) {
                return;
            }

            $user = $this->getUserById($userId, true);

            if (!$user || !$user->isActive()) {
                return;
            }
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

        if (!$this->isInProcessRun) {
            $preferences = $this->getPreferencesById($userId);

            if (!$preferences) {
                return;
            }

            if (!$preferences->get('receiveStreamEmailNotifications')) {
                return;
            }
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

        $related = $this->getNoteRelatedEntity($note);

        if ($related && !$aclManager->tryCheck($user, $related, Table::ACTION_READ)) {
            return;
        }

        $parentId = $note->getParentId();
        $parentType = $note->getParentType();

        $emailAddress = $user->getEmailAddress();

        if (!$emailAddress) {
            return;
        }

        $data = [];

        $data['userName'] = $note->get('createdByName');

        $data['post'] = Markdown::transform($note->getPost() ?? '');

        $parent = null;
        $userLanguage = $this->getUserLanguage($user);
        $htmlizer = $this->getHtmlizer($user);

        if ($parentId && $parentType) {
            if (!$this->hasRepository($parentType)) {
                return;
            }

            $parent = $this->getEntityByTypeAndId($parentType, $parentId);

            if (!$parent || !$this->checkParentAccess($aclManager, $user, $parent)) {
                return;
            }

            $data['url'] = "{$this->getSiteUrl($user)}/#$parentType/view/$parentId";
            $data['parentName'] = $aclManager->checkField($user, $parentType, Field::NAME) ?
                $parent->get(Field::NAME) :
                '';
            $data['parentType'] = $parentType;
            $data['parentId'] = $parentId;

            $data['name'] = $data['parentName'];

            $data['entityType'] = $userLanguage->translateLabel($parentType, 'scopeNames');
            $data['entityTypeLowerFirst'] = Util::mbLowerCaseFirst($data['entityType']);

            $subjectTpl = $this->getTemplate('notePost', 'subject', $parentType);
            $bodyTpl = $this->getTemplate('notePost', 'body', $parentType);

            $subjectTpl = str_replace(["\n", "\r"], '', $subjectTpl);

            $subject = $htmlizer->render(
                $note,
                $subjectTpl,
                $data,
                true,
                true
            );

            $body = $htmlizer->render(
                $note,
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

            $subjectTpl = $this->getTemplate('notePostNoParent', 'subject');
            $bodyTpl = $this->getTemplate('notePostNoParent', 'body');

            $subjectTpl = str_replace(["\n", "\r"], '', $subjectTpl);

            $subject = $htmlizer->render($note, $subjectTpl, $data, true, true);
            $body = $htmlizer->render($note, $bodyTpl, $data, true, true);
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

        $userKey = $user->hasId() ? "\0" . $user->getId() : null;

        if ($userKey !== null && array_key_exists($userKey, $this->userIdPortalCacheMap)) {
            $portal = $this->userIdPortalCacheMap[$userKey];
        } else {
            $portal = $this->resolveActivePortal($user);

            if ($portal) {
                $this->getPortalRepository()->loadUrlField($portal);
            }

            if ($userKey !== null) {
                $this->userIdPortalCacheMap[$userKey] = $portal;
            }
        }

        if ($portal) {
            return rtrim($portal->get('url'), '/');
        }

        return $this->applicationConfig->getSiteUrl();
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

        $noteForUser = $this->cloneNoteForUser($note);
        $this->noteAccessControl->apply($noteForUser, $user);

        $parentId = $noteForUser->getParentId();
        $parentType = $noteForUser->getParentType();

        $emailAddress = $user->getEmailAddress();

        if (!$emailAddress) {
            return;
        }

        $data = [];

        if (!$parentId || !$parentType || !$this->hasRepository($parentType)) {
            return;
        }

        $parent = $this->getEntityByTypeAndId($parentType, $parentId);

        if (!$parent || !$this->checkParentAccess($aclManager, $user, $parent)) {
            return;
        }

        $superParent = $this->loadSuperParentForNote($noteForUser);
        $canReadSuperParent = $superParent !== null &&
            $aclManager->tryCheck($user, $superParent, Table::ACTION_READ);

        $userLanguage = $this->getUserLanguage($user);
        $htmlizer = $this->getHtmlizer($user);

        $data['url'] = "{$this->getSiteUrl($user)}/#$parentType/view/$parentId";
        $data['parentName'] = $aclManager->checkField($user, $parentType, Field::NAME) ?
            $parent->get(Field::NAME) :
            '';
        $data['parentType'] = $parentType;
        $data['parentId'] = $parentId;
        $data['superParentName'] = $canReadSuperParent &&
            $aclManager->checkField($user, $superParent->getEntityType(), Field::NAME) ?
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

        $subjectTpl = $this->getTemplate('noteStatus', 'subject', $parentType);
        $bodyTpl = $this->getTemplate('noteStatus', 'body', $parentType);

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

        $emailId = $noteData->emailId ?? null;

        if (!is_string($emailId) || $emailId === '') {
            return;
        }

        $emailSubject = $this->getEmailById($emailId);

        if (!$emailSubject || !$aclManager->tryCheck($user, $emailSubject, Table::ACTION_READ)) {
            return;
        }

        if ($this->isUserEmailRecipient($user, $emailSubject)) {
            return;
        }

        $noteForUser = $this->cloneNoteForUser($note, alwaysClone: true);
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
                    $this->hasRepository($personType)
                ) {
                    $personEntity = $this->getEntityByTypeAndId($personType, $personId);

                    if (
                        $personEntity &&
                        $aclManager->tryCheck($user, $personEntity, Table::ACTION_READ) &&
                        $aclManager->checkField($user, $personType, Field::NAME)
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

        if (!$parentId || !is_string($parentId) || !$parentType || !$this->hasRepository($parentType)) {
            return;
        }

        $parent = $this->getEntityByTypeAndId($parentType, $parentId);

        if (!$parent || !$this->checkParentAccess($aclManager, $user, $parent)) {
            return;
        }

        $userLanguage = $this->getUserLanguage($user);
        $htmlizer = $this->getHtmlizer($user);

        $data['url'] = "{$this->getSiteUrl($user)}/#$parentType/view/$parentId";
        $data['parentName'] = $aclManager->checkField($user, $parentType, Field::NAME) ?
            $parent->get(Field::NAME) :
            '';
        $data['parentType'] = $parentType;
        $data['parentId'] = $parentId;

        $data['name'] = $data['parentName'];

        $data['entityType'] = $userLanguage->translateLabel($parentType, 'scopeNames');
        $data['entityTypeLowerFirst'] = Util::mbLowerCaseFirst($data['entityType']);

        $subjectTpl = $this->getTemplate('noteEmailReceived', 'subject', $parentType);
        $bodyTpl = $this->getTemplate('noteEmailReceived', 'body', $parentType);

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
        $userKey = $this->isInProcessRun && $user->hasId() ? "\0" . $user->getId() : null;

        if ($userKey !== null && isset($this->userHtmlizerCache[$userKey])) {
            return $this->userHtmlizerCache[$userKey];
        }

        $htmlizer = $this->htmlizerFactory->createForUser($user);

        if ($userKey !== null) {
            $this->userHtmlizerCache[$userKey] = $htmlizer;
        }

        return $htmlizer;
    }

    private function getUserAclManager(User $user): ?AclManager
    {
        $userKey = $this->isInProcessRun && $user->hasId() ? "\0" . $user->getId() : null;

        if ($userKey !== null && array_key_exists($userKey, $this->userAclManagerCache)) {
            return $this->userAclManagerCache[$userKey];
        }

        try {
            $aclManager = $this->userAclManagerProvider->get($user);
        } catch (NotAvailable) {
            $aclManager = null;
        }

        if ($userKey !== null) {
            $this->userAclManagerCache[$userKey] = $aclManager;
        }

        return $aclManager;
    }

    private function resolveActivePortal(User $user): ?Portal
    {
        $userKey = $this->isInProcessRun && $user->hasId() ? "\0" . $user->getId() : null;

        if ($userKey !== null && array_key_exists($userKey, $this->userActivePortalCache)) {
            return $this->userActivePortalCache[$userKey];
        }

        $portal = $this->userAclManagerProvider->resolveActivePortal($user);

        if ($userKey !== null) {
            $this->userActivePortalCache[$userKey] = $portal;
        }

        return $portal;
    }

    private function getUserLanguage(User $user): Language
    {
        $userKey = $this->isInProcessRun && $user->hasId() ? "\0" . $user->getId() : null;

        if ($userKey !== null && isset($this->userLanguageCache[$userKey])) {
            return $this->userLanguageCache[$userKey];
        }

        $preferences = $user->hasId() ?
            $this->getPreferencesById($user->getId()) :
            null;

        $langName = $preferences?->get('language');
        $resolvedLanguage = null;

        if (is_string($langName) && $langName !== '') {
            $resolvedLanguage = $this->getLanguageByName($langName);
        } elseif ($user->isPortal()) {
            $portalLang = $this->resolveActivePortal($user)?->get('language');

            if (is_string($portalLang) && $portalLang !== '') {
                $resolvedLanguage = $this->getLanguageByName($portalLang);
            }
        }

        $resolvedLanguage ??= $this->language;

        if ($userKey !== null) {
            $this->userLanguageCache[$userKey] = $resolvedLanguage;
        }

        return $resolvedLanguage;
    }

    private function getLanguageByName(string $langName): Language
    {
        if (!$this->isInProcessRun) {
            return $this->languageFactory->create($langName);
        }

        $key = "\0" . $langName;

        if (!isset($this->languageByNameCache[$key])) {
            $this->languageByNameCache[$key] = $this->languageFactory->create($langName);
        }

        return $this->languageByNameCache[$key];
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
                $matchedPortal = $this->resolveActivePortal($user);

                return true;
            }

            if ($note->get('targetType') !== Note::TARGET_PORTALS) {
                return false;
            }

            $notePortalIdList = $note->getLinkMultipleIdList('portals');

            if ($notePortalIdList === []) {
                return false;
            }

            $primaryPortal = $this->resolveActivePortal($user);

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

    /**
     * @param list<Notification> $notificationList
     */
    private function preloadForNotifications(array $notificationList): void
    {
        $rawUserIds = [];

        foreach ($notificationList as $notification) {
            try {
                $type = $notification->getType();

                if ($type === Notification::TYPE_NOTE) {
                    $rawUserIds[] = $notification->getUserId();
                } else if ($type === Notification::TYPE_MENTION_IN_POST) {
                    $rawUserIds[] = $notification->get('userId');
                }
            } catch (Throwable) {
                continue;
            }
        }

        $uniqueUserIds = $this->normalizeIdList($rawUserIds);

        $this->preloadUsers($uniqueUserIds);

        /** @var array<string, list<string>> $requestedUserIdsByCanonicalKey */
        $requestedUserIdsByCanonicalKey = [];
        /** @var list<string> $canonicalUserIdsForPreferences */
        $canonicalUserIdsForPreferences = [];

        foreach ($uniqueUserIds as $requestedUserId) {
            $user = $this->preloadedUsers["\0" . $requestedUserId] ?? null;

            if ($user === null || !$user->isActive() || !$this->hasUserEmailAddress($user)) {
                continue;
            }

            $canonicalUserId = $user->hasId() ? $user->getId() : $requestedUserId;
            $canonicalKey = "\0" . $canonicalUserId;

            if (!isset($requestedUserIdsByCanonicalKey[$canonicalKey])) {
                $canonicalUserIdsForPreferences[] = $canonicalUserId;
                $requestedUserIdsByCanonicalKey[$canonicalKey] = [];
            }

            $requestedUserIdsByCanonicalKey[$canonicalKey][] = $requestedUserId;
        }

        $this->preloadPreferences($canonicalUserIdsForPreferences, $requestedUserIdsByCanonicalKey);

        $rawNoteIds = [];

        foreach ($notificationList as $notification) {
            try {
                $type = $notification->getType();

                if ($type !== Notification::TYPE_NOTE && $type !== Notification::TYPE_MENTION_IN_POST) {
                    continue;
                }

                $userId = $type === Notification::TYPE_NOTE
                    ? $notification->getUserId()
                    : $notification->get('userId');

                if (!is_string($userId) || $userId === '') {
                    continue;
                }

                $userKey = "\0" . $userId;
                $user = $this->preloadedUsers[$userKey] ?? null;

                if ($user === null || !$user->isActive() || !$this->hasUserEmailAddress($user)) {
                    continue;
                }

                if (isset($this->preloadedPreferenceIds[$userKey])) {
                    $preferences = $this->preloadedPreferences[$userKey] ?? null;
                    $prefAttr = $type === Notification::TYPE_MENTION_IN_POST
                        ? 'receiveMentionEmailNotifications'
                        : 'receiveStreamEmailNotifications';

                    if (!$preferences || !$preferences->get($prefAttr)) {
                        continue;
                    }
                }

                $relatedNoteId = $this->extractRelatedNoteId($notification);

                if ($relatedNoteId !== null) {
                    $rawNoteIds[] = $relatedNoteId;
                }
            } catch (Throwable) {
                continue;
            }
        }

        $uniqueNoteIds = $this->normalizeIdList($rawNoteIds);

        $this->preloadNotes($uniqueNoteIds);

        $noteNotificationTypeList = $this->getNoteNotificationTypeList();
        $allowedEmailReceivedEntityTypeList = $this->config->get('streamEmailNotificationsEmailReceivedEntityTypeList');

        /** @var array<string, list<mixed>> $rawEntityIdsByType */
        $rawEntityIdsByType = [];
        /** @var list<mixed> $rawEmailIds */
        $rawEmailIds = [];
        /** @var list<array{emailId: string, userId: string}> $emailReceivedPairs */
        $emailReceivedPairs = [];

        foreach ($notificationList as $notification) {
            try {
                $type = $notification->getType();

                if ($type !== Notification::TYPE_MENTION_IN_POST && $type !== Notification::TYPE_NOTE) {
                    continue;
                }

                $userId = $type === Notification::TYPE_NOTE
                    ? $notification->getUserId()
                    : $notification->get('userId');

                if (!is_string($userId) || $userId === '') {
                    continue;
                }

                $userKey = "\0" . $userId;
                $user = $this->preloadedUsers[$userKey] ?? null;

                if ($user === null || !$user->isActive() || !$this->hasUserEmailAddress($user)) {
                    continue;
                }

                if (isset($this->preloadedPreferenceIds[$userKey])) {
                    $preferences = $this->preloadedPreferences[$userKey] ?? null;
                    $prefAttr = $type === Notification::TYPE_MENTION_IN_POST
                        ? 'receiveMentionEmailNotifications'
                        : 'receiveStreamEmailNotifications';

                    if (!$preferences || !$preferences->get($prefAttr)) {
                        continue;
                    }
                }

                $relatedNoteId = $this->extractRelatedNoteId($notification);

                if ($relatedNoteId === null) {
                    continue;
                }

                $note = $this->preloadedNotes["\0" . $relatedNoteId] ?? null;

                if ($note === null || ($user->isPortal() && $note->isInternal())) {
                    continue;
                }

                $parentType = $note->getParentType();
                $parentId = $note->getParentId();
                $noteRelatedType = $note->getRelatedType();
                $noteRelatedId = $note->getRelatedId();

                if ($type === Notification::TYPE_MENTION_IN_POST) {
                    if (
                        is_string($noteRelatedType) &&
                        $noteRelatedType !== '' &&
                        is_string($noteRelatedId) &&
                        $noteRelatedId !== ''
                    ) {
                        $rawEntityIdsByType[$noteRelatedType][] = $noteRelatedId;
                    }

                    if ($parentId && is_string($parentType) && $parentType !== '') {
                        $rawEntityIdsByType[$parentType][] = $parentId;
                    }

                    continue;
                }

                $noteType = $note->getType();

                if (!in_array($noteType, $noteNotificationTypeList)) {
                    continue;
                }

                if ($noteType === Note::TYPE_POST) {
                    if (
                        is_string($noteRelatedType) &&
                        $noteRelatedType !== '' &&
                        is_string($noteRelatedId) &&
                        $noteRelatedId !== ''
                    ) {
                        $rawEntityIdsByType[$noteRelatedType][] = $noteRelatedId;
                    }

                    if ($parentId && is_string($parentType) && $parentType !== '') {
                        $rawEntityIdsByType[$parentType][] = $parentId;
                    }

                    continue;
                }

                if ($noteType === Note::TYPE_UPDATE) {
                    $noteData = $note->getData();

                    if (!isset($noteData->value)) {
                        continue;
                    }

                    if ($parentId && is_string($parentType) && $parentType !== '') {
                        $rawEntityIdsByType[$parentType][] = $parentId;

                        $superParentType = $note->getSuperParentType();
                        $superParentId = $note->getSuperParentId();

                        if (
                            is_string($superParentType) &&
                            $superParentType !== '' &&
                            is_string($superParentId) &&
                            $superParentId !== ''
                        ) {
                            $rawEntityIdsByType[$superParentType][] = $superParentId;
                        }
                    }

                    continue;
                }

                if ($noteType === Note::TYPE_EMAIL_RECEIVED) {
                    if (
                        is_array($allowedEmailReceivedEntityTypeList) &&
                        !in_array($parentType, $allowedEmailReceivedEntityTypeList)
                    ) {
                        continue;
                    }

                    $noteData = $note->getData();
                    $emailId = $noteData->emailId ?? null;

                    if (!is_string($emailId) || $emailId === '') {
                        continue;
                    }

                    $rawEmailIds[] = $emailId;

                    if ($user->hasId()) {
                        $emailReceivedPairs[] = [
                            'emailId' => $emailId,
                            'userId' => $user->getId(),
                        ];
                    }

                    $personType = $noteData->personEntityType ?? null;
                    $personId = $noteData->personEntityId ?? null;

                    if (
                        is_string($personType) &&
                        $personType !== '' &&
                        is_string($personId) &&
                        $personId !== ''
                    ) {
                        $rawEntityIdsByType[$personType][] = $personId;
                    }

                    $rawParentId = $note->get('parentId');

                    if (
                        is_string($parentType) &&
                        $parentType !== '' &&
                        is_string($rawParentId) &&
                        $rawParentId !== ''
                    ) {
                        $rawEntityIdsByType[$parentType][] = $rawParentId;
                    }

                    continue;
                }

                if (
                    is_string($noteRelatedType) &&
                    $noteRelatedType !== '' &&
                    is_string($noteRelatedId) &&
                    $noteRelatedId !== ''
                ) {
                    $rawEntityIdsByType[$noteRelatedType][] = $noteRelatedId;
                }

                $noteData = $note->getData();
                $dataEmailId = $noteData->emailId ?? null;

                if (is_string($dataEmailId) && $dataEmailId !== '') {
                    $rawEmailIds[] = $dataEmailId;
                }

                if ($parentId && is_string($parentType) && $parentType !== '') {
                    $rawEntityIdsByType[$parentType][] = $parentId;
                }
            } catch (Throwable) {
                continue;
            }
        }

        if (isset($rawEntityIdsByType[Email::ENTITY_TYPE])) {
            foreach ($rawEntityIdsByType[Email::ENTITY_TYPE] as $rawEmailId) {
                $rawEmailIds[] = $rawEmailId;
            }

            unset($rawEntityIdsByType[Email::ENTITY_TYPE]);
        }

        $uniqueEmailIds = $this->normalizeIdList($rawEmailIds);

        $this->preloadEmails($uniqueEmailIds);
        $this->preloadEntitiesByType($rawEntityIdsByType);

        $foundEmailIds = [];
        $foundUserIds = [];

        foreach ($emailReceivedPairs as $pair) {
            $email = $this->preloadedEmails["\0" . $pair['emailId']] ?? null;

            if ($email === null || !$email->hasId()) {
                continue;
            }

            $foundEmailIds[] = $email->getId();
            $foundUserIds[] = $pair['userId'];
        }

        $uniqueFoundEmailIds = $this->normalizeIdList($foundEmailIds);
        $uniqueFoundUserIds = $this->normalizeIdList($foundUserIds);

        if ($uniqueFoundEmailIds !== [] && $uniqueFoundUserIds !== []) {
            $this->preloadUserEmailAddressIds($uniqueFoundUserIds);
            $this->preloadEmailRecipientAddressIds($uniqueFoundEmailIds);
        }
    }

    private function extractRelatedNoteId(Notification $notification): ?string
    {
        try {
            $related = $notification->getRelated();
        } catch (Throwable) {
            return null;
        }

        if (!$related || $related->getEntityType() !== Note::ENTITY_TYPE) {
            return null;
        }

        return $related->getId();
    }

    /**
     * @param list<string> $uniqueUserIds
     */
    private function preloadUsers(array $uniqueUserIds): void
    {
        if ($uniqueUserIds === []) {
            return;
        }

        try {
            $repository = $this->entityManager->getRDBRepositoryByClass(User::class);
        } catch (Throwable) {
            return;
        }

        $this->loadEntitiesByRdbBatch(
            $repository,
            $uniqueUserIds,
            $this->preloadedUsers,
            $this->preloadedUserIds,
        );
    }

    /**
     * @param list<string> $canonicalUserIds
     * @param array<string, list<string>> $requestedUserIdsByCanonicalKey
     */
    private function preloadPreferences(
        array $canonicalUserIds,
        array $requestedUserIdsByCanonicalKey,
    ): void {
        if ($canonicalUserIds === []) {
            return;
        }

        try {
            $repository = $this->entityManager->getRepository(Preferences::ENTITY_TYPE);
        } catch (Throwable) {
            return;
        }

        if (!$repository instanceof PreferencesRepository) {
            return;
        }

        foreach (array_chunk($canonicalUserIds, self::PRELOAD_BATCH_SIZE) as $chunk) {
            try {
                $preferencesMap = $repository->getByIdList($chunk);
            } catch (Throwable) {
                continue;
            }

            foreach ($chunk as $canonicalUserId) {
                $canonicalKey = "\0" . $canonicalUserId;
                $hasPreferences = array_key_exists($canonicalUserId, $preferencesMap);
                $preferences = $hasPreferences ? $preferencesMap[$canonicalUserId] : null;

                $this->preloadedPreferenceIds[$canonicalKey] = true;

                if ($hasPreferences) {
                    $this->preloadedPreferences[$canonicalKey] = $preferences;
                }

                foreach ($requestedUserIdsByCanonicalKey[$canonicalKey] ?? [] as $requestedUserId) {
                    $requestedKey = "\0" . $requestedUserId;
                    $this->preloadedPreferenceIds[$requestedKey] = true;

                    if ($hasPreferences) {
                        $this->preloadedPreferences[$requestedKey] = $preferences;
                    }
                }
            }
        }
    }

    /**
     * @param list<string> $uniqueNoteIds
     */
    private function preloadNotes(array $uniqueNoteIds): void
    {
        if ($uniqueNoteIds === []) {
            return;
        }

        try {
            $repository = $this->entityManager->getRDBRepositoryByClass(Note::class);
        } catch (Throwable) {
            return;
        }

        $this->loadEntitiesByRdbBatch(
            $repository,
            $uniqueNoteIds,
            $this->preloadedNotes,
            $this->preloadedNoteIds,
        );
    }

    /**
     * @param list<string> $uniqueEmailIds
     */
    private function preloadEmails(array $uniqueEmailIds): void
    {
        if ($uniqueEmailIds === []) {
            return;
        }

        try {
            $repository = $this->entityManager->getRDBRepositoryByClass(Email::class);
        } catch (Throwable) {
            return;
        }

        $this->loadEntitiesByRdbBatch(
            $repository,
            $uniqueEmailIds,
            $this->preloadedEmails,
            $this->preloadedEmailIds,
        );
    }

    /**
     * @param array<string, list<mixed>> $rawEntityIdsByType
     */
    private function preloadEntitiesByType(array $rawEntityIdsByType): void
    {
        foreach ($rawEntityIdsByType as $entityType => $rawIds) {
            $uniqueIds = $this->normalizeIdList($rawIds);

            if ($uniqueIds === []) {
                continue;
            }

            if ($entityType === User::ENTITY_TYPE) {
                $missingUserIds = array_values(array_filter(
                    $uniqueIds,
                    fn (string $id): bool => !isset($this->preloadedUserIds["\0" . $id]),
                ));

                $this->preloadUsers($missingUserIds);

                continue;
            }

            if ($entityType === Note::ENTITY_TYPE) {
                $missingNoteIds = array_values(array_filter(
                    $uniqueIds,
                    fn (string $id): bool => !isset($this->preloadedNoteIds["\0" . $id]),
                ));

                $this->preloadNotes($missingNoteIds);

                continue;
            }

            try {
                $defs = $this->entityManager->getDefs();

                if ($defs->hasEntity($entityType) && $defs->getEntity($entityType)->getParam('skipRebuild')) {
                    continue;
                }

                if (!$this->hasRepository($entityType)) {
                    continue;
                }

                $repository = $this->entityManager->getRepository($entityType);
            } catch (Throwable) {
                continue;
            }

            if (!$repository instanceof RDBRepository) {
                continue;
            }

            $missingIds = array_values(array_filter(
                $uniqueIds,
                fn (string $id): bool => !isset($this->preloadedEntityIds[$entityType]["\0" . $id]),
            ));

            if ($missingIds === []) {
                continue;
            }

            $this->preloadedEntities[$entityType] ??= [];
            $this->preloadedEntityIds[$entityType] ??= [];

            $this->loadEntitiesByRdbBatch(
                $repository,
                $missingIds,
                $this->preloadedEntities[$entityType],
                $this->preloadedEntityIds[$entityType],
            );
        }
    }

    /**
     * @template TEntity of Entity
     * @param RDBRepository<TEntity> $repository
     * @param list<string> $idList
     * @param array<string, TEntity> $targetMap
     * @param array<string, true> $preloadedIdSet
     */
    private function loadEntitiesByRdbBatch(
        RDBRepository $repository,
        array $idList,
        array &$targetMap,
        array &$preloadedIdSet,
    ): void {
        foreach (array_chunk($idList, self::PRELOAD_BATCH_SIZE) as $chunk) {
            /** @var array<string, true> $chunkSet */
            $chunkSet = [];

            foreach ($chunk as $requestedId) {
                $chunkSet["\0" . $requestedId] = true;
            }

            try {
                $collection = $repository
                    ->where([Attribute::ID => $chunk])
                    ->find();
            } catch (Throwable) {
                // Leave $preloadedIdSet unset for this chunk so per-notification processing
                // falls back to single-record lookup inside its own try/catch isolation.
                continue;
            }

            $hasReturnedRows = false;
            $hasUnmatchedReturnedRow = false;
            $hasNonAsciiReturnedRow = false;
            /** @var array<string, true> $returnedFoldedSet */
            $returnedFoldedSet = [];
            /** @var array<string, TEntity> $chunkFound */
            $chunkFound = [];

            try {
                foreach ($collection as $entity) {
                    if (!$entity->hasId()) {
                        continue;
                    }

                    $storedId = $entity->getId();
                    $storedKey = "\0" . $storedId;
                    $hasReturnedRows = true;

                    $chunkFound[$storedKey] = $entity;

                    if (!isset($chunkSet[$storedKey])) {
                        $hasUnmatchedReturnedRow = true;
                    }

                    $returnedFoldedSet["\0" . strtolower(rtrim($storedId, ' '))] = true;

                    if (!$hasNonAsciiReturnedRow && preg_match('/[^\x20-\x7E]/', $storedId) === 1) {
                        $hasNonAsciiReturnedRow = true;
                    }
                }
            } catch (Throwable) {
                continue;
            }

            foreach ($chunkFound as $storedKey => $entity) {
                $targetMap[$storedKey] = $entity;
                $preloadedIdSet[$storedKey] = true;
            }

            if (!$hasReturnedRows) {
                foreach ($chunk as $requestedId) {
                    $preloadedIdSet["\0" . $requestedId] = true;
                }

                continue;
            }

            // Under non-binary collations (e.g. MariaDB CI/AI/PAD-SPACE or ICU), a requested FK ID
            // may match a row whose stored ID differs in case/spacing/accents. Fall back at most once
            // per distinct potentially collation-matched unmatched ID via getById() so the DB's native
            // collation is authoritative (avoiding blind PHP case-folding cross-contamination on PG CS).
            foreach ($chunk as $requestedId) {
                $requestedKey = "\0" . $requestedId;

                if (isset($targetMap[$requestedKey])) {
                    $preloadedIdSet[$requestedKey] = true;

                    continue;
                }

                if (
                    !$hasUnmatchedReturnedRow &&
                    !isset($returnedFoldedSet["\0" . strtolower(rtrim($requestedId, ' '))]) &&
                    !$hasNonAsciiReturnedRow &&
                    preg_match('/[^\x20-\x7E]/', $requestedId) !== 1
                ) {
                    $preloadedIdSet[$requestedKey] = true;

                    continue;
                }

                try {
                    $entity = $repository->getById($requestedId);
                } catch (Throwable) {
                    // Leave $preloadedIdSet[$requestedKey] unset so per-notification processing
                    // handles the error inside its own try/catch isolation.
                    continue;
                }

                $preloadedIdSet[$requestedKey] = true;

                if ($entity !== null) {
                    $targetMap[$requestedKey] = $entity;
                }
            }
        }
    }

    /**
     * @param list<string> $userIds
     */
    private function preloadUserEmailAddressIds(array $userIds): void
    {
        foreach (array_chunk($userIds, self::PRELOAD_BATCH_SIZE) as $chunk) {
            /** @var array<string, true> $chunkSet */
            $chunkSet = [];
            /** @var array<string, array<string, true>> $chunkMap */
            $chunkMap = [];

            foreach ($chunk as $userId) {
                $key = "\0" . $userId;
                $chunkSet[$key] = true;
                $chunkMap[$key] = [];
            }

            try {
                $query = $this->entityManager
                    ->getQueryBuilder()
                    ->select()
                    ->from(EmailAddress::ENTITY_TYPE, 'emailAddress')
                    ->select([
                        ['ee.entityId', 'entityId'],
                        [Attribute::ID, 'emailAddressId'],
                    ])
                    ->join(
                        EmailAddress::RELATION_ENTITY_EMAIL_ADDRESS,
                        'ee',
                        [
                            'ee.emailAddressId:' => Attribute::ID,
                        ]
                    )
                    ->where([
                        'ee.entityType' => User::ENTITY_TYPE,
                        'ee.entityId' => $chunk,
                        'ee.deleted' => false,
                    ])
                    ->build();

                $sth = $this->entityManager->getQueryExecutor()->execute($query);

                $hasUnmatchedRow = false;

                while (is_array($row = $sth->fetch(PDO::FETCH_ASSOC))) {
                    $entityId = $row['entityId'] ?? null;
                    $emailAddressId = $row['emailAddressId'] ?? null;

                    if (
                        (!is_string($entityId) && !is_int($entityId)) ||
                        (!is_string($emailAddressId) && !is_int($emailAddressId))
                    ) {
                        continue;
                    }

                    $entityIdStr = (string) $entityId;
                    $emailAddressIdStr = (string) $emailAddressId;

                    if ($entityIdStr === '' || $emailAddressIdStr === '') {
                        continue;
                    }

                    $entityKey = "\0" . $entityIdStr;

                    if (!isset($chunkSet[$entityKey])) {
                        $hasUnmatchedRow = true;

                        continue;
                    }

                    $chunkMap[$entityKey]["\0" . $emailAddressIdStr] = true;
                }
            } catch (Throwable) {
                continue;
            }

            if ($hasUnmatchedRow) {
                continue;
            }

            foreach ($chunkMap as $entityKey => $addressSet) {
                $this->preloadedUserEmailAddressIds[$entityKey] = $addressSet;
            }
        }
    }

    /**
     * @param list<string> $emailIds
     */
    private function preloadEmailRecipientAddressIds(array $emailIds): void
    {
        foreach (array_chunk($emailIds, self::PRELOAD_BATCH_SIZE) as $chunk) {
            /** @var array<string, true> $chunkSet */
            $chunkSet = [];
            /** @var array<string, array<string, true>> $chunkMap */
            $chunkMap = [];

            foreach ($chunk as $emailId) {
                $key = "\0" . $emailId;
                $chunkSet[$key] = true;
                $chunkMap[$key] = [];
            }

            try {
                $query = $this->entityManager
                    ->getQueryBuilder()
                    ->select()
                    ->from(EmailAddress::ENTITY_TYPE, 'emailAddress')
                    ->select([
                        ['eea.emailId', 'emailId'],
                        [Attribute::ID, 'emailAddressId'],
                    ])
                    ->join(
                        self::RELATION_EMAIL_EMAIL_ADDRESS,
                        'eea',
                        [
                            'eea.emailAddressId:' => Attribute::ID,
                        ]
                    )
                    ->where([
                        'eea.emailId' => $chunk,
                        'eea.addressType' => [Email::ADDRESS_TO, Email::ADDRESS_CC],
                        'eea.deleted' => false,
                    ])
                    ->build();

                $sth = $this->entityManager->getQueryExecutor()->execute($query);

                $hasUnmatchedRow = false;

                while (is_array($row = $sth->fetch(PDO::FETCH_ASSOC))) {
                    $emailId = $row['emailId'] ?? null;
                    $emailAddressId = $row['emailAddressId'] ?? null;

                    if (
                        (!is_string($emailId) && !is_int($emailId)) ||
                        (!is_string($emailAddressId) && !is_int($emailAddressId))
                    ) {
                        continue;
                    }

                    $emailIdStr = (string) $emailId;
                    $emailAddressIdStr = (string) $emailAddressId;

                    if ($emailIdStr === '' || $emailAddressIdStr === '') {
                        continue;
                    }

                    $emailKey = "\0" . $emailIdStr;

                    if (!isset($chunkSet[$emailKey])) {
                        $hasUnmatchedRow = true;

                        continue;
                    }

                    $chunkMap[$emailKey]["\0" . $emailAddressIdStr] = true;
                }
            } catch (Throwable) {
                continue;
            }

            if ($hasUnmatchedRow) {
                continue;
            }

            foreach ($chunkMap as $emailKey => $addressSet) {
                $this->preloadedEmailRecipientAddressIds[$emailKey] = $addressSet;
            }
        }
    }

    private function hasRepository(string $entityType): bool
    {
        if (!$this->isInProcessRun) {
            return $this->entityManager->hasRepository($entityType);
        }

        $key = "\0" . $entityType;

        if (!array_key_exists($key, $this->hasRepositoryCache)) {
            $this->hasRepositoryCache[$key] = $this->entityManager->hasRepository($entityType);
        }

        return $this->hasRepositoryCache[$key];
    }

    private function getUserById(string $userId, bool $useRepository = false): ?User
    {
        $key = "\0" . $userId;

        if (isset($this->preloadedUserIds[$key])) {
            return $this->preloadedUsers[$key] ?? null;
        }

        if ($useRepository) {
            return $this->entityManager->getRDBRepositoryByClass(User::class)->getById($userId);
        }

        /** @var ?User */
        return $this->entityManager->getEntityById(User::ENTITY_TYPE, $userId);
    }

    private function getPreferencesById(string $userId): ?Preferences
    {
        $key = "\0" . $userId;

        if (isset($this->preloadedPreferenceIds[$key])) {
            return $this->preloadedPreferences[$key] ?? null;
        }

        /** @var ?Preferences $preferences */
        $preferences = $this->entityManager->getEntityById(Preferences::ENTITY_TYPE, $userId);

        if ($this->isInProcessRun) {
            $this->preloadedPreferenceIds[$key] = true;
            $this->preloadedPreferences[$key] = $preferences;
        }

        return $preferences;
    }

    private function getNoteById(string $noteId, bool $useRepository = false): ?Note
    {
        $key = "\0" . $noteId;

        if (isset($this->preloadedNoteIds[$key])) {
            return $this->preloadedNotes[$key] ?? null;
        }

        if ($useRepository) {
            return $this->entityManager->getRDBRepositoryByClass(Note::class)->getById($noteId);
        }

        /** @var ?Note */
        return $this->entityManager->getEntityById(Note::ENTITY_TYPE, $noteId);
    }

    private function getEmailById(string $emailId): ?Entity
    {
        $key = "\0" . $emailId;

        if (isset($this->preloadedEmailIds[$key])) {
            return $this->preloadedEmails[$key] ?? null;
        }

        return $this->entityManager->getEntityById(Email::ENTITY_TYPE, $emailId);
    }

    private function getEntityByTypeAndId(string $entityType, string $id): ?Entity
    {
        $wasPreloaded = false;
        $preloaded = $this->getPreloadedEntity($entityType, $id, $wasPreloaded);

        if ($wasPreloaded) {
            return $preloaded;
        }

        return $this->entityManager->getEntityById($entityType, $id);
    }

    private function getPreloadedEntity(string $entityType, string $id, bool &$wasPreloaded): ?Entity
    {
        $key = "\0" . $id;

        if ($entityType === User::ENTITY_TYPE) {
            if (isset($this->preloadedUserIds[$key])) {
                $wasPreloaded = true;

                return $this->preloadedUsers[$key] ?? null;
            }

            return null;
        }

        if ($entityType === Note::ENTITY_TYPE) {
            if (isset($this->preloadedNoteIds[$key])) {
                $wasPreloaded = true;

                return $this->preloadedNotes[$key] ?? null;
            }

            return null;
        }

        if ($entityType === Email::ENTITY_TYPE) {
            if (isset($this->preloadedEmailIds[$key])) {
                $wasPreloaded = true;

                return $this->preloadedEmails[$key] ?? null;
            }

            return null;
        }

        if (isset($this->preloadedEntityIds[$entityType][$key])) {
            $wasPreloaded = true;

            return $this->preloadedEntities[$entityType][$key] ?? null;
        }

        return null;
    }

    private function getNoteRelatedEntity(Note $note): ?Entity
    {
        $relatedType = $note->getRelatedType();
        $relatedId = $note->getRelatedId();

        if (
            is_string($relatedType) &&
            $relatedType !== '' &&
            is_string($relatedId) &&
            $relatedId !== ''
        ) {
            $wasPreloaded = false;
            $preloaded = $this->getPreloadedEntity($relatedType, $relatedId, $wasPreloaded);

            if ($wasPreloaded) {
                return $preloaded;
            }
        }

        return $note->getRelated();
    }

    private function loadSuperParentForNote(Note $note): ?Entity
    {
        $superParentId = $note->getSuperParentId();
        $superParentType = $note->getSuperParentType();

        if (
            is_string($superParentId) &&
            $superParentId !== '' &&
            is_string($superParentType) &&
            $superParentType !== ''
        ) {
            $wasPreloaded = false;
            $superParent = $this->getPreloadedEntity($superParentType, $superParentId, $wasPreloaded);

            if ($wasPreloaded) {
                $name = $superParent?->get(Field::NAME);
                $entityName = is_scalar($name) ? (string) $name : null;

                $note->set('superParentName', $entityName);

                if (!$note->isNew() && !$note->isAttributeChanged('superParentId')) {
                    $note->setFetched('superParentName', $entityName);
                }

                return $superParent;
            }
        }

        $note->loadParentNameField('superParent');

        return $note->getSuperParent();
    }

    private function cloneNoteForUser(Note $note, bool $alwaysClone = false): Note
    {
        if (!$alwaysClone && !$this->isInProcessRun) {
            return $note;
        }

        $cloned = clone $note;

        if ($cloned->has('data')) {
            $data = $cloned->get('data');

            if ($data instanceof stdClass) {
                $cloned->set('data', ObjectUtil::clone($data));
            }
        }

        return $cloned;
    }

    private function getTemplate(string $type, string $name, ?string $entityType = null): string
    {
        if (!$this->isInProcessRun) {
            return $this->templateFileManager->getTemplate($type, $name, $entityType);
        }

        $key = $type . "\0" . $name . "\0" . ($entityType ?? '');

        if (!array_key_exists($key, $this->templateCache)) {
            $this->templateCache[$key] = $this->templateFileManager->getTemplate($type, $name, $entityType);
        }

        return $this->templateCache[$key];
    }

    private function isUserEmailRecipient(User $user, Entity $emailSubject): bool
    {
        $userId = $user->hasId() ? $user->getId() : null;
        $emailId = $emailSubject->hasId() ? $emailSubject->getId() : null;

        if (
            $userId !== null &&
            $emailId !== null &&
            array_key_exists("\0" . $userId, $this->preloadedUserEmailAddressIds) &&
            array_key_exists("\0" . $emailId, $this->preloadedEmailRecipientAddressIds)
        ) {
            $userAddressIdSet = $this->preloadedUserEmailAddressIds["\0" . $userId];
            $emailRecipientIdSet = $this->preloadedEmailRecipientAddressIds["\0" . $emailId];

            if ($userAddressIdSet === [] || $emailRecipientIdSet === []) {
                return false;
            }

            foreach ($userAddressIdSet as $addressKey => $_) {
                if (isset($emailRecipientIdSet[$addressKey])) {
                    return true;
                }
            }

            return false;
        }

        $emailAddresses = $this->entityManager
            ->getRelation($user, Link::EMAIL_ADDRESSES)
            ->find();

        foreach ($emailAddresses as $ea) {
            if (
                $this->entityManager->getRelation($emailSubject, 'toEmailAddresses')->isRelated($ea) ||
                $this->entityManager->getRelation($emailSubject, 'ccEmailAddresses')->isRelated($ea)
            ) {
                return true;
            }
        }

        return false;
    }

    private function hasUserEmailAddress(User $user): bool
    {
        return (bool) ($user->getEmailAddress() ?: $user->get('emailAddress'));
    }

    /**
     * @param array<mixed> $idList
     * @return list<string>
     */
    private function normalizeIdList(array $idList): array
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

    private function clearRunCaches(): void
    {
        $this->isInProcessRun = false;
        $this->preloadedUsers = [];
        $this->preloadedUserIds = [];
        $this->preloadedPreferences = [];
        $this->preloadedPreferenceIds = [];
        $this->preloadedNotes = [];
        $this->preloadedNoteIds = [];
        $this->preloadedEntities = [];
        $this->preloadedEntityIds = [];
        $this->preloadedEmails = [];
        $this->preloadedEmailIds = [];
        $this->preloadedUserEmailAddressIds = [];
        $this->preloadedEmailRecipientAddressIds = [];
        $this->hasRepositoryCache = [];
        $this->templateCache = [];
        $this->userAclManagerCache = [];
        $this->userHtmlizerCache = [];
        $this->userLanguageCache = [];
        $this->languageByNameCache = [];
        $this->userActivePortalCache = [];
        $this->userIdPortalCacheMap = [];
    }
}
