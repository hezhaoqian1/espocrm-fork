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

namespace tests\unit\Espo\Modules\Crm\Tools\Meeting;

use Espo\Core\Acl;
use Espo\Core\Acl\Exceptions\NotImplemented;
use Espo\Core\Acl\Permission;
use Espo\Core\Acl\Table;
use Espo\Core\Api\Request;
use Espo\Core\Api\Response;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\Conflict;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Exceptions\NotFound;
use Espo\Core\HookManager;
use Espo\Core\Htmlizer\Htmlizer;
use Espo\Core\Htmlizer\HtmlizerFactory;
use Espo\Core\InjectableFactory;
use Espo\Core\Mail\EmailSender;
use Espo\Core\Mail\Exceptions\SendingError;
use Espo\Core\Mail\Sender as MailSender;
use Espo\Core\Mail\Sender\AttachmentContainer;
use Espo\Core\Name\Field;
use Espo\Core\ORM\Entity as CoreEntity;
use Espo\Core\ORM\EntityManager as CoreEntityManager;
use Espo\Core\ORM\Helper as OrmHelper;
use Espo\Core\ORM\Repository\Option\SaveOption;
use Espo\Core\Record\CreateParamsFetcher;
use Espo\Core\Record\DeleteParamsFetcher;
use Espo\Core\Record\FindParamsFetcher;
use Espo\Core\Record\ReadParamsFetcher;
use Espo\Core\Record\SearchParamsFetcher;
use Espo\Core\Record\ServiceContainer as RecordServiceContainer;
use Espo\Core\Record\UpdateParamsFetcher;
use Espo\Core\Utils\Config;
use Espo\Core\Utils\Config\ApplicationConfig;
use Espo\Core\Utils\DateTime as DateTimeUtil;
use Espo\Core\Utils\Language;
use Espo\Core\Utils\Log;
use Espo\Core\Utils\Metadata;
use Espo\Core\Utils\TemplateFileManager;
use Espo\Entities\Attachment;
use Espo\Entities\Email;
use Espo\Entities\Note;
use Espo\Entities\UniqueId;
use Espo\Entities\User;
use Espo\Modules\Crm\Business\Event\Invitations;
use Espo\Modules\Crm\Controllers\Call as CallController;
use Espo\Modules\Crm\Controllers\Meeting as MeetingController;
use Espo\Modules\Crm\Entities\Call;
use Espo\Modules\Crm\Entities\Contact;
use Espo\Modules\Crm\Entities\Lead;
use Espo\Modules\Crm\Entities\Meeting;
use Espo\Modules\Crm\Tools\Meeting\Invitation\Invitee;
use Espo\Modules\Crm\Tools\Meeting\Invitation\Sender;
use Espo\Modules\Crm\Tools\Meeting\Service;
use Espo\ORM\BaseEntity;
use Espo\ORM\CollectionFactory;
use Espo\ORM\Defs;
use Espo\ORM\Defs\EntityDefs;
use Espo\ORM\Defs\FieldDefs;
use Espo\ORM\Entity;
use Espo\ORM\EntityCollection;
use Espo\ORM\EntityManager;
use Espo\ORM\Exceptions\ValidationException;
use Espo\ORM\Name\Attribute;
use Espo\ORM\Repository\RDBRelation;
use Espo\ORM\Repository\RDBRelationSelectBuilder;
use Espo\ORM\Repository\RDBRepository;
use Espo\Tools\Email\SendService;
use LogicException;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use stdClass;

class MeetingServiceAndInvitationSecurityTest extends TestCase
{
    private const int MASS_SET_OVER_LIMIT = 201;

    /** @var User&MockObject */
    private User $user;
    /** @var EntityManager&MockObject */
    private EntityManager $entityManager;
    /** @var HookManager&MockObject */
    private HookManager $hookManager;
    /** @var Acl&MockObject */
    private Acl $acl;
    /** @var Metadata&MockObject */
    private Metadata $metadata;

    protected function setUp(): void
    {
        $this->user = $this->createMock(User::class);
        $this->user->method('getId')->willReturn('user-1');
        $this->setEntityType($this->user, User::ENTITY_TYPE);

        $this->entityManager = $this->createMock(EntityManager::class);
        $this->hookManager = $this->createMock(HookManager::class);
        $this->acl = $this->createMock(Acl::class);
        $this->metadata = $this->createMock(Metadata::class);
    }

    private function setEntityType(BaseEntity $entity, string $entityType): void
    {
        $prop = new ReflectionProperty(BaseEntity::class, 'entityType');
        $prop->setValue($entity, $entityType);
    }

    /**
     * @return Meeting&MockObject
     */
    private function createMeetingMock(string $id, string $status = Meeting::STATUS_PLANNED): Meeting
    {
        $meeting = $this->createMock(Meeting::class);
        $this->setEntityType($meeting, Meeting::ENTITY_TYPE);
        $meeting->method('getId')->willReturn($id);
        $meeting->method('getStatus')->willReturn($status);

        return $meeting;
    }

    private function createService(): Service
    {
        return new Service(
            $this->user,
            $this->entityManager,
            $this->hookManager,
            $this->acl,
            $this->metadata,
        );
    }

    /**
     * @param array<string, mixed> $values
     */
    private function createRealAttendee(string $entityType, array $values): BaseEntity
    {
        $defs = [
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'name' => ['type' => Entity::VARCHAR],
                'firstName' => ['type' => Entity::VARCHAR],
                'middleName' => ['type' => Entity::VARCHAR],
                'lastName' => ['type' => Entity::VARCHAR],
                'accountName' => ['type' => Entity::VARCHAR],
                'phoneNumber' => ['type' => Entity::VARCHAR],
                'userName' => ['type' => Entity::VARCHAR],
                'acceptanceStatus' => ['type' => Entity::VARCHAR, 'notStorable' => true],
                'emailAddress' => ['type' => Entity::VARCHAR],
                'assignedUserId' => ['type' => Entity::FOREIGN_ID],
                'createdById' => ['type' => Entity::FOREIGN_ID],
                'description' => ['type' => Entity::TEXT],
                'password' => ['type' => Entity::VARCHAR],
            ],
            'relations' => [],
        ];

        $entity = match ($entityType) {
            Lead::ENTITY_TYPE => new Lead(
                Lead::ENTITY_TYPE,
                $defs,
                $this->createMock(EntityManager::class),
                $this->createMock(OrmHelper::class),
            ),
            Contact::ENTITY_TYPE => new Contact(
                Contact::ENTITY_TYPE,
                $defs,
                $this->createMock(EntityManager::class),
                $this->createMock(OrmHelper::class),
            ),
            User::ENTITY_TYPE => new User(
                User::ENTITY_TYPE,
                $defs,
                $this->createMock(EntityManager::class),
                $this->createMock(OrmHelper::class),
            ),
            default => new BaseEntity($entityType, $defs),
        };

        $entity->set($values);
        $entity->setAsFetched();

        return $entity;
    }

    private function stubCollectionFactory(): void
    {
        $collectionFactory = $this->createMock(CollectionFactory::class);
        $collectionFactory->method('create')->willReturnCallback(
            static function (?string $entityType = null, array $data = []): EntityCollection {
                /** @var Entity[] $data */
                return new EntityCollection($data, $entityType);
            }
        );

        $this->entityManager->method('getCollectionFactory')->willReturn($collectionFactory);
    }

    /**
     * @param string[] $options
     */
    private function stubAcceptanceStatusDefs(string $entityType, array $options = ['None', 'Accepted', 'Tentative', 'Declined']): void
    {
        $fieldDefs = $this->createMock(FieldDefs::class);
        $fieldDefs->method('getParam')->with('options')->willReturn($options);

        $entityDefs = $this->createMock(EntityDefs::class);
        $entityDefs->method('getField')->with('acceptanceStatus')->willReturn($fieldDefs);
        $entityDefs->method('tryGetField')->with('acceptanceStatus')->willReturn($fieldDefs);

        $defs = $this->createMock(Defs::class);
        $defs->method('getEntity')->with($entityType)->willReturn($entityDefs);
        $defs->method('tryGetEntity')->with($entityType)->willReturn($entityDefs);

        $this->entityManager->method('getDefs')->willReturn($defs);
    }

    /**
     * @param InjectableFactory&MockObject $injectableFactory
     */
    private function createMeetingController(InjectableFactory $injectableFactory): MeetingController
    {
        return new MeetingController(
            $this->createMock(SearchParamsFetcher::class),
            $this->createMock(CreateParamsFetcher::class),
            $this->createMock(ReadParamsFetcher::class),
            $this->createMock(UpdateParamsFetcher::class),
            $this->createMock(DeleteParamsFetcher::class),
            $this->createMock(RecordServiceContainer::class),
            $this->createMock(FindParamsFetcher::class),
            $this->createMock(Config::class),
            $this->user,
            $this->acl,
            $injectableFactory,
        );
    }

    /**
     * @param InjectableFactory&MockObject $injectableFactory
     */
    private function createCallController(InjectableFactory $injectableFactory): CallController
    {
        return new CallController(
            $this->createMock(SearchParamsFetcher::class),
            $this->createMock(CreateParamsFetcher::class),
            $this->createMock(ReadParamsFetcher::class),
            $this->createMock(UpdateParamsFetcher::class),
            $this->createMock(DeleteParamsFetcher::class),
            $this->createMock(RecordServiceContainer::class),
            $this->createMock(FindParamsFetcher::class),
            $this->createMock(Config::class),
            $this->user,
            $this->acl,
            $injectableFactory,
        );
    }

    /**
     * @param array<string, mixed> $body
     * @return Request&MockObject
     */
    private function createRequestWithBody(array $body, ?string $routeId = null): Request
    {
        $request = $this->createMock(Request::class);
        $request->method('getParsedBody')->willReturn((object) $body);
        $request->method('getRouteParam')->with('id')->willReturn($routeId);

        return $request;
    }

    // =========================================================================
    // Defect 1: Meeting\Service::getAttendees
    // =========================================================================

    public function testGetAttendeesChecksFieldAclWithCorrectArgumentOrderAndForbiddenListsAndForeignScope(): void
    {
        $meeting = $this->createMeetingMock('m-1');

        $this->entityManager->method('getEntityById')
            ->with(Meeting::ENTITY_TYPE, 'm-1')
            ->willReturn($meeting);

        $this->stubCollectionFactory();

        // Scope READ: Meeting=true, User=true, Contact=true, Lead=false
        $this->acl->method('checkScope')->willReturnCallback(
            static fn (string $scope, ?string $action = null): bool => match ($scope) {
                Meeting::ENTITY_TYPE => $action === Table::ACTION_READ,
                User::ENTITY_TYPE => $action === Table::ACTION_READ,
                Contact::ENTITY_TYPE => $action === Table::ACTION_READ,
                Lead::ENTITY_TYPE => false,
                default => false,
            }
        );

        $this->acl->method('checkEntityRead')->willReturn(true);

        // Track every checkField call to assert (scope, field) argument order!
        $checkFieldCalls = [];
        $this->acl->method('checkField')->willReturnCallback(
            static function (string $scope, string $field, string $action = Table::ACTION_READ) use (&$checkFieldCalls): bool {
                $checkFieldCalls[] = [$scope, $field, $action];

                // If called with swapped args ('users', 'Meeting'), deny would NOT match 'Meeting'
                if ($scope === Meeting::ENTITY_TYPE && $field === Meeting::LINK_USERS) {
                    return false;
                }

                return true;
            }
        );

        // 'contacts' forbidden via getScopeForbiddenLinkList on Meeting
        $this->acl->method('getScopeForbiddenFieldList')->willReturn([]);
        $this->acl->method('getScopeForbiddenAttributeList')->willReturn([]);
        $this->acl->method('getScopeForbiddenLinkList')->willReturnCallback(
            static fn (string $scope): array => $scope === Meeting::ENTITY_TYPE ? [Meeting::LINK_CONTACTS] : []
        );

        $queriedLinks = [];
        $repo = $this->createMock(RDBRepository::class);
        $repo->method('getRelation')->willReturnCallback(
            function (Entity $e, string $link) use (&$queriedLinks): RDBRelation {
                $queriedLinks[] = $link;

                $builder = $this->createMock(RDBRelationSelectBuilder::class);
                $builder->method('select')->willReturnSelf();
                $builder->method('order')->willReturnSelf();
                $builder->method('find')->willReturn(new EntityCollection([]));

                $relation = $this->createMock(RDBRelation::class);
                $relation->method('select')->willReturn($builder);
                $relation->method('order')->willReturn($builder);

                return $relation;
            }
        );

        $this->entityManager->method('getRDBRepository')->with(Meeting::ENTITY_TYPE)->willReturn($repo);

        $result = $this->createService()->getAttendees(Meeting::ENTITY_TYPE, 'm-1');

        // None of the 3 links should have been queried:
        // - users denied via checkField('Meeting', 'users', 'read')
        // - contacts denied via getScopeForbiddenLinkList('Meeting')
        // - leads denied via checkScope('Lead', 'read')
        $this->assertSame([], $queriedLinks);
        $this->assertSame([], $result->getValueMapList());

        // Must NEVER call checkField with swapped args like ('users', 'Meeting')
        foreach ($checkFieldCalls as [$scope, $field]) {
            $this->assertNotSame(
                Meeting::ENTITY_TYPE,
                $field,
                "checkField() was called with swapped arguments: scope='$scope', field='$field'."
            );
        }
        $this->assertContains([Meeting::ENTITY_TYPE, Meeting::LINK_USERS, Table::ACTION_READ], $checkFieldCalls);
    }

    public function testGetAttendeesFetchesFullEntityWithoutPartialSelectAndStripsUnauthorizedAndExtraFields(): void
    {
        $meeting = $this->createMeetingMock('m-2');

        $this->entityManager->method('getEntityById')
            ->with(Meeting::ENTITY_TYPE, 'm-2')
            ->willReturn($meeting);

        $this->stubCollectionFactory();

        $this->acl->method('checkScope')->willReturn(true);
        $this->acl->method('checkField')->willReturn(true);
        $this->acl->method('getScopeForbiddenFieldList')->willReturn([]);
        $this->acl->method('getScopeForbiddenAttributeList')->willReturn([]);
        $this->acl->method('getScopeForbiddenLinkList')->willReturn([]);

        $allowedContact = $this->createRealAttendee(Contact::ENTITY_TYPE, [
            'id' => 'c-allowed',
            'name' => 'Alice Allowed',
            'acceptanceStatus' => 'Accepted',
            'emailAddress' => 'alice@example.com',
            'assignedUserId' => 'user-1',
            'description' => 'Private CRM note',
        ]);

        $deniedWithEmail = $this->createRealAttendee(Contact::ENTITY_TYPE, [
            'id' => 'c-denied-email',
            'name' => 'Bob Secret',
            'acceptanceStatus' => 'Tentative',
            'emailAddress' => 'bob@secret.example.com',
            'assignedUserId' => 'other-user',
            'description' => 'Top secret',
        ]);

        $deniedWithoutEmail = $this->createRealAttendee(Contact::ENTITY_TYPE, [
            'id' => 'c-denied-no-email',
            'name' => 'Carol Secret',
            'acceptanceStatus' => 'None',
            'emailAddress' => null,
            'assignedUserId' => 'other-user',
        ]);

        // Ownership ACL checks assignedUserId! If partial select dropped it, this check could not work.
        $this->acl->method('checkEntityRead')->willReturnCallback(
            static function (Entity $e) use ($meeting): bool {
                if ($e === $meeting) {
                    return true;
                }

                return $e->get('assignedUserId') === 'user-1';
            }
        );

        $selectWasCalled = false;

        $repo = $this->createMock(RDBRepository::class);
        $repo->method('getRelation')->willReturnCallback(
            function (Entity $e, string $link) use (
                &$selectWasCalled,
                $allowedContact,
                $deniedWithEmail,
                $deniedWithoutEmail,
            ): RDBRelation {
                $items = $link === Meeting::LINK_CONTACTS
                    ? [$allowedContact, $deniedWithEmail, $deniedWithoutEmail]
                    : [];

                $builder = $this->createMock(RDBRelationSelectBuilder::class);
                $builder->method('select')->willReturnCallback(
                    function () use (&$selectWasCalled, $builder): RDBRelationSelectBuilder {
                        $selectWasCalled = true;

                        return $builder;
                    }
                );
                $builder->method('order')->willReturnSelf();
                $builder->method('find')->willReturn(new EntityCollection($items));

                $relation = $this->createMock(RDBRelation::class);
                $relation->method('select')->willReturnCallback(
                    function () use (&$selectWasCalled, $builder): RDBRelationSelectBuilder {
                        $selectWasCalled = true;

                        return $builder;
                    }
                );
                $relation->method('order')->willReturn($builder);

                return $relation;
            }
        );

        $this->entityManager->method('getRDBRepository')->with(Meeting::ENTITY_TYPE)->willReturn($repo);

        $result = $this->createService()->getAttendees(Meeting::ENTITY_TYPE, 'm-2');
        $list = $result->getValueMapList();

        $this->assertFalse($selectWasCalled, 'getAttendees() must not use partial ->select() that drops ownership columns before ACL check.');
        $this->assertCount(1, $list, 'Unauthorized attendees must be excluded completely (no data or dummy@dummy.dummy leak).');
        $this->assertSame('c-allowed', $list[0]->id);
        $this->assertSame('Alice Allowed', $list[0]->name);
        $this->assertSame('Accepted', $list[0]->acceptanceStatus);
        $this->assertSame('alice@example.com', $list[0]->emailAddress);
        $this->assertSame(Contact::ENTITY_TYPE, $list[0]->_scope);
        // Non-attendee fields must not be exposed in output
        $this->assertObjectNotHasProperty('assignedUserId', $list[0]);
        $this->assertObjectNotHasProperty('description', $list[0]);
    }

    public function testGetAttendeesRespectsAttendeeNameAndEmailAddressFieldReadAclWithoutEmailExistenceOracle(): void
    {
        $meeting = $this->createMeetingMock('m-3');

        $this->entityManager->method('getEntityById')
            ->with(Meeting::ENTITY_TYPE, 'm-3')
            ->willReturn($meeting);

        $this->stubCollectionFactory();

        $this->acl->method('checkScope')->willReturn(true);
        $this->acl->method('checkEntityRead')->willReturn(true);
        $this->acl->method('getScopeForbiddenFieldList')->willReturn([]);
        $this->acl->method('getScopeForbiddenAttributeList')->willReturn([]);
        $this->acl->method('getScopeForbiddenLinkList')->willReturn([]);

        // Deny name and emailAddress READ on Contact
        $this->acl->method('checkField')->willReturnCallback(
            static function (string $scope, string $field): bool {
                if ($scope === Contact::ENTITY_TYPE && in_array($field, [Field::NAME, Field::EMAIL_ADDRESS], true)) {
                    return false;
                }

                return true;
            }
        );

        $contactWithEmail = $this->createRealAttendee(Contact::ENTITY_TYPE, [
            'id' => 'c-1',
            'name' => 'Secret Name 1',
            'acceptanceStatus' => 'Accepted',
            'emailAddress' => 'secret1@example.com',
        ]);

        $contactWithoutEmail = $this->createRealAttendee(Contact::ENTITY_TYPE, [
            'id' => 'c-2',
            'name' => 'Secret Name 2',
            'acceptanceStatus' => 'None',
            'emailAddress' => null,
        ]);

        $contactOrderBy = null;
        $repo = $this->createMock(RDBRepository::class);
        $repo->method('getRelation')->willReturnCallback(
            function (Entity $e, string $link) use ($contactWithEmail, $contactWithoutEmail, &$contactOrderBy): RDBRelation {
                $items = $link === Meeting::LINK_CONTACTS
                    ? [$contactWithEmail, $contactWithoutEmail]
                    : [];

                $builder = $this->createMock(RDBRelationSelectBuilder::class);
                $builder->method('select')->willReturnSelf();
                $builder->method('order')->willReturnCallback(
                    static function (mixed $orderBy) use ($link, &$contactOrderBy, $builder): RDBRelationSelectBuilder {
                        if ($link === Meeting::LINK_CONTACTS) {
                            $contactOrderBy = $orderBy;
                        }

                        return $builder;
                    }
                );
                $builder->method('find')->willReturn(new EntityCollection($items));

                $relation = $this->createMock(RDBRelation::class);
                $relation->method('select')->willReturn($builder);
                $relation->method('order')->willReturnCallback(
                    static function (mixed $orderBy) use ($link, &$contactOrderBy, $builder): RDBRelationSelectBuilder {
                        if ($link === Meeting::LINK_CONTACTS) {
                            $contactOrderBy = $orderBy;
                        }

                        return $builder;
                    }
                );

                return $relation;
            }
        );

        $this->entityManager->method('getRDBRepository')->with(Meeting::ENTITY_TYPE)->willReturn($repo);

        $list = $this->createService()->getAttendees(Meeting::ENTITY_TYPE, 'm-3')->getValueMapList();

        $this->assertCount(2, $list);
        $this->assertSame(Attribute::ID, $contactOrderBy, 'When name field READ ACL is denied, must not order by name.');

        foreach ($list as $item) {
            $this->assertObjectNotHasProperty(Field::NAME, $item, 'Attendee name must not be leaked when name READ ACL is denied.');
            $this->assertObjectNotHasProperty(Field::EMAIL_ADDRESS, $item, 'Attendee emailAddress must not be leaked or replaced with dummy@dummy.dummy when emailAddress READ ACL is denied.');
        }
    }

    public function testGetAttendeesEnforcesEntityTypeAndScopeReadBeforeDbLookup(): void
    {
        $this->entityManager->expects($this->never())->method('getEntityById');

        try {
            $this->createService()->getAttendees('Account', 'acc-1');
            $this->fail('Expected LogicException for unsupported entity type.');
        } catch (LogicException) {
            $this->addToAssertionCount(1);
        }

        $this->acl->method('checkScope')
            ->with(Meeting::ENTITY_TYPE, Table::ACTION_READ)
            ->willReturn(false);

        $this->expectException(Forbidden::class);
        $this->createService()->getAttendees(Meeting::ENTITY_TYPE, 'm-1');
    }

    public function testGetAttendeesNormalizesMissingRecordToForbiddenForRestrictedScope(): void
    {
        $this->acl->method('checkScope')
            ->with(Meeting::ENTITY_TYPE, Table::ACTION_READ)
            ->willReturn(true);
        $this->acl->method('checkAdmin')->willReturn(false);
        $this->acl->method('getLevel')
            ->with(Meeting::ENTITY_TYPE, Table::ACTION_READ)
            ->willReturn(Table::LEVEL_OWN);
        $this->entityManager->method('getEntityById')
            ->with(Meeting::ENTITY_TYPE, 'missing-id')
            ->willReturn(null);

        $this->expectException(Forbidden::class);
        $this->createService()->getAttendees(Meeting::ENTITY_TYPE, 'missing-id');
    }

    // =========================================================================
    // Defect 2: Meeting\Service::setAcceptance
    // =========================================================================

    public function testSetAcceptanceChecksScopeReadBeforeDbLookup(): void
    {
        $this->stubAcceptanceStatusDefs(Meeting::ENTITY_TYPE);

        $this->acl->method('checkScope')
            ->with(Meeting::ENTITY_TYPE, Table::ACTION_READ)
            ->willReturn(false);

        $this->entityManager->expects($this->never())->method('getEntityById');

        $this->expectException(Forbidden::class);
        $this->createService()->setAcceptance(Meeting::ENTITY_TYPE, 'm-1', Meeting::ATTENDEE_STATUS_ACCEPTED);
    }

    public function testSetAcceptanceDeniesWhenEntityReadAccessIsRevokedEvenIfUserIsLinked(): void
    {
        $this->stubAcceptanceStatusDefs(Meeting::ENTITY_TYPE);

        $this->acl->method('checkScope')
            ->with(Meeting::ENTITY_TYPE, Table::ACTION_READ)
            ->willReturn(true);

        $meeting = $this->createMock(CoreEntity::class);
        $this->setEntityType($meeting, Meeting::ENTITY_TYPE);
        $meeting->method('getId')->willReturn('m-revoked');
        $meeting->method('hasLinkMultipleId')->with(Meeting::LINK_USERS, 'user-1')->willReturn(true);

        $this->entityManager->method('getEntityById')
            ->with(Meeting::ENTITY_TYPE, 'm-revoked')
            ->willReturn($meeting);

        $this->acl->method('checkEntityRead')->with($meeting)->willReturn(false);

        // Must NOT update relation, create Stream note, or fire hook
        $this->entityManager->expects($this->never())->method('getRDBRepository');
        $this->entityManager->expects($this->never())->method('createEntity');
        $this->hookManager->expects($this->never())->method('process');

        $this->expectException(Forbidden::class);
        $this->createService()->setAcceptance(Meeting::ENTITY_TYPE, 'm-revoked', Meeting::ATTENDEE_STATUS_ACCEPTED);
    }

    public function testSetAcceptanceNormalizesMissingRecordToForbiddenForNonAdminClosingOracle(): void
    {
        $this->stubAcceptanceStatusDefs(Call::ENTITY_TYPE);

        $this->acl->method('checkScope')
            ->with(Call::ENTITY_TYPE, Table::ACTION_READ)
            ->willReturn(true);
        $this->acl->method('checkAdmin')->willReturn(false);

        $this->entityManager->method('getEntityById')
            ->with(Call::ENTITY_TYPE, 'non-existent-id')
            ->willReturn(null);

        $this->expectException(Forbidden::class);
        $this->createService()->setAcceptance(Call::ENTITY_TYPE, 'non-existent-id', Meeting::ATTENDEE_STATUS_ACCEPTED);
    }

    public function testSetAcceptanceThrowsNotFoundForAdminOnMissingRecord(): void
    {
        $this->stubAcceptanceStatusDefs(Call::ENTITY_TYPE);

        $this->acl->method('checkScope')
            ->with(Call::ENTITY_TYPE, Table::ACTION_READ)
            ->willReturn(true);
        $this->acl->method('checkAdmin')->willReturn(true);

        $this->entityManager->method('getEntityById')
            ->with(Call::ENTITY_TYPE, 'non-existent-id')
            ->willReturn(null);

        $this->expectException(NotFound::class);
        $this->createService()->setAcceptance(Call::ENTITY_TYPE, 'non-existent-id', Meeting::ATTENDEE_STATUS_ACCEPTED);
    }

    public function testSetAcceptanceSucceedsForAuthorizedLinkedAttendee(): void
    {
        $this->stubAcceptanceStatusDefs(Meeting::ENTITY_TYPE);

        $this->acl->method('checkScope')
            ->with(Meeting::ENTITY_TYPE, Table::ACTION_READ)
            ->willReturn(true);

        $meeting = $this->createMock(CoreEntity::class);
        $this->setEntityType($meeting, Meeting::ENTITY_TYPE);
        $meeting->method('getId')->willReturn('m-ok');
        $meeting->method('hasLinkMultipleId')->with(Meeting::LINK_USERS, 'user-1')->willReturn(true);
        $meeting->method('get')->willReturnMap([
            [Field::NAME, 'Weekly Sync'],
            [Meeting::FIELD_DATE_START, '2026-06-01 10:00:00'],
        ]);

        $this->entityManager->method('getEntityById')
            ->with(Meeting::ENTITY_TYPE, 'm-ok')
            ->willReturn($meeting);
        $this->acl->method('checkEntityRead')->with($meeting)->willReturn(true);

        $relation = $this->createMock(RDBRelation::class);
        $relation->method('getColumn')->with($this->user, 'status')->willReturn(Meeting::ATTENDEE_STATUS_NONE);
        $relation->expects($this->once())
            ->method('updateColumnsById')
            ->with('user-1', ['status' => Meeting::ATTENDEE_STATUS_ACCEPTED]);

        $repo = $this->createMock(RDBRepository::class);
        $repo->method('getRelation')->with($meeting, Meeting::LINK_USERS)->willReturn($relation);
        $this->entityManager->method('getRDBRepository')->with(Meeting::ENTITY_TYPE)->willReturn($repo);

        $this->metadata->method('get')->willReturnCallback(
            static fn (array $path): mixed => match ($path) {
                ['scopes', Meeting::ENTITY_TYPE, 'stream'] => true,
                ['entityDefs', Meeting::ENTITY_TYPE, 'fields', 'acceptanceStatus', 'style', Meeting::ATTENDEE_STATUS_ACCEPTED] => 'success',
                default => null,
            }
        );

        $this->entityManager->expects($this->once())
            ->method('createEntity')
            ->with(Note::ENTITY_TYPE, $this->anything(), [SaveOption::CREATED_BY_ID => 'user-1']);

        $this->hookManager->expects($this->once())
            ->method('process')
            ->with(Meeting::ENTITY_TYPE, 'afterConfirmation', $meeting, [], $this->isType('array'));

        $this->createService()->setAcceptance(Meeting::ENTITY_TYPE, 'm-ok', Meeting::ATTENDEE_STATUS_ACCEPTED);
    }

    // =========================================================================
    // Defect 3: massSetHeld / massSetNotHeld & Controllers/{Meeting,Call}
    // =========================================================================

    public function testMassSetHeldAndNotHeldEnforceMassUpdatePermission(): void
    {
        $this->acl->method('getPermissionLevel')
            ->with(Permission::MASS_UPDATE)
            ->willReturn(Table::LEVEL_NO);
        $this->acl->method('checkScope')->willReturn(true);
        $this->acl->method('checkField')->willReturn(true);

        $this->entityManager->expects($this->never())->method('getEntityById');
        $this->entityManager->expects($this->never())->method('saveEntity');

        foreach (['massSetHeld', 'massSetNotHeld'] as $method) {
            try {
                $this->createService()->$method(Meeting::ENTITY_TYPE, ['m-1']);
                $this->fail("Expected Forbidden when MASS_UPDATE permission is 'no' in $method().");
            } catch (Forbidden) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testMassSetEnforcesStatusForbiddenEditFieldList(): void
    {
        $this->acl->method('getPermissionLevel')
            ->with(Permission::MASS_UPDATE)
            ->willReturn(Table::LEVEL_YES);
        $this->acl->method('checkScope')
            ->with(Call::ENTITY_TYPE, Table::ACTION_EDIT)
            ->willReturn(true);
        $this->acl->method('checkField')
            ->with(Call::ENTITY_TYPE, Meeting::FIELD_STATUS, Table::ACTION_EDIT)
            ->willReturn(true);
        $this->acl->method('getScopeForbiddenFieldList')
            ->with(Call::ENTITY_TYPE, Table::ACTION_EDIT)
            ->willReturn([Meeting::FIELD_STATUS]);

        $this->entityManager->expects($this->never())->method('getEntityById');

        foreach (['massSetHeld', 'massSetNotHeld'] as $method) {
            try {
                $this->createService()->$method(Call::ENTITY_TYPE, ['c-1']);
                $this->fail("Expected Forbidden when status is in forbidden edit field list in $method().");
            } catch (Forbidden) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testMassSetRejectsInvalidAndOversizedIdsWithBadRequestInServiceAndControllers(): void
    {
        $this->acl->method('getPermissionLevel')
            ->with(Permission::MASS_UPDATE)
            ->willReturn(Table::LEVEL_YES);
        $this->acl->method('checkScope')->willReturn(true);
        $this->acl->method('checkField')->willReturn(true);
        $this->acl->method('getScopeForbiddenFieldList')->willReturn([]);
        $this->acl->method('getScopeForbiddenAttributeList')->willReturn([]);

        $this->entityManager->expects($this->never())->method('getEntityById');

        $invalidBatches = [
            [123],
            [['nested']],
            [null],
            [''],
            ['   '],
            ['assoc' => 'id-1'],
            array_map(static fn (int $i): string => 'id-' . $i, range(1, self::MASS_SET_OVER_LIMIT)),
        ];

        $service = $this->createService();

        foreach ($invalidBatches as $batch) {
            try {
                $service->massSetHeld(Meeting::ENTITY_TYPE, $batch);
                $this->fail('Expected BadRequest for invalid ids in Service::massSetHeld().');
            } catch (BadRequest) {
                $this->addToAssertionCount(1);
            }

            try {
                $service->massSetNotHeld(Call::ENTITY_TYPE, $batch);
                $this->fail('Expected BadRequest for invalid ids in Service::massSetNotHeld().');
            } catch (BadRequest) {
                $this->addToAssertionCount(1);
            }
        }

        // Also test both controllers reject invalid ids BEFORE calling Service
        $injectableFactory = $this->createMock(InjectableFactory::class);
        $injectableFactory->expects($this->never())->method('create');

        $meetingController = $this->createMeetingController($injectableFactory);
        $callController = $this->createCallController($injectableFactory);

        foreach ($invalidBatches as $batch) {
            $request = $this->createRequestWithBody(['ids' => $batch]);

            foreach ([$meetingController, $callController] as $controller) {
                try {
                    $controller->postActionMassSetHeld($request);
                    $this->fail('Expected BadRequest in postActionMassSetHeld().');
                } catch (BadRequest) {
                    $this->addToAssertionCount(1);
                }

                try {
                    $controller->postActionMassSetNotHeld($request);
                    $this->fail('Expected BadRequest in postActionMassSetNotHeld().');
                } catch (BadRequest) {
                    $this->addToAssertionCount(1);
                }
            }
        }
    }

    public function testMassSetCatchesPerRecordValidationConflictForbiddenAndPassesMassUpdateSaveOptions(): void
    {
        $this->acl->method('getPermissionLevel')
            ->with(Permission::MASS_UPDATE)
            ->willReturn(Table::LEVEL_YES);
        $this->acl->method('checkScope')->willReturn(true);
        $this->acl->method('checkField')->willReturn(true);
        $this->acl->method('getScopeForbiddenFieldList')->willReturn([]);
        $this->acl->method('getScopeForbiddenAttributeList')->willReturn([]);
        $this->acl->method('checkEntityEdit')->willReturn(true);

        $lockedEntity = $this->createMock(Meeting::class);
        $lockedEntity->method('getId')->willReturn('m-locked');
        $conflictEntity = $this->createMock(Meeting::class);
        $conflictEntity->method('getId')->willReturn('m-conflict');
        $forbiddenEntity = $this->createMock(Meeting::class);
        $forbiddenEntity->method('getId')->willReturn('m-forbidden');
        $okEntity = $this->createMock(Meeting::class);
        $okEntity->method('getId')->willReturn('m-ok');

        $entityMap = [
            'm-locked' => $lockedEntity,
            'm-conflict' => $conflictEntity,
            'm-forbidden' => $forbiddenEntity,
            'm-ok' => $okEntity,
        ];

        $this->entityManager->method('getEntityById')->willReturnCallback(
            static fn (string $type, string $id): ?Entity => $entityMap[$id] ?? null
        );

        $savedOkOptions = null;
        $savedIds = [];

        $this->entityManager->method('saveEntity')->willReturnCallback(
            static function (Entity $entity, array $options = []) use (&$savedOkOptions, &$savedIds): Entity {
                $id = $entity->getId();

                if ($id === 'm-locked') {
                    throw new ValidationException('Record is locked.');
                }

                if ($id === 'm-conflict') {
                    throw new Conflict('Record conflict.');
                }

                if ($id === 'm-forbidden') {
                    throw new Forbidden('Hook denied.');
                }

                $savedIds[] = $id;
                $savedOkOptions = $options;

                return $entity;
            }
        );

        $okEntity->expects($this->exactly(2))
            ->method('set')
            ->willReturnCallback(
                function (string $attr, mixed $value) use ($okEntity): Meeting {
                    $this->assertSame(Meeting::FIELD_STATUS, $attr);
                    $this->assertContains($value, [Meeting::STATUS_HELD, Meeting::STATUS_NOT_HELD]);

                    return $okEntity;
                }
            );

        $service = $this->createService();
        $service->massSetHeld(Meeting::ENTITY_TYPE, ['m-locked', 'm-conflict', 'm-forbidden', 'm-ok', 'm-ok']);
        $service->massSetNotHeld(Meeting::ENTITY_TYPE, ['m-locked', 'm-ok']);

        $this->assertSame(['m-ok', 'm-ok'], $savedIds);
        $this->assertSame(
            [
                SaveOption::MASS_UPDATE => true,
                SaveOption::MODIFIED_BY_ID => 'user-1',
            ],
            $savedOkOptions
        );
    }

    public function testControllersRejectNonStringInputsWithBadRequestInsteadOfTypeError(): void
    {
        $injectableFactory = $this->createMock(InjectableFactory::class);
        $injectableFactory->expects($this->never())->method('create');

        $meetingController = $this->createMeetingController($injectableFactory);
        $callController = $this->createCallController($injectableFactory);
        $response = $this->createMock(Response::class);

        foreach ([$meetingController, $callController] as $controller) {
            // Non-string id / status in setAcceptanceStatus
            try {
                $controller->postActionSetAcceptanceStatus(
                    $this->createRequestWithBody(['id' => ['bad'], 'status' => 'Accepted'])
                );
                $this->fail('Expected BadRequest for non-string id in postActionSetAcceptanceStatus().');
            } catch (BadRequest) {
                $this->addToAssertionCount(1);
            }

            try {
                $controller->postActionSetAcceptanceStatus(
                    $this->createRequestWithBody(['id' => 'm-1', 'status' => 123])
                );
                $this->fail('Expected BadRequest for non-string status in postActionSetAcceptanceStatus().');
            } catch (BadRequest) {
                $this->addToAssertionCount(1);
            }

            // Non-string id in sendInvitations / sendCancellation
            try {
                $controller->postActionSendInvitations($this->createRequestWithBody(['id' => ['bad']]));
                $this->fail('Expected BadRequest for non-string id in postActionSendInvitations().');
            } catch (BadRequest) {
                $this->addToAssertionCount(1);
            }

            try {
                $controller->postActionSendCancellation($this->createRequestWithBody(['id' => 999]));
                $this->fail('Expected BadRequest for non-string id in postActionSendCancellation().');
            } catch (BadRequest) {
                $this->addToAssertionCount(1);
            }

            // Blank route id in getActionAttendees
            try {
                $controller->getActionAttendees($this->createRequestWithBody([], '   '), $response);
                $this->fail('Expected BadRequest for blank route id in getActionAttendees().');
            } catch (BadRequest) {
                $this->addToAssertionCount(1);
            }

            // Associative targets and blank target entityType/id
            try {
                $controller->postActionSendInvitations($this->createRequestWithBody([
                    'id' => 'm-1',
                    'targets' => ['k' => (object) ['entityType' => Contact::ENTITY_TYPE, 'id' => 'c-1']],
                ]));
                $this->fail('Expected BadRequest for associative targets.');
            } catch (BadRequest) {
                $this->addToAssertionCount(1);
            }

            try {
                $controller->postActionSendCancellation($this->createRequestWithBody([
                    'id' => 'm-1',
                    'targets' => [(object) ['entityType' => '   ', 'id' => 'c-1']],
                ]));
                $this->fail('Expected BadRequest for blank target entityType.');
            } catch (BadRequest) {
                $this->addToAssertionCount(1);
            }
        }
    }

    // =========================================================================
    // Defect 4: Invitation\Sender
    // =========================================================================

    /**
     * @param Contact[] $contacts
     * @param Lead[] $leads
     * @param User[] $users
     * @param list<string> $events
     * @return array{Sender, Invitations&MockObject}
     */
    private function createSenderFixture(
        Meeting $meeting,
        array $users,
        array $contacts,
        array $leads,
        array &$events,
        bool $passAcl = true,
        bool $isSystemUser = false,
        ?callable $onSendInvitation = null,
        ?callable $onSendCancellation = null,
    ): array {
        $sendService = $this->createMock(SendService::class);
        $sendService->method('getUserSmtpParams')->willReturn(null);

        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('user-1');
        $user->method('isSystem')->willReturn($isSystemUser);

        $invitations = $this->createMock(Invitations::class);
        $invitations->method('sendInvitation')->willReturnCallback(
            function (Entity $entity, Entity $attendee, string $link, ?string $emailAddress) use (&$events, $onSendInvitation): void {
                $events[] = 'sendInvitation:' . $attendee->getId() . ':' . $emailAddress;

                if ($onSendInvitation !== null) {
                    $onSendInvitation($entity, $attendee, $link, $emailAddress);
                }
            }
        );
        $invitations->method('sendCancellation')->willReturnCallback(
            function (Entity $entity, Entity $attendee, string $link, ?string $emailAddress) use (&$events, $onSendCancellation): void {
                $events[] = 'sendCancellation:' . $attendee->getId() . ':' . $emailAddress;

                if ($onSendCancellation !== null) {
                    $onSendCancellation($entity, $attendee, $link, $emailAddress);
                }
            }
        );

        $injectableFactory = $this->createMock(InjectableFactory::class);
        $injectableFactory->method('createWithBinding')
            ->with(Invitations::class, $this->anything())
            ->willReturn($invitations);

        $config = $this->createMock(Config::class);
        $config->method('get')->willReturn(false);

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')->willReturnCallback(
            static fn (string $key): mixed => match ($key) {
                'scopes.Meeting.completedStatusList' => [Meeting::STATUS_HELD],
                'scopes.Meeting.canceledStatusList' => [Meeting::STATUS_NOT_HELD],
                default => null,
            }
        );

        $log = $this->createMock(Log::class);

        $relationData = [
            Meeting::LINK_USERS => $users,
            Meeting::LINK_CONTACTS => $contacts,
            Meeting::LINK_LEADS => $leads,
        ];

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getRelation')->willReturnCallback(
            function (Entity $e, string $link) use ($relationData, &$events): RDBRelation {
                $items = $relationData[$link] ?? [];

                $builder = $this->createMock(RDBRelationSelectBuilder::class);
                $builder->method('where')->willReturnSelf();
                $builder->method('find')->willReturn(new EntityCollection($items));

                $relation = $this->createMock(RDBRelation::class);
                $relation->method('where')->willReturn($builder);
                $relation->method('find')->willReturn(new EntityCollection($items));
                $relation->method('updateColumns')->willReturnCallback(
                    static function (Entity $target, array $columns) use (&$events): void {
                        $events[] = 'updateColumns:' . $target->getId() . ':' . ($columns['status'] ?? '');
                    }
                );

                return $relation;
            }
        );

        if ($passAcl) {
            $sender = new Sender(
                $sendService,
                $user,
                $injectableFactory,
                $entityManager,
                $config,
                $metadata,
                $log,
                $this->acl,
            );
        } else {
            $sender = new Sender(
                $sendService,
                $user,
                $injectableFactory,
                $entityManager,
                $config,
                $metadata,
                $log,
            );
        }

        return [$sender, $invitations];
    }

    /**
     * @return Contact&MockObject
     */
    private function createContactMock(string $id, ?string $emailAddress): Contact
    {
        $contact = $this->createMock(Contact::class);
        $this->setEntityType($contact, Contact::ENTITY_TYPE);
        $contact->method('getId')->willReturn($id);
        $contact->method('getEmailAddress')->willReturn($emailAddress);

        return $contact;
    }

    /**
     * @return Lead&MockObject
     */
    private function createLeadMock(string $id, ?string $emailAddress): Lead
    {
        $lead = $this->createMock(Lead::class);
        $this->setEntityType($lead, Lead::ENTITY_TYPE);
        $lead->method('getId')->willReturn($id);
        $lead->method('getEmailAddress')->willReturn($emailAddress);

        return $lead;
    }

    public function testSenderDoesNotResetAttendeeStatusBeforeSendOrOnSmtpError(): void
    {
        $meeting = $this->createMeetingMock('m-1');

        $cFail = $this->createContactMock('c-fail', 'fail@example.com');
        $cOk = $this->createContactMock('c-ok', 'ok@example.com');

        $this->acl->method('checkEntityEdit')->willReturn(true);
        $this->acl->method('checkScope')->willReturn(true);
        $this->acl->method('checkField')->willReturn(true);
        $this->acl->method('checkEntityRead')->willReturn(true);
        $this->acl->method('getScopeForbiddenFieldList')->willReturn([]);
        $this->acl->method('getScopeForbiddenAttributeList')->willReturn([]);
        $this->acl->method('getScopeForbiddenLinkList')->willReturn([]);

        $events = [];
        [$sender] = $this->createSenderFixture(
            meeting: $meeting,
            users: [],
            contacts: [$cFail, $cOk],
            leads: [],
            events: $events,
            passAcl: true,
            onSendInvitation: static function (Entity $e, Entity $attendee): void {
                if ($attendee->getId() === 'c-fail') {
                    throw new SendingError('SMTP connection refused');
                }
            },
        );

        $sent = $sender->sendInvitation($meeting, [
            new Invitee(Contact::ENTITY_TYPE, 'c-fail'),
            new Invitee(Contact::ENTITY_TYPE, 'c-ok'),
        ]);

        $this->assertSame([$cOk], $sent);
        $this->assertSame(
            [
                'sendInvitation:c-fail:fail@example.com',
                'sendInvitation:c-ok:ok@example.com',
                'updateColumns:c-ok:None',
            ],
            $events,
            'Status must NOT be reset before send succeeds, and failed recipients must keep their prior status.'
        );
    }

    public function testSenderDoesNotResetStatusForDuplicateOrEmptyEmailAndHandlesEmptyTargets(): void
    {
        $meeting = $this->createMeetingMock('m-2');

        $cFirst = $this->createContactMock('c-first', 'dup@example.com');
        $lDuplicate = $this->createLeadMock('l-dup', 'DUP@example.com');
        $cWhitespace = $this->createContactMock('c-blank', '   ');

        $this->acl->method('checkEntityEdit')->willReturn(true);
        $this->acl->method('checkScope')->willReturn(true);
        $this->acl->method('checkField')->willReturn(true);
        $this->acl->method('checkEntityRead')->willReturn(true);
        $this->acl->method('getScopeForbiddenFieldList')->willReturn([]);
        $this->acl->method('getScopeForbiddenAttributeList')->willReturn([]);
        $this->acl->method('getScopeForbiddenLinkList')->willReturn([]);

        $events = [];
        [$sender] = $this->createSenderFixture(
            meeting: $meeting,
            users: [],
            contacts: [$cFirst, $cWhitespace],
            leads: [$lDuplicate],
            events: $events,
            passAcl: true,
        );

        // Empty targets array must send to NO ONE!
        $emptyResult = $sender->sendInvitation($meeting, []);
        $this->assertSame([], $emptyResult);
        $this->assertSame([], $events, 'Passing empty targets=[] must not send invitations to all attendees.');

        // Duplicate email recipient & whitespace email recipient must not have status reset
        $sent = $sender->sendInvitation($meeting);
        $this->assertSame([$cFirst], $sent);
        $this->assertSame(
            [
                'sendInvitation:c-first:dup@example.com',
                'updateColumns:c-first:None',
            ],
            $events
        );
    }

    public function testSenderEnforcesAttendeeLinkScopeEntityAndEmailAddressReadAcl(): void
    {
        $meeting = $this->createMeetingMock('m-acl');

        $uSecret = $this->createMock(User::class);
        $this->setEntityType($uSecret, User::ENTITY_TYPE);
        $uSecret->method('getId')->willReturn('u-secret');
        $uSecret->method('getEmailAddress')->willReturn('u-secret@example.com');

        $cAllowed = $this->createContactMock('c-allowed', 'allowed@example.com');
        $cDenied = $this->createContactMock('c-denied', 'denied@example.com');
        $lDenied = $this->createLeadMock('l-denied', 'lead@example.com');

        $this->acl->method('checkEntityEdit')->with($meeting)->willReturn(true);
        $this->acl->method('getScopeForbiddenFieldList')->willReturn([]);
        $this->acl->method('getScopeForbiddenAttributeList')->willReturn([]);
        $this->acl->method('getScopeForbiddenLinkList')->willReturn([]);

        // Deny Meeting.users field READ, deny Lead scope READ, allow Contact scope & Contact.emailAddress
        $this->acl->method('checkScope')->willReturnCallback(
            static fn (string $scope, ?string $action = null): bool => match ($scope) {
                User::ENTITY_TYPE => true,
                Contact::ENTITY_TYPE => $action === Table::ACTION_READ,
                Lead::ENTITY_TYPE => false,
                default => false,
            }
        );

        $this->acl->method('checkField')->willReturnCallback(
            static function (string $scope, string $field): bool {
                if ($scope === Meeting::ENTITY_TYPE && $field === Meeting::LINK_USERS) {
                    return false;
                }

                return true;
            }
        );

        // Allow only c-allowed entity read
        $this->acl->method('checkEntityRead')->willReturnCallback(
            static fn (Entity $e): bool => $e->getId() === 'c-allowed'
        );

        $events = [];
        [$sender] = $this->createSenderFixture(
            meeting: $meeting,
            users: [$uSecret],
            contacts: [$cAllowed, $cDenied],
            leads: [$lDenied],
            events: $events,
            passAcl: true,
        );

        $sent = $sender->sendInvitation($meeting);

        $this->assertSame([$cAllowed], $sent);
        $this->assertSame(
            [
                'sendInvitation:c-allowed:allowed@example.com',
                'updateColumns:c-allowed:None',
            ],
            $events
        );
    }

    public function testSenderBlocksSendingWhenAttendeeEmailAddressFieldReadAclDenied(): void
    {
        $meeting = $this->createMeetingMock('m-email-acl');

        $cHiddenEmail = $this->createContactMock('c-hidden-email', 'secret@example.com');

        $this->acl->method('checkEntityEdit')->with($meeting)->willReturn(true);
        $this->acl->method('checkScope')->willReturn(true);
        $this->acl->method('checkEntityRead')->willReturn(true);
        $this->acl->method('getScopeForbiddenFieldList')->willReturn([]);
        $this->acl->method('getScopeForbiddenAttributeList')->willReturn([]);
        $this->acl->method('getScopeForbiddenLinkList')->willReturn([]);
        $this->acl->method('checkField')->willReturnCallback(
            static fn (string $scope, string $field): bool => !($scope === Contact::ENTITY_TYPE && $field === Field::EMAIL_ADDRESS)
        );

        $events = [];
        [$sender] = $this->createSenderFixture(
            meeting: $meeting,
            users: [],
            contacts: [$cHiddenEmail],
            leads: [],
            events: $events,
            passAcl: true,
        );

        $sent = $sender->sendInvitation($meeting);

        $this->assertSame([], $sent);
        $this->assertSame([], $events);
    }

    public function testSenderEnforcesEntityEditAclWhenAclProvided(): void
    {
        $meeting = $this->createMeetingMock('m-no-edit');
        $c1 = $this->createContactMock('c-1', 'c1@example.com');

        $this->acl->method('checkEntityEdit')->with($meeting)->willReturn(false);

        $events = [];
        [$sender] = $this->createSenderFixture(
            meeting: $meeting,
            users: [],
            contacts: [$c1],
            leads: [],
            events: $events,
            passAcl: true,
        );

        $this->expectException(Forbidden::class);
        $sender->sendInvitation($meeting);
    }

    public function testSenderPreservesSevenArgConstructorBcAndAllowsSystemUserCalls(): void
    {
        $meeting = $this->createMeetingMock('m-sys');

        $c1 = $this->createContactMock('c-1', 'c1@example.com');

        // 1. 7-arg BC constructor (no Acl passed) still sends and updates status AFTER send
        $eventsBc = [];
        [$senderBc] = $this->createSenderFixture(
            meeting: $meeting,
            users: [],
            contacts: [$c1],
            leads: [],
            events: $eventsBc,
            passAcl: false,
        );

        $this->assertSame([$c1], $senderBc->sendInvitation($meeting));
        $this->assertSame(
            [
                'sendInvitation:c-1:c1@example.com',
                'updateColumns:c-1:None',
            ],
            $eventsBc
        );

        // 2. System user with Acl passed keeps working even when user ACL denies
        $this->acl->expects($this->never())->method('checkEntityRead');
        $this->acl->expects($this->never())->method('checkEntityEdit');

        $eventsSys = [];
        [$senderSys] = $this->createSenderFixture(
            meeting: $meeting,
            users: [],
            contacts: [$c1],
            leads: [],
            events: $eventsSys,
            passAcl: true,
            isSystemUser: true,
        );

        $this->assertSame([$c1], $senderSys->sendInvitation($meeting));
        $this->assertSame(
            [
                'sendInvitation:c-1:c1@example.com',
                'updateColumns:c-1:None',
            ],
            $eventsSys
        );
    }

    public function testSenderCancellationDoesNotResetStatusOnSmtpErrorAndEnforcesForbiddenLinks(): void
    {
        $meeting = $this->createMeetingMock('m-cancel', Meeting::STATUS_NOT_HELD);
        $cFail = $this->createContactMock('c-fail', 'fail@example.com');
        $cOk = $this->createContactMock('c-ok', 'ok@example.com');
        $lForbidden = $this->createLeadMock('l-forb', 'lead@example.com');

        $this->acl->method('checkEntityEdit')->with($meeting)->willReturn(true);
        $this->acl->method('checkScope')->willReturn(true);
        $this->acl->method('checkField')->willReturn(true);
        $this->acl->method('checkEntityRead')->willReturn(true);
        $this->acl->method('getScopeForbiddenFieldList')->willReturn([]);
        $this->acl->method('getScopeForbiddenAttributeList')->willReturn([]);
        $this->acl->method('getScopeForbiddenLinkList')->willReturnCallback(
            static fn (string $scope): array => $scope === Meeting::ENTITY_TYPE ? [Meeting::LINK_LEADS] : []
        );

        $events = [];
        [$sender] = $this->createSenderFixture(
            meeting: $meeting,
            users: [],
            contacts: [$cFail, $cOk],
            leads: [$lForbidden],
            events: $events,
            passAcl: true,
            onSendCancellation: static function (Entity $e, Entity $attendee): void {
                if ($attendee->getId() === 'c-fail') {
                    throw new SendingError('SMTP rejected');
                }
            },
        );

        $sent = $sender->sendCancellation($meeting);

        $this->assertSame([$cOk], $sent);
        $this->assertSame(
            [
                'sendCancellation:c-fail:fail@example.com',
                'sendCancellation:c-ok:ok@example.com',
                'updateColumns:c-ok:None',
            ],
            $events
        );
    }

    public function testSetAcceptanceValidatesStatusBeforeDbLookup(): void
    {
        $this->stubAcceptanceStatusDefs(Meeting::ENTITY_TYPE);

        $this->acl->method('checkScope')
            ->with(Meeting::ENTITY_TYPE, Table::ACTION_READ)
            ->willReturn(true);

        $this->entityManager->expects($this->never())->method('getEntityById');

        foreach ([Meeting::ATTENDEE_STATUS_NONE, 'InvalidStatus'] as $badStatus) {
            try {
                $this->createService()->setAcceptance(Meeting::ENTITY_TYPE, 'm-1', $badStatus);
                $this->fail("Expected BadRequest for disallowed status '$badStatus'.");
            } catch (BadRequest) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testGetAttendeesBlocksLeadFallbackNameLeakPersonNamePartsEmailDataAndLinkAttributes(): void
    {
        $meeting = $this->createMeetingMock('m-lead-name');
        $this->entityManager->method('getEntityById')->with(Meeting::ENTITY_TYPE, 'm-lead-name')->willReturn($meeting);
        $this->stubCollectionFactory();

        // Real Lead entity where Lead.name is DENIED while Lead.emailAddress is ALLOWED:
        // Lead::hasNameInternal()/getNameInternal() would synthesize name from emailAddress if mutated in-place!
        $lead = $this->createRealAttendee(Lead::ENTITY_TYPE, [
            'id' => 'l-1',
            'name' => 'Secret Lead',
            'accountName' => 'Secret Acq Corp',
            'emailAddress' => 'lead@corp.test',
            'acceptanceStatus' => 'Accepted',
        ]);

        // Real Contact where Contact.lastName (personName part) is DENIED and emailAddressData is forbidden.
        $contact = $this->createRealAttendee(Contact::ENTITY_TYPE, [
            'id' => 'c-1',
            'name' => 'Jane HiddenLast',
            'firstName' => 'Jane',
            'lastName' => 'HiddenLast',
            'emailAddress' => 'jane@corp.test',
            'acceptanceStatus' => 'Tentative',
        ]);

        // User link forbidden via 'usersIds' attribute on Meeting.
        $userAttendee = $this->createRealAttendee(User::ENTITY_TYPE, [
            'id' => 'u-2',
            'name' => 'Hidden User',
            'emailAddress' => 'u2@corp.test',
            'acceptanceStatus' => 'None',
        ]);

        $this->acl->method('checkScope')->willReturn(true);
        $this->acl->method('checkEntityRead')->willReturn(true);
        $this->acl->method('getScopeForbiddenLinkList')->willReturn([]);
        $this->acl->method('getScopeForbiddenFieldList')->willReturnCallback(
            static fn (string $scope): array => match ($scope) {
                Lead::ENTITY_TYPE => [Field::NAME],
                Contact::ENTITY_TYPE => ['lastName'],
                default => [],
            }
        );
        $this->acl->method('getScopeForbiddenAttributeList')->willReturnCallback(
            static fn (string $scope): array => match ($scope) {
                Meeting::ENTITY_TYPE => ['usersIds'],
                Contact::ENTITY_TYPE => ['emailAddressData'],
                default => [],
            }
        );
        $this->acl->method('checkField')->willReturnCallback(
            static fn (string $scope, string $field): bool =>
                !($scope === Lead::ENTITY_TYPE && $field === Field::NAME) &&
                !($scope === Contact::ENTITY_TYPE && $field === 'lastName')
        );

        $orderByMap = [];
        $queriedLinks = [];
        $repo = $this->createMock(RDBRepository::class);
        $repo->method('getRelation')->willReturnCallback(
            function (Entity $e, string $link) use ($userAttendee, $contact, $lead, &$orderByMap, &$queriedLinks): RDBRelation {
                $queriedLinks[] = $link;
                $items = match ($link) {
                    Meeting::LINK_USERS => [$userAttendee],
                    Meeting::LINK_CONTACTS => [$contact],
                    Meeting::LINK_LEADS => [$lead],
                    default => [],
                };

                $builder = $this->createMock(RDBRelationSelectBuilder::class);
                $builder->method('find')->willReturn(new EntityCollection($items));

                $relation = $this->createMock(RDBRelation::class);
                $relation->method('order')->willReturnCallback(
                    static function (mixed $orderBy) use ($link, &$orderByMap, $builder): RDBRelationSelectBuilder {
                        $orderByMap[$link] = $orderBy;

                        return $builder;
                    }
                );

                return $relation;
            }
        );
        $this->entityManager->method('getRDBRepository')->with(Meeting::ENTITY_TYPE)->willReturn($repo);

        $list = $this->createService()->getAttendees(Meeting::ENTITY_TYPE, 'm-lead-name')->getValueMapList();

        $this->assertNotContains(Meeting::LINK_USERS, $queriedLinks, 'usersIds forbidden attribute must block Meeting.users link.');
        $this->assertSame(Attribute::ID, $orderByMap[Meeting::LINK_CONTACTS] ?? null, 'Denied Contact.lastName must prevent ordering by name.');
        $this->assertSame(Attribute::ID, $orderByMap[Meeting::LINK_LEADS] ?? null, 'Denied Lead.name must prevent ordering by name.');
        $this->assertCount(2, $list);

        // Contact: name denied via lastName, emailAddress denied via emailAddressData!
        $this->assertSame('c-1', $list[0]->id);
        $this->assertObjectNotHasProperty(Field::NAME, $list[0]);
        $this->assertObjectNotHasProperty(Field::EMAIL_ADDRESS, $list[0]);

        // Lead: name denied while emailAddress allowed -> name MUST NOT be synthesized from emailAddress/accountName!
        $this->assertSame('l-1', $list[1]->id);
        $this->assertSame('lead@corp.test', $list[1]->emailAddress);
        $this->assertObjectNotHasProperty(Field::NAME, $list[1], 'Lead::getNameInternal() must not leak emailAddress into name.');
        $this->assertSame('Secret Lead', $lead->get(Field::NAME), 'Original cached Lead entity must not be mutated.');
    }

    public function testInvitationsFiltersIcsAttendeesOrganizerAndInviteeNameByCallerAcl(): void
    {
        $meeting = $this->createMock(Meeting::class);
        $this->setEntityType($meeting, Meeting::ENTITY_TYPE);
        $meeting->method('getId')->willReturn('m-ics');
        $meeting->method('getUid')->willReturn('uid-ics');
        $meeting->method('get')->willReturnMap([
            ['dateStart', '2026-06-01 10:00:00'],
            ['dateEnd', '2026-06-01 11:00:00'],
            ['dateStartDate', null],
            [Field::NAME, 'Board Meeting'],
            ['description', 'Confidential agenda'],
        ]);

        /** @var User $callerAttendee */
        $callerAttendee = $this->createRealAttendee(User::ENTITY_TYPE, [
            'id' => 'u-caller',
            'name' => 'Caller User',
            'firstName' => 'Caller',
            'lastName' => 'User',
            'emailAddress' => 'caller@corp.test',
            'acceptanceStatus' => Meeting::ATTENDEE_STATUS_ACCEPTED,
        ]);
        /** @var Contact $allowedContactNoName */
        $allowedContactNoName = $this->createRealAttendee(Contact::ENTITY_TYPE, [
            'id' => 'c-ok',
            'name' => 'Visible Contact SecretLast',
            'firstName' => 'Visible',
            'lastName' => 'SecretLast',
            'emailAddress' => 'visible@corp.test',
            'acceptanceStatus' => Meeting::ATTENDEE_STATUS_TENTATIVE,
        ]);
        /** @var Contact $deniedContact */
        $deniedContact = $this->createRealAttendee(Contact::ENTITY_TYPE, [
            'id' => 'c-denied',
            'name' => 'Hidden Contact',
            'emailAddress' => 'hidden-contact@corp.test',
            'acceptanceStatus' => Meeting::ATTENDEE_STATUS_ACCEPTED,
        ]);
        /** @var Lead $deniedScopeLead */
        $deniedScopeLead = $this->createRealAttendee(Lead::ENTITY_TYPE, [
            'id' => 'l-secret',
            'name' => 'Secret Lead',
            'emailAddress' => 'secret-lead@corp.test',
            'acceptanceStatus' => Meeting::ATTENDEE_STATUS_ACCEPTED,
        ]);
        /** @var User $deniedOrganizer */
        $deniedOrganizer = $this->createRealAttendee(User::ENTITY_TYPE, [
            'id' => 'u-org-secret',
            'name' => 'Secret Organizer',
            'emailAddress' => 'secret-org@corp.test',
        ]);

        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')->willReturnCallback(
            static fn (string $scope): bool => $scope !== Lead::ENTITY_TYPE
        );
        $acl->method('checkEntityRead')->willReturnCallback(
            static fn (Entity $e): bool => !in_array($e->getId(), ['c-denied', 'u-org-secret'], true)
        );
        $acl->method('getScopeForbiddenFieldList')->willReturnCallback(
            static fn (string $scope): array => $scope === Contact::ENTITY_TYPE ? ['lastName'] : []
        );
        $acl->method('getScopeForbiddenAttributeList')->willReturn([]);
        $acl->method('getScopeForbiddenLinkList')->willReturn([]);
        $acl->method('checkField')->willReturnCallback(
            static fn (string $scope, string $field): bool => !($scope === Contact::ENTITY_TYPE && $field === 'lastName')
        );

        $emailEntity = $this->createMock(Email::class);
        $emailEntity->method('addToAddress')->willReturnSelf();
        $emailEntity->method('setSubject')->willReturnSelf();
        $emailEntity->method('setBody')->willReturnSelf();
        $emailEntity->method('setIsHtml')->willReturnSelf();
        $emailEntity->method('setParent')->willReturnSelf();

        $capturedIcsContents = null;
        $attachmentEntity = $this->createMock(Attachment::class);
        $attachmentEntity->method('setName')->willReturnSelf();
        $attachmentEntity->method('setType')->willReturnSelf();
        $attachmentEntity->method('setContents')->willReturnCallback(
            static function (string $contents) use (&$capturedIcsContents, $attachmentEntity): Attachment {
                $capturedIcsContents = $contents;

                return $attachmentEntity;
            }
        );

        $uniqueIdEntity = $this->createMock(UniqueId::class);
        $uniqueIdEntity->method('getIdValue')->willReturn('uid-token-1');

        $emailRepo = $this->createMock(RDBRepository::class);
        $emailRepo->method('getNew')->willReturn($emailEntity);
        $attachRepo = $this->createMock(RDBRepository::class);
        $attachRepo->method('getNew')->willReturn($attachmentEntity);
        $uidRepo = $this->createMock(RDBRepository::class);
        $uidRepo->method('getNew')->willReturn($uniqueIdEntity);
        $prefRepo = $this->createMock(RDBRepository::class);
        $prefRepo->method('getById')->willReturn(null);

        $coreEm = $this->createMock(CoreEntityManager::class);
        $coreEm->method('getRDBRepositoryByClass')->willReturnCallback(
            static fn (string $cls): RDBRepository => match ($cls) {
                Email::class => $emailRepo,
                Attachment::class => $attachRepo,
                UniqueId::class => $uidRepo,
                default => $prefRepo,
            }
        );
        $coreEm->method('getRepositoryByClass')->willReturn($prefRepo);
        $coreEm->method('getRelation')->willReturnCallback(
            function (Entity $e, string $link) use ($callerAttendee, $allowedContactNoName, $deniedContact, $deniedScopeLead, $deniedOrganizer): RDBRelation {
                $rel = $this->createMock(RDBRelation::class);

                if ($link === Field::ASSIGNED_USER) {
                    $rel->method('findOne')->willReturn($deniedOrganizer);

                    return $rel;
                }

                $items = match ($link) {
                    Meeting::LINK_USERS => [$callerAttendee],
                    Meeting::LINK_CONTACTS => [$allowedContactNoName, $deniedContact],
                    Meeting::LINK_LEADS => [$deniedScopeLead],
                    default => [],
                };
                $rel->method('find')->willReturn(new EntityCollection($items));

                return $rel;
            }
        );

        $mailSender = $this->createMock(MailSender::class);
        $mailSender->method('withoutInlineAttachments')->willReturnSelf();
        $mailSender->method('withAttachments')->willReturnSelf();
        $mailSender->expects($this->once())->method('send');

        $emailSender = $this->createMock(EmailSender::class);
        $emailSender->method('create')->willReturn($mailSender);

        $capturedRenderData = null;
        $htmlizer = $this->createMock(Htmlizer::class);
        $htmlizer->method('render')->willReturnCallback(
            static function (Entity $e, string $tpl, array $data) use (&$capturedRenderData): string {
                $capturedRenderData = $data;

                return 'rendered';
            }
        );
        $htmlizerFactory = $this->createMock(HtmlizerFactory::class);
        $htmlizerFactory->method('createNoAcl')->willReturn($htmlizer);
        $htmlizerFactory->method('createForUser')->willReturn($htmlizer);

        $language = $this->createMock(Language::class);
        $language->method('translateLabel')->willReturn('Meeting');
        $tplManager = $this->createMock(TemplateFileManager::class);
        $tplManager->method('getTemplate')->willReturn('tpl');
        $appConfig = $this->createMock(ApplicationConfig::class);
        $appConfig->method('getSiteUrl')->willReturn('https://crm.test');
        $appConfig->method('getTimeZone')->willReturn('UTC');
        $appConfig->method('getLanguage')->willReturn('en_US');
        $appConfig->method('getTimeFormat')->willReturn('HH:mm');
        $dateTime = $this->createMock(DateTimeUtil::class);
        $dateTime->method('convertSystemDateTime')->willReturn('10:00');

        $callerUser = $this->createMock(User::class);
        $callerUser->method('isSystem')->willReturn(false);

        $invitations = new Invitations(
            $coreEm,
            null,
            $emailSender,
            $language,
            $tplManager,
            $htmlizerFactory,
            $appConfig,
            $dateTime,
            $acl,
            $callerUser,
            $this->metadata,
        );

        $invitations->sendInvitation($meeting, $allowedContactNoName, Meeting::LINK_CONTACTS, 'visible@corp.test');

        $this->assertIsString($capturedIcsContents);
        $this->assertStringContainsString('caller@corp.test', $capturedIcsContents);
        $this->assertStringContainsString('visible@corp.test', $capturedIcsContents);
        $this->assertStringNotContainsString('hidden-contact@corp.test', $capturedIcsContents, '.ics must NOT leak denied Contact attendee.');
        $this->assertStringNotContainsString('secret-lead@corp.test', $capturedIcsContents, '.ics must NOT leak denied Lead scope attendee.');
        $this->assertStringNotContainsString('secret-org@corp.test', $capturedIcsContents, '.ics must NOT leak denied organizer.');
        $this->assertStringNotContainsString('SecretLast', $capturedIcsContents, '.ics must NOT leak Contact name when lastName is forbidden.');
        $this->assertIsArray($capturedRenderData);
        $this->assertArrayHasKey('inviteeName', $capturedRenderData);
        $this->assertNull($capturedRenderData['inviteeName'], 'Template inviteeName must be null when Contact.lastName is forbidden.');
    }

    public function testControllersAndSenderRejectOversizedTargetsAndServiceHandlesNotImplementedScope(): void
    {
        // 1. Oversized targets (> 200) rejected with BadRequest in BOTH controllers and Sender!
        $oversizedRawTargets = array_map(
            static fn (int $i): stdClass => (object) ['entityType' => Contact::ENTITY_TYPE, 'id' => "c-{$i}"],
            range(1, Sender::MAX_TARGETS_COUNT + 1)
        );
        $oversizedInvitees = array_map(
            static fn (int $i): Invitee => new Invitee(Contact::ENTITY_TYPE, "c-{$i}"),
            range(1, Sender::MAX_TARGETS_COUNT + 1)
        );

        $injectableFactory = $this->createMock(InjectableFactory::class);
        $injectableFactory->expects($this->never())->method('create');
        $meetingController = $this->createMeetingController($injectableFactory);
        $callController = $this->createCallController($injectableFactory);

        foreach ([$meetingController, $callController] as $controller) {
            try {
                $controller->postActionSendInvitations($this->createRequestWithBody([
                    'id' => 'm-1',
                    'targets' => $oversizedRawTargets,
                ]));
                $this->fail('Controller must reject oversized targets with BadRequest.');
            } catch (BadRequest) {
                $this->addToAssertionCount(1);
            }
        }

        $meeting = $this->createMeetingMock('m-over');
        $this->acl->method('checkEntityEdit')->willReturn(true);
        $events = [];
        [$sender] = $this->createSenderFixture($meeting, [], [], [], $events, passAcl: true);

        try {
            $sender->sendInvitation($meeting, $oversizedInvitees);
            $this->fail('Sender must reject oversized targets with BadRequest.');
        } catch (BadRequest) {
            $this->addToAssertionCount(1);
        }

        // 2. Service::setAcceptance & massSetHeld catch NotImplemented -> Forbidden, missing acceptanceStatus -> BadRequest.
        $aclNotImpl = $this->createMock(Acl::class);
        $aclNotImpl->method('getPermissionLevel')->with(Permission::MASS_UPDATE)->willReturn(Table::LEVEL_YES);
        $aclNotImpl->method('checkScope')->willThrowException(new NotImplemented());

        $svcNotImpl = new Service($this->user, $this->entityManager, $this->hookManager, $aclNotImpl, $this->metadata);

        foreach ([
            fn () => $svcNotImpl->setAcceptance('BogusScope', 'id-1', Meeting::ATTENDEE_STATUS_ACCEPTED),
            fn () => $svcNotImpl->massSetHeld('BogusScope', ['id-1']),
        ] as $call) {
            try {
                $call();
                $this->fail('NotImplemented scope must map to Forbidden (not 500).');
            } catch (Forbidden) {
                $this->addToAssertionCount(1);
            }
        }

        $aclAllow = $this->createMock(Acl::class);
        $aclAllow->method('checkScope')->willReturn(true);
        $defsNull = $this->createMock(Defs::class);
        $defsNull->method('tryGetEntity')->willReturn(null);
        $emNullDefs = $this->createMock(EntityManager::class);
        $emNullDefs->method('getDefs')->willReturn($defsNull);

        $svcMissingField = new Service($this->user, $emNullDefs, $this->hookManager, $aclAllow, $this->metadata);

        try {
            $svcMissingField->setAcceptance('Account', 'acc-1', Meeting::ATTENDEE_STATUS_ACCEPTED);
            $this->fail('Entity without acceptanceStatus field must return BadRequest (not RuntimeException 500).');
        } catch (BadRequest) {
            $this->addToAssertionCount(1);
        }
    }
}
