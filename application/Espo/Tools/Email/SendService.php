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

namespace Espo\Tools\Email;

use Espo\Core\Acl;
use Espo\Core\Acl\Table;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\Error;
use Espo\Core\Exceptions\ErrorSilent;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Exceptions\NotFound;
use Espo\Core\Field\DateTime;
use Espo\Core\FieldValidation\FieldValidationManager;
use Espo\Core\Mail\Account\Account;
use Espo\Core\Mail\Account\GroupAccount\Account as GroupAccount;
use Espo\Core\Mail\Account\GroupAccount\AccountFactory as GroupAccountFactory;
use Espo\Core\Mail\Account\GroupAccount\Service as GroupAccountService;
use Espo\Core\Mail\Account\PersonalAccount\Account as PersonalAccount;
use Espo\Core\Mail\Account\PersonalAccount\AccountFactory as PersonalAccountFactory;
use Espo\Core\Mail\Account\PersonalAccount\Service as PersonalAccountService;
use Espo\Core\Mail\Account\SendingAccountProvider;
use Espo\Core\Mail\ConfigDataProvider;
use Espo\Core\Mail\EmailSender;
use Espo\Core\Mail\Exceptions\NoSmtp;
use Espo\Core\Mail\Exceptions\SendingError;
use Espo\Core\Mail\Sender;
use Espo\Core\Mail\SenderParams;
use Espo\Core\Mail\Smtp\HandlerProcessor;
use Espo\Core\Mail\SmtpParams;
use Espo\Core\Name\Link;
use Espo\Core\ORM\Repository\Option\SaveOption;
use Espo\Core\Utils\Config;
use Espo\Core\Utils\Json;
use Espo\Core\Utils\Log;
use Espo\Entities\Email;
use Espo\Entities\EmailAccount;
use Espo\Entities\EmailAddress;
use Espo\Entities\InboundEmail;
use Espo\Entities\User;
use Espo\Modules\Crm\Entities\CaseObj;
use Espo\ORM\Collection;
use Espo\ORM\Entity;
use Espo\ORM\EntityManager;
use Espo\ORM\Name\Attribute;
use Espo\Tools\Stream\Service as StreamService;
use Exception;
use LogicException;

use const FILTER_VALIDATE_EMAIL;

/**
 * Email sending service.
 */
class SendService
{
    private const LINK_EMAIL_ADDRESSES = Link::EMAIL_ADDRESSES;

    /** @var string[] */
    private array $notAllowedStatusList = [
        Email::STATUS_ARCHIVED,
        Email::STATUS_SENT,
        Email::STATUS_BEING_IMPORTED,
    ];

    public function __construct(
        private User $user,
        private EntityManager $entityManager,
        private FieldValidationManager $fieldValidationManager,
        private EmailSender $emailSender,
        private StreamService $streamService,
        private Config $config,
        private Log $log,
        private Acl $acl,
        private SendingAccountProvider $accountProvider,
        private PersonalAccountService $personalAccountService,
        private GroupAccountService $groupAccountService,
        private HandlerProcessor $handlerProcessor,
        private PersonalAccountFactory $personalAccountFactory,
        private GroupAccountFactory $groupAccountFactory,
        private ConfigDataProvider $configDataProvider,
        private GroupFolderApplier $groupFolderApplier,
    ) {}

    private bool $revertOnError = true;

    /**
     * Returns a clone with error-revert behavior configured (used by SendScheduledEmails
     * to keep DB status=Sending until processFail() atomically reverts status + sendAt).
     *
     * @internal
     */
    public function withRevertOnError(bool $revertOnError): self
    {
        $clone = clone $this;
        $clone->revertOnError = $revertOnError;

        return $clone;
    }

    /**
     * Send an email entity.
     *
     * @params Email $entity An email entity.
     * @params ?User $user A user from what to send.
     *
     * @throws BadRequest If not valid.
     * @throws Forbidden If sender is not allowed to use the from address.
     * @throws SendingError On error while sending.
     * @throws NoSmtp No SMTP settings.
     * @throws Error An error.
     */
    public function send(Email $entity, ?User $user = null): void
    {
        $revertOnError = $this->revertOnError;
        if (in_array($entity->getStatus(), $this->notAllowedStatusList)) {
            throw new Error("Can't send email with status `{$entity->getStatus()}`.");
        }

        $entity->getToAddressList();

        if (!$this->fieldValidationManager->check($entity, 'to', 'required')) {
            if ($revertOnError) {
                $this->revertSendingToDraft($entity, onlyIfSending: false);
            }

            throw new BadRequest("Empty To address.");
        }

        $systemIsShared = $this->configDataProvider->isSystemOutboundAddressShared();
        $systemFromName = $this->config->get('outboundEmailFromName');
        $systemFromAddress = $this->configDataProvider->getSystemOutboundAddress();

        $sender = $this->emailSender->create();

        $userAddressList = [];

        if ($user) {
            // @todo Use getEmailAddressGroup.
            /** @var Collection<EmailAddress> $emailAddressCollection */
            $emailAddressCollection = $this->entityManager
                ->getRelation($user, self::LINK_EMAIL_ADDRESSES)
                ->find();

            foreach ($emailAddressCollection as $ea) {
                $userAddressList[] = $ea->getLower();
            }
        }

        $originalFromAddress = $entity->getFromAddress();

        if (!$originalFromAddress) {
            if ($revertOnError) {
                $this->revertSendingToDraft($entity);
            }

            throw new Error("Email sending: Can't send with empty 'from' address.");
        }

        $fromAddress = strtolower($originalFromAddress);

        $isUserAddress = in_array($fromAddress, $userAddressList);
        $isSystemAddress =
            $systemFromAddress !== null &&
            $systemFromAddress !== '' &&
            $fromAddress === strtolower($systemFromAddress);

        $smtpParams = null;
        $personalAccount = null;
        $groupAccount = null;
        $hasAuthorizedSharedAccount = false;
        $params = SenderParams::create();

        try {
            if ($user && $isUserAddress) {
                [$smtpParams, $personalAccount] = $this->getPersonalAccount($user, $originalFromAddress);
            }

            if ($user && $smtpParams) {
                $sender->withSmtpParams($smtpParams);
            }

            if (!$smtpParams) {
                [$smtpParams, $groupAccount, $hasAuthorizedSharedAccount] =
                    $this->getGroupAccount($user, $originalFromAddress);

                if ($smtpParams) {
                    $sender->withSmtpParams($smtpParams);
                }
            }
        } catch (Exception $e) {
            if ($revertOnError) {
                $this->revertSendingToDraft($entity);
            }

            throw $e;
        }

        if (!$smtpParams && $isSystemAddress) {
            $params = $params->withFromName($systemFromName);
        }

        // Otherwise, allow users to send from the system SMTP with their own from-address.
        if (!$smtpParams && !$systemIsShared) {
            if ($revertOnError) {
                $this->revertSendingToDraft($entity);
            }

            if ($isSystemAddress) {
                throw new NoSmtp("Can not use system SMTP. System SMTP is not shared.");
            }

            throw new NoSmtp("No SMTP params for $fromAddress.");
        }

        if (
            !$smtpParams &&
            $user &&
            !$user->isEffectiveAdmin() &&
            !$isUserAddress &&
            !$isSystemAddress
        ) {
            if ($revertOnError) {
                $this->revertSendingToDraft($entity);
            }

            if ($hasAuthorizedSharedAccount) {
                throw new NoSmtp("No SMTP params for $fromAddress.");
            }

            throw new Forbidden("Not allowed 'from' address.");
        }

        if (
            !$smtpParams &&
            $user &&
            in_array($fromAddress, $userAddressList)
        ) {
            $params = $params->withFromName($user->getName());
        }

        $parent = null;
        $parentId = $entity->getParentId();
        $parentType = $entity->getParentType();

        if ($parentType && $parentId && $this->entityManager->hasRepository($parentType)) {
            $parentEntity = $this->entityManager->getEntityById($parentType, $parentId);

            if ($parentEntity && $this->acl->tryCheck($parentEntity, Table::ACTION_READ)) {
                $parent = $parentEntity;
                $params = $this->applyParent($parent, $params);
            }
        }

        try {
            $this->validateEmailAddresses($entity);
        } catch (Exception $e) {
            if ($revertOnError) {
                $this->revertSendingToDraft($entity);
            }

            throw $e;
        }

        $messageContainer = new Sender\MessageContainer();

        if (
            $groupAccount instanceof GroupAccount && $groupAccount->storeSentEmails() ||
            $personalAccount instanceof PersonalAccount && $personalAccount->storeSentEmails()
        ) {
            $sender->withMessageContainer($messageContainer);
        }

        $this->applyReplied($entity, $sender);

        $sender->withParams($params);

        try {
            $sender->send($entity);
        } catch (Exception $e) {
            if ($revertOnError) {
                $this->revertSendingToDraft($entity, onlyIfSending: false);
            }

            $this->log->error("Email sending error.", ['exception' => $e]);

            $errorData = [
                'id' => $entity->getId(),
                'message' => $e->getMessage(),
            ];

            throw ErrorSilent::createWithBody('sendingFail', Json::encode($errorData));
        }

        if ($groupAccount) {
            $groupAccountId = $groupAccount->getId();

            if ($groupAccountId) {
                $entity->addLinkMultipleId('inboundEmails', $groupAccountId);
            }
        }

        if ($personalAccount) {
            $personalAccountId = $personalAccount->getId();

            if ($personalAccountId) {
                $entity->addLinkMultipleId('emailAccounts', $personalAccountId);
            }
        }

        $saveOptions = [
            Email::SAVE_OPTION_IS_JUST_SENT => true,
        ];

        $actorUser = $user ?? $this->user;

        if ($actorUser->hasId()) {
            $saveOptions[SaveOption::MODIFIED_BY_ID] = $actorUser->getId();
        }

        $this->entityManager->saveEntity($entity, $saveOptions);

        $this->store($messageContainer, $groupAccount, $personalAccount);

        if ($parent) {
            $this->streamService->noteEmailSent($parent, $entity, $actorUser);
        }
    }

    private function applyParent(?Entity $parent, SenderParams $params): SenderParams
    {
        // @todo Refactor. Move to a separate class? Make extensible?
        if ($parent instanceof CaseObj) {
            $inboundEmailId = $parent->getInboundEmailId();

            if (!$inboundEmailId) {
                return $params;
            }

            $inboundEmail = $this->entityManager
                ->getRDBRepositoryByClass(InboundEmail::class)
                ->getById($inboundEmailId);

            if (!$inboundEmail || !$inboundEmail->getReplyToAddress()) {
                return $params;
            }

            $params = $params->withReplyToAddress($inboundEmail->getReplyToAddress());
        }

        return $params;
    }

    private function store(
        Sender\MessageContainer $messageContainer,
        ?Account $groupAccount,
        ?Account $personalAccount,
    ): void {

        $message = $messageContainer->message;

        if (!$message) {
            return;
        }

        if ($groupAccount instanceof GroupAccount && $groupAccount->storeSentEmails()) {
            $id = $groupAccount->getId() ?? null;

            if (!$id) {
                throw new LogicException();
            }

            try {
                $this->groupAccountService->storeSentMessage($id, $message);
            } catch (Exception $e) {
                $text = "Could not store sent email; group account {$groupAccount->getId()}); " .
                    $e->getMessage() . ".";

                $this->log->error($text, ['exception' => $e]);
            }
        }

        if ($personalAccount instanceof PersonalAccount && $personalAccount->storeSentEmails()) {
            $id = $personalAccount->getId() ?? null;

            if (!$id) {
                throw new LogicException();
            }

            try {
                $this->personalAccountService->storeSentMessage($id, $message);
            } catch (Exception $e) {
                $text = "Could not store sent email; personal account {$personalAccount->getId()}; " .
                    $e->getMessage() . ".";

                $this->log->error($text, ['exception' => $e]);
            }
        }
    }

    /**
     * @return array{?SmtpParams, ?Account}
     */
    private function getPersonalAccount(User $user, string $emailAddress): array
    {
        $personalAccount = $this->accountProvider->getPersonal($user, $emailAddress);

        if (!$personalAccount) {
            return [null, null];
        }

        if (!$personalAccount->isAvailableForSending()) {
            return [null, null];
        }

        $smtpParams = $personalAccount->getSmtpParams();

        if (!$smtpParams) {
            return [null, null];
        }

        $smtpParams = $smtpParams->withFromName($user->getName());

        return [$smtpParams, $personalAccount];
    }

    private function revertSendingToDraft(Email $entity, bool $onlyIfSending = true): void
    {
        if ($entity->isNew() || !$entity->hasId()) {
            return;
        }

        $currentStatus = $entity->getStatus();

        if ($onlyIfSending && $currentStatus !== Email::STATUS_SENDING) {
            return;
        }

        if (
            $currentStatus === Email::STATUS_DRAFT &&
            $entity->getFetched('status') === Email::STATUS_DRAFT
        ) {
            return;
        }

        $sendAt = $entity->getSendAt();
        $clearSendAt = $sendAt !== null && $sendAt->toTimestamp() <= time();

        $set = [
            'status' => Email::STATUS_DRAFT,
            'modifiedAt' => DateTime::createNow()->toString(),
        ];

        if ($clearSendAt) {
            $set['sendAt'] = null;
        }

        $where = [
            Attribute::ID => $entity->getId(),
            Attribute::DELETED => false,
        ];

        if ($onlyIfSending || $currentStatus === Email::STATUS_SENDING) {
            $where['status'] = Email::STATUS_SENDING;
        } else {
            $where['OR'] = [
                ['status!=' => [Email::STATUS_SENT, Email::STATUS_ARCHIVED]],
                ['status' => null],
            ];
        }

        $update = $this->entityManager
            ->getQueryBuilder()
            ->update()
            ->in(Email::ENTITY_TYPE)
            ->set($set)
            ->where($where)
            ->build();

        $updated = $this->entityManager
            ->getQueryExecutor()
            ->execute($update)
            ->rowCount();

        if ($updated === 1) {
            $entity->setFetched('status', Email::STATUS_DRAFT);
            $entity->setStatus(Email::STATUS_DRAFT);

            if ($clearSendAt) {
                $entity->setFetched('sendAt', null);
                $entity->setSendAt(null);
            }
        }
    }

    /**
     * @return array{?SmtpParams, ?Account, bool}
     */
    private function getGroupAccount(?User $user, string $emailAddress): array
    {
        $groupAccount = $user ?
            $this->accountProvider->getShared($user, $emailAddress) :
            $this->accountProvider->getGroup($emailAddress);

        if (!$groupAccount) {
            return [null, null, false];
        }

        $smtpParams = $groupAccount->getSmtpParams();

        if (!$smtpParams) {
            return [null, null, $user !== null];
        }

        return [$smtpParams, $groupAccount, $user !== null];
    }

    /**
     * @throws Forbidden
     * @throws NotFound
     */
    public function checkSendTestEmailAccess(TestSendData $data): void
    {
        $userId = $data->getUserId();

        if (
            $userId &&
            $userId !== $this->user->getId() &&
            !$this->user->isEffectiveAdmin()
        ) {
            throw new Forbidden();
        }

        $this->assertSendTestEmailAccess($data->getType(), $data->getId());
    }

    /**
     * @throws Forbidden
     * @throws Error
     * @throws NotFound
     * @throws NoSmtp
     */
    public function sendTestEmail(SmtpParams $params, TestSendData $data): void
    {
        $emailAddress = $data->getEmailAddress();
        $userId = $data->getUserId();
        $type = $data->getType();
        $id = $data->getId();

        if (
            $userId &&
            $userId !== $this->user->getId() &&
            !$this->user->isEffectiveAdmin()
        ) {
            throw new Forbidden();
        }

        $emailAccount = $this->assertSendTestEmailAccess($type, $id);

        if ($params->useAuth() && $params->getPassword() === null) {
            $params = $params->withPassword(
                $this->obtainSendTestEmailPassword($type, $id)
            );
        }

        /** @var ?User $user */
        $user = $userId ?
            $this->entityManager->getRDBRepositoryByClass(User::class)->getById($userId) :
            null;

        if ($userId && !$user) {
            throw new NotFound("User not found.");
        }

        $email = $this->entityManager->getRDBRepositoryByClass(Email::class)->getNew();

        $email
            ->setSubject('EspoCRM: Test Email')
            ->setBody('Email sending test.')
            ->setIsHtml(false)
            ->addToAddress($emailAddress);

        $handlerClassName = null;

        if ($type === 'emailAccount' && $id) {
            $handlerClassName = $emailAccount?->getSmtpHandlerClassName();
        }

        if ($type === 'inboundEmail' && $id) {
            /** @var ?InboundEmail $inboundEmail */
            $inboundEmail = $this->entityManager->getEntityById(InboundEmail::ENTITY_TYPE, $id);

            if ($inboundEmail) {
                $handlerClassName = $inboundEmail->getSmtpHandlerClassName();
            }
        }

        if ($handlerClassName && $id) {
            $params = $this->handlerProcessor->handle($handlerClassName, $params, $id);
        }

        try {
            $this->emailSender
                ->withSmtpParams($params)
                ->send($email);
        } catch (Exception $e) {
            $this->log->warning("Email sending:" . $e->getMessage() . "; " . $e->getCode());

            if ($e instanceof SendingError) {
                throw ErrorSilent::createWithBody(
                    'sendingFail',
                    Error\Body::create()
                        ->withMessageTranslation($e->getMessage(), Email::ENTITY_TYPE)
                );
            }

            $errorData = ['message' => $e->getMessage()];

            throw ErrorSilent::createWithBody('sendingFail', Json::encode($errorData));
        }
    }

    /**
     * @throws Forbidden
     * @throws NotFound
     */
    private function assertSendTestEmailAccess(?string $type, ?string $id): ?EmailAccount
    {
        if ($this->user->isPortal()) {
            throw new Forbidden();
        }

        if ($type === 'emailAccount') {
            if (!$this->acl->checkScope(EmailAccount::ENTITY_TYPE)) {
                throw new Forbidden();
            }

            if (!$id) {
                if (!$this->acl->checkScope(EmailAccount::ENTITY_TYPE, Table::ACTION_CREATE)) {
                    throw new Forbidden();
                }

                return null;
            }

            /** @var ?EmailAccount $emailAccount */
            $emailAccount = $this->entityManager->getEntityById(EmailAccount::ENTITY_TYPE, $id);

            if (!$emailAccount) {
                throw $this->user->isEffectiveAdmin() ? new NotFound() : new Forbidden();
            }

            if (
                !$this->user->isEffectiveAdmin() &&
                (
                    $emailAccount->getAssignedUser()?->getId() !== $this->user->getId() ||
                    !$this->acl->checkEntityEdit($emailAccount)
                )
            ) {
                throw new Forbidden();
            }

            return $emailAccount;
        }

        if (!$this->user->isEffectiveAdmin()) {
            throw new Forbidden();
        }

        return null;
    }

    /**
     * @throws Error
     */
    public function validateEmailAddresses(Email $entity): void
    {
        $from = $entity->getFromAddress();

        if ($from) {
            if (!filter_var($from, FILTER_VALIDATE_EMAIL)) {
                throw new Error('From email address is not valid.');
            }
        }

        foreach ($entity->getToAddressList() as $address) {
            if (!filter_var($address, FILTER_VALIDATE_EMAIL)) {
                throw new Error('To email address is not valid.');
            }
        }

        foreach ($entity->getCcAddressList() as $address) {
            if (!filter_var($address, FILTER_VALIDATE_EMAIL)) {
                throw new Error('CC email address is not valid.');
            }
        }

        foreach ($entity->getBccAddressList() as $address) {
            if (!filter_var($address, FILTER_VALIDATE_EMAIL)) {
                throw new Error('BCC email address is not valid.');
            }
        }
    }

    /**
     * Get a user personal SMTP params.
     */
    public function getUserSmtpParams(string $userId): ?SmtpParams
    {
        /** @var ?User $user */
        $user = $this->entityManager->getRDBRepositoryByClass(User::class)->getById($userId);

        if (!$user || !$user->isActive() || $user->isPortal()) {
            return null;
        }

        $address = $user->getEmailAddress();

        if (!$address) {
            return null;
        }

        $account = $this->accountProvider->getPersonal($user, $address);

        if (!$account) {
            return null;
        }

        $smtpParams = $account->getSmtpParams();

        return $smtpParams
            ?->withFromName($user->getName())
            ->withFromAddress($address);

    }

    /**
     * @throws Forbidden
     * @throws Error
     * @throws NoSmtp
     */
    private function obtainSendTestEmailPassword(?string $type, ?string $id): ?string
    {
        if ($type === 'emailAccount') {
            if (!$this->acl->checkScope(EmailAccount::ENTITY_TYPE)) {
                throw new Forbidden();
            }

            if (!$id) {
                return null;
            }

            $personalAccount = $this->personalAccountFactory->create($id);

            if (
                !$this->user->isEffectiveAdmin() &&
                $personalAccount->getUser()->getId() !== $this->user->getId()
            ) {
                throw new Forbidden();
            }

            $smtpParams = $personalAccount->getSmtpParams();

            return $smtpParams?->getPassword();
        }

        if (!$this->user->isEffectiveAdmin()) {
            throw new Forbidden();
        }

        if ($type === 'inboundEmail') {
            if (!$id) {
                return null;
            }

            $smtpParams = $this->groupAccountFactory
                ->create($id)
                ->getSmtpParams();

            return $smtpParams?->getPassword();
        }

        return $this->config->get('smtpPassword');
    }

    private function applyReplied(Email $entity, Sender $sender): void
    {
        $replied = $entity->getReplied();

        if ($replied && $replied->getMessageId()) {
            $sender->withAddedHeader('In-Reply-To', $replied->getMessageId());
            $sender->withAddedHeader('References', $replied->getMessageId());
        }

        if ($replied && $replied->getGroupFolder()) {
            $entity->setGroupFolder($replied->getGroupFolder());

            $this->groupFolderApplier->apply($entity, $replied->getGroupFolder());
        }
    }
}
