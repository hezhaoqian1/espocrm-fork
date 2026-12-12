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

namespace Espo\Tools\Stream;

use Closure;
use Espo\Core\Acl\AssignmentChecker\Helper as AssignmentHelper;
use Espo\Core\ApplicationState;
use Espo\Core\Di\InjectableFactoryAware;
use Espo\Core\InjectableFactory;
use Espo\Core\Portal\AclManagerContainer as PortalAclManagerContainer;
use Espo\Entities\Portal;
use Espo\ORM\Exceptions\DeadlockException;
use Espo\Core\Field\DateTime;
use Espo\Core\Field\LinkMultiple;
use Espo\Core\Field\LinkParent;
use Espo\Core\Name\Field;
use Espo\ORM\Repository\Option\SaveContext;
use Espo\Core\ORM\Repository\Option\SaveOption;
use Espo\Core\ORM\Type\FieldType;
use Espo\Entities\StreamSubscription;
use Espo\Modules\Crm\Entities\Account;
use Espo\ORM\Name\Attribute;
use Espo\ORM\Query\Part\Condition;
use Espo\ORM\Query\Part\Expression;
use Espo\ORM\Query\Select;
use Espo\ORM\Query\SelectBuilder;
use Espo\ORM\Query\UpdateBuilder;
use Espo\Repositories\EmailAddress as EmailAddressRepository;

use Espo\ORM\Query\Part\Expression as Expr;
use Espo\ORM\Query\Part\Order;
use Espo\ORM\Entity;
use Espo\ORM\EntityCollection;
use Espo\ORM\Collection;
use Espo\ORM\EntityManager;

use Espo\Entities\User;
use Espo\Entities\Note;
use Espo\Entities\Email;
use Espo\Entities\EmailAddress;

use Espo\Core\Acl\Exceptions\NotAvailable;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Record\ServiceContainer as RecordServiceContainer;
use Espo\Core\Utils\SystemUser;
use Espo\Core\ORM\Entity as CoreEntity;
use Espo\Core\Utils\Config;
use Espo\Core\Utils\Metadata;
use Espo\Core\AclManager;
use Espo\Core\Acl\Table;
use Espo\Core\Acl\Exceptions\NotImplemented as AclNotImplemented;
use Espo\Core\Utils\FieldUtil;
use Espo\Core\Record\Collection as RecordCollection;
use Espo\Core\Select\SelectBuilderFactory;
use Espo\Core\Select\SearchParams;
use Espo\Core\Utils\Acl\UserAclManagerProvider;

use Espo\Tools\Object\MetadataProvider as ObjectMetadataProvider;
use PDO;
use stdClass;
use Throwable;

class Service implements InjectableFactoryAware
{
    public const int CHUNK_SIZE = 200;

    private const string FIELD_ASSIGNED_USERS = Field::ASSIGNED_USERS;

    private ?InjectableFactory $injectableFactory = null;

    /**
     * @var array<
     *   string,
     *   array<
     *     string,
     *     array{
     *       actualList: string[],
     *       notActualList: string[],
     *       fieldType: string,
     *     }
     *   >
     * >
     */
    private $auditedFieldsCache = [];

    public function __construct(
        private EntityManager $entityManager,
        private Config $config,
        private User $user,
        private Metadata $metadata,
        private AclManager $aclManager,
        private FieldUtil $fieldUtil,
        private SelectBuilderFactory $selectBuilderFactory,
        private UserAclManagerProvider $userAclManagerProvider,
        private RecordServiceContainer $recordServiceContainer,
        private SystemUser $systemUser,
        private AssignmentHelper $assignmentHelper,
        private ObjectMetadataProvider $objectMetadataProvider,
        private ?PortalAclManagerContainer $portalAclManagerContainer = null,
        private ?ApplicationState $applicationState = null,
    ) {}

    public function setInjectableFactory(InjectableFactory $injectableFactory): void
    {
        $this->injectableFactory = $injectableFactory;
    }

    private function getStatusField(string $entityType): ?string
    {
        return $this->metadata->get("scopes.$entityType.statusField");
    }

    public function checkIsFollowed(Entity $entity, ?string $userId = null): bool
    {
        if (!$userId) {
            $userId = $this->user->getId();
        }

        return (bool) $this->entityManager
            ->getRDBRepository(StreamSubscription::ENTITY_TYPE)
            ->select([Attribute::ID])
            ->where([
                'userId' => $userId,
                'entityType' => $entity->getEntityType(),
                'entityId' => $entity->getId(),
            ])
            ->findOne();
    }

    /**
     * Check whether each given user is active, non-system, and has both
     * `stream` and `read` access to the entity (evaluating all active portals
     * for portal users via batched queries).
     *
     * @param User[] $users
     * @return array<string, bool>
     */
    public function checkUsersCanFollowEntity(Entity $entity, array $users): array
    {
        if (!$this->checkIsEnabled($entity->getEntityType())) {
            $deniedMap = [];

            foreach ($users as $user) {
                if (!$user->hasId()) {
                    continue;
                }

                $userId = $user->getId();

                if ($userId !== '') {
                    $deniedMap[$userId] = false;
                }
            }

            return $deniedMap;
        }

        return $this->evaluateUsersCanFollowEntity($entity, $users);
    }

    /**
     * @param string[] $sourceUserIdList
     * @param ?list<string> $addedUserIdList
     * @param-out ?list<string> $addedUserIdList
     *
     * @internal Must be left for bc.
     */
    public function followEntityMass(
        Entity $entity,
        array $sourceUserIdList,
        bool $skipAclCheck = false,
        ?array &$addedUserIdList = null,
    ): void {
        $addedUserIdList = [];

        if (!$this->checkIsEnabled($entity->getEntityType())) {
            return;
        }

        $userIdList = [];

        foreach ($sourceUserIdList as $id) {
            if (!is_string($id) || $id === '' || $id === $this->systemUser->getId()) {
                continue;
            }

            $userIdList[] = $id;
        }

        $userIdList = array_values(array_unique($userIdList));

        if ($userIdList === []) {
            return;
        }

        if (!$skipAclCheck) {
            $usersById = $this->loadActiveUsersById($userIdList);
            $accessMap = $this->evaluateUsersCanFollowEntity($entity, array_values($usersById));

            foreach ($userIdList as $i => $userId) {
                if (!($accessMap[$userId] ?? false)) {
                    unset($userIdList[$i]);
                }
            }

            $userIdList = array_values($userIdList);
        }

        if ($userIdList === []) {
            return;
        }

        foreach (array_chunk($userIdList, self::CHUNK_SIZE) as $chunk) {
            /** @var list<string> $chunkAdded */
            $chunkAdded = [];

            $this->runInChunkTransaction(function () use ($entity, $chunk, &$chunkAdded): void {
                $chunkAdded = [];

                $existingQuery = $this->entityManager->getQueryBuilder()
                    ->select()
                    ->from(StreamSubscription::ENTITY_TYPE)
                    ->select('userId')
                    ->where([
                        'entityType' => $entity->getEntityType(),
                        'entityId' => $entity->getId(),
                        'userId' => $chunk,
                    ])
                    ->forUpdate()
                    ->build();

                $sth = $this->entityManager->getQueryExecutor()->execute($existingQuery);

                /** @var array<int, array<string, mixed>> $rows */
                $rows = $sth->fetchAll(PDO::FETCH_ASSOC);
                $sth->closeCursor();

                /** @var string[] $existingUserIdList */
                $existingUserIdList = [];

                foreach ($rows as $row) {
                    $existingUserId = $row['userId'] ?? null;

                    if (is_string($existingUserId) && $existingUserId !== '') {
                        $existingUserIdList[] = $existingUserId;
                    }
                }

                $missingUserIdList = array_values(array_diff($chunk, $existingUserIdList));

                if ($missingUserIdList === []) {
                    return;
                }

                $collection = new EntityCollection();

                foreach ($missingUserIdList as $userId) {
                    $subscription = $this->entityManager->getNewEntity(StreamSubscription::ENTITY_TYPE);

                    $subscription->set([
                        'userId' => $userId,
                        'entityId' => $entity->getId(),
                        'entityType' => $entity->getEntityType(),
                    ]);

                    $collection[] = $subscription;
                }

                $this->entityManager->getMapper()->massInsert($collection);

                $chunkAdded = $missingUserIdList;
            });

            foreach ($chunkAdded as $addedUserId) {
                $addedUserIdList[] = $addedUserId;
            }
        }
    }

    private function runInChunkTransaction(Closure $function): void
    {
        $txManager = $this->entityManager->getTransactionManager();

        if ($txManager->isStarted()) {
            $function();

            return;
        }

        $attempts = 4;

        while (true) {
            $txManager->start();

            try {
                $function();
                $txManager->commit();

                return;
            } catch (DeadlockException $e) {
                try {
                    $txManager->rollback();
                } catch (Throwable) {
                }

                $attempts--;

                if ($attempts <= 0) {
                    throw $e;
                }
            } catch (Throwable $e) {
                if ($txManager->isStarted()) {
                    try {
                        $txManager->rollback();
                    } catch (Throwable) {
                    }
                }

                throw $e;
            }
        }
    }

    public function followEntity(Entity $entity, string $userId, bool $skipAclCheck = false): bool
    {
        if ($userId === '' || $userId === $this->systemUser->getId()) {
            return false;
        }

        if (!$this->checkIsEnabled($entity->getEntityType())) {
            return false;
        }

        if (!$skipAclCheck) {
            $user = $this->entityManager
                ->getRDBRepositoryByClass(User::class)
                ->where([
                    Attribute::ID => $userId,
                    User::ATTR_IS_ACTIVE => true,
                ])
                ->findOne();

            if (!$user) {
                return false;
            }

            $accessMap = $this->evaluateUsersCanFollowEntity($entity, [$user]);

            if (!($accessMap[$userId] ?? false)) {
                return false;
            }
        }

        if ($this->checkIsFollowed($entity, $userId)) {
            return true;
        }

        $this->entityManager->createEntity(StreamSubscription::ENTITY_TYPE, [
            'entityId' => $entity->getId(),
            'entityType' => $entity->getEntityType(),
            'userId' => $userId,
        ]);

        return true;
    }

    /**
     * No stream check access intentionally.
     */
    public function unfollowEntity(Entity $entity, string $userId): bool
    {
        if (!$this->checkIsEnabled($entity->getEntityType())) {
            return false;
        }

        $delete = $this->entityManager->getQueryBuilder()
            ->delete()
            ->from(StreamSubscription::ENTITY_TYPE)
            ->where([
                'userId' => $userId,
                'entityId' => $entity->getId(),
                'entityType' => $entity->getEntityType(),
            ])
            ->build();

        $this->entityManager->getQueryExecutor()->execute($delete);

        return true;
    }

    /**
     * Unfollow multiple users in bounded chunks.
     * No stream check access intentionally.
     *
     * @param string[] $userIdList
     */
    public function unfollowEntityMass(Entity $entity, array $userIdList): void
    {
        if (!$this->checkIsEnabled($entity->getEntityType())) {
            return;
        }

        $validUserIdList = [];

        foreach ($userIdList as $id) {
            if (!is_string($id) || $id === '') {
                continue;
            }

            $validUserIdList[] = $id;
        }

        $validUserIdList = array_values(array_unique($validUserIdList));

        if ($validUserIdList === []) {
            return;
        }

        foreach (array_chunk($validUserIdList, self::CHUNK_SIZE) as $chunk) {
            $delete = $this->entityManager->getQueryBuilder()
                ->delete()
                ->from(StreamSubscription::ENTITY_TYPE)
                ->where([
                    'userId' => $chunk,
                    'entityId' => $entity->getId(),
                    'entityType' => $entity->getEntityType(),
                ])
                ->build();

            $this->entityManager->getQueryExecutor()->execute($delete);
        }
    }

    public function unfollowAllUsersFromEntity(Entity $entity): void
    {
        if (!$entity->hasId()) {
            return;
        }

        $delete = $this->entityManager->getQueryBuilder()
            ->delete()
            ->from(StreamSubscription::ENTITY_TYPE)
            ->where([
                'entityId' => $entity->getId(),
                'entityType' => $entity->getEntityType(),
            ])
            ->build();

        $this->entityManager->getQueryExecutor()->execute($delete);
    }

    /**
     * Unfollow all portal users from an entity.
     *
     * @since 9.0.0
     */
    public function unfollowPortalUsersFromEntity(Entity $entity): void
    {
        if (!$entity->hasId()) {
            return;
        }

        $delete = $this->entityManager->getQueryBuilder()
            ->delete()
            ->from(StreamSubscription::ENTITY_TYPE)
            ->where([
                'entityId' => $entity->getId(),
                'entityType' => $entity->getEntityType(),
            ])
            ->where(
                Condition::in(
                    Expression::column('userId'),
                    SelectBuilder::create()
                        ->from(User::ENTITY_TYPE)
                        ->select('id')
                        ->where(['type' => User::TYPE_PORTAL])
                        ->build()
                )
            )
            ->build();

        $this->entityManager->getQueryExecutor()->execute($delete);
    }

    private function loadAssignedUserName(Entity $entity): void
    {
        $user = $this->entityManager
            ->getRDBRepositoryByClass(User::class)
            ->select(['name'])
            ->where([
                Attribute::ID =>  $entity->get('assignedUserId'),
            ])
            ->findOne();

        if ($user) {
            $entity->set('assignedUserName', $user->getName());
        }
    }

    /**
     * Notes having `related` or `superParent` are subjects to access control
     * through `users` and `teams` fields.
     *
     * When users or teams of `related` or `parent` record are changed,
     * the note record will be changed too.
     */
    private function processNoteTeamsUsers(Note $note, Entity $entity): void
    {
        if (!$entity instanceof CoreEntity) {
            return;
        }

        $note->setAclIsProcessed();
        $note->setTeamsIds([]);

        if ($entity->hasLinkMultipleField(Field::TEAMS)) {
            $note->setTeamsIds($entity->getLinkMultipleIdList(Field::TEAMS));
        }

        $userIds = array_merge(
            $this->getAssignedUserIds($entity),
            $this->getCollaboratorIds($entity)
        );

        $userIds = array_values(array_unique($userIds));

        $note->setUsersIds($userIds);
    }

    /**
     * @return string[]
     */
    private function getAssignedUserIds(CoreEntity $entity): array
    {
        $ownerUserField = $this->aclManager->getReadOwnerUserField($entity->getEntityType());

        if (!$ownerUserField) {
            return [];
        }

        $defs = $this->entityManager->getDefs()->getEntity($entity->getEntityType());

        if (!$defs->hasField($ownerUserField)) {
            return [];
        }

        $fieldDefs = $defs->getField($ownerUserField);

        if ($fieldDefs->getType() === FieldType::LINK_MULTIPLE) {
            $ownerUserIdAttribute = $ownerUserField . 'Ids';
        } else if ($fieldDefs->getType() === FieldType::LINK) {
            $ownerUserIdAttribute = $ownerUserField . 'Id';
        } else {
            return [];
        }

        if (!$entity->has($ownerUserIdAttribute)) {
            return [];
        }

        if ($fieldDefs->getType() === FieldType::LINK_MULTIPLE) {
            return $entity->getLinkMultipleIdList($ownerUserField);
        }

        $userId = $entity->get($ownerUserIdAttribute);

        if ($userId) {
            return [$userId];
        }

        return [];
    }

    /**
     * @return string[]
     */
    private function getCollaboratorIds(CoreEntity $entity): array
    {
        if (!$this->metadata->get("scopes.{$entity->getEntityType()}.collaborators")) {
            return [];
        }

        $field = Field::COLLABORATORS;

        if (!$entity->hasLinkMultipleField($field)) {
            return [];
        }

        return $entity->getLinkMultipleIdList($field);
    }

    public function noteEmailReceived(Entity $entity, Email $email, bool $isInitial = false): void
    {
        $entityType = $entity->getEntityType();

        if (
            $this->entityManager
                ->getRDBRepository(Note::ENTITY_TYPE)
                ->where([
                    'type' => Note::TYPE_EMAIL_RECEIVED,
                    'parentId' => $entity->getId(),
                    'parentType' => $entityType,
                    'relatedId' => $email->getId(),
                    'relatedType' => Email::ENTITY_TYPE,
                ])
                ->findOne()
        ) {
            return;
        }

        $note = $this->getNewNote();

        $note->setType(Note::TYPE_EMAIL_RECEIVED);
        $note->setParent($entity);
        $note->setRelated($email);

        $this->processNoteTeamsUsers($note, $email);

        if ($email->getAccount()) {
            $note->setSuperParent($email->getAccount());
        }

        $data = [
            'emailId' => $email->getId(),
            'emailName' => $email->getSubject(),
            'isInitial' => $isInitial,
            'hasAttachment' => count($email->getAttachmentIdList()) > 0,
        ];

        $withContent = $this->toStoreEmailContent($entityType);

        if ($withContent) {
            $note->setPost($email->getBodyPlainWithoutReplyPart());
            $data['attachmentsIds'] = $email->getAttachmentIdList();
        }

        $from = $email->getFromAddress();

        if ($from) {
            $person = $this->getEmailAddressRepository()->getEntityByAddress($from);

            if ($person) {
                $data[Note::DATA_ATTR_PERSON_TYPE] = $person->getEntityType();
                $data[Note::DATA_ATTR_PERSON_NAME] = $person->get(Field::NAME);
                $data[Note::DATA_ATTR_PERSON_ID] = $person->getId();

                if (
                    !$isInitial &&
                    $person instanceof User &&
                    ($person->isRegular() || $person->isAdmin())
                ) {
                    $note->setType(Note::TYPE_EMAIL_SENT);
                }
            }
        }

        $note->setData($data);

        $this->entityManager->saveEntity($note);

        // @todo Also for the super-parent.
        $this->updateStreamUpdatedAt($entity);
    }

    public function noteEmailSent(Entity $entity, Email $email, ?User $user = null): void
    {
        $entityType = $entity->getEntityType();

        $note = $this->getNewNote();

        $note->setType(Note::TYPE_EMAIL_SENT);
        $note->setParent($entity);
        $note->setRelated($email);

        $this->processNoteTeamsUsers($note, $email);

        if ($email->getAccount()) {
            $note->setSuperParent($email->getAccount());
        }

        $data = [
            'emailId' => $email->getId(),
            'emailName' => $email->getSubject(),
            'hasAttachment' => count($email->getAttachmentIdList()) > 0,
        ];

        $withContent = $this->toStoreEmailContent($entityType);

        if ($withContent) {
            $note->setPost($email->getBodyPlainWithoutReplyPart());
            $data['attachmentsIds'] = $email->getAttachmentIdList();
        }

        $actorUser = $user ?? $this->user;

        $person = null;

        if (!$actorUser->isSystem()) {
            $person = $actorUser;
        } else {
            $createdBy = $email->getCreatedBy();

            if ($createdBy) {
                $person = $this->entityManager->getEntityById(User::ENTITY_TYPE, $createdBy->getId());
            }

            if (!$person) {
                $from = $email->getFromAddress();

                if ($from) {
                    $person = $this->getEmailAddressRepository()->getEntityByAddress($from);
                }
            }
        }

        if ($person) {
            $data[Note::DATA_ATTR_PERSON_TYPE] = $person->getEntityType();
            $data[Note::DATA_ATTR_PERSON_NAME] = $person->get(Field::NAME);
            $data[Note::DATA_ATTR_PERSON_ID] = $person->getId();
        }

        $note->setData($data);

        $saveOptions = [];

        if (!$actorUser->isSystem() && $actorUser->hasId()) {
            $saveOptions[SaveOption::CREATED_BY_ID] = $actorUser->getId();
        }

        $this->entityManager->saveEntity($note, $saveOptions);

        // @todo Also for the super-parent.
        $this->updateStreamUpdatedAt($entity);
    }

    /**
     * @param array<string, mixed> $options
     */
    public function noteCreate(Entity $entity, array $options = []): void
    {
        $entityType = $entity->getEntityType();

        $note = $this->getNewNote();

        $note->setType(Note::TYPE_CREATE);
        $note->setParent(LinkParent::fromEntity($entity));

        $this->setSuperParent($entity, $note, true);

        $data = [];

        if (
            $entity instanceof CoreEntity &&
            // Exclude for Email as the assignedUsers serves not for direct assignment.
            $entity->getEntityType() !== Email::ENTITY_TYPE &&
            $this->assignmentHelper->hasAssignedUsersField($entity->getEntityType()) &&
            $entity->getLinkMultipleIdList(self::FIELD_ASSIGNED_USERS) !== []
        ) {
            /** @var LinkMultiple $users */
            $users = $entity->getValueObject(self::FIELD_ASSIGNED_USERS);

            $data[Note::DATA_ATTR_ASSIGNED_USERS] = array_map(function ($it) {
                return [
                    Attribute::ID => $it->getId(),
                    Field::NAME => $it->getName(),
                ];
            }, $users->getList());
        } else if (
            $this->assignmentHelper->hasAssignedUserField($entity->getEntityType()) &&
            $entity->get(Field::ASSIGNED_USER . 'Id')
        ) {
            $this->loadAssignedUserName($entity);

            $data[Note::DATA_ATTR_ASSIGNED_USER_ID] = $entity->get(Field::ASSIGNED_USER . 'Id');
            $data[Note::DATA_ATTR_ASSIGNED_USER_NAME] = $entity->get(Field::ASSIGNED_USER . 'Name');
        }

        $field = $this->getStatusField($entityType);

        if ($field) {
            $value = $entity->get($field);

            if ($value) {
                $data[Note::DATA_ATTR_STATUS_VALUE] = $value;
                $data[Note::DATA_ATTR_STATUS_FIELD] = $field;
            }
        }

        $note->setData($data);

        $noteOptions = [];

        if (!empty($options[SaveOption::CREATED_BY_ID])) {
            $noteOptions[SaveOption::CREATED_BY_ID] = $options[SaveOption::CREATED_BY_ID];
        }

        $noteOptions[SaveContext::NAME] = SaveContext::obtainFromRawOptions($options)?->createDerived();

        $this->entityManager->saveEntity($note, $noteOptions);

        $superParent = $note->getSuperParent();

        if ($superParent && $superParent->getEntityType() !== $entity->getEntityType()) {
            $this->updateStreamUpdatedAt($superParent);
        }
    }

    /**
     * @param array<string, mixed> $options
     */
    public function noteCreateRelated(
        Entity $entity,
        string $parentType,
        string $parentId,
        array $options = []
    ): void {

        $note = $this->getNewNote();

        $note->setType(Note::TYPE_CREATE_RELATED);
        $note->setParent(LinkParent::create($parentType, $parentId));
        $note->setRelated($entity);

        $this->processNoteTeamsUsers($note, $entity);

        $this->setSuperParent($entity, $note, false);

        $noteOptions = [];

        if (!empty($options[SaveOption::CREATED_BY_ID])) {
            $noteOptions[SaveOption::CREATED_BY_ID] = $options[SaveOption::CREATED_BY_ID];
        }

        $noteOptions[SaveContext::NAME] = SaveContext::obtainFromRawOptions($options)?->createDerived();

        $this->entityManager->saveEntity($note, $noteOptions);

        $parent = $this->entityManager->getEntityById($parentType, $parentId);

        if ($parent) {
            $this->updateStreamUpdatedAt($parent);
        }
    }

    /**
     * @param array<string, mixed> $options
     */
    public function noteRelate(Entity $entity, Entity $parent, array $options = []): void
    {
        $note = $this->getNewNote();

        $note->setType(Note::TYPE_RELATE);
        $note->setParent($parent);
        $note->setRelated($entity);

        $this->processNoteTeamsUsers($note, $entity);

        $noteOptions = [];

        if (!empty($options[SaveOption::CREATED_BY_ID])) {
            $noteOptions[SaveOption::CREATED_BY_ID] = $options[SaveOption::CREATED_BY_ID];
        }

        $noteOptions[SaveContext::NAME] = SaveContext::obtainFromRawOptions($options)?->createDerived();

        $this->entityManager->saveEntity($note, $noteOptions);

        if (!$this->checkIsEnabled($parent->getEntityType())) {
            return;
        }

        $this->updateStreamUpdatedAt($parent);
    }

    /**
     * @param array<string, mixed> $options
     */
    public function noteUnrelate(Entity $entity, Entity $parent, array $options = []): void
    {
        $note = $this->getNewNote();

        $note->setType(Note::TYPE_UNRELATE);
        $note->setParent($parent);
        $note->setRelated($entity);

        $this->processNoteTeamsUsers($note, $entity);

        $noteOptions = [];

        if (!empty($options[SaveOption::MODIFIED_BY_ID])) {
            $noteOptions[SaveOption::CREATED_BY_ID] = $options[SaveOption::MODIFIED_BY_ID];
        }

        $noteOptions[SaveContext::NAME] = SaveContext::obtainFromRawOptions($options)?->createDerived();

        $this->entityManager->saveEntity($note, $noteOptions);

        if (!$this->checkIsEnabled($parent->getEntityType())) {
            return;
        }

        $this->updateStreamUpdatedAt($parent);
    }

    /**
     * @param array<string, mixed> $options
     */
    public function noteAssign(Entity $entity, array $options = []): void
    {
        $note = $this->getNewNote();

        $note->setType(Note::TYPE_ASSIGN);
        $note->setParent(LinkParent::fromEntity($entity));

        $this->setSuperParent($entity, $note, true);
        $this->setAssignData($entity, $note);

        $noteOptions = [];

        if (!empty($options[SaveOption::CREATED_BY_ID])) {
            $noteOptions[SaveOption::CREATED_BY_ID] = $options[SaveOption::CREATED_BY_ID];
        }

        if (!empty($options[SaveOption::MODIFIED_BY_ID])) {
            $noteOptions[SaveOption::CREATED_BY_ID] = $options[SaveOption::MODIFIED_BY_ID];
        }

        $noteOptions[SaveContext::NAME] = SaveContext::obtainFromRawOptions($options)?->createDerived();

        $this->entityManager->saveEntity($note, $noteOptions);
    }

    /**
     * @return array<
     *   string,
     *   array{
     *     actualList: string[],
     *     notActualList: string[],
     *     fieldType: string,
     *   }
     * >
     */
    private function getAuditedFieldsData(Entity $entity): array
    {
        $entityType = $entity->getEntityType();

        if (array_key_exists($entityType, $this->auditedFieldsCache)) {
            return $this->auditedFieldsCache[$entityType];
        }

        /** @var array<string, array<string, mixed>> $fields */
        $fields = $this->metadata->get(['entityDefs', $entityType, 'fields']);

        $hasStream = (bool) $this->metadata->get("scopes.$entityType.stream");

        $auditedFields = [];

        foreach ($fields as $field => $defs) {
            if (empty($defs['audited'])) {
                continue;
            }

            if ($hasStream && $this->getStatusField($entityType) === $field) {
                continue;
            }

            /** @var ?string $type */
            $type = $defs['type'] ?? null;

            if (!$type) {
                continue;
            }

            $auditedFields[$field] = [
                'actualList' => $this->fieldUtil->getActualAttributeList($entityType, $field),
                'notActualList' => $this->fieldUtil->getNotActualAttributeList($entityType, $field),
                'fieldType' => $type,
            ];
        }

        $this->auditedFieldsCache[$entityType] = $auditedFields;

        return $this->auditedFieldsCache[$entityType];
    }

    /**
     * @since 9.0.0
     * @internal
     */
    public function checkEntityNeedsUpdatedAt(Entity $entity): bool
    {
        if ($entity->isNew() && $entity->get(Field::STREAM_UPDATED_AT)) {
            return false;
        }

        return
            $entity->isNew() ||
            $this->hasAuditedFieldChanged($entity) ||
            $this->hasStatusFieldChanged($entity) ||
            $this->hasAssignedUserChanged($entity) &&
            $this->checkIsEnabled($entity->getEntityType());
    }

    private function hasAssignedUserChanged(Entity $entity): bool
    {
        if (
            $entity->hasAttribute(Field::ASSIGNED_USER . 'Id') &&
            $entity->isAttributeChanged(Field::ASSIGNED_USER . 'Id')
        ) {
            return true;
        }

        if (
            $entity instanceof CoreEntity &&
            $entity->hasLinkMultipleField(self::FIELD_ASSIGNED_USERS) &&
            $entity->isAttributeChanged(self::FIELD_ASSIGNED_USERS . 'Ids')
        ) {
            return true;
        }

        return false;
    }

    private function hasStatusFieldChanged(Entity $entity): bool
    {
        $field = $this->getStatusField($entity->getEntityType());

        if (!$field) {
            return false;
        }

        return $entity->isAttributeChanged($field);
    }

    private function hasAuditedFieldChanged(Entity $entity): bool
    {
        $auditedFields = $this->getAuditedFieldsData($entity);

        foreach ($auditedFields as $item) {
            foreach ($item['actualList'] as $attribute) {
                if ($entity->isAttributeChanged($attribute)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @param array<string, mixed> $options
     */
    public function handleAudited(Entity $entity, array $options = []): void
    {
        [$updatedFieldList, $was, $became] = $this->getUpdates($entity);

        $statusData = $this->getStatusUpdateDate($entity);

        if (count($updatedFieldList) === 0 && !$statusData) {
            return;
        }

        $note = $this->getNewNote();

        $note->setType(Note::TYPE_UPDATE);
        $note->setParent(LinkParent::fromEntity($entity));

        $note->setData([
            Note::DATA_ATTR_FIELDS => $updatedFieldList,
            Note::DATA_ATTR_ATTRIBUTES => [
                'was' => (object) $was,
                'became' => (object) $became,
            ],
            ...($statusData ?? []),
        ]);

        $noteOptions = [];

        if (!empty($options['modifiedById'])) {
            $noteOptions['createdById'] = $options['modifiedById'];
        }

        $noteOptions[SaveContext::NAME] = SaveContext::obtainFromRawOptions($options)?->createDerived();

        $this->entityManager->saveEntity($note, $noteOptions);
    }

    /**
     * @return string[]
     * @internal Must be left for backward compatibility.
     */
    public function getEntityFollowerIdList(Entity $entity): array
    {
        $subQuery = $this->buildFollowerSubscriptionSubQuery($entity);

        $userList = $this->entityManager
            ->getRDBRepository(User::ENTITY_TYPE)
            ->select([Attribute::ID])
            ->where([
                'id=s' => $subQuery,
                'isActive' => true,
            ])
            ->find();

        $idList = [];

        foreach ($userList as $user) {
            $idList[] = $user->getId();
        }

        return $idList;
    }

    /**
     * @return RecordCollection<User>
     * @throws Forbidden
     * @throws BadRequest
     */
    public function findEntityFollowers(Entity $entity, SearchParams $searchParams): RecordCollection
    {
        $builder = $this->selectBuilderFactory
            ->create()
            ->from(User::ENTITY_TYPE)
            ->withSearchParams($searchParams)
            ->withStrictAccessControl()
            ->buildQueryBuilder();

        if (!$searchParams->getOrderBy()) {
            $builder->order([]);
            $builder->order(
                Order::createByPositionInList(Expr::column(Attribute::ID), [$this->user->getId()])
            );
            $builder->order('name');
        }

        $builder->where([
            'id=s' => $this->buildFollowerSubscriptionSubQuery($entity),
        ]);

        $query = $builder->build();

        /** @var Collection<User> $collection */
        $collection = $this->entityManager
            ->getRDBRepositoryByClass(User::class)
            ->clone($query)
            ->find();

        $total = $this->entityManager
            ->getRDBRepository(User::ENTITY_TYPE)
            ->clone($query)
            ->count();

        $userService = $this->recordServiceContainer->get(User::ENTITY_TYPE);

        foreach ($collection as $e) {
            $userService->prepareEntityForOutput($e);
        }

        /** @var RecordCollection<User> */
        return new RecordCollection($collection, $total);
    }

    /**
     * @return array{
     *   idList: string[],
     *   nameMap: stdClass,
     * }
     */
    public function getEntityFollowers(Entity $entity, int $offset = 0, ?int $limit = null): array
    {
        if (!$limit) {
            $limit = 200;
        }

        $subQuery = $this->buildFollowerSubscriptionSubQuery($entity);

        $userList = $this->entityManager
            ->getRDBRepository(User::ENTITY_TYPE)
            ->select([Attribute::ID, 'name'])
            ->limit($offset, $limit)
            ->where([
                'id=s' => $subQuery,
                'isActive' => true,
            ])
            ->order(
                Order::createByPositionInList(Expr::column(Attribute::ID), [$this->user->getId()])
            )
            ->order('name')
            ->find();

        $data = [
            'idList' => [],
            'nameMap' => (object) [],
        ];

        foreach ($userList as $user) {
            $id = $user->getId();

            $data['idList'][] = $id;
            $data['nameMap']->$id = $user->get(Field::NAME);
        }

        return $data;
    }

    private function buildFollowerSubscriptionSubQuery(Entity $entity): Select
    {
        return $this->entityManager
            ->getQueryBuilder()
            ->select()
            ->from(StreamSubscription::ENTITY_TYPE)
            ->select('userId')
            ->where([
                'entityId' => $entity->getId(),
                'entityType' => $entity->getEntityType(),
            ])
            ->build();
    }

    /**
     * @param User[] $users
     * @return array<string, bool>
     */
    private function evaluateUsersCanFollowEntity(Entity $entity, array $users): array
    {
        /** @var array<string, bool> $result */
        $result = [];
        /** @var array<string, User> $internalUsers */
        $internalUsers = [];
        /** @var array<string, User> $portalUsers */
        $portalUsers = [];

        $systemUserId = $this->systemUser->getId();
        $isPortalSession = $this->applicationState?->isPortal() ?? false;
        $currentUserId = $this->user->hasId() ? $this->user->getId() : null;

        foreach ($users as $user) {
            if (!$user->hasId()) {
                continue;
            }

            $userId = $user->getId();

            if ($userId === '') {
                continue;
            }

            $result[$userId] = false;

            if ($userId === $systemUserId || !$user->isActive() || $user->isSystem()) {
                continue;
            }

            if ($user->isPortal()) {
                if ($isPortalSession && $currentUserId !== null && $userId === $currentUserId) {
                    $result[$userId] = $this->checkUserCanFollowWithAclManager($user, $entity, $this->aclManager);

                    continue;
                }

                $portalUsers[$userId] = $user;
            } else {
                $internalUsers[$userId] = $user;
            }
        }

        foreach ($internalUsers as $userId => $user) {
            $result[$userId] = $this->checkInternalUserCanFollowEntity($user, $entity);
        }

        if ($portalUsers !== []) {
            $portalAclManagerContainer = $this->resolvePortalAclManagerContainer();

            if ($portalAclManagerContainer !== null) {
                $activePortalsByUserId = $this->loadActivePortalsForUsers(array_keys($portalUsers));

                foreach ($portalUsers as $userId => $user) {
                    $result[$userId] = $this->checkPortalUserCanFollowEntity(
                        $user,
                        $entity,
                        $activePortalsByUserId[$userId] ?? [],
                        $portalAclManagerContainer,
                    );
                }
            } else {
                foreach ($portalUsers as $userId => $user) {
                    $result[$userId] = $this->checkInternalUserCanFollowEntity($user, $entity);
                }
            }
        }

        return $result;
    }

    private function resolvePortalAclManagerContainer(): ?PortalAclManagerContainer
    {
        if ($this->portalAclManagerContainer === null && $this->injectableFactory !== null) {
            $this->portalAclManagerContainer = $this->injectableFactory->create(PortalAclManagerContainer::class);
        }

        return $this->portalAclManagerContainer;
    }

    private function checkInternalUserCanFollowEntity(User $user, Entity $entity): bool
    {
        $aclManager = $this->getUserAclManager($user);

        if (!$aclManager) {
            return false;
        }

        return $this->checkUserCanFollowWithAclManager($user, $entity, $aclManager);
    }

    private function checkUserCanFollowWithAclManager(User $user, Entity $entity, AclManager $aclManager): bool
    {
        try {
            return
                $aclManager->checkEntityStream($user, $entity) &&
                $aclManager->checkEntityRead($user, $entity);
        } catch (AclNotImplemented) {
            return false;
        }
    }

    /**
     * @param Portal[] $activePortals
     */
    private function checkPortalUserCanFollowEntity(
        User $user,
        Entity $entity,
        array $activePortals,
        PortalAclManagerContainer $portalAclManagerContainer,
    ): bool {
        foreach ($activePortals as $portal) {
            if (!$portal->isActive()) {
                continue;
            }

            try {
                $aclManager = $portalAclManagerContainer->get($portal);
                $portalUser = clone $user;
                $portalUser->set('portalId', $portal->getId());

                if (
                    $aclManager->checkEntityStream($portalUser, $entity) &&
                    $aclManager->checkEntityRead($portalUser, $entity)
                ) {
                    return true;
                }
            } catch (AclNotImplemented | NotAvailable) {
                continue;
            }
        }

        return false;
    }

    /**
     * @param string[] $portalUserIdList
     * @return array<string, Portal[]>
     */
    private function loadActivePortalsForUsers(array $portalUserIdList): array
    {
        /** @var array<string, array<string, string>> $portalIdsByUserId */
        $portalIdsByUserId = [];
        /** @var array<string, string> $portalIdMap */
        $portalIdMap = [];

        foreach (array_chunk($portalUserIdList, self::CHUNK_SIZE) as $userIdChunk) {
            $linkQuery = $this->entityManager
                ->getQueryBuilder()
                ->select()
                ->from(Portal::ENTITY_TYPE)
                ->select('portalUser.userId', 'userId')
                ->select(Attribute::ID, 'portalId')
                ->join(
                    'PortalUser',
                    'portalUser',
                    [
                        'portalUser.portalId:' => Attribute::ID,
                        'portalUser.deleted' => false,
                    ]
                )
                ->where([
                    'portalUser.userId' => $userIdChunk,
                    'isActive' => true,
                ])
                ->build();

            $sth = $this->entityManager
                ->getQueryExecutor()
                ->execute($linkQuery);

            /** @var array<int, array<string, mixed>> $linkRows */
            $linkRows = $sth->fetchAll(PDO::FETCH_ASSOC);
            $sth->closeCursor();

            foreach ($linkRows as $row) {
                $userId = $row['userId'] ?? null;
                $portalId = $row['portalId'] ?? null;

                if (!is_string($userId) || $userId === '' || !is_string($portalId) || $portalId === '') {
                    continue;
                }

                $portalIdsByUserId[$userId][$portalId] = $portalId;
                $portalIdMap[$portalId] = $portalId;
            }
        }

        /** @var array<string, Portal> $activePortalsById */
        $activePortalsById = [];

        if ($portalIdMap !== []) {
            foreach (array_chunk(array_values($portalIdMap), self::CHUNK_SIZE) as $portalIdChunk) {
                $portalCollection = $this->entityManager
                    ->getRDBRepositoryByClass(Portal::class)
                    ->where([
                        Attribute::ID => $portalIdChunk,
                        'isActive' => true,
                    ])
                    ->find();

                foreach ($portalCollection as $portal) {
                    if ($portal->hasId() && $portal->isActive()) {
                        $activePortalsById[$portal->getId()] = $portal;
                    }
                }
            }
        }

        /** @var array<string, Portal[]> $activePortalsByUserId */
        $activePortalsByUserId = [];

        foreach ($portalIdsByUserId as $userId => $userPortalIdMap) {
            $portals = [];

            foreach ($userPortalIdMap as $portalId) {
                if (isset($activePortalsById[$portalId])) {
                    $portals[] = $activePortalsById[$portalId];
                }
            }

            $activePortalsByUserId[$userId] = $portals;
        }

        return $activePortalsByUserId;
    }

    /**
     * @param string[] $userIdList
     * @return array<string, User>
     */
    private function loadActiveUsersById(array $userIdList): array
    {
        $usersById = [];

        foreach (array_chunk($userIdList, self::CHUNK_SIZE) as $chunk) {
            $userList = $this->entityManager
                ->getRDBRepositoryByClass(User::class)
                ->where([
                    Attribute::ID => $chunk,
                    User::ATTR_IS_ACTIVE => true,
                ])
                ->find();

            foreach ($userList as $user) {
                $usersById[$user->getId()] = $user;
            }
        }

        return $usersById;
    }

    private function getUserAclManager(User $user): ?AclManager
    {
        try {
            return $this->userAclManagerProvider->get($user);
        } catch (NotAvailable) {
            return null;
        }
    }

    /**
     * @return Collection<User>
     */
    public function getSubscriberList(string $parentType, string $parentId, bool $isInternal = false): Collection
    {
        if (!$this->checkIsEnabled($parentType)) {
            /** @var Collection<User> */
            return $this->entityManager->getCollectionFactory()->create(User::ENTITY_TYPE);
        }

        $builder = $this->entityManager
            ->getQueryBuilder()
            ->select()
            ->from(StreamSubscription::ENTITY_TYPE)
            ->select('userId')
            ->where([
                'entityId' => $parentId,
                'entityType' => $parentType,
            ]);

        if ($isInternal) {
            $builder
                ->join(User::ENTITY_TYPE, 'user', ['user.id:' => 'userId'])
                ->where([
                    'user.type!=' => User::TYPE_PORTAL,
                ]);
        }

        $subQuery = $builder->build();

        /** @var Collection<User> */
        return $this->entityManager
            ->getRDBRepository(User::ENTITY_TYPE)
            ->where([
                'isActive' => true,
                'id=s' => $subQuery,
            ])
            ->select([Attribute::ID, 'type'])
            ->find();
    }

    private function getEmailAddressRepository(): EmailAddressRepository
    {
        /** @var EmailAddressRepository */
        return $this->entityManager->getRepository(EmailAddress::ENTITY_TYPE);
    }

    private function setSuperParent(Entity $entity, Note $note, bool $processTeamsUsers): void
    {
        $link = $this->objectMetadataProvider->getAccountLink($entity->getEntityType());

        if (!$link) {
            return;
        }

        $accountId = $entity->get($link . 'Id');

        if (!$accountId) {
            return;
        }

        $note->setSuperParent(LinkParent::create(Account::ENTITY_TYPE, $accountId));

        if ($processTeamsUsers) {
            // only if it has super parent
            $this->processNoteTeamsUsers($note, $entity);
        }
    }

    private function getNewNote(): Note
    {
        /** @var Note */
        return $this->entityManager->getNewEntity(Note::ENTITY_TYPE);
    }

    private function setAssignData(Entity $entity, Note $note): void
    {
        if (
            $entity instanceof CoreEntity &&
            $entity->getEntityType() !== Email::ENTITY_TYPE &&
            // Exclude for Email as the assignedUsers serves not for direct assignment.
            $this->assignmentHelper->hasAssignedUsersField($entity->getEntityType()) &&
            $entity->getLinkMultipleIdList(self::FIELD_ASSIGNED_USERS) !== []
        ) {
            $data = [];

            $newIds = $entity->getLinkMultipleIdList(self::FIELD_ASSIGNED_USERS);
            /** @var array<string, ?string> $newNames */
            $newNames = get_object_vars($entity->get(self::FIELD_ASSIGNED_USERS . 'Names') ?? (object) []);

            $this->prepareUserNameMap($newIds, $newNames);

            /** @var string[] $prevIds */
            $prevIds = $entity->getFetched(self::FIELD_ASSIGNED_USERS . 'Ids') ?? [];
            /** @var array<string, ?string> $prevNames */
            $prevNames = get_object_vars($entity->getFetched(self::FIELD_ASSIGNED_USERS . 'Names') ?? (object) []);

            $addedIds = array_values(array_diff($newIds, $prevIds));
            $removedIds = array_values(array_diff($prevIds, $newIds));
            $names = array_merge($prevNames, $newNames);

            $data[Note::DATA_ATTR_ADDED_ASSIGNED_USERS] = array_map(function ($id) use ($names) {
                return [
                    Attribute::ID => $id,
                    Field::NAME => $names[$id] ?? null,
                ];
            }, $addedIds);

            $data[Note::DATA_ATTR_REMOVED_ASSIGNED_USERS] = array_map(function ($id) use ($names) {
                return [
                    Attribute::ID => $id,
                    Field::NAME => $names[$id] ?? null,
                ];
            }, $removedIds);

            $note->setData($data);

            return;
        }

        if (
            $this->assignmentHelper->hasAssignedUserField($entity->getEntityType()) &&
            $entity->get(Field::ASSIGNED_USER . 'Id')
        ) {
            $this->loadAssignedUserName($entity);

            $note->setData([
                Note::DATA_ATTR_ASSIGNED_USER_ID => $entity->get(Field::ASSIGNED_USER . 'Id'),
                Note::DATA_ATTR_ASSIGNED_USER_NAME => $entity->get(Field::ASSIGNED_USER . 'Name'),
            ]);

            return;
        }


        $note->setData([Note::DATA_ATTR_ASSIGNED_USER_ID => null]);
    }

    /**
     * Whether the Stream is enabled for an entity type.
     */
    public function checkIsEnabled(string $entityType): bool
    {
        return (bool) $this->metadata->get("scopes.$entityType.stream");
    }

    /**
     * @since 9.0.0
     */
    public function updateStreamUpdatedAt(Entity $entity): void
    {
        if (!$entity->hasAttribute(Field::STREAM_UPDATED_AT)) {
            return;
        }

        $now = DateTime::createNow()->toString();

        $updateQuery = UpdateBuilder::create()
            ->in($entity->getEntityType())
            ->where([Attribute::ID => $entity->getId()])
            ->set([Field::STREAM_UPDATED_AT => $now])
            ->build();

        $this->entityManager->getQueryExecutor()->execute($updateQuery);

        $entity->set(Field::STREAM_UPDATED_AT, $now);
        $entity->setFetched(Field::STREAM_UPDATED_AT, $now);
    }

    private function toStoreEmailContent(string $entityType): bool
    {
        return in_array($entityType, $this->config->get('streamEmailWithContentEntityTypeList', []));
    }

    /**
     * @return array{string[], array<string, mixed>, array<string, mixed>}
     */
    private function getUpdates(Entity $entity): array
    {
        $auditedFields = $this->getAuditedFieldsData($entity);

        $updatedFieldList = [];
        $was = [];
        $became = [];

        foreach ($auditedFields as $field => $item) {
            $updated = false;

            foreach ($item['actualList'] as $attribute) {
                if ($entity->hasFetched($attribute) && $entity->isAttributeChanged($attribute)) {
                    $updated = true;

                    break;
                }
            }

            if (!$updated) {
                continue;
            }

            $updatedFieldList[] = $field;

            foreach ($item['actualList'] as $attribute) {
                $was[$attribute] = $entity->getFetched($attribute);
                $became[$attribute] = $entity->get($attribute);
            }

            foreach ($item['notActualList'] as $attribute) {
                $was[$attribute] = $entity->getFetched($attribute);
                $became[$attribute] = $entity->get($attribute);
            }

            if ($item['fieldType'] === FieldType::LINK_PARENT) {
                $wasParentType = $was[$field . 'Type'];
                $wasParentId = $was[$field . 'Id'];

                if (
                    $wasParentType &&
                    $wasParentId &&
                    $this->entityManager->hasRepository($wasParentType)
                ) {
                    $wasParent = $this->entityManager->getEntityById($wasParentType, $wasParentId);

                    if ($wasParent) {
                        $was[$field . 'Name'] = $wasParent->get(Field::NAME);
                    }
                }
            }
        }

        return [$updatedFieldList, $was, $became];
    }

    /**
     * @param Entity $entity
     * @return ?array<string, mixed>
     */
    private function getStatusUpdateDate(Entity $entity): ?array
    {
        $statusField = $this->getStatusField($entity->getEntityType());
        $statusData = null;

        if (
            $statusField &&
            $entity->isAttributeChanged($statusField) &&
            $entity->get($statusField)
        ) {
            $statusData = [
                'value' => $entity->get($statusField),
            ];
        }

        return $statusData;
    }

    /**
     * @param string[] $ids
     * @param array<string, ?string> $names
     */
    private function prepareUserNameMap(array $ids, array &$names): void
    {
        foreach ($ids as $id) {
            if (array_key_exists($id, $names) && $names[$id] !== null) {
                continue;
            }

            $user = $this->entityManager->getRDBRepositoryByClass(User::class)->getById($id);

            $names[$id] = $user?->getName() ?? null;
        }
    }
}
