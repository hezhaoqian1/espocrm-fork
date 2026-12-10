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
use Espo\Core\Field\LinkParent;
use Espo\Core\Name\Field;
use Espo\Core\Name\Link;
use Espo\Core\Notification\EmailNotificationHandler;
use Espo\Core\Mail\SenderParams;
use Espo\Core\Portal\AclManagerContainer as PortalAclManagerContainer;
use Espo\Core\Utils\Acl\UserAclManagerProvider;
use Espo\Core\Utils\Config\ApplicationConfig;
use Espo\Core\Utils\DateTime as DateTimeUtil;
use Espo\Core\Utils\Markdown\Markdown;
use Espo\Core\Utils\ObjectUtil;
use Espo\Entities\Note;
use Espo\ORM\Collection;
use Espo\ORM\Entity;
use Espo\ORM\Name\Attribute;
use Espo\ORM\Query\Part\Order;
use Espo\Repositories\Portal as PortalRepository;
use Espo\Entities\Email;
use Espo\Entities\Notification;
use Espo\Entities\Portal;
use Espo\Entities\Preferences;
use Espo\Entities\User;
use Espo\ORM\EntityManager;
use Espo\ORM\Query\SelectBuilder as SelectBuilder;
use Espo\Core\Htmlizer\Htmlizer;
use Espo\Core\Htmlizer\HtmlizerFactory as HtmlizerFactory;
use Espo\Core\InjectableFactory;
use Espo\Core\Mail\EmailSender as EmailSender;
use Espo\Core\Utils\Config;
use Espo\Core\Utils\Language;
use Espo\Core\Utils\Log;
use Espo\Core\Utils\Metadata;
use Espo\Core\Utils\TemplateFileManager;
use Espo\Core\Utils\Util;
use Espo\Tools\Stream\NoteAccessControl;

use Exception;
use DateTime;
use Throwable;

class Processor
{
    private const HOURS_THRESHOLD = 5;
    private const PROCESS_MAX_COUNT = 200;

    private const TYPE_STATUS = 'Status';

    /** @var array<string, Htmlizer> */
    private array $htmlizerMap = [];

    /** @var array<string,?EmailNotificationHandler>  */
    private $emailNotificationEntityHandlerHash = [];
    /** @var array<string, Portal[]> */
    private array $userIdActivePortalsCacheMap = [];
    /** @var array<string, ?string> */
    private array $portalUrlCacheMap = [];

    public function __construct(
        private EntityManager $entityManager,
        private HtmlizerFactory $htmlizerFactory,
        private EmailSender $emailSender,
        private Config $config,
        private InjectableFactory $injectableFactory,
        private TemplateFileManager $templateFileManager,
        private Metadata $metadata,
        private Language $language,
        private Log $log,
        private NoteAccessControl $noteAccessControl,
        private ApplicationConfig $applicationConfig,
        private UserAclManagerProvider $userAclManagerProvider,
        private ?PortalAclManagerContainer $portalAclManagerContainer = null,
    ) {}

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
            ->join('user')
            ->where([
                'type' => Notification::TYPE_MENTION_IN_POST,
                'user.isActive' => true,
                'user.type!=' => [
                    User::TYPE_SYSTEM,
                    User::TYPE_API,
                    User::TYPE_PORTAL,
                ],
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
                'user.isActive' => true,
                'user.type!=' => [
                    User::TYPE_SYSTEM,
                    User::TYPE_API,
                ],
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

        if (!$user || !$this->isEligibleUser($user, allowPortal: false)) {
            return;
        }

        $emailAddress = $user->get('emailAddress');

        if (!$emailAddress) {
            return;
        }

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

        if (!$note || !$this->hasValidNoteEntityTypes($note)) {
            return;
        }

        $aclManager = $this->getUserAclManager($user);

        if (!$aclManager || !$this->checkEntityRead($aclManager, $user, $note)) {
            return;
        }

        $parent = null;

        $parentId = $note->getParentId();
        $parentType = $note->getParentType();

        $data = [];
        $canReadParentName = true;

        if ($parentId && $parentType) {
            if (!$this->entityManager->hasRepository($parentType)) {
                return;
            }

            $parent = $this->entityManager->getEntityById($parentType, $parentId);

            if (!$parent) {
                return;
            }

            if (!$this->checkParentAccess($aclManager, $user, $parent)) {
                return;
            }

            $canReadParentName = $this->canReadEntityName($aclManager, $user, $parentType);

            $data['url'] = "{$this->getSiteUrl($user, $note)}/#$parentType/view/$parentId";
            $data['parentName'] = $canReadParentName
                ? $parent->get(Field::NAME)
                : null;
            $data['parentType'] = $parentType;
            $data['parentId'] = $parentId;
        } else {
            $data['url'] = $this->getSiteUrl($user, $note) . '/#Notification';
        }

        $data['userName'] = $note->get('createdByName');

        $canReadPost = $aclManager->checkField($user, Note::ENTITY_TYPE, Note::FIELD_POST);

        $data['post'] = $canReadPost
            ? Markdown::transform($note->getPost() ?? '')
            : '';

        $noteCopy = clone $note;
        if (!$canReadPost) {
            $noteCopy->set(Note::FIELD_POST, '');
        }
        if (!$canReadParentName) {
            $noteCopy->set('parentName', null);
        }
        $this->sanitizeNoteSuperParent($noteCopy, $aclManager, $user);
        $this->sanitizeNoteRelated($noteCopy, $aclManager, $user);

        $subjectTpl = $this->templateFileManager->getTemplate('mention', 'subject');
        $bodyTpl = $this->templateFileManager->getTemplate('mention', 'body');

        $subjectTpl = str_replace(["\n", "\r"], '', $subjectTpl);

        $htmlizer = $this->getHtmlizer($user);

        $subject = $htmlizer->render($noteCopy, $subjectTpl, $data, true);
        $body = $htmlizer->render($noteCopy, $bodyTpl, $data, true);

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

        if (!$user || !$this->isEligibleUser($user)) {
            return;
        }

        if ($user->isPortal() && $note->isInternal()) {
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

        if (!$this->hasValidNoteEntityTypes($note)) {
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
            $parent = null;
            $parentId = $note->getParentId();
            $parentType = $note->getParentType();

            if ($parentId && $parentType) {
                if (!$this->entityManager->hasRepository($parentType)) {
                    return;
                }

                $parent = $this->entityManager->getEntityById($parentType, $parentId);

                if (!$parent) {
                    return;
                }
            }

            if ($this->resolveNoteAclContext($user, $note, $parent) === null) {
                return;
            }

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
        if (!$this->isEligibleUser($user)) {
            return;
        }

        if ($user->isPortal() && $note->isInternal()) {
            return;
        }

        $parentId = $note->getParentId();
        $parentType = $note->getParentType();

        $emailAddress = $user->getEmailAddress();

        if (!$emailAddress) {
            return;
        }

        if (!$this->hasValidNoteEntityTypes($note)) {
            return;
        }

        $parent = null;

        if ($parentId && $parentType) {
            if (!$this->entityManager->hasRepository($parentType)) {
                return;
            }

            $parent = $this->entityManager->getEntityById($parentType, $parentId);

            if (!$parent) {
                return;
            }
        }

        $aclContext = $this->resolveNoteAclContext($user, $note, $parent);

        if ($aclContext === null) {
            return;
        }

        [$aclManager, $portal] = $aclContext;

        $data = [];

        $data['userName'] = $note->get('createdByName');

        $canReadPost = $aclManager->checkField($user, Note::ENTITY_TYPE, Note::FIELD_POST);

        $data['post'] = $canReadPost
            ? Markdown::transform($note->getPost() ?? '')
            : '';

        $noteCopy = clone $note;
        if (!$canReadPost) {
            $noteCopy->set(Note::FIELD_POST, '');
        }
        $this->sanitizeNoteSuperParent($noteCopy, $aclManager, $user);
        $this->sanitizeNoteRelated($noteCopy, $aclManager, $user);

        if ($parent && $parentId && $parentType) {
            $canReadParentName = $this->canReadEntityName($aclManager, $user, $parentType);
            $parentName = $canReadParentName
                ? $parent->get(Field::NAME)
                : null;

            if (!$canReadParentName) {
                $noteCopy->set('parentName', null);
            }

            $data['url'] = "{$this->getSiteUrl($user, $note, $portal)}/#$parentType/view/$parentId";
            $data['parentName'] = $parentName;
            $data['parentType'] = $parentType;
            $data['parentId'] = $parentId;

            $data['name'] = $parentName;

            $data['entityType'] = $this->language->translateLabel($parentType, 'scopeNames');
            $data['entityTypeLowerFirst'] = Util::mbLowerCaseFirst($data['entityType']);

            $subjectTpl = $this->templateFileManager->getTemplate('notePost', 'subject', $parentType);
            $bodyTpl = $this->templateFileManager->getTemplate('notePost', 'body', $parentType);

            $subjectTpl = str_replace(["\n", "\r"], '', $subjectTpl);

            $htmlizer = $this->getHtmlizer($user, $portal, $aclManager);

            $subject = $htmlizer->render(
                $noteCopy,
                $subjectTpl,
                $data,
                true
            );

            $body = $htmlizer->render(
                $noteCopy,
                $bodyTpl,
                $data,
                true
            );
        } else {
            $data['url'] = "{$this->getSiteUrl($user, $note, $portal)}/#Notification";

            $subjectTpl = $this->templateFileManager->getTemplate('notePostNoParent', 'subject');
            $bodyTpl = $this->templateFileManager->getTemplate('notePostNoParent', 'body');

            $subjectTpl = str_replace(["\n", "\r"], '', $subjectTpl);

            $htmlizer = $this->getHtmlizer($user, $portal, $aclManager);

            $subject = $htmlizer->render($noteCopy, $subjectTpl, $data, true);
            $body = $htmlizer->render($noteCopy, $bodyTpl, $data, true);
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

        try {
            $this->emailSender
                ->withParams($senderParams)
                ->send($email);
        } catch (Exception $e) {
            $this->log->error("Email notification: {$e->getMessage()}", ['exception' => $e]);
        }
    }

    /**
     * @return Portal[]
     */
    private function getActivePortals(User $user): array
    {
        if (!$user->isPortal() || !$user->hasId()) {
            return [];
        }

        $userId = $user->getId();

        if (array_key_exists($userId, $this->userIdActivePortalsCacheMap)) {
            return $this->userIdActivePortalsCacheMap[$userId];
        }

        /** @var Collection<Portal> $portalList */
        $portalList = $this->entityManager
            ->getRDBRepository(User::ENTITY_TYPE)
            ->getRelation($user, User::LINK_PORTALS)
            ->where(['isActive' => true])
            ->order(Attribute::ID, Order::ASC)
            ->find();

        $defaultPortalId = $this->config->get('defaultPortalId');

        $defaultPortal = null;
        $otherPortals = [];

        foreach ($portalList as $item) {
            if ($defaultPortal === null && $defaultPortalId && $item->getId() === $defaultPortalId) {
                $defaultPortal = $item;

                continue;
            }

            $otherPortals[] = $item;
        }

        $ordered = $defaultPortal !== null
            ? [$defaultPortal, ...$otherPortals]
            : $otherPortals;

        $this->userIdActivePortalsCacheMap[$userId] = $ordered;

        return $ordered;
    }

    private function getPortalUrl(Portal $portal): ?string
    {
        $portalKey = $portal->hasId() ? $portal->getId() : spl_object_hash($portal);

        if (!array_key_exists($portalKey, $this->portalUrlCacheMap)) {
            $this->getPortalRepository()->loadUrlField($portal);
            $url = $portal->get('url');

            $this->portalUrlCacheMap[$portalKey] = is_string($url) && $url !== ''
                ? rtrim($url, '/')
                : null;
        }

        return $this->portalUrlCacheMap[$portalKey];
    }

    private function getSiteUrl(User $user, ?Note $note = null, ?Portal $portal = null): string
    {
        if (!$user->isPortal()) {
            return $this->applicationConfig->getSiteUrl();
        }

        if ($portal !== null) {
            $url = $this->getPortalUrl($portal);

            if ($url !== null) {
                return $url;
            }
        }

        $activePortals = $this->getActivePortals($user);

        if (
            $note !== null &&
            (!$note->getParentId() || !$note->getParentType()) &&
            $note->getTargetType() === Note::TARGET_PORTALS
        ) {
            $targetPortalIds = $note->getLinkMultipleIdList(Note::LINK_PORTALS);

            foreach ($activePortals as $activePortal) {
                if (in_array($activePortal->getId(), $targetPortalIds, true)) {
                    $url = $this->getPortalUrl($activePortal);

                    if ($url !== null) {
                        return $url;
                    }
                }
            }
        }

        foreach ($activePortals as $activePortal) {
            $url = $this->getPortalUrl($activePortal);

            if ($url !== null) {
                return $url;
            }
        }

        return $this->applicationConfig->getSiteUrl();
    }

    protected function processNotificationNoteStatus(Note $note, User $user): void
    {
        if (!$this->isEligibleUser($user)) {
            return;
        }

        if ($user->isPortal() && $note->isInternal()) {
            return;
        }

        $parentId = $note->getParentId();
        $parentType = $note->getParentType();

        $emailAddress = $user->getEmailAddress();

        if (!$emailAddress) {
            return;
        }

        if (!$parentId || !$parentType) {
            return;
        }

        if (!$this->hasValidNoteEntityTypes($note)) {
            return;
        }

        if (!$this->entityManager->hasRepository($parentType)) {
            return;
        }

        $parent = $this->entityManager->getEntityById($parentType, $parentId);

        if (!$parent) {
            return;
        }

        $aclContext = $this->resolveNoteAclContext($user, $note, $parent);

        if ($aclContext === null) {
            return;
        }

        [$aclManager, $portal] = $aclContext;

        $field = $this->metadata->get("scopes.$parentType.statusField");

        if (!$field || !is_string($field)) {
            return;
        }

        if (!$aclManager->checkField($user, $parentType, $field)) {
            return;
        }

        $noteCopy = clone $note;
        $noteCopy->setData(ObjectUtil::clone($note->getData()));

        if ($portal === null) {
            $this->noteAccessControl->apply($noteCopy, $user);
        } else {
            $this->sanitizePortalUpdateNote($noteCopy, $aclManager, $user, $parentType, $field);
        }

        $noteData = $noteCopy->getData();

        $value = $noteData->value ?? null;

        if ($value === null) {
            return;
        }

        $canReadParentName = $this->canReadEntityName($aclManager, $user, $parentType);
        $parentName = $canReadParentName
            ? $parent->get(Field::NAME)
            : null;

        if (!$canReadParentName) {
            $noteCopy->set('parentName', null);
        }

        $superParentData = $this->sanitizeNoteSuperParent($noteCopy, $aclManager, $user);
        $this->sanitizeNoteRelated($noteCopy, $aclManager, $user);

        $data = [];

        $data['url'] = "{$this->getSiteUrl($user, $note, $portal)}/#$parentType/view/$parentId";
        $data['parentName'] = $parentName;
        $data['parentType'] = $parentType;
        $data['parentId'] = $parentId;
        $data['superParentName'] = $superParentData['name'];
        $data['superParentType'] = $superParentData['type'];
        $data['superParentId'] = $superParentData['id'];
        $data['name'] = $parentName;
        $data['entityType'] = $this->language->translateLabel($parentType, 'scopeNames');
        $data['entityTypeLowerFirst'] = Util::mbLowerCaseFirst($data['entityType']);

        $data['value'] = $value;
        $data['field'] = $field;
        $data['valueTranslated'] = $this->language->translateOption($value, $field, $parentType);
        $data['fieldTranslated'] = $this->language->translateLabel($field, 'fields', $parentType);
        $data['fieldTranslatedLowerCase'] = Util::mbLowerCaseFirst($data['fieldTranslated']);

        $data['userName'] = $noteCopy->get('createdByName');

        $subjectTpl = $this->templateFileManager->getTemplate('noteStatus', 'subject', $parentType);
        $bodyTpl = $this->templateFileManager->getTemplate('noteStatus', 'body', $parentType);

        $subjectTpl = str_replace(["\n", "\r"], '', $subjectTpl);

        $htmlizer = $this->getHtmlizer($user, $portal, $aclManager);

        $subject = $htmlizer->render(
            entity: $noteCopy,
            template: $subjectTpl,
            additionalData: $data,
            skipLinks: true,
        );

        $body = $htmlizer->render(
            entity: $noteCopy,
            template: $bodyTpl,
            additionalData: $data,
            skipLinks: true,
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

        $sender = $this->emailSender->withParams($senderParams);

        try {
            $sender->send($email);
        } catch (Exception $e) {
            $this->log->error("Email notification: {$e->getMessage()}", ['exception' => $e]);
        }
    }

    protected function processNotificationNoteEmailReceived(Note $note, User $user): void
    {
        if (!$this->isEligibleUser($user)) {
            return;
        }

        if ($user->isPortal() && $note->isInternal()) {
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

        if (!$parentId || !$parentType || !$this->entityManager->hasRepository($parentType)) {
            return;
        }

        if (!$this->hasValidNoteEntityTypes($note)) {
            return;
        }

        $parent = $this->entityManager->getEntityById($parentType, $parentId);

        if (!$parent) {
            return;
        }

        $noteData = $note->getData();

        if (
            !isset($noteData->emailId) ||
            !is_string($noteData->emailId) ||
            $noteData->emailId === ''
        ) {
            return;
        }

        $emailSubject = $this->entityManager->getEntityById(Email::ENTITY_TYPE, $noteData->emailId);

        if (!$emailSubject) {
            return;
        }

        $aclContext = $this->resolveNoteAclContext($user, $note, $parent, $emailSubject);

        if ($aclContext === null) {
            return;
        }

        [$aclManager, $portal] = $aclContext;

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

        $data = [];

        [$fromName, $canReadPerson] = $this->resolveEmailReceivedFromName($aclManager, $user, $noteData);
        $data['fromName'] = $fromName;

        $canReadSubject = $this->canReadEntityName($aclManager, $user, Email::ENTITY_TYPE);

        $data['subject'] = '';

        if (isset($noteData->emailName) && is_string($noteData->emailName) && $canReadSubject) {
            $data['subject'] = $noteData->emailName;
        }

        $canReadEmailBody =
            $aclManager->checkField($user, Email::ENTITY_TYPE, 'body') &&
            $aclManager->checkField($user, Email::ENTITY_TYPE, 'bodyPlain') &&
            $aclManager->checkField($user, Note::ENTITY_TYPE, Note::FIELD_POST);

        $data['post'] = $canReadEmailBody
            ? Markdown::transform($note->getPost() ?? '')
            : '';

        $canReadParentName = $this->canReadEntityName($aclManager, $user, $parentType);
        $parentName = $canReadParentName
            ? $parent->get(Field::NAME)
            : null;

        $noteCopy = clone $note;
        $sanitizedData = ObjectUtil::clone($noteData);

        if (!$canReadSubject) {
            unset($sanitizedData->emailName);
        }

        if (!$canReadPerson) {
            unset(
                $sanitizedData->personEntityName,
                $sanitizedData->personEntityType,
                $sanitizedData->personEntityId,
            );
        }

        if (
            $data['fromName'] === '' ||
            !$aclManager->checkField($user, Email::ENTITY_TYPE, 'fromString') ||
            !$aclManager->checkField($user, Email::ENTITY_TYPE, 'from')
        ) {
            unset($sanitizedData->fromString);
        }

        $noteCopy->setData($sanitizedData);

        if (!$canReadEmailBody) {
            $noteCopy->set(Note::FIELD_POST, '');
        }

        if (!$canReadParentName) {
            $noteCopy->set('parentName', null);
        }

        $this->sanitizeNoteSuperParent($noteCopy, $aclManager, $user);
        $this->sanitizeNoteRelated($noteCopy, $aclManager, $user);

        $data['url'] = "{$this->getSiteUrl($user, $note, $portal)}/#$parentType/view/$parentId";
        $data['parentName'] = $parentName;
        $data['parentType'] = $parentType;
        $data['parentId'] = $parentId;

        $data['name'] = $parentName;

        $data['entityType'] = $this->language->translateLabel($parentType, 'scopeNames');
        $data['entityTypeLowerFirst'] = Util::mbLowerCaseFirst($data['entityType']);

        $subjectTpl = $this->templateFileManager->getTemplate('noteEmailReceived', 'subject', $parentType);
        $bodyTpl = $this->templateFileManager->getTemplate('noteEmailReceived', 'body', $parentType);

        $subjectTpl = str_replace(["\n", "\r"], '', $subjectTpl);

        $htmlizer = $this->getHtmlizer($user, $portal, $aclManager);

        $subject = $htmlizer->render(
            $noteCopy,
            $subjectTpl,
            $data,
            true
        );

        $body = $htmlizer->render(
            $noteCopy,
            $bodyTpl,
            $data,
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

        try {
            $this->emailSender
                ->withParams($senderParams)
                ->send($email);
        } catch (Exception $e) {
            $this->log->error("Email notification: {$e->getMessage()}", ['exception' => $e]);
        }
    }

    private function getHtmlizer(User $user, ?Portal $portal = null, ?AclManager $aclManager = null): Htmlizer
    {
        $userKey = $user->hasId() ? $user->getId() : spl_object_hash($user);
        $key = $portal !== null
            ? $userKey . ':' . ($portal->hasId() ? $portal->getId() : spl_object_hash($portal))
            : $userKey;

        if (!isset($this->htmlizerMap[$key])) {
            $this->htmlizerMap[$key] = $portal !== null && $aclManager !== null
                ? $this->htmlizerFactory->createForUser($user, null, $aclManager)
                : $this->htmlizerFactory->createForUser($user);
        }

        return $this->htmlizerMap[$key];
    }

    /**
     * Resolve the `(AclManager, ?Portal)` context for a user and note.
     *
     * @return ?array{AclManager, ?Portal}
     */
    private function resolveNoteAclContext(
        User $user,
        Note $note,
        ?Entity $parent = null,
        ?Entity $emailSubject = null,
    ): ?array {
        if ($user->isPortal() && $this->portalAclManagerContainer !== null) {
            return $this->resolvePortalNoteAclContext($user, $note, $parent, $emailSubject);
        }

        $aclManager = $this->getUserAclManager($user);

        if (!$aclManager) {
            return null;
        }

        if (!$this->checkNoteContextAccess($aclManager, $user, $note, $parent, $emailSubject)) {
            return null;
        }

        return [$aclManager, null];
    }

    /**
     * @return ?array{AclManager, Portal}
     */
    private function resolvePortalNoteAclContext(
        User $user,
        Note $note,
        ?Entity $parent = null,
        ?Entity $emailSubject = null,
    ): ?array {
        if ($this->portalAclManagerContainer === null) {
            return null;
        }

        $activePortals = $this->getActivePortals($user);

        if ($activePortals === []) {
            return null;
        }

        $candidatePortals = $activePortals;

        if ((!$note->getParentId() || !$note->getParentType()) && $note->getTargetType() === Note::TARGET_PORTALS) {
            $targetPortalIds = $note->getLinkMultipleIdList(Note::LINK_PORTALS);

            if ($targetPortalIds === []) {
                return null;
            }

            $candidatePortals = array_values(array_filter(
                $activePortals,
                static fn (Portal $portal): bool => in_array($portal->getId(), $targetPortalIds, true),
            ));
        }

        foreach ($candidatePortals as $portal) {
            $portalAclManager = $this->portalAclManagerContainer->get($portal);
            $userForCheck = $user;

            if ($user->getPortalId() !== $portal->getId()) {
                $userForCheck = clone $user;
                $userForCheck->set(User::ATTR_PORTAL_ID, $portal->getId());
            }

            if ($this->checkNoteContextAccess($portalAclManager, $userForCheck, $note, $parent, $emailSubject)) {
                return [$portalAclManager, $portal];
            }
        }

        return null;
    }

    private function checkNoteContextAccess(
        AclManager $aclManager,
        User $user,
        Note $note,
        ?Entity $parent = null,
        ?Entity $emailSubject = null,
    ): bool {
        if (!$this->checkEntityRead($aclManager, $user, $note)) {
            return false;
        }

        if ($parent !== null && !$this->checkParentAccess($aclManager, $user, $parent)) {
            return false;
        }

        if ($emailSubject !== null && !$this->checkEntityRead($aclManager, $user, $emailSubject)) {
            return false;
        }

        return true;
    }

    private function canReadEntityName(AclManager $aclManager, User $user, string $entityType): bool
    {
        if (!$aclManager->checkField($user, $entityType, Field::NAME)) {
            return false;
        }

        if (
            $entityType === Email::ENTITY_TYPE &&
            !$aclManager->checkField($user, Email::ENTITY_TYPE, 'subject')
        ) {
            return false;
        }

        return true;
    }

    /**
     * @return array{type: ?string, id: ?string, name: mixed}
     */
    private function sanitizeNoteSuperParent(Note $noteCopy, AclManager $aclManager, User $user): array
    {
        $superParentId = $noteCopy->getSuperParentId();
        $superParentType = $noteCopy->getSuperParentType();
        $superParentName = null;
        $canReadSuperParent = false;

        if ($superParentId && $superParentType && $this->entityManager->hasRepository($superParentType)) {
            $superParent = $this->entityManager->getEntityById($superParentType, $superParentId);

            if ($superParent && $this->checkEntityRead($aclManager, $user, $superParent)) {
                $canReadSuperParent = true;

                if ($this->canReadEntityName($aclManager, $user, $superParentType)) {
                    $superParentName = $superParent->get(Field::NAME);
                }
            }
        }

        if (!$canReadSuperParent) {
            $superParentType = null;
            $superParentId = null;

            if (
                $noteCopy->getSuperParentType() !== null ||
                $noteCopy->getSuperParentId() !== null ||
                $noteCopy->get('superParentName') !== null
            ) {
                $noteCopy->set([
                    'superParentType' => null,
                    'superParentId' => null,
                    'superParentName' => null,
                ]);
            }
        } elseif ($superParentName === null) {
            if ($noteCopy->get('superParentName') !== null) {
                $noteCopy->set('superParentName', null);
            }
        } elseif ($noteCopy->get('superParentName') !== $superParentName) {
            $noteCopy->set('superParentName', $superParentName);
        }

        return [
            'type' => $superParentType,
            'id' => $superParentId,
            'name' => $superParentName,
        ];
    }

    private function sanitizeNoteRelated(Note $noteCopy, AclManager $aclManager, User $user): void
    {
        $relatedType = $noteCopy->getRelatedType();

        if (!$relatedType) {
            if ($noteCopy->get('relatedName') !== null) {
                $noteCopy->set('relatedName', null);
            }

            return;
        }

        if (!$this->canReadEntityName($aclManager, $user, $relatedType)) {
            $noteCopy->set('relatedName', null);

            return;
        }

        $relatedId = $noteCopy->getRelatedId();

        if ($relatedId && $this->entityManager->hasRepository($relatedType)) {
            $related = $this->entityManager->getEntityById($relatedType, $relatedId);

            if (!$related || !$this->checkEntityRead($aclManager, $user, $related)) {
                $noteCopy->set('relatedName', null);
            }
        } elseif ($noteCopy->get('relatedName') !== null) {
            $noteCopy->set('relatedName', null);
        }
    }

    private function sanitizePortalUpdateNote(
        Note $noteCopy,
        AclManager $aclManager,
        User $user,
        string $parentType,
        string $statusField,
    ): void {
        $forbiddenFieldList = $aclManager->getScopeForbiddenFieldList($user, $parentType);
        $forbiddenAttributeList = $aclManager->getScopeForbiddenAttributeList($user, $parentType);

        $data = $noteCopy->getData();

        if (isset($data->fields) && is_array($data->fields)) {
            /** @var string[] $fields */
            $fields = array_values(array_filter($data->fields, static fn (mixed $f): bool => is_string($f)));
            $data->fields = array_values(array_diff($fields, $forbiddenFieldList));
        }

        if (isset($data->attributes) && $data->attributes instanceof \stdClass) {
            $linksMeta = $this->metadata->get(['entityDefs', $parentType, 'links']);
            $linksMeta = is_array($linksMeta) ? $linksMeta : [];

            /** @var array<string, bool> $entityReadCache */
            $entityReadCache = [];

            foreach (['was', 'became'] as $bucket) {
                if (!isset($data->attributes->$bucket) || !$data->attributes->$bucket instanceof \stdClass) {
                    continue;
                }

                $bucketObj = $data->attributes->$bucket;

                foreach ($forbiddenAttributeList as $attribute) {
                    unset($bucketObj->$attribute);
                }

                foreach ($linksMeta as $linkName => $linkDefs) {
                    if (!is_string($linkName) || !is_array($linkDefs)) {
                        continue;
                    }

                    $foreignEntityType = $linkDefs['entity'] ?? null;

                    if (!is_string($foreignEntityType) || $foreignEntityType === '') {
                        continue;
                    }

                    $namesAttr = $linkName . 'Names';

                    if (property_exists($bucketObj, $namesAttr)) {
                        if (
                            !$aclManager->tryCheck($user, $foreignEntityType, Table::ACTION_READ) ||
                            !$this->canReadEntityName($aclManager, $user, $foreignEntityType)
                        ) {
                            unset($bucketObj->$namesAttr);
                        } elseif (
                            $bucketObj->$namesAttr instanceof \stdClass &&
                            $this->entityManager->hasRepository($foreignEntityType)
                        ) {
                            foreach (get_object_vars($bucketObj->$namesAttr) as $foreignId => $_) {
                                $foreignIdStr = (string) $foreignId;
                                $cacheKey = $foreignEntityType . ':' . $foreignIdStr;

                                if (!array_key_exists($cacheKey, $entityReadCache)) {
                                    $foreignEntity = $this->entityManager->getEntityById($foreignEntityType, $foreignIdStr);
                                    $entityReadCache[$cacheKey] = $foreignEntity !== null &&
                                        $this->checkEntityRead($aclManager, $user, $foreignEntity);
                                }

                                if (!$entityReadCache[$cacheKey]) {
                                    unset($bucketObj->$namesAttr->$foreignId);
                                }
                            }
                        } elseif ($bucketObj->$namesAttr !== null) {
                            unset($bucketObj->$namesAttr);
                        }
                    }

                    $nameAttr = $linkName . 'Name';

                    if (property_exists($bucketObj, $nameAttr)) {
                        if (
                            !$aclManager->tryCheck($user, $foreignEntityType, Table::ACTION_READ) ||
                            !$this->canReadEntityName($aclManager, $user, $foreignEntityType)
                        ) {
                            unset($bucketObj->$nameAttr);
                        } elseif ($this->entityManager->hasRepository($foreignEntityType)) {
                            $idAttr = $linkName . 'Id';
                            $foreignId = $bucketObj->$idAttr ?? null;

                            if (!is_string($foreignId) || $foreignId === '') {
                                unset($bucketObj->$nameAttr);
                            } else {
                                $cacheKey = $foreignEntityType . ':' . $foreignId;

                                if (!array_key_exists($cacheKey, $entityReadCache)) {
                                    $foreignEntity = $this->entityManager->getEntityById($foreignEntityType, $foreignId);
                                    $entityReadCache[$cacheKey] = $foreignEntity !== null &&
                                        $this->checkEntityRead($aclManager, $user, $foreignEntity);
                                }

                                if (!$entityReadCache[$cacheKey]) {
                                    unset($bucketObj->$nameAttr);
                                }
                            }
                        }
                    }
                }
            }
        }

        if (
            in_array($statusField, $forbiddenFieldList, true) ||
            in_array($statusField, $forbiddenAttributeList, true)
        ) {
            unset($data->value, $data->style);
        }

        $noteCopy->setData($data);

        $createdById = $noteCopy->getCreatedById();
        $isSelfAuthor = $user->hasId() && $createdById === $user->getId();

        if ($noteCopy->get('createdByGender') !== null && !$aclManager->checkField($user, User::ENTITY_TYPE, 'gender')) {
            $noteCopy->set('createdByGender', null);
        }

        if (
            ($noteCopy->get('createdByName') !== null || $noteCopy->get('createdByGender') !== null) &&
            !$isSelfAuthor
        ) {
            $canReadCreatedBy = false;

            if ($createdById) {
                $createdBy = $this->entityManager->getEntityById(User::ENTITY_TYPE, $createdById);

                if (
                    $createdBy !== null &&
                    $this->checkEntityRead($aclManager, $user, $createdBy) &&
                    $this->canReadEntityName($aclManager, $user, User::ENTITY_TYPE)
                ) {
                    $canReadCreatedBy = true;
                }
            }

            if (!$canReadCreatedBy) {
                $noteCopy->set('createdByName', null);
                $noteCopy->set('createdByGender', null);
            }
        }
    }

    private function isEligibleUser(User $user, bool $allowPortal = true): bool
    {
        if (!$user->isActive()) {
            return false;
        }

        if ($user->isSystem() || $user->isApi()) {
            return false;
        }

        if (!$allowPortal && $user->isPortal()) {
            return false;
        }

        return true;
    }

    private function getUserAclManager(User $user): ?AclManager
    {
        try {
            return $this->userAclManagerProvider->get($user);
        } catch (NotAvailable) {
            return null;
        }
    }

    private function hasValidNoteEntityTypes(Note $note): bool
    {
        $parentType = $note->getParentType();

        if ($parentType && !$this->entityManager->hasRepository($parentType)) {
            return false;
        }

        $relatedType = $note->getRelatedType();

        if ($relatedType && !$this->entityManager->hasRepository($relatedType)) {
            return false;
        }

        return true;
    }

    /**
     * @return array{string, bool} `[fromName, canReadPerson]`
     */
    private function resolveEmailReceivedFromName(AclManager $aclManager, User $user, \stdClass $noteData): array
    {
        if (!$aclManager->checkField($user, Email::ENTITY_TYPE, 'from')) {
            return ['', false];
        }

        $personName = $noteData->personEntityName ?? null;
        $personType = $noteData->personEntityType ?? null;
        $personId = $noteData->personEntityId ?? null;

        $hasPersonRef =
            is_string($personType) &&
            $personType !== '' &&
            is_string($personId) &&
            $personId !== '';

        if (is_string($personName) && $personName !== '') {
            if (!$hasPersonRef) {
                $canReadFromName = $aclManager->checkField($user, Email::ENTITY_TYPE, 'fromName');

                return [$canReadFromName ? $personName : '', $canReadFromName];
            }

            if (!$this->entityManager->hasRepository($personType)) {
                return ['', false];
            }

            $person = $this->entityManager->getEntityById($personType, $personId);

            if ($person !== null) {
                if (
                    $aclManager->checkField($user, Email::ENTITY_TYPE, 'fromName') &&
                    $this->checkEntityRead($aclManager, $user, $person) &&
                    $aclManager->checkField($user, $personType, Field::NAME)
                ) {
                    return [$personName, true];
                }

                return ['', false];
            }
        }

        $fromString = $noteData->fromString ?? null;

        if (
            is_string($fromString) &&
            $fromString !== '' &&
            $aclManager->checkField($user, Email::ENTITY_TYPE, 'fromString')
        ) {
            return [$fromString, false];
        }

        return ['', false];
    }

    private function checkEntityRead(AclManager $aclManager, User $user, Entity $entity): bool
    {
        try {
            return $aclManager->checkEntityRead($user, $entity);
        } catch (NotImplemented) {
            return false;
        }
    }

    private function checkParentAccess(AclManager $aclManager, User $user, Entity $parent): bool
    {
        if (!$this->metadata->get(['scopes', $parent->getEntityType(), 'stream'])) {
            return false;
        }

        try {
            return $aclManager->checkEntityRead($user, $parent) &&
                $aclManager->checkEntityStream($user, $parent);
        } catch (NotImplemented) {
            return false;
        }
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
