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

namespace Espo\Core\Mail\Importer;

use Espo\Core\Acl;
use Espo\Core\Acl\Table;
use Espo\Core\AclManager;
use Espo\Core\Di\AclManagerAware;
use Espo\Core\Field\DateTime as DateTimeField;
use Espo\Core\Field\Link;
use Espo\Core\Field\LinkMultiple;
use Espo\Core\Field\LinkParent;
use Espo\Core\Job\Job\Data as JobData;
use Espo\Core\Job\JobSchedulerFactory;
use Espo\Core\Mail\FiltersMatcher;
use Espo\Core\Mail\Importer;
use Espo\Core\Mail\Importer\Exceptions\DuplicateException;
use Espo\Core\Mail\Message;
use Espo\Core\Mail\MessageWrapper;
use Espo\Core\Mail\Parser;
use Espo\Core\Mail\ParserFactory;
use Espo\Core\Mail\Parsers\MailMimeParser;
use Espo\Core\Name\Field;
use Espo\Core\ORM\Repository\Option\SaveOption;
use Espo\Core\Notification\AssignmentNotificator;
use Espo\Core\Notification\AssignmentNotificatorFactory;
use Espo\Core\Notification\AssignmentNotificator\Params as AssignmentNotificatorParams;
use Espo\Core\Utils\Config;
use Espo\Core\FieldProcessing\Relation\LinkMultipleSaver;
use Espo\Core\FieldProcessing\Saver\Params as SaverParams;
use Espo\Core\Job\QueueName;
use Espo\Core\ORM\Entity as CoreEntity;
use Espo\Core\Utils\InlineAttachment\InlineAttachmentUtil;
use Espo\Entities\Attachment;
use Espo\Entities\Email;
use Espo\Entities\EmailFilter;
use Espo\Entities\Team;
use Espo\Entities\User;
use Espo\ORM\Defs\Params\AttributeParam;
use Espo\ORM\Entity;
use Espo\ORM\Exceptions\DeadlockException;
use Espo\ORM\Name\Attribute;
use Espo\Repositories\Email as EmailRepository;
use Espo\ORM\EntityManager;
use Espo\Tools\Email\GroupFolderApplier;
use Espo\Tools\Stream\Jobs\ProcessNoteAcl;

use Closure;
use DateTime;
use Exception;
use Throwable;

class DefaultImporter implements Importer, AclManagerAware
{
    private const int SUBJECT_MAX_LENGTH = 255;
    private const string PROCESS_ACL_DELAY_PERIOD = '5 seconds';

    /** @var AssignmentNotificator<Email>  */
    private AssignmentNotificator $notificator;
    private FiltersMatcher $filtersMatcher;
    private ?AclManager $aclManager = null;

    public function __construct(
        private EntityManager $entityManager,
        private Config $config,
        AssignmentNotificatorFactory $notificatorFactory,
        private ParserFactory $parserFactory,
        private LinkMultipleSaver $linkMultipleSaver,
        private DuplicateFinder $duplicateFinder,
        private JobSchedulerFactory $jobSchedulerFactory,
        private ParentFinder $parentFinder,
        private AutoReplyDetector $autoReplyDetector,
        private EmailSaver $emailSaver,
        private GroupFolderApplier $groupFolderApplier,
    ) {
        $this->notificator = $notificatorFactory->createByClass(Email::class);
        $this->filtersMatcher = new FiltersMatcher();
    }

    public function setAclManager(AclManager $aclManager): void
    {
        $this->aclManager = $aclManager;
    }

    public function import(Message $message, Data $data): ?Email
    {
        $parser = $this->getParser($message);

        $email = $this->entityManager->getRDBRepositoryByClass(Email::class)->getNew();
        $email->set('isBeingImported', true);

        $subject = $this->getSubject($parser, $message);

        $email
            ->setSubject($subject)
            ->setStatus(Email::STATUS_ARCHIVED)
            ->setIsHtml(false)
            ->setGroupFolderId($data->getGroupEmailFolderId())
            ->setTeams(LinkMultiple::create()->withAddedIdList($data->getTeamIdList()));

        if ($data->getAssignedUserId()) {
            $email->setAssignedUserId($data->getAssignedUserId());
            $email->addAssignedUserId($data->getAssignedUserId());
        }

        foreach ($data->getUserIdList() as $uId) {
            $email->addUserId($uId);
        }

        $this->setFromStrings($parser, $message, $email);
        $this->setAddresses($parser, $message, $email);

        foreach ($data->getFolderData() as $uId => $folderId) {
            $email->setUserColumnFolderId($uId, $folderId);
        }

        $toSkip = $this->processFilters($email, $data->getFilterList(), true);

        if ($toSkip) {
            return null;
        }

        $isSystemEmail = $this->processMessageId($parser, $message, $email);

        if ($isSystemEmail) {
            return null;
        }

        $this->processDate($parser, $message, $email);

        $importingUser = $data->getUser();
        $importingUserAcl = $importingUser !== null && $this->aclManager !== null
            ? $this->aclManager->createUserAcl($importingUser)
            : null;

        $duplicate = $this->findDuplicate($email, $message);

        if ($duplicate && $data->rejectDuplicates()) {
            throw new DuplicateException($duplicate);
        }

        if ($duplicate && $duplicate->getStatus() !== Email::STATUS_BEING_IMPORTED) {
            $this->entityManager->refreshEntity($duplicate);

            $this->processDuplicate($duplicate, $data, $email->getGroupFolder()?->getId());

            return $duplicate;
        }

        $email->setIsAutoReply($this->autoReplyDetector->detect($message));

        $this->processDeliveryDate($parser, $message, $email);

        if (!$email->getDateSent()) {
            $email->setDateSent(DateTimeField::createNow());
        }

        $inlineAttachmentList = [];
        $parentFound = null;

        try {
            if (!$data->fetchOnlyHeader()) {
                $forbiddenEmailEditAttrs = $importingUserAcl !== null
                    ? $importingUserAcl->getScopeForbiddenAttributeList(Email::ENTITY_TYPE, Table::ACTION_EDIT)
                    : [];
                $forbiddenEmailEditFields = $importingUserAcl !== null
                    ? $importingUserAcl->getScopeForbiddenFieldList(Email::ENTITY_TYPE, Table::ACTION_EDIT)
                    : [];
                $forbiddenEmailEditLinks = $importingUserAcl !== null
                    ? $importingUserAcl->getScopeForbiddenLinkList(Email::ENTITY_TYPE, Table::ACTION_EDIT)
                    : [];

                $attachmentsAttrForbidden =
                    in_array('attachments', $forbiddenEmailEditLinks, true) ||
                    in_array('attachments', $forbiddenEmailEditFields, true) ||
                    in_array('attachments', $forbiddenEmailEditAttrs, true) ||
                    in_array('attachmentsIds', $forbiddenEmailEditAttrs, true) ||
                    in_array('attachmentsNames', $forbiddenEmailEditAttrs, true) ||
                    in_array('attachmentsTypes', $forbiddenEmailEditAttrs, true);

                $bodyAttrForbidden =
                    in_array('body', $forbiddenEmailEditFields, true) ||
                    in_array('body', $forbiddenEmailEditAttrs, true);

                $canCreateRegularAttachments = $importingUser === null || (
                    $importingUserAcl !== null &&
                    $importingUserAcl->checkScope(Attachment::ENTITY_TYPE, Table::ACTION_CREATE) &&
                    $importingUserAcl->checkField(Email::ENTITY_TYPE, 'attachments', Table::ACTION_EDIT) &&
                    !$attachmentsAttrForbidden
                );
                $canCreateInlineAttachments = $importingUser === null || (
                    $importingUserAcl !== null &&
                    $importingUserAcl->checkScope(Attachment::ENTITY_TYPE, Table::ACTION_CREATE) &&
                    $importingUserAcl->checkField(Email::ENTITY_TYPE, 'body', Table::ACTION_EDIT) &&
                    !$bodyAttrForbidden
                );

                if ($parser instanceof MailMimeParser) {
                    $inlineAttachmentList = $parser->parseBodyAndAttachments(
                        $message,
                        $email,
                        !$canCreateRegularAttachments,
                        $importingUser?->getId(),
                        !$canCreateInlineAttachments,
                    );
                } else {
                    $inlineAttachmentList = $parser->getInlineAttachmentList($message, $email);

                    if ($importingUser !== null) {
                        if (!$canCreateInlineAttachments && $inlineAttachmentList !== []) {
                            $this->cleanupInlineAttachmentEntities($inlineAttachmentList, false);
                            $inlineAttachmentList = [];
                        }

                        if (!$canCreateRegularAttachments) {
                            $hasRegularAttachments = is_array($email->get('attachmentsIds')) && $email->get('attachmentsIds') !== [];

                            if ($hasRegularAttachments) {
                                $this->cleanupAttachments([], $email, false);
                                $email->set('attachmentsIds', []);
                            }
                        } else {
                            $this->stampRegularAttachmentsCreatedBy($email, $importingUser->getId());
                        }
                    }
                }

                $this->stripForeignInlineAttachments($email, $inlineAttachmentList);

                $toSkip = $this->processFilters($email, $data->getFilterList());

                if ($toSkip) {
                    $this->cleanupAttachments($inlineAttachmentList, $email, false);

                    return null;
                }
            } else {
                $email->setBody('Not fetched. The email size exceeds the limit.');
                $email->setIsHtml(false);
            }

            $this->processInReplyTo($parser, $message, $email, $importingUser, $importingUserAcl);

            if ($importingUser !== null) {
                $parentFound = $this->parentFinder instanceof DefaultParentFinder
                    ? $this->parentFinder->findForUser($email, $message, $importingUser)
                    : $this->parentFinder->find($email, $message);

                if (
                    $parentFound !== null &&
                    (
                        $importingUserAcl === null ||
                        !$this->isParentEntityTypeAllowed($parentFound->getEntityType()) ||
                        !$importingUserAcl->checkEntityRead($parentFound) ||
                        !$this->isLinkFieldAllowed($importingUserAcl, Email::ENTITY_TYPE, Field::PARENT, Table::ACTION_EDIT)
                    )
                ) {
                    $parentFound = null;
                }
            } else {
                $parentFound = $this->parentFinder->find($email, $message);
            }

            if ($parentFound) {
                $email->setParent($parentFound);
            }

            // @todo Consider refactoring so that the same logic is not called again for a duplicate.
            if ($email->getGroupFolder()) {
                $this->applyGroupFolder($email, $email->getGroupFolder()->getId());
            }
        } catch (Throwable $e) {
            if (!($e instanceof DeadlockException && $this->entityManager->getTransactionManager()->getLevel() > 0)) {
                $this->cleanupAttachments($inlineAttachmentList, $email, true);
            }

            throw $e;
        }

        $locked = false;

        if (!$duplicate) {
            try {
                $this->entityManager->getLocker()->lockExclusive(Email::ENTITY_TYPE);
                $locked = true;

                $duplicate = $this->findDuplicate($email, $message);

                if ($duplicate) {
                    $this->entityManager->getLocker()->rollback();
                    $locked = false;

                    if ($data->rejectDuplicates()) {
                        throw new DuplicateException($duplicate);
                    }

                    if ($duplicate->getStatus() !== Email::STATUS_BEING_IMPORTED) {
                        $this->cleanupAttachments($inlineAttachmentList, $email, false);
                        $this->entityManager->refreshEntity($duplicate);

                        $this->processDuplicate($duplicate, $data, $email->getGroupFolder()?->getId());

                        return $duplicate;
                    }
                }
            } catch (Throwable $e) {
                if ($locked) {
                    $this->entityManager->getLocker()->rollback();
                }

                if (!($e instanceof DeadlockException && $this->entityManager->getTransactionManager()->getLevel() > 0)) {
                    $this->cleanupAttachments($inlineAttachmentList, $email, true);
                }

                throw $e;
            }
        }

        if ($duplicate) {
            try {
                $this->copyAttributesToDuplicate($email, $duplicate, $inlineAttachmentList);
                $this->getEmailRepository()->fillAccount($duplicate, $importingUser !== null, $importingUserAcl);

                $this->processDuplicate($duplicate, $data, $email->getGroupFolder()?->getId());
            } catch (Throwable $e) {
                if (!($e instanceof DeadlockException && $this->entityManager->getTransactionManager()->getLevel() > 0)) {
                    $this->cleanupAttachments($inlineAttachmentList, $email, true);
                }

                throw $e;
            }

            $this->cleanupAttachments($inlineAttachmentList, $email, false);

            return $duplicate;
        }

        if (!$email->getMessageId()) {
            $email->setDummyMessageId();
        }

        $email
            ->setStatus(Email::STATUS_BEING_IMPORTED)
            ->setIsImported(true);

        if ($importingUser !== null) {
            $email->set('createdById', $importingUser->getId());
        }

        try {
            $this->entityManager->saveEntity($email, [
                SaveOption::SKIP_ALL => true,
                SaveOption::KEEP_NEW => true,
            ]);

            $this->entityManager->getLocker()->commit();
            $locked = false;
        } catch (Throwable $e) {
            if ($locked) {
                $this->entityManager->getLocker()->rollback();
            }

            if (!($e instanceof DeadlockException && $this->entityManager->getTransactionManager()->getLevel() > 0)) {
                $this->cleanupAttachments($inlineAttachmentList, $email, true);
            }

            throw $e;
        }

        $finalized = false;

        try {
            if ($parentFound) {
                $this->processEmailWithParent($email, $parentFound, $importingUser, $importingUserAcl);
            }

            $email->setStatus(Email::STATUS_ARCHIVED);

            if ($importingUser !== null) {
                $this->emailSaver->save($email, [
                    'skipAddressUserLinking' => true,
                    'importingUserId' => $importingUser->getId(),
                    'importingUserAcl' => $importingUserAcl,
                    'enforceImportingAccountAcl' => true,
                    SaveOption::CREATED_BY_ID => $importingUser->getId(),
                ]);
            } else {
                $this->emailSaver->save($email);
            }

            $finalized = true;

            $this->processAttachmentSave($inlineAttachmentList, $email, $importingUser);
        } catch (Throwable $e) {
            if (
                !$finalized &&
                !($e instanceof DeadlockException && $this->entityManager->getTransactionManager()->getLevel() > 0)
            ) {
                $this->cleanupAttachments($inlineAttachmentList, $email, true);
                $this->cleanupFailedImportStub($email);
            }

            throw $e;
        }

        return $email;
    }

    /**
     * @param Attachment[] $ephemeralInlineAttachments
     */
    private function copyAttributesToDuplicate(
        Email $email,
        Email $duplicate,
        array $ephemeralInlineAttachments = [],
    ): void {
        $duplicateBody = $duplicate->get('body');
        $duplicateBodyPlain = $duplicate->get('bodyPlain');
        $hasDuplicateBody = is_string($duplicateBody) && $duplicateBody !== '';
        $hasDuplicateBodyPlain = is_string($duplicateBodyPlain) && $duplicateBodyPlain !== '';

        $values = [
            'from' => $email->get('from'),
            'to' => $email->get('to'),
            'cc' => $email->get('cc'),
            'bcc' => $email->get('bcc'),
            'replyTo' => $email->get('replyTo'),
            'name' => $email->get(Field::NAME),
            'dateSent' => $email->get('dateSent'),
            'parentType' => $email->get('parentType'),
            'parentId' => $email->get('parentId'),
            'messageId' => $email->get('messageId'),
            'fromString' => $email->get('fromString'),
            'replyToString' => $email->get('replyToString'),
        ];

        if (!$hasDuplicateBody) {
            $body = $email->get('body');

            if (is_string($body) && $body !== '' && $ephemeralInlineAttachments !== []) {
                $ephemeralMap = [];

                foreach ($ephemeralInlineAttachments as $attachment) {
                    if ($attachment->hasId()) {
                        $ephemeralMap[strtolower($attachment->getId())] = true;
                    }
                }

                if ($ephemeralMap !== []) {
                    $body = InlineAttachmentUtil::neutralizeEncoded($body);

                    $body = InlineAttachmentUtil::replace(
                        $body,
                        static function (string $id) use ($ephemeralMap): ?string {
                            if (isset($ephemeralMap[strtolower($id)])) {
                                /** @noinspection SpellCheckingInspection */
                                return "?entryPoint=%61ttachment&id=$id";
                            }

                            return null;
                        },
                        onlyQuoted: false
                    );
                }
            }

            $values['body'] = $body;
        }

        if (!$hasDuplicateBodyPlain) {
            $values['bodyPlain'] = $email->get('bodyPlain');
        }

        if (!$hasDuplicateBody && !$hasDuplicateBodyPlain) {
            $values['isHtml'] = $email->get('isHtml');
        }

        $duplicate->setMultiple($values);
    }

    private function processEmailWithParent(
        Email $email,
        ?Entity $parent = null,
        ?User $importingUser = null,
        ?Acl $importingUserAcl = null,
    ): void {
        $parentType = $email->get(Field::PARENT . 'Type');
        $parentId = $email->get(Field::PARENT . 'Id');

        if (!$parentId || !$parentType) {
            return;
        }

        $emailKeepParentTeamsEntityList = $this->config->get('emailKeepParentTeamsEntityList') ?? [];

        if (
            !in_array($parentType, $emailKeepParentTeamsEntityList) ||
            !$this->entityManager->hasRepository($parentType)
        ) {
            return;
        }

        $parent ??= $email->getParent();

        if (!$parent) {
            return;
        }

        if (!$parent instanceof CoreEntity) {
            return;
        }

        if ($importingUser !== null) {
            if (
                $importingUserAcl === null ||
                !$this->isLinkFieldAllowed($importingUserAcl, Email::ENTITY_TYPE, Field::TEAMS, Table::ACTION_EDIT) ||
                !$this->isLinkFieldAllowed($importingUserAcl, $parentType, Field::TEAMS, Table::ACTION_READ)
            ) {
                return;
            }
        }

        foreach ($parent->getLinkMultipleIdList(Field::TEAMS) as $parentTeamId) {
            if ($importingUser !== null) {
                if (!$this->canUserAssignTeam($importingUser, $importingUserAcl, $parentTeamId)) {
                    continue;
                }
            }

            $email->addTeamId($parentTeamId);
        }
    }

    /**
     * @param Table::ACTION_READ|Table::ACTION_EDIT $action
     */
    private function isFieldAllowed(Acl $acl, string $scope, string $field, string $action): bool
    {
        if (!$acl->checkField($scope, $field, $action)) {
            return false;
        }

        if (in_array($field, $acl->getScopeForbiddenFieldList($scope, $action), true)) {
            return false;
        }

        return !in_array($field, $acl->getScopeForbiddenAttributeList($scope, $action), true);
    }

    /**
     * @param Table::ACTION_READ|Table::ACTION_EDIT $action
     */
    private function isLinkFieldAllowed(Acl $acl, string $scope, string $field, string $action): bool
    {
        if (!$acl->checkField($scope, $field, $action)) {
            return false;
        }

        if (
            in_array($field, $acl->getScopeForbiddenFieldList($scope, $action), true) ||
            in_array($field, $acl->getScopeForbiddenLinkList($scope, $action), true)
        ) {
            return false;
        }

        $forbiddenAttrs = $acl->getScopeForbiddenAttributeList($scope, $action);

        foreach ([
            $field,
            $field . 'Id',
            $field . 'Ids',
            $field . 'Type',
            $field . 'Name',
            $field . 'Names',
        ] as $attr) {
            if (in_array($attr, $forbiddenAttrs, true)) {
                return false;
            }
        }

        return true;
    }

    private function isParentEntityTypeAllowed(string $entityType): bool
    {
        $entityList = $this->entityManager
            ->getDefs()
            ->getEntity(Email::ENTITY_TYPE)
            ->getField(Field::PARENT)
            ->getParam('entityList') ?? [];

        return is_array($entityList) && in_array($entityType, $entityList, true);
    }

    private function canUserAssignTeam(?User $user, ?Acl $acl, string $teamId): bool
    {
        if ($user === null || $acl === null) {
            return false;
        }

        $team = $this->entityManager->getEntityById(Team::ENTITY_TYPE, $teamId);

        if ($team === null || !$acl->checkEntityRead($team)) {
            return false;
        }

        $assignmentPermission = $acl->getPermissionLevel('assignmentPermission');

        if ($assignmentPermission === Table::LEVEL_ALL) {
            return true;
        }

        if ($assignmentPermission === Table::LEVEL_TEAM) {
            return in_array($teamId, $user->getTeamIdList(), true);
        }

        return false;
    }

    /**
     * Stamp importing user as createdById on regular attachments created by the MIME parser.
     */
    private function stampRegularAttachmentsCreatedBy(Email $email, string $userId): void
    {
        $regularIds = $email->get('attachmentsIds');

        if (!is_array($regularIds) || $regularIds === []) {
            return;
        }

        foreach ($regularIds as $id) {
            if (!is_string($id) || $id === '') {
                continue;
            }

            $loaded = $this->entityManager->getEntityById(Attachment::ENTITY_TYPE, $id);

            if (!$loaded instanceof Attachment) {
                continue;
            }

            $loaded->set('createdById', $userId);
            $this->entityManager->saveEntity($loaded, [
                SaveOption::CREATED_BY_ID => $userId,
                SaveOption::SKIP_MODIFIED_BY => true,
            ]);
        }
    }

    /**
     * Remove attachments persisted during parsing when an import aborts before finalization.
     *
     * @param Attachment[] $inlineAttachmentList
     */
    private function cleanupAttachments(
        array $inlineAttachmentList,
        Email $email,
        bool $inExceptionHandler = false,
    ): void {
        /** @var array<string, Attachment> $byId */
        $byId = [];

        foreach ($inlineAttachmentList as $attachment) {
            if ($attachment->hasId()) {
                $byId[$attachment->getId()] = $attachment;
            }
        }

        $regularIds = $email->get('attachmentsIds');

        if (is_array($regularIds)) {
            foreach ($regularIds as $id) {
                if (!is_string($id) || $id === '' || isset($byId[$id])) {
                    continue;
                }

                $loaded = $this->runBestEffortCleanupStep(
                    fn (): ?Entity => $this->entityManager->getEntityById(Attachment::ENTITY_TYPE, $id),
                    !$inExceptionHandler
                );

                if ($loaded instanceof Attachment) {
                    $byId[$id] = $loaded;
                }
            }
        }

        foreach ($byId as $attachment) {
            $this->runBestEffortCleanupStep(
                function () use ($attachment): void {
                    $this->entityManager->removeEntity($attachment);
                },
                !$inExceptionHandler
            );
        }
    }

    /**
     * @param Attachment[] $inlineAttachmentList
     */
    private function cleanupInlineAttachmentEntities(
        array $inlineAttachmentList,
        bool $inExceptionHandler = false,
    ): void {
        foreach ($inlineAttachmentList as $attachment) {
            if (!$attachment->hasId()) {
                continue;
            }

            $this->runBestEffortCleanupStep(
                function () use ($attachment): void {
                    $this->entityManager->removeEntity($attachment);
                },
                !$inExceptionHandler
            );
        }
    }

    /**
     * Remove a committed STATUS_BEING_IMPORTED stub row if finalization fails before STATUS_ARCHIVED,
     * preventing permanent 409 Conflict lockout on retry.
     */
    private function cleanupFailedImportStub(Email $email): void
    {
        if (!$email->hasId()) {
            return;
        }

        $this->runBestEffortCleanupStep(
            function () use ($email): void {
                $fresh = $this->entityManager->getEntityById(Email::ENTITY_TYPE, $email->getId());

                if ($fresh instanceof Email && $fresh->getStatus() === Email::STATUS_BEING_IMPORTED) {
                    $this->entityManager->removeEntity($fresh, [SaveOption::SILENT => true]);
                }
            },
            false
        );
    }

    /**
     * Execute a best-effort cleanup DB step safely across MariaDB and PostgreSQL:
     * - Inside an active transaction (txLevel > 0), wrap in a nested savepoint so a SQL error
     *   never leaves PostgreSQL in an aborted (25P02) state for subsequent cleanup or callers.
     * - Always rethrow DeadlockException when inside a transaction or outside an exception handler
     *   so TransactionManager can roll back/retry instead of silently losing writes.
     *
     * @template T
     * @param Closure(): T $step
     * @return T|null
     */
    private function runBestEffortCleanupStep(Closure $step, bool $rethrowDeadlock): mixed
    {
        $txManager = $this->entityManager->getTransactionManager();
        $inTx = $txManager->getLevel() > 0;

        try {
            if ($inTx) {
                return $txManager->run($step);
            }

            return $step();
        } catch (DeadlockException $e) {
            if ($inTx || $rethrowDeadlock) {
                throw $e;
            }

            return null;
        } catch (Throwable) {
            return null;
        }
    }

    private function findDuplicate(Email $email, Message $message): ?Email
    {
        return $this->duplicateFinder->find($email, $message);
    }

    private function processDuplicate(Email $email, Data $data, ?string $groupFolderId): void
    {
        $assignedUserId = $data->getAssignedUserId();

        if ($email->getStatus() === Email::STATUS_ARCHIVED) {
            $this->getEmailRepository()->loadFromField($email);
            $this->getEmailRepository()->loadToField($email);
        }

        $fetchedTeamIds = $email->getTeams()->getIdList();
        $fetchedUserIds = $email->getUsers()->getIdList();
        $fetchedAssignedUserIds = $email->getAssignedUsers()->getIdList();

        $email->setLinkMultipleIdList('users', []);
        $email->setLinkMultipleIdList(Field::TEAMS, []);
        $email->setLinkMultipleIdList(Field::ASSIGNED_USERS, []);

        $processNoteAcl = false;

        if ($assignedUserId) {
            if (!in_array($assignedUserId, $fetchedUserIds)) {
                $processNoteAcl = true;

                $email->addUserId($assignedUserId);
            }

            if (!in_array($assignedUserId, $fetchedAssignedUserIds)) {
                $email->addAssignedUserId($assignedUserId);
            }
        }

        foreach ($data->getUserIdList() as $uId) {
            if (!in_array($uId, $fetchedUserIds)) {
                $processNoteAcl = true;

                $email->addUserId($uId);
            }
        }

        foreach ($data->getFolderData() as $uId => $folderId) {
            if (!in_array($uId, $fetchedUserIds)) {
                $email->setUserColumnFolderId($uId, $folderId);

                continue;
            }

            // Can cause skip-notification bypass. @todo Revise.
            $this->entityManager
                ->getRelation($email, 'users')
                ->updateColumnsById($uId, [Email::USERS_COLUMN_FOLDER_ID => $folderId]);
        }

        $email->set('isBeingImported', true);

        $this->getEmailRepository()->applyUsersFilters($email);

        if ($groupFolderId && !$email->getGroupFolder()) {
            $this->relateWithGroupFolder($email, $groupFolderId);

            $addedFromFolder = $this->applyGroupFolder(
                email: $email,
                groupFolderId: $groupFolderId,
                fetchedUserIds: $fetchedUserIds,
                fetchedTeamIds: $fetchedTeamIds,
            );

            if ($addedFromFolder) {
                $processNoteAcl = true;
            }
        }

        foreach ($data->getTeamIdList() as $teamId) {
            if (!in_array($teamId, $fetchedTeamIds)) {
                $processNoteAcl = true;

                $email->addTeamId($teamId);
            }
        }

        $saverParams = SaverParams::create()->withRawOptions([
            'skipLinkMultipleRemove' => true,
            'skipLinkMultipleUpdate' => true,
        ]);

        $this->linkMultipleSaver->process($email, 'users', $saverParams);
        $this->linkMultipleSaver->process($email, Field::ASSIGNED_USERS, $saverParams);
        $this->linkMultipleSaver->process($email, Field::TEAMS, $saverParams);

        if ($this->notificationsEnabled()) {
            $notificatorParams = AssignmentNotificatorParams::create()
                ->withRawOptions([Email::SAVE_OPTION_IS_BEING_IMPORTED => true]);

            $this->notificator->process($email, $notificatorParams);
        }

        $email->set('isBeingImported', false);
        $email->clear('teamsIds');
        $email->clear('usersIds');
        $email->clear('assignedUsersIds');

        $email->setAsFetched();

        if ($email->getParentType() && $processNoteAcl) {
            $this->scheduleAclJob($email);
        }
    }

    private function notificationsEnabled(): bool
    {
        return in_array(
            Email::ENTITY_TYPE,
            $this->config->get('assignmentNotificationsEntityList') ?? []
        );
    }

    private function getSubject(Parser $parser, Message $message): string
    {
        $subject = '';

        if ($parser->hasHeader($message, 'subject')) {
            $subject = $parser->getHeader($message, 'subject');
        }

        if (!empty($subject)) {
            $subject = trim($subject);
        }

        if ($subject !== '0' && empty($subject)) {
            $subject = '(No Subject)';
        }

        if (mb_strlen($subject) > self::SUBJECT_MAX_LENGTH) {
            $subject = mb_substr($subject, 0, self::SUBJECT_MAX_LENGTH);
        }

        return $subject;
    }

    private function setFromStrings(Parser $parser, Message $message, Email $email): void
    {
        $fromAddressData = $parser->getAddressData($message, 'from');

        if ($fromAddressData) {
            $namePart = ($fromAddressData->name ? ($fromAddressData->name . ' ') : '');

            $email->set('fromString', "$namePart<$fromAddressData->address>");
        }

        $replyToData = $parser->getAddressData($message, 'reply-To');

        if ($replyToData) {
            $namePart = ($replyToData->name ? ($replyToData->name . ' ') : '');

            $email->set('replyToString', "$namePart<$replyToData->address>");
        }
    }

    private function setAddresses(Parser $parser, Message $message, Email $email): void
    {
        $from = $parser->getAddressList($message, 'from');
        $to = $parser->getAddressList($message, 'to');
        $cc = $parser->getAddressList($message, 'cc');
        $replyTo = $parser->getAddressList($message, 'reply-To');

        $email->setFromAddress($from[0] ?? null);
        $email->setToAddressList($to);
        $email->setCcAddressList($cc);
        $email->setReplyToAddressList($replyTo);

        $email->set('addressNameMap', $parser->getAddressNameMap($message));
    }

    /**
     * @return bool True if an email is system.
     */
    private function processMessageId(Parser $parser, Message $message, Email $email): bool
    {
        if (!$parser->hasHeader($message, 'message-Id')) {
            return false;
        }

        $messageId = $parser->getMessageId($message);

        if (!$messageId) {
            return false;
        }

        $email->setMessageId($messageId);

        if ($parser->hasHeader($message, 'delivered-To')) {
            $deliveredTo = $parser->getHeader($message, 'delivered-To') ?? '';

            $messageIdInternal = "$messageId-$deliveredTo";

            $messageIdInternalMaxLength = $email->getAttributeParam('messageIdInternal', AttributeParam::LEN);

            if ($messageIdInternalMaxLength) {
                $messageIdInternal = mb_substr($messageIdInternal, 0, $messageIdInternalMaxLength);
            }

            $email->set('messageIdInternal', $messageIdInternal);
        }

        if (stripos($messageId, '@espo-system') !== false) {
            return true;
        }

        return false;
    }

    private function processDate(Parser $parser, Message $message, Email $email): void
    {
        if (!$parser->hasHeader($message, 'date')) {
            return;
        }

        $dateString = $parser->getHeader($message, 'date') ?? 'now';

        try {
            $dateSent = DateTimeField::fromDateTime(new DateTime($dateString));
        } catch (Exception) {
            return;
        }

        $email->setDateSent($dateSent);
    }

    private function processDeliveryDate(Parser $parser, Message $message, Email $email): void
    {
        if (!$parser->hasHeader($message, 'delivery-Date')) {
            return;
        }

        $dateString = $parser->getHeader($message, 'delivery-Date') ?? 'now';

        try {
            $deliveryDate = DateTimeField::fromDateTime(new DateTime($dateString));
        } catch (Exception) {
            return;
        }

        $email->setDeliveryDate($deliveryDate);
    }

    private function processInReplyTo(
        Parser $parser,
        Message $message,
        Email $email,
        ?User $importingUser = null,
        ?Acl $importingUserAcl = null,
    ): void {
        if (!$parser->hasHeader($message, 'in-Reply-To')) {
            return;
        }

        $stringValue = $parser->getHeader($message, 'in-Reply-To');

        if (!$stringValue) {
            return;
        }

        $values = explode(' ', $stringValue);

        $inReplyTo = $values[0] ?? null;

        if (!$inReplyTo) {
            return;
        }

        if ($inReplyTo[0] !== '<') {
            $inReplyTo = "<$inReplyTo>";
        }

        if ($importingUser !== null) {
            if (
                $importingUserAcl === null ||
                !$importingUserAcl->checkScope(Email::ENTITY_TYPE, Table::ACTION_READ) ||
                !$this->isLinkFieldAllowed($importingUserAcl, Email::ENTITY_TYPE, 'replied', Table::ACTION_EDIT) ||
                !$this->isFieldAllowed($importingUserAcl, Email::ENTITY_TYPE, 'messageId', Table::ACTION_READ)
            ) {
                return;
            }

            $candidates = $this->entityManager
                ->getRDBRepositoryByClass(Email::class)
                ->where(['messageId' => $inReplyTo])
                ->order(Attribute::ID)
                ->find();

            $replied = null;

            foreach ($candidates as $candidate) {
                if ($importingUserAcl->checkEntityRead($candidate)) {
                    $replied = $candidate;

                    break;
                }
            }
        } else {
            $replied = $this->entityManager
                ->getRDBRepositoryByClass(Email::class)
                ->where(['messageId' => $inReplyTo])
                ->order(Attribute::ID)
                ->findOne();
        }

        if (!$replied) {
            return;
        }

        $email->setReplied($replied);

        $canCopyTeams = $importingUser === null || (
            $importingUserAcl !== null &&
            $this->isLinkFieldAllowed($importingUserAcl, Email::ENTITY_TYPE, Field::TEAMS, Table::ACTION_EDIT) &&
            $this->isLinkFieldAllowed($importingUserAcl, Email::ENTITY_TYPE, Field::TEAMS, Table::ACTION_READ)
        );

        if (!$canCopyTeams) {
            return;
        }

        foreach ($replied->getTeams()->getIdList() as $teamId) {
            if ($importingUser !== null && !$this->canUserAssignTeam($importingUser, $importingUserAcl, $teamId)) {
                continue;
            }

            $email->addTeamId($teamId);
        }
    }

    /**
     * @param iterable<EmailFilter> $filterList
     * @return bool True if to skip.
     */
    private function processFilters(Email $email, iterable $filterList, bool $skipBody = false): bool
    {
        $matchedFilter = $this->filtersMatcher->findMatch($email, $filterList, $skipBody);

        if (!$matchedFilter) {
            return false;
        }

        if ($matchedFilter->getAction() === EmailFilter::ACTION_SKIP) {
            return true;
        }

        if (
            $matchedFilter->getAction() === EmailFilter::ACTION_MOVE_TO_GROUP_FOLDER &&
            $matchedFilter->getGroupEmailFolderId()
        ) {
            $email->setGroupFolderId($matchedFilter->getGroupEmailFolderId());
        }

        return false;
    }


    /**
     * @param Attachment[] $inlineAttachmentList
     */
    private function processAttachmentSave(
        array $inlineAttachmentList,
        Email $email,
        ?User $importingUser = null,
    ): void {
        $list = array_values($inlineAttachmentList);

        foreach ($list as $index => $attachment) {
            try {
                $attachment->setTargetField('body');
                $attachment->setRelated(LinkParent::fromEntity($email));

                $options = [SaveOption::SKIP_MODIFIED_BY => true];

                if ($importingUser !== null) {
                    $attachment->set('createdById', $importingUser->getId());
                    $options[SaveOption::CREATED_BY_ID] = $importingUser->getId();
                }

                $this->entityManager->saveEntity($attachment, $options);
            } catch (Throwable $e) {
                if (!($e instanceof DeadlockException && $this->entityManager->getTransactionManager()->getLevel() > 0)) {
                    for ($i = $index; $i < count($list); $i++) {
                        $remaining = $list[$i];

                        if (!$remaining->hasId()) {
                            continue;
                        }

                        $this->runBestEffortCleanupStep(
                            function () use ($remaining): void {
                                $this->entityManager->removeEntity($remaining);
                            },
                            false
                        );
                    }
                }

                throw $e;
            }
        }
    }

    private function getParser(Message $message): Parser
    {
        return $message instanceof MessageWrapper ?
            ($message->getParser() ?? $this->parserFactory->create()) :
            $this->parserFactory->create();
    }

    private function getEmailRepository(): EmailRepository
    {
        /** @var EmailRepository */
        return $this->entityManager->getRDBRepositoryByClass(Email::class);
    }

    private function relateWithGroupFolder(Email $email, string $groupFolderId): void
    {
        $this->entityManager
            ->getRelation($email, 'groupFolder')
            ->relateById($groupFolderId);
    }

    /**
     * @param string[] $fetchedUserIds
     * @param string[] $fetchedTeamIds
     */
    private function applyGroupFolder(
        Email $email,
        string $groupFolderId,
        array $fetchedUserIds = [],
        array $fetchedTeamIds = [],
    ): bool {

        return $this->groupFolderApplier->apply(
            email: $email,
            groupFolder: Link::create($groupFolderId),
            ignoreUserIds: $fetchedUserIds,
            ignoreTeamIds: $fetchedTeamIds,
        );
    }

    private function scheduleAclJob(Email $email): void
    {
        // Need to update acl fields (users and teams)
        // of notes related to the duplicate email.
        // To grant access to the user who received the email.

        $dt = new DateTime();

        /** @noinspection PhpUnhandledExceptionInspection */
        $dt->modify('+' . self::PROCESS_ACL_DELAY_PERIOD);

        $this->jobSchedulerFactory
            ->create()
            ->setClassName(ProcessNoteAcl::class)
            ->setData(
                JobData::create(['notify' => true])
                    ->withTargetId($email->getId())
                    ->withTargetType(Email::ENTITY_TYPE)
            )
            ->setQueue(QueueName::Q1)
            ->setTime($dt)
            ->schedule();
    }

    /**
     * @param Attachment[] $attachments
     */
    private function stripForeignInlineAttachments(Email $email, array $attachments): void
    {
        $body = $email->getBody();

        if (!$email->isHtml() || !$body) {
            return;
        }

        $map = [];

        foreach ($attachments as $attachment) {
            $map[$attachment->getId()] = true;
        }

        $body = InlineAttachmentUtil::neutralizeEncoded($body);

        $body = InlineAttachmentUtil::replace($body, function ($id) use ($map) {
            if (isset($map[$id])) {
                return null;
            }

            /** @noinspection SpellCheckingInspection */
            return "?entryPoint=%61ttachment&id=$id";
        }, onlyQuoted: false);

        $email->setBody($body);
    }
}
