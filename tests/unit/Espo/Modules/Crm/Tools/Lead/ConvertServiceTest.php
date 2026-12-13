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

namespace tests\unit\Espo\Modules\Crm\Tools\Lead;

use Closure;
use Espo\Classes\Acl\Email\AccessChecker as EmailAccessChecker;
use Espo\Classes\Acl\Email\OwnershipChecker as EmailOwnershipChecker;
use Espo\Classes\FieldSanitizers\Phone as PhoneFieldSanitizer;
use Espo\Core\Acl;
use Espo\Core\Acl\AccessChecker\ScopeChecker;
use Espo\Core\Acl\DefaultAccessChecker;
use Espo\Core\Acl\DefaultOwnershipChecker;
use Espo\Core\Acl\ScopeData;
use Espo\Core\Acl\Table;
use Espo\Core\AclManager;
use Espo\Core\Api\Request;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\ConflictSilent;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\ApplicationState;
use Espo\Core\Field\Link\LinkFactory;
use Espo\Core\Field\LinkMultiple\LinkMultipleFactory;
use Espo\Core\FieldSanitize\Sanitizer\Data as SanitizerData;
use Espo\Core\HookManager;
use Espo\Core\InjectableFactory;
use Espo\Core\Name\Field;
use Espo\Core\ORM\Defs\AttributeParam as CoreAttributeParam;
use Espo\Core\ORM\Helper;
use Espo\Core\ORM\Repository\HookMediator;
use Espo\Core\ORM\Type\FieldType;
use Espo\Core\PhoneNumber\Sanitizer as PhoneNumberSanitizer;
use Espo\Core\Record\CreateResult;
use Espo\Core\Record\Service as RecordService;
use Espo\Core\Record\ServiceContainer;
use Espo\Core\Repositories\Database as DatabaseRepository;
use Espo\Core\Utils\Config;
use Espo\Core\Utils\FieldUtil;
use Espo\Core\Utils\Id\RecordIdGenerator;
use Espo\Core\Utils\Json;
use Espo\Core\Utils\Metadata;
use Espo\Core\Utils\SystemUser;
use Espo\Entities\Attachment;
use Espo\Entities\Email;
use Espo\Entities\User;
use Espo\Modules\Crm\Controllers\Lead as LeadController;
use Espo\Modules\Crm\Entities\Account;
use Espo\Modules\Crm\Entities\Call;
use Espo\Modules\Crm\Entities\Contact;
use Espo\Modules\Crm\Entities\Document;
use Espo\Modules\Crm\Entities\Lead;
use Espo\Modules\Crm\Entities\Meeting;
use Espo\Modules\Crm\Entities\Opportunity;
use Espo\Modules\Crm\Tools\Lead\Convert\Params;
use Espo\Modules\Crm\Tools\Lead\Convert\Values;
use Espo\Modules\Crm\Tools\Lead\ConvertService;
use Espo\ORM\DataLoader\Loader as EntityDataLoader;
use Espo\ORM\Defs;
use Espo\ORM\Defs\EntityDefs;
use Espo\ORM\Defs\Params\AttributeParam;
use Espo\ORM\Entity;
use Espo\ORM\EntityCollection;
use Espo\ORM\EntityManager;
use Espo\ORM\Name\Attribute;
use Espo\ORM\Repository\RDBRelation;
use Espo\ORM\Repository\RDBRelationSelectBuilder;
use Espo\ORM\Repository\RDBRepository;
use Espo\ORM\Repository\RDBSelectBuilder;
use Espo\ORM\TransactionManager;
use Espo\ORM\Value\GeneralAttributeExtractor;
use Espo\ORM\Value\GeneralValueFactory;
use Espo\ORM\Value\ValueAccessor;
use Espo\ORM\Value\ValueAccessorFactory;
use Espo\Repositories\Attachment as AttachmentRepository;
use Espo\Tools\Stream\Service as StreamService;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use stdClass;

class ConvertServiceTest extends TestCase
{
    private Acl&MockObject $acl;
    private ServiceContainer&MockObject $recordServiceContainer;
    private EntityManager&MockObject $entityManager;
    private User&MockObject $user;
    private StreamService&MockObject $streamService;
    private Metadata&MockObject $metadata;
    private FieldUtil&MockObject $fieldUtil;
    private ConvertService $service;

    protected function setUp(): void
    {
        $this->acl = $this->createMock(Acl::class);
        $this->recordServiceContainer = $this->createMock(ServiceContainer::class);
        $this->entityManager = $this->createMock(EntityManager::class);
        $transactionManager = $this->createMock(TransactionManager::class);
        $transactionManager->method('run')->willReturnCallback(fn (Closure $fn): mixed => $fn());
        $this->entityManager->method('getTransactionManager')->willReturn($transactionManager);
        $this->user = $this->createMock(User::class);
        $this->user->method('getId')->willReturn('user-1');
        $this->streamService = $this->createMock(StreamService::class);
        $this->metadata = $this->createMock(Metadata::class);
        $this->fieldUtil = $this->createMock(FieldUtil::class);

        $this->service = new ConvertService(
            $this->acl,
            $this->recordServiceContainer,
            $this->entityManager,
            $this->user,
            $this->streamService,
            $this->metadata,
            $this->fieldUtil,
        );
    }

    public function testDuplicateCheckDeniedWithoutCreateScopeAccess(): void
    {
        $lead = $this->createLeadEntity('lead-1');
        $leadService = $this->createMock(RecordService::class);
        $leadService->method('getEntity')->with('lead-1')->willReturn($lead);

        $accountRepo = $this->createMock(RDBRepository::class);
        $accountRepo->method('getNew')->willReturn(
            new Account(Account::ENTITY_TYPE, [
                'attributes' => ['id' => ['type' => Entity::ID], 'name' => ['type' => Entity::VARCHAR]],
                'relations' => [],
            ], $this->entityManager)
        );
        $this->entityManager->method('getRDBRepositoryByClass')->willReturnMap([
            [Account::class, $accountRepo],
            [Lead::class, $this->createMock(RDBRepository::class)],
        ]);

        $accountService = $this->createMock(RecordService::class);
        $accountService->expects($this->never())->method('findDuplicates');

        $this->recordServiceContainer->method('getByClass')->willReturnMap([
            [Lead::class, $leadService],
            [Account::class, $accountService],
        ]);

        $this->acl->method('checkEntityEdit')->with($lead)->willReturn(true);
        $this->acl->method('checkScope')->willReturnMap([
            [Account::ENTITY_TYPE, Table::ACTION_CREATE, false],
        ]);

        $records = Values::create()->with(Account::ENTITY_TYPE, (object) ['name' => 'Acme']);

        $this->expectException(Forbidden::class);

        $this->service->convert('lead-1', $records, new Params(skipDuplicateCheck: false));
    }

    public function testCheckCreateAccessPreventsPartialConversionWhenSecondTargetIsForbidden(): void
    {
        $lead = $this->createLeadEntity('lead-partial-acl');
        $leadService = $this->createMock(RecordService::class);
        $leadService->method('getEntity')->with('lead-partial-acl')->willReturn($lead);

        $accountService = $this->createMock(RecordService::class);
        $accountService->expects($this->never())->method('create');

        $contactService = $this->createMock(RecordService::class);
        $contactService->expects($this->never())->method('create');

        $this->recordServiceContainer->method('getByClass')->willReturnMap([
            [Lead::class, $leadService],
            [Account::class, $accountService],
            [Contact::class, $contactService],
        ]);

        $this->acl->method('checkEntityEdit')->with($lead)->willReturn(true);
        $this->acl->method('checkScope')->willReturnMap([
            [Account::ENTITY_TYPE, Table::ACTION_CREATE, true],
            [Contact::ENTITY_TYPE, Table::ACTION_CREATE, false],
        ]);

        $records = Values::create()
            ->with(Account::ENTITY_TYPE, (object) ['name' => 'Acme'])
            ->with(Contact::ENTITY_TYPE, (object) ['lastName' => 'Doe']);

        $this->expectException(Forbidden::class);

        $this->service->convert('lead-partial-acl', $records, new Params(skipDuplicateCheck: true));
    }

    public function testDuplicateCheckRejectsMalformedEmailOrPhoneDataWithBadRequestAndStripsForeignFields(): void
    {
        $lead = $this->createLeadEntity('lead-malformed');
        $leadService = $this->createMock(RecordService::class);
        $leadService->method('getEntity')->with('lead-malformed')->willReturn($lead);

        $accountRepo = $this->createMock(RDBRepository::class);
        $accountRepo->method('getNew')->willReturn(
            new Account(Account::ENTITY_TYPE, [
                'attributes' => [
                    'id' => ['type' => Entity::ID],
                    'name' => ['type' => Entity::VARCHAR],
                    'emailAddressData' => ['type' => Entity::JSON_ARRAY],
                    'foreignSecret' => ['type' => Entity::FOREIGN],
                ],
                'relations' => [],
            ], $this->entityManager)
        );
        $leadRepo = $this->createMock(RDBRepository::class);
        $this->configureLeadLockMock($leadRepo, $lead);
        $this->entityManager->method('getRDBRepositoryByClass')->willReturnMap([
            [Account::class, $accountRepo],
            [Lead::class, $leadRepo],
        ]);

        $this->metadata->method('get')->willReturnCallback(function (string|array $key, mixed $default = null) {
            $path = is_array($key) ? implode('.', $key) : $key;

            return match ($path) {
                'entityDefs.Account.fields' => [
                    'emailAddress' => ['type' => FieldType::EMAIL],
                    'phoneNumber' => ['type' => FieldType::PHONE],
                    'foreignSecret' => ['type' => FieldType::FOREIGN],
                ],
                default => $default,
            };
        });

        $capturedEntity = null;
        $accountService = $this->createMock(RecordService::class);
        $accountService->method('sanitizeInput')->willReturnCallback(function (stdClass $data): void {
            // Simulates Service::sanitizeInputForeign() populating a foreign field without ACL.
            $data->foreignSecret = 'leaked-from-foreign-entity';
        });
        $accountService->method('findDuplicates')->willReturnCallback(function (Entity $entity) use (&$capturedEntity): ?EntityCollection {
            $capturedEntity = $entity;

            return null;
        });

        $accountService->method('create')->willReturn(new CreateResult($this->createAccountEntity('acc-ok')));

        $this->recordServiceContainer->method('getByClass')->willReturnMap([
            [Lead::class, $leadService],
            [Account::class, $accountService],
        ]);

        $this->acl->method('checkEntityEdit')->with($lead)->willReturn(true);
        $this->acl->method('checkScope')->willReturn(true);
        $this->streamService->method('checkIsFollowed')->willReturn(false);

        // Case 1: Malformed emailAddressData -> must throw 400 BadRequest before findDuplicates().
        $badRecords = Values::create()->with(Account::ENTITY_TYPE, (object) [
            'name' => 'Acme',
            'emailAddressData' => ['not-an-object'],
        ]);

        try {
            $this->service->convert('lead-malformed', $badRecords, new Params(skipDuplicateCheck: false));
            $this->fail('Expected BadRequest for malformed emailAddressData.');
        } catch (BadRequest) {
            $this->assertNull($capturedEntity, 'findDuplicates must not be called for malformed emailAddressData.');
        }

        // Case 2: Malformed phoneNumberData / emailAddressData types -> must throw 400 BadRequest.
        $badTypePayloads = [
            'array phoneNumber' => ['phoneNumberData' => [(object) ['phoneNumber' => ['12345']]]],
            'bool phoneNumber' => ['phoneNumberData' => [(object) ['phoneNumber' => true]]],
            'NAN phoneNumber' => ['phoneNumberData' => [(object) ['phoneNumber' => NAN]]],
            'INF phoneNumber' => ['phoneNumberData' => [(object) ['phoneNumber' => INF]]],
            '-INF phoneNumber' => ['phoneNumberData' => [(object) ['phoneNumber' => -INF]]],
            'int emailAddress' => ['emailAddressData' => [(object) ['emailAddress' => 12345]]],
            'bool emailAddress' => ['emailAddressData' => [(object) ['emailAddress' => false]]],
            'non-stdClass object item' => ['emailAddressData' => [new class { public string $emailAddress = 'a@b.com'; }]],
        ];

        foreach ($badTypePayloads as $label => $payload) {
            $badTypeRecords = Values::create()->with(Account::ENTITY_TYPE, (object) array_merge(['name' => 'Acme'], $payload));

            try {
                $this->service->convert('lead-malformed', $badTypeRecords, new Params(skipDuplicateCheck: false));
                $this->fail("Expected BadRequest for $label.");
            } catch (BadRequest) {
                $this->assertNull($capturedEntity, "findDuplicates must not be called for $label.");
            }
        }

        // Case 2b: Invalid/duplicate emailAddressData & phoneNumberData -> must throw 400 BadRequest (not 500).
        $invalidPayloads = [
            'invalid email syntax' => ['emailAddressData' => [(object) ['emailAddress' => 'not-an-email']]],
            'case-insensitive duplicate email' => [
                'emailAddressData' => [
                    (object) ['emailAddress' => 'a@b.com'],
                    (object) ['emailAddress' => 'A@B.COM'],
                ],
            ],
            'duplicate phone' => [
                'phoneNumberData' => [
                    (object) ['phoneNumber' => '+15551234567'],
                    (object) ['phoneNumber' => '+15551234567'],
                ],
            ],
        ];

        foreach ($invalidPayloads as $label => $payload) {
            $invalidRecords = Values::create()->with(Account::ENTITY_TYPE, (object) array_merge(['name' => 'Acme'], $payload));

            try {
                $this->service->convert('lead-malformed', $invalidRecords, new Params(skipDuplicateCheck: false));
                $this->fail("Expected BadRequest for $label.");
            } catch (BadRequest) {
                $this->assertNull($capturedEntity, "findDuplicates must not be called for $label.");
            }
        }

        // Case 3: Valid payload where sanitizeInputForeign() injected a foreign field -> stripped before findDuplicates().
        $validRecords = Values::create()->with(Account::ENTITY_TYPE, (object) [
            'name' => 'Acme',
            'emailAddressData' => [(object) ['emailAddress' => 'ok@example.com', 'primary' => true]],
        ]);
        $this->acl->method('checkField')->willReturn(false);
        $this->acl->method('checkLink')->willReturn(false);

        $this->service->convert('lead-malformed', $validRecords, new Params(skipDuplicateCheck: false));

        $this->assertInstanceOf(Account::class, $capturedEntity);
        $this->assertFalse($capturedEntity->has('foreignSecret'), 'Foreign field injected by sanitizeInputForeign must be stripped before findDuplicates().');
    }

    public function testDuplicateCheckAppliesFilterCreateInputAndSanitizeInput(): void
    {
        $lead = $this->createLeadEntity('lead-2');
        $leadService = $this->createMock(RecordService::class);
        $leadService->method('getEntity')->with('lead-2')->willReturn($lead);

        $newAccount = new Account(Account::ENTITY_TYPE, [
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'name' => ['type' => Entity::VARCHAR],
                'secretField' => ['type' => Entity::VARCHAR],
            ],
            'relations' => [],
        ], $this->entityManager);

        $accountRepo = $this->createMock(RDBRepository::class);
        $accountRepo->method('getNew')->willReturn($newAccount);

        $this->entityManager->method('getRDBRepositoryByClass')->willReturnMap([
            [Account::class, $accountRepo],
            [Lead::class, $this->createMock(RDBRepository::class)],
        ]);

        $capturedEntity = null;
        $accountService = $this->createMock(RecordService::class);
        $accountService->expects($this->once())
            ->method('filterCreateInput')
            ->willReturnCallback(function (stdClass $data): void {
                unset($data->id);
                unset($data->secretField);
            });
        $accountService->expects($this->once())
            ->method('sanitizeInput')
            ->willReturnCallback(function (stdClass $data): void {
                if (isset($data->name) && is_string($data->name)) {
                    $data->name = trim($data->name);
                }
            });
        $accountService->expects($this->once())
            ->method('findDuplicates')
            ->willReturnCallback(function (Entity $entity) use (&$capturedEntity): EntityCollection {
                $capturedEntity = $entity;

                $dup = new Account(Account::ENTITY_TYPE, [
                    'attributes' => [
                        'id' => ['type' => Entity::ID],
                        'name' => ['type' => Entity::VARCHAR],
                    ],
                ], $this->entityManager);
                $dup->setMultiple(['id' => 'existing-1', 'name' => 'Acme']);

                return new EntityCollection([$dup], Account::ENTITY_TYPE);
            });
        $accountService->expects($this->once())->method('prepareEntityForOutput');

        $this->recordServiceContainer->method('getByClass')->willReturnMap([
            [Lead::class, $leadService],
            [Account::class, $accountService],
        ]);

        $this->acl->method('checkEntityEdit')->with($lead)->willReturn(true);
        $this->acl->method('checkScope')->willReturn(true);

        $records = Values::create()->with(Account::ENTITY_TYPE, (object) [
            'id' => 'existing-1',
            'name' => '  Acme  ',
            'secretField' => 'probe-value',
        ]);

        try {
            $this->service->convert('lead-2', $records, new Params(skipDuplicateCheck: false));
            $this->fail('Expected ConflictSilent for duplicate.');
        } catch (ConflictSilent) {
            // Expected.
        }

        $this->assertInstanceOf(Account::class, $capturedEntity);
        $this->assertFalse($capturedEntity->hasId(), 'Injected id must be stripped by filterCreateInput before duplicate check.');
        $this->assertFalse($capturedEntity->has('secretField'), 'Forbidden field must be stripped before duplicate check.');
        $this->assertSame('Acme', $capturedEntity->get('name'), 'Input must be sanitized before duplicate check.');
    }

    public function testDuplicateCheckCallsPrepareEntityForOutputBeforeReadingName(): void
    {
        $lead = $this->createLeadEntity('lead-3');
        $leadService = $this->createMock(RecordService::class);
        $leadService->method('getEntity')->with('lead-3')->willReturn($lead);

        $newAccount = new Account(Account::ENTITY_TYPE, [
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'name' => ['type' => Entity::VARCHAR],
            ],
            'relations' => [],
        ], $this->entityManager);

        $dup = new Account(Account::ENTITY_TYPE, [
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'name' => ['type' => Entity::VARCHAR],
            ],
            'relations' => [],
        ], $this->entityManager);
        $dup->setMultiple(['id' => 'dup-secret', 'name' => 'Confidential Corp']);
        $dup->setAsFetched();

        $accountRepo = $this->createMock(RDBRepository::class);
        $accountRepo->method('getNew')->willReturn($newAccount);
        $this->entityManager->method('getRDBRepositoryByClass')->willReturnMap([
            [Account::class, $accountRepo],
            [Lead::class, $this->createMock(RDBRepository::class)],
        ]);

        $accountService = $this->createMock(RecordService::class);
        $accountService->method('findDuplicates')->willReturn(new EntityCollection([$dup], Account::ENTITY_TYPE));
        $accountService->expects($this->once())
            ->method('prepareEntityForOutput')
            ->with($dup)
            ->willReturnCallback(function (Entity $entity): void {
                $entity->clear(Field::NAME);
            });

        $this->recordServiceContainer->method('getByClass')->willReturnMap([
            [Lead::class, $leadService],
            [Account::class, $accountService],
        ]);

        $this->acl->method('checkEntityEdit')->with($lead)->willReturn(true);
        $this->acl->method('checkScope')->willReturn(true);

        $records = Values::create()->with(Account::ENTITY_TYPE, (object) ['name' => 'Confidential Corp']);

        try {
            $this->service->convert('lead-3', $records, new Params(skipDuplicateCheck: false));
            $this->fail('Expected ConflictSilent.');
        } catch (ConflictSilent $e) {
            $body = Json::decode((string) $e->getBody());
            $this->assertIsArray($body);
            $this->assertCount(1, $body);
            $this->assertSame('dup-secret', $body[0]->id);
            $this->assertNull($body[0]->name, 'Forbidden name cleared by prepareEntityForOutput must not leak.');
            $this->assertSame(Account::ENTITY_TYPE, $body[0]->_entityType);
        }
    }

    public function testProcessLinksSkipsUnauthorizedActivitiesAndDocuments(): void
    {
        $lead = $this->createLeadEntity('lead-links');
        $account = $this->createAccountEntity('acc-new');
        $contact = $this->createContactEntity('con-new');
        $opportunity = $this->createOpportunityEntity('opp-new');

        $editableMeeting = $this->createActivityEntity(Meeting::class, Meeting::ENTITY_TYPE, 'm-ok', Lead::ENTITY_TYPE, 'lead-links');
        $forbiddenMeeting = $this->createActivityEntity(Meeting::class, Meeting::ENTITY_TYPE, 'm-no', Lead::ENTITY_TYPE, 'lead-links');
        $editableCall = $this->createActivityEntity(Call::class, Call::ENTITY_TYPE, 'c-ok', Lead::ENTITY_TYPE, 'lead-links');
        $forbiddenCall = $this->createActivityEntity(Call::class, Call::ENTITY_TYPE, 'c-no', Lead::ENTITY_TYPE, 'lead-links');
        $editableEmail = $this->createActivityEntity(Email::class, Email::ENTITY_TYPE, 'e-ok', Lead::ENTITY_TYPE, 'lead-links');
        $forbiddenEmail = $this->createActivityEntity(Email::class, Email::ENTITY_TYPE, 'e-no', Lead::ENTITY_TYPE, 'lead-links');
        $editableDoc = $this->createDocumentEntity('d-ok');
        $forbiddenDoc = $this->createDocumentEntity('d-no');

        $this->setupConvertMocks(
            lead: $lead,
            createdAccount: $account,
            createdContact: $contact,
            createdOpportunity: $opportunity,
            meetings: [$editableMeeting, $forbiddenMeeting],
            calls: [$editableCall, $forbiddenCall],
            emails: [$editableEmail, $forbiddenEmail],
            documents: [$editableDoc, $forbiddenDoc],
        );

        $this->acl->method('checkScope')->willReturn(true);
        $this->acl->method('checkField')->willReturn(true);
        $this->acl->method('checkLink')->willReturn(true);
        $this->acl->method('checkEntityEdit')->willReturnCallback(
            fn (Entity $e): bool => in_array($e->getId(), ['lead-links', 'm-ok', 'c-ok', 'e-ok', 'd-ok'], true)
        );

        $savedIds = [];
        $this->entityManager->method('saveEntity')->willReturnCallback(
            function (Entity $e) use (&$savedIds): void {
                $savedIds[] = $e->getEntityType() . ':' . $e->getId();
            }
        );

        $relatedOps = [];
        $this->setupRelationRecorder($relatedOps);

        $records = Values::create()
            ->with(Account::ENTITY_TYPE, (object) ['name' => 'New Acc'])
            ->with(Contact::ENTITY_TYPE, (object) ['lastName' => 'Doe'])
            ->with(Opportunity::ENTITY_TYPE, (object) ['name' => 'Deal']);

        $this->service->convert('lead-links', $records, new Params(skipDuplicateCheck: true));

        $this->assertContains('Meeting:m-ok', $savedIds);
        $this->assertNotContains('Meeting:m-no', $savedIds, 'Unauthorized meeting must not be modified.');
        $this->assertContains('Call:c-ok', $savedIds);
        $this->assertNotContains('Call:c-no', $savedIds, 'Unauthorized call must not be modified.');
        $this->assertContains('Email:e-ok', $savedIds);
        $this->assertNotContains('Email:e-no', $savedIds, 'Unauthorized email must not be modified.');

        $this->assertContains('Meeting:m-ok:contacts->con-new', $relatedOps);
        $this->assertNotContains('Meeting:m-no:contacts->con-new', $relatedOps);
        $this->assertContains('Call:c-ok:contacts->con-new', $relatedOps);
        $this->assertNotContains('Call:c-no:contacts->con-new', $relatedOps);
        $this->assertContains('Document:d-ok:accounts->acc-new', $relatedOps);
        $this->assertContains('Document:d-ok:opportunities->opp-new', $relatedOps);
        $this->assertNotContains('Document:d-no:accounts->acc-new', $relatedOps);
        $this->assertNotContains('Document:d-no:opportunities->opp-new', $relatedOps);
    }

    public function testProcessLinksEnforcesFieldAndLinkEditAclAndSkipsUnneededQueries(): void
    {
        $lead = $this->createLeadEntity('lead-field-acl');
        $account = $this->createAccountEntity('acc-fa');
        $contact = $this->createContactEntity('con-fa');
        $opportunity = $this->createOpportunityEntity('opp-fa');

        $meeting = $this->createActivityEntity(Meeting::class, Meeting::ENTITY_TYPE, 'm-fa', Lead::ENTITY_TYPE, 'lead-field-acl');
        $call = $this->createActivityEntity(Call::class, Call::ENTITY_TYPE, 'c-fa', Lead::ENTITY_TYPE, 'lead-field-acl');
        $email = $this->createActivityEntity(Email::class, Email::ENTITY_TYPE, 'e-fa', Lead::ENTITY_TYPE, 'lead-field-acl');
        $doc = $this->createDocumentEntity('d-fa');

        $queriedLinks = [];
        $selectedColumnsByLink = [];

        $this->setupConvertMocks(
            lead: $lead,
            createdAccount: $account,
            createdContact: $contact,
            createdOpportunity: $opportunity,
            meetings: [$meeting],
            calls: [$call],
            emails: [$email],
            documents: [$doc],
            queriedLinks: $queriedLinks,
            selectedColumnsByLink: $selectedColumnsByLink,
        );

        $this->acl->method('checkScope')->willReturn(true);
        $this->acl->method('checkEntityEdit')->willReturn(true);
        // Meeting.parent is edit-forbidden (field ACL), Call.contacts is edit-forbidden (link ACL),
        // Email.parent is edit-forbidden (field ACL), Document.accounts is edit-forbidden (link ACL).
        $this->acl->method('checkField')->willReturnCallback(
            fn (string $scope, string $field, string $action = Table::ACTION_READ): bool =>
                !($scope === Meeting::ENTITY_TYPE && $field === 'parent' && $action === Table::ACTION_EDIT) &&
                !($scope === Email::ENTITY_TYPE && $field === 'parent' && $action === Table::ACTION_EDIT)
        );
        $this->acl->method('checkLink')->willReturnCallback(
            fn (string $scope, string $link, string $action = Table::ACTION_READ): bool =>
                !($scope === Call::ENTITY_TYPE && $link === 'contacts' && $action === Table::ACTION_EDIT) &&
                !($scope === Document::ENTITY_TYPE && $link === 'accounts' && $action === Table::ACTION_EDIT)
        );

        $savedIds = [];
        $this->entityManager->method('saveEntity')->willReturnCallback(
            function (Entity $e) use (&$savedIds): void {
                $savedIds[] = $e->getEntityType() . ':' . $e->getId();
            }
        );

        $relatedOps = [];
        $this->setupRelationRecorder($relatedOps);

        $records = Values::create()
            ->with(Account::ENTITY_TYPE, (object) ['name' => 'Acc'])
            ->with(Contact::ENTITY_TYPE, (object) ['lastName' => 'Doe'])
            ->with(Opportunity::ENTITY_TYPE, (object) ['name' => 'Deal']);

        $this->service->convert('lead-field-acl', $records, new Params(skipDuplicateCheck: true));

        // Meeting: contacts allowed, parent forbidden -> related to contact, NOT reparented/saved.
        $this->assertContains('Meeting:m-fa:contacts->con-fa', $relatedOps);
        $this->assertNotContains('Meeting:m-fa', $savedIds, 'Meeting.parent edit-forbidden must block reparenting.');
        // Call: contacts forbidden, parent allowed -> NOT related to contact, IS reparented/saved.
        $this->assertNotContains('Call:c-fa:contacts->con-fa', $relatedOps, 'Call.contacts edit-forbidden must block relating.');
        $this->assertContains('Call:c-fa', $savedIds);
        // Email: parent forbidden -> emails relation must NOT even be queried!
        $this->assertNotContains('emails', $queriedLinks, 'Emails relation must not be queried when Email.parent cannot be edited.');
        $this->assertNotContains('Email:e-fa', $savedIds);
        // Document: accounts forbidden, opportunities allowed.
        $this->assertNotContains('Document:d-fa:accounts->acc-fa', $relatedOps, 'Document.accounts link-forbidden must block relating.');
        $this->assertContains('Document:d-fa:opportunities->opp-fa', $relatedOps);

        // Verify processLinks loads full rows (never narrow partial select) so custom AccessCheckers/hooks never N+1 reload.
        $this->assertArrayNotHasKey('meetings', $selectedColumnsByLink, 'Meetings must load full rows before checkEntityEdit().');
        $this->assertArrayNotHasKey('calls', $selectedColumnsByLink, 'Calls must load full rows before checkEntityEdit() / saveEntity().');
        $this->assertArrayNotHasKey('documents', $selectedColumnsByLink, 'Documents must load full rows before checkEntityEdit().');
    }

    public function testProcessLinksDoesNotReparentMeetingOrCallWithNonLeadParent(): void
    {
        $lead = $this->createLeadEntity('lead-parent');
        $contact = $this->createContactEntity('con-parent');
        $opportunity = $this->createOpportunityEntity('opp-parent');

        $caseMeeting = $this->createActivityEntity(Meeting::class, Meeting::ENTITY_TYPE, 'm-case', 'Case', 'case-99');
        $leadMeeting = $this->createActivityEntity(Meeting::class, Meeting::ENTITY_TYPE, 'm-lead', Lead::ENTITY_TYPE, 'lead-parent');
        $otherLeadCall = $this->createActivityEntity(Call::class, Call::ENTITY_TYPE, 'c-other', Lead::ENTITY_TYPE, 'other-lead');
        $leadCall = $this->createActivityEntity(Call::class, Call::ENTITY_TYPE, 'c-lead', Lead::ENTITY_TYPE, 'lead-parent');
        $otherEmail = $this->createActivityEntity(Email::class, Email::ENTITY_TYPE, 'e-other', 'Case', 'case-99');
        $leadEmail = $this->createActivityEntity(Email::class, Email::ENTITY_TYPE, 'e-lead', Lead::ENTITY_TYPE, 'lead-parent');

        $selectedColumnsByLink = [];
        $this->setupConvertMocks(
            lead: $lead,
            createdAccount: null,
            createdContact: $contact,
            createdOpportunity: $opportunity,
            meetings: [$caseMeeting, $leadMeeting],
            calls: [$otherLeadCall, $leadCall],
            emails: [$otherEmail, $leadEmail],
            documents: [],
            selectedColumnsByLink: $selectedColumnsByLink,
        );

        $this->acl->method('checkScope')->willReturn(true);
        $this->acl->method('checkField')->willReturn(true);
        $this->acl->method('checkLink')->willReturn(true);
        $this->acl->method('checkEntityEdit')->willReturn(true);

        $savedIds = [];
        $this->entityManager->method('saveEntity')->willReturnCallback(
            function (Entity $e) use (&$savedIds): void {
                $savedIds[] = $e->getEntityType() . ':' . $e->getId();
            }
        );

        $relatedOps = [];
        $this->setupRelationRecorder($relatedOps);

        $records = Values::create()
            ->with(Contact::ENTITY_TYPE, (object) ['lastName' => 'Doe'])
            ->with(Opportunity::ENTITY_TYPE, (object) ['name' => 'Deal']);

        $this->service->convert('lead-parent', $records, new Params(skipDuplicateCheck: true));

        // Attendee link still added for editable non-Lead-parent meeting/call, but parentId/parentType MUST NOT be overwritten!
        $this->assertContains('Meeting:m-case:contacts->con-parent', $relatedOps);
        $this->assertContains('Call:c-other:contacts->con-parent', $relatedOps);
        $this->assertNotContains('Meeting:m-case', $savedIds);
        $this->assertNotContains('Call:c-other', $savedIds);
        $this->assertNotContains('Email:e-other', $savedIds);
        $this->assertSame('Case', $caseMeeting->get('parentType'));
        $this->assertSame('case-99', $caseMeeting->get('parentId'));
        $this->assertSame(Lead::ENTITY_TYPE, $otherLeadCall->get('parentType'));
        $this->assertSame('other-lead', $otherLeadCall->get('parentId'));
        $this->assertSame('Case', $otherEmail->get('parentType'));

        // Meetings/calls/emails actually parented to this Lead ARE reparented to Opportunity.
        $this->assertContains('Meeting:m-lead', $savedIds);
        $this->assertContains('Call:c-lead', $savedIds);
        $this->assertContains('Email:e-lead', $savedIds);
        $this->assertSame(Opportunity::ENTITY_TYPE, $leadMeeting->get('parentType'));
        $this->assertSame('opp-parent', $leadMeeting->get('parentId'));
        $this->assertSame(Opportunity::ENTITY_TYPE, $leadCall->get('parentType'));
        $this->assertSame('opp-parent', $leadCall->get('parentId'));
        $this->assertSame(Opportunity::ENTITY_TYPE, $leadEmail->get('parentType'));
        $this->assertSame('opp-parent', $leadEmail->get('parentId'));
        $this->assertArrayNotHasKey('emails', $selectedColumnsByLink);
    }

    public function testProcessLinksEmailsChecksIsParentLeadBeforeAclAndAvoidsPartialEntityReload(): void
    {
        $lead = $this->createLeadEntity('lead-email-perf');
        $opportunity = $this->createOpportunityEntity('opp-email-perf');

        $spyLoader = $this->createMock(EntityDataLoader::class);
        $spyLoader->expects($this->never())->method('load');

        $emailDefs = [
            'fields' => [
                'assignedUsers' => ['type' => FieldType::LINK_MULTIPLE],
                'teams' => ['type' => FieldType::LINK_MULTIPLE],
            ],
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'parentType' => ['type' => Entity::VARCHAR],
                'parentId' => ['type' => Entity::FOREIGN_ID],
                'status' => ['type' => Entity::VARCHAR],
                'assignedUserId' => ['type' => Entity::FOREIGN_ID],
                'assignedUserName' => ['type' => Entity::FOREIGN, AttributeParam::NOT_STORABLE => true],
                'createdById' => ['type' => Entity::FOREIGN_ID],
                'createdByName' => ['type' => Entity::FOREIGN, AttributeParam::NOT_STORABLE => true],
                'assignedUsersIds' => [
                    'type' => Entity::JSON_ARRAY,
                    AttributeParam::NOT_STORABLE => true,
                    CoreAttributeParam::IS_LINK_MULTIPLE_ID_LIST => true,
                ],
                'assignedUsersNames' => [
                    'type' => Entity::JSON_OBJECT,
                    AttributeParam::NOT_STORABLE => true,
                ],
                'teamsIds' => [
                    'type' => Entity::JSON_ARRAY,
                    AttributeParam::NOT_STORABLE => true,
                    CoreAttributeParam::IS_LINK_MULTIPLE_ID_LIST => true,
                ],
                'teamsNames' => [
                    'type' => Entity::JSON_OBJECT,
                    AttributeParam::NOT_STORABLE => true,
                ],
                'body' => ['type' => Entity::TEXT],
            ],
            'relations' => [
                'assignedUsers' => ['type' => Entity::MANY_MANY, 'entity' => User::ENTITY_TYPE],
                'teams' => ['type' => Entity::MANY_MANY, 'entity' => 'Team'],
            ],
        ];

        $ormDefs = $this->createMock(Defs::class);
        $ormDefs->method('getEntity')->with(Email::ENTITY_TYPE)->willReturn(EntityDefs::fromRaw($emailDefs, Email::ENTITY_TYPE));
        $this->entityManager->method('getDefs')->willReturn($ormDefs);

        $linkFactory = new LinkFactory();
        $linkMultipleFactory = new LinkMultipleFactory($ormDefs, $this->entityManager);
        $valueFactory = $this->createMock(GeneralValueFactory::class);
        $valueFactory->method('isCreatableFromEntity')->willReturnCallback(
            fn (Entity $e, string $field): bool => match ($field) {
                'assignedUsers', 'teams' => $linkMultipleFactory->isCreatableFromEntity($e, $field),
                default => $linkFactory->isCreatableFromEntity($e, $field),
            }
        );
        $valueFactory->method('createFromEntity')->willReturnCallback(
            fn (Entity $e, string $field): object => match ($field) {
                'assignedUsers', 'teams' => $linkMultipleFactory->createFromEntity($e, $field),
                default => $linkFactory->createFromEntity($e, $field),
            }
        );
        $extractor = $this->createMock(GeneralAttributeExtractor::class);

        $valueAccessorFactory = $this->createMock(ValueAccessorFactory::class);
        $valueAccessorFactory->method('create')->willReturnCallback(
            fn (Entity $e): ValueAccessor => new ValueAccessor($e, $valueFactory, $extractor)
        );

        $rawRows = [
            [
                'id' => 'email-other-parent',
                'parentType' => 'Case',
                'parentId' => 'case-1',
                'status' => Email::STATUS_ARCHIVED,
                'assignedUserId' => 'user-2',
                'assignedUserName' => 'Other User',
                'createdById' => 'user-2',
                'createdByName' => 'Other User',
            ],
            [
                'id' => 'email-owned-by-user',
                'parentType' => Lead::ENTITY_TYPE,
                'parentId' => 'lead-email-perf',
                'status' => Email::STATUS_ARCHIVED,
                'assignedUserId' => 'user-1',
                'assignedUserName' => 'Current User',
                'createdById' => 'user-2',
                'createdByName' => 'Other User',
            ],
            [
                'id' => 'email-draft-created-by-user',
                'parentType' => Lead::ENTITY_TYPE,
                'parentId' => 'lead-email-perf',
                'status' => Email::STATUS_DRAFT,
                'assignedUserId' => 'user-2',
                'assignedUserName' => 'Other User',
                'createdById' => 'user-1',
                'createdByName' => 'Current User',
            ],
            [
                'id' => 'email-unowned-triggers-link-multiple',
                'parentType' => Lead::ENTITY_TYPE,
                'parentId' => 'lead-email-perf',
                'status' => Email::STATUS_ARCHIVED,
                'assignedUserId' => 'user-2',
                'assignedUserName' => 'Other User',
                'createdById' => 'user-2',
                'createdByName' => 'Other User',
            ],
        ];

        $leadService = $this->createMock(RecordService::class);
        $leadService->method('getEntity')->with('lead-email-perf')->willReturn($lead);

        $opportunityService = $this->createMock(RecordService::class);
        $opportunityService->method('create')->willReturn(new CreateResult($opportunity));

        $this->recordServiceContainer->method('getByClass')->willReturnMap([
            [Lead::class, $leadService],
            [Opportunity::class, $opportunityService],
        ]);

        // Hydrate Email entities via where(['parentType' => 'Lead', 'parentId' => ...]) -> find() without narrow select.
        $leadRepo = $this->createMock(RDBRepository::class);
        $this->configureLeadLockMock($leadRepo, $lead);
        $leadRepo->method('getRelation')->willReturnCallback(
            function (Entity $entity, string $link) use ($rawRows, $emailDefs, $valueAccessorFactory, $spyLoader): RDBRelation {
                $rel = $this->createMock(RDBRelation::class);

                $buildEmails = function () use ($link, $rawRows, $emailDefs, $valueAccessorFactory, $spyLoader): EntityCollection {
                    $entities = [];

                    if ($link === 'emails') {
                        foreach ($rawRows as $row) {
                            $email = new Email(
                                Email::ENTITY_TYPE,
                                $emailDefs,
                                $this->entityManager,
                                $valueAccessorFactory,
                                loader: $spyLoader,
                            );

                            $email->setMultiple($row);
                            $email->setAsFetched();

                            $entities[] = $email;
                        }
                    }

                    return new EntityCollection($entities, $link === 'emails' ? Email::ENTITY_TYPE : $link);
                };

                $builder = $this->createMock(RDBRelationSelectBuilder::class);
                $builder->method('find')->willReturnCallback($buildEmails);

                $rel->method('where')->willReturn($builder);
                $rel->method('select')->willReturn($builder);
                $rel->method('find')->willReturnCallback($buildEmails);

                return $rel;
            }
        );

        $emptyRelBuilder = $this->createMock(RDBRelationSelectBuilder::class);
        $emptyRelBuilder->method('find')->willReturn(new EntityCollection([], User::ENTITY_TYPE));
        $emptyRel = $this->createMock(RDBRelation::class);
        $emptyRel->method('select')->willReturn($emptyRelBuilder);
        $emailRepo = $this->createMock(RDBRepository::class);
        $emailRepo->method('getRelation')->willReturn($emptyRel);
        $this->entityManager->method('getRDBRepository')->with(Email::ENTITY_TYPE)->willReturn($emailRepo);

        $this->entityManager->method('getRDBRepositoryByClass')->willReturnMap([
            [Lead::class, $leadRepo],
        ]);
        $this->streamService->method('checkIsFollowed')->willReturn(false);

        $this->user->method('getLinkMultipleIdList')->with('teams')->willReturn(['team-1']);

        $defaultOwnershipChecker = new DefaultOwnershipChecker();
        $realEmailOwnershipChecker = new EmailOwnershipChecker($defaultOwnershipChecker);
        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('checkOwnershipOwn')->willReturnCallback(
            fn (User $u, Entity $e): bool => $realEmailOwnershipChecker->checkOwn($u, $e)
        );
        $aclManager->method('checkOwnershipTeam')->willReturnCallback(
            fn (User $u, Entity $e): bool => $realEmailOwnershipChecker->checkTeam($u, $e)
        );
        $aclManager->method('checkOwnershipShared')->willReturn(false);

        $realEmailAccessChecker = new EmailAccessChecker(
            new DefaultAccessChecker($aclManager, $this->createMock(Config::class), new ScopeChecker())
        );
        $teamScopeData = ScopeData::fromRaw((object) [
            'read' => Table::LEVEL_TEAM,
            'edit' => Table::LEVEL_TEAM,
        ]);

        $aclCheckedEmailIds = [];

        $this->acl->method('checkScope')->willReturn(true);
        $this->acl->method('checkField')->willReturn(true);
        $this->acl->method('checkLink')->willReturn(true);
        $this->acl->method('checkEntityEdit')->willReturnCallback(
            function (Entity $e) use (&$aclCheckedEmailIds, $realEmailAccessChecker, $teamScopeData): bool {
                if ($e instanceof Email) {
                    $aclCheckedEmailIds[] = $e->getId();

                    return $realEmailAccessChecker->checkEntityEdit($this->user, $e, $teamScopeData);
                }

                return true;
            }
        );

        $savedIds = [];
        $this->entityManager->method('saveEntity')->willReturnCallback(
            function (Entity $e) use (&$savedIds): void {
                $savedIds[] = $e->getEntityType() . ':' . $e->getId();
            }
        );

        $records = Values::create()->with(Opportunity::ENTITY_TYPE, (object) ['name' => 'Deal']);

        $this->service->convert('lead-email-perf', $records, new Params(skipDuplicateCheck: true));

        // Non-Lead-parent email must short-circuit BEFORE checkEntityEdit() is invoked.
        $this->assertSame(
            ['email-owned-by-user', 'email-draft-created-by-user', 'email-unowned-triggers-link-multiple'],
            $aclCheckedEmailIds,
            'isParentLead() must run before checkEntityEdit() on emails.'
        );
        $this->assertContains('Email:email-owned-by-user', $savedIds);
        $this->assertContains('Email:email-draft-created-by-user', $savedIds);
        $this->assertNotContains('Email:email-unowned-triggers-link-multiple', $savedIds);
        $this->assertNotContains('Email:email-other-parent', $savedIds);
    }

    public function testDuplicateCheckRejectsNonStringScalarPhoneOrEmailAndAcceptsWhitespacePaddedData(): void
    {
        $lead = $this->createLeadEntity('lead-scalar-trim');
        $leadService = $this->createMock(RecordService::class);
        $leadService->method('getEntity')->with('lead-scalar-trim')->willReturn($lead);

        $accountRepo = $this->createMock(RDBRepository::class);
        $accountRepo->method('getNew')->willReturn(
            new Account(Account::ENTITY_TYPE, [
                'attributes' => [
                    'id' => ['type' => Entity::ID],
                    'name' => ['type' => Entity::VARCHAR],
                    'emailAddress' => ['type' => Entity::VARCHAR],
                    'emailAddressData' => ['type' => Entity::JSON_ARRAY],
                    'phoneNumber' => ['type' => Entity::VARCHAR],
                    'phoneNumberData' => ['type' => Entity::JSON_ARRAY],
                ],
                'relations' => [],
            ], $this->entityManager)
        );
        $leadRepo = $this->createMock(RDBRepository::class);
        $this->configureLeadLockMock($leadRepo, $lead);
        $this->entityManager->method('getRDBRepositoryByClass')->willReturnMap([
            [Account::class, $accountRepo],
            [Lead::class, $leadRepo],
        ]);

        $this->metadata->method('get')->willReturnCallback(function (string|array $key, mixed $default = null) {
            $path = is_array($key) ? implode('.', $key) : $key;

            return match ($path) {
                'entityDefs.Account.fields' => [
                    'emailAddress' => ['type' => FieldType::EMAIL],
                    'phoneNumber' => ['type' => FieldType::PHONE],
                ],
                default => $default,
            };
        });

        $realPhoneSanitizer = new PhoneFieldSanitizer(new PhoneNumberSanitizer($this->createMock(Config::class)));

        // Direct sanitizer safety check: non-string scalar phoneNumber must NOT throw TypeError,
        // and boolean phoneNumber inside phoneNumberData must NOT be coerced to '1'/''.
        $rawBadSanitizeData = (object) [
            'phoneNumber' => ['+15551234567'],
            'phoneNumberData' => [
                (object) ['phoneNumber' => true],
                (object) ['phoneNumber' => false],
            ],
        ];
        $realPhoneSanitizer->sanitize(new SanitizerData($rawBadSanitizeData), 'phoneNumber');
        $this->assertSame(['+15551234567'], $rawBadSanitizeData->phoneNumber);
        $this->assertTrue($rawBadSanitizeData->phoneNumberData[0]->phoneNumber, 'Boolean true in phoneNumberData must not be coerced to string "1".');
        $this->assertFalse($rawBadSanitizeData->phoneNumberData[1]->phoneNumber, 'Boolean false in phoneNumberData must not be coerced to empty string.');

        $capturedEntity = null;
        $accountService = $this->createMock(RecordService::class);
        $accountService->method('sanitizeInput')->willReturnCallback(
            function (stdClass $data) use ($realPhoneSanitizer): void {
                $realPhoneSanitizer->sanitize(new SanitizerData($data), 'phoneNumber');
            }
        );
        $accountService->method('findDuplicates')->willReturnCallback(
            function (Entity $entity) use (&$capturedEntity): ?EntityCollection {
                $capturedEntity = $entity;

                return null;
            }
        );
        $accountService->method('create')->willReturn(new CreateResult($this->createAccountEntity('acc-trimmed')));

        $this->recordServiceContainer->method('getByClass')->willReturnMap([
            [Lead::class, $leadService],
            [Account::class, $accountService],
        ]);

        $this->acl->method('checkEntityEdit')->willReturn(true);
        $this->acl->method('checkScope')->willReturn(true);
        $this->acl->method('checkField')->willReturn(false);
        $this->acl->method('checkLink')->willReturn(false);
        $this->streamService->method('checkIsFollowed')->willReturn(false);

        // Non-string scalar phoneNumber / emailAddress must throw BadRequest (never 500 TypeError).
        foreach (
            [
                'array phoneNumber' => (object) ['name' => 'Acme', 'phoneNumber' => ['+15551234567']],
                'object emailAddress' => (object) ['name' => 'Acme', 'emailAddress' => (object) ['a' => 'b@c.com']],
            ] as $label => $payload
        ) {
            try {
                $this->service->convert(
                    'lead-scalar-trim',
                    Values::create()->with(Account::ENTITY_TYPE, $payload),
                    new Params(skipDuplicateCheck: false)
                );
                $this->fail("Expected BadRequest for $label.");
            } catch (BadRequest) {
                $this->addToAssertionCount(1);
            }
        }

        // Whitespace-padded emailAddressData & phoneNumberData must be trimmed and accepted.
        $paddedRecords = Values::create()->with(Account::ENTITY_TYPE, (object) [
            'name' => 'Acme',
            'emailAddressData' => [(object) ['emailAddress' => '  alice@example.com  ']],
            'phoneNumberData' => [(object) ['phoneNumber' => '  +15551234567  ']],
        ]);

        $this->service->convert('lead-scalar-trim', $paddedRecords, new Params(skipDuplicateCheck: false));

        $this->assertInstanceOf(Account::class, $capturedEntity);
        $emailData = $capturedEntity->get('emailAddressData');
        $this->assertIsArray($emailData);
        $this->assertSame('alice@example.com', $emailData[0]->emailAddress ?? null);
    }

    public function testLeadControllerRejectsMalformedConvertPayloadsWithBadRequestInsteadOfTypeError(): void
    {
        $injectableFactory = $this->createMock(InjectableFactory::class);
        $injectableFactory->expects($this->never())->method('create');

        $controller = new class ($injectableFactory) extends LeadController {
            public function __construct(InjectableFactory $injectableFactory)
            {
                $this->injectableFactory = $injectableFactory;
            }
        };

        $badConvertBodies = [
            'non-string id' => (object) ['id' => ['lead-1'], 'records' => (object) []],
            'non-object record payload' => (object) ['id' => 'lead-1', 'records' => (object) ['Account' => 'bad']],
            'non-bool skipDuplicateCheck' => (object) ['id' => 'lead-1', 'records' => (object) [], 'skipDuplicateCheck' => 'yes'],
        ];

        foreach ($badConvertBodies as $label => $body) {
            $request = $this->createMock(Request::class);
            $request->method('getParsedBody')->willReturn($body);

            try {
                $controller->postActionConvert($request);
                $this->fail("Expected BadRequest for postActionConvert $label.");
            } catch (BadRequest) {
                $this->addToAssertionCount(1);
            }
        }

        $badAttrRequest = $this->createMock(Request::class);
        $badAttrRequest->method('getParsedBody')->willReturn((object) ['id' => ['lead-1']]);

        $this->expectException(BadRequest::class);
        $controller->postActionGetConvertAttributes($badAttrRequest);
    }

    public function testContactOnlyConversionWithReadOnlySelectedAccountReparentsActivitiesButBlocksAccountMutations(): void
    {
        $lead = $this->createLeadEntity('lead-ro-contact-only');
        $readOnlyAccount = $this->createAccountEntity('acc-ro-only');

        $contact = $this->getMockBuilder(Contact::class)
            ->setConstructorArgs([
                Contact::ENTITY_TYPE,
                [
                    'attributes' => [
                        'id' => ['type' => Entity::ID],
                        'accountId' => ['type' => Entity::FOREIGN_ID],
                    ],
                    'relations' => [],
                ],
                $this->entityManager,
                $this->createMock(Helper::class),
            ])
            ->onlyMethods(['getAccount'])
            ->getMock();
        $contact->setMultiple(['id' => 'con-ro-only', 'accountId' => 'acc-ro-only']);
        $contact->setAsFetched();
        $contact->method('getAccount')->willReturn($readOnlyAccount);

        $meeting = $this->createActivityEntity(Meeting::class, Meeting::ENTITY_TYPE, 'm-ro-only', Lead::ENTITY_TYPE, 'lead-ro-contact-only');
        $call = $this->createActivityEntity(Call::class, Call::ENTITY_TYPE, 'c-ro-only', Lead::ENTITY_TYPE, 'lead-ro-contact-only');
        $email = $this->createActivityEntity(Email::class, Email::ENTITY_TYPE, 'e-ro-only', Lead::ENTITY_TYPE, 'lead-ro-contact-only');
        $doc = $this->createDocumentEntity('d-ro-only');

        $this->setupConvertMocks(
            lead: $lead,
            createdAccount: null,
            createdContact: $contact,
            createdOpportunity: null,
            meetings: [$meeting],
            calls: [$call],
            emails: [$email],
            documents: [$doc],
            selectedAccountById: ['acc-ro-only' => $readOnlyAccount],
        );

        $this->acl->method('checkScope')->willReturn(true);
        $this->acl->method('checkField')->willReturn(true);
        $this->acl->method('checkLink')->willReturn(true);
        $this->acl->method('checkEntityRead')->willReturnCallback(
            fn (Entity $e): bool => $e->getId() === 'acc-ro-only'
        );
        $this->acl->method('checkEntityEdit')->willReturnCallback(
            fn (Entity $e): bool => $e->getId() !== 'acc-ro-only'
        );

        $savedIds = [];
        $this->entityManager->method('saveEntity')->willReturnCallback(
            function (Entity $e) use (&$savedIds): void {
                $savedIds[] = $e->getEntityType() . ':' . $e->getId();
            }
        );

        $relatedOps = [];
        $this->setupRelationRecorder($relatedOps);

        $records = Values::create()->with(Contact::ENTITY_TYPE, (object) ['lastName' => 'Solo', 'accountId' => 'acc-ro-only']);

        $this->service->convert('lead-ro-contact-only', $records, new Params(skipDuplicateCheck: true));

        // Editable activities MUST reparent to readable selected Account (LinkCheck only requires READ on parent Account).
        $this->assertSame(Account::ENTITY_TYPE, $meeting->get('parentType'));
        $this->assertSame('acc-ro-only', $meeting->get('parentId'));
        $this->assertSame(Account::ENTITY_TYPE, $call->get('parentType'));
        $this->assertSame('acc-ro-only', $call->get('parentId'));
        $this->assertSame(Account::ENTITY_TYPE, $email->get('parentType'));
        $this->assertSame('acc-ro-only', $email->get('parentId'));
        $this->assertContains('Meeting:m-ro-only', $savedIds);
        $this->assertContains('Call:c-ro-only', $savedIds);
        $this->assertContains('Email:e-ro-only', $savedIds);

        // Read-only Account MUST NOT be mutated via Lead.createdAccount or Document.accounts M2M link.
        $this->assertNull($lead->get('createdAccountId'));
        $this->assertNotContains('Document:d-ro-only:accounts->acc-ro-only', $relatedOps);
    }

    public function testReadOnlySelectedAccountStillLinksOpportunityButBlocksAccountMutationAndReparenting(): void
    {
        $lead = $this->createLeadEntity('lead-ro-acc');
        $readOnlyAccount = $this->createAccountEntity('acc-ro');
        $opportunity = $this->createOpportunityEntity('opp-ro');

        $contact = $this->getMockBuilder(Contact::class)
            ->setConstructorArgs([
                Contact::ENTITY_TYPE,
                [
                    'attributes' => [
                        'id' => ['type' => Entity::ID],
                        'accountId' => ['type' => Entity::FOREIGN_ID],
                    ],
                    'relations' => [],
                ],
                $this->entityManager,
                $this->createMock(Helper::class),
            ])
            ->onlyMethods(['getAccount'])
            ->getMock();
        $contact->setMultiple(['id' => 'con-ro', 'accountId' => 'acc-ro']);
        $contact->setAsFetched();
        $contact->method('getAccount')->willReturn($readOnlyAccount);

        $meeting = $this->createActivityEntity(Meeting::class, Meeting::ENTITY_TYPE, 'm-ro', Lead::ENTITY_TYPE, 'lead-ro-acc');
        $doc = $this->createDocumentEntity('d-ro');

        $capturedOpportunityData = null;
        $queriedLinks = [];

        $this->setupConvertMocks(
            lead: $lead,
            createdAccount: null,
            createdContact: $contact,
            createdOpportunity: $opportunity,
            meetings: [$meeting],
            calls: [],
            emails: [],
            documents: [$doc],
            selectedAccountById: ['acc-ro' => $readOnlyAccount],
            capturedOpportunityData: $capturedOpportunityData,
            queriedLinks: $queriedLinks,
        );

        $this->acl->method('checkScope')->willReturn(true);
        $this->acl->method('checkField')->willReturn(true);
        $this->acl->method('checkLink')->willReturn(true);
        $this->acl->method('checkEntityRead')->willReturnCallback(
            fn (Entity $e): bool => $e->getId() === 'acc-ro'
        );
        $this->acl->method('checkEntityEdit')->willReturnCallback(
            fn (Entity $e): bool => $e->getId() !== 'acc-ro'
        );

        $savedIds = [];
        $this->entityManager->method('saveEntity')->willReturnCallback(
            function (Entity $e) use (&$savedIds): void {
                $savedIds[] = $e->getEntityType() . ':' . $e->getId();
            }
        );

        $relatedOps = [];
        $this->setupRelationRecorder($relatedOps);

        $records = Values::create()
            ->with(Contact::ENTITY_TYPE, (object) ['lastName' => 'Doe', 'accountId' => 'acc-ro'])
            ->with(Opportunity::ENTITY_TYPE, (object) ['name' => 'Deal']);

        $this->service->convert('lead-ro-acc', $records, new Params(skipDuplicateCheck: true));

        // Read-only selected account MUST still be passed to Opportunity creation (Opportunity LinkCheck validates READ).
        $this->assertInstanceOf(stdClass::class, $capturedOpportunityData);
        $this->assertSame('acc-ro', $capturedOpportunityData->accountId ?? null, 'Readable selected account must still link Opportunity.accountId.');

        // Read-only selected account MUST NOT be mutated as Lead.createdAccount or receive Document.accounts link.
        $this->assertNull($lead->get('createdAccountId'), 'Read-only existing account must not be linked as Lead createdAccount.');
        $this->assertNotContains('Document:d-ro:accounts->acc-ro', $relatedOps, 'Document must not be related to read-only account.');
        // Opportunity WAS created, so Document IS related to Opportunity and Meeting reparented to Opportunity (not acc-ro).
        $this->assertContains('Document:d-ro:opportunities->opp-ro', $relatedOps);
        $this->assertSame(Opportunity::ENTITY_TYPE, $meeting->get('parentType'));
        $this->assertSame('opp-ro', $meeting->get('parentId'));
    }

    public function testContactOnlyConversionSkipsEmailAndDocumentQueriesEntirely(): void
    {
        $lead = $this->createLeadEntity('lead-contact-only');
        $contact = $this->createContactEntity('con-only');
        $queriedLinks = [];

        $this->setupConvertMocks(
            lead: $lead,
            createdAccount: null,
            createdContact: $contact,
            createdOpportunity: null,
            meetings: [],
            calls: [],
            emails: [],
            documents: [],
            queriedLinks: $queriedLinks,
        );

        $this->acl->method('checkScope')->willReturn(true);
        $this->acl->method('checkField')->willReturn(true);
        $this->acl->method('checkLink')->willReturn(true);
        $this->acl->method('checkEntityEdit')->willReturn(true);

        $records = Values::create()->with(Contact::ENTITY_TYPE, (object) ['lastName' => 'Only']);
        $this->service->convert('lead-contact-only', $records, new Params(skipDuplicateCheck: true));

        $this->assertNotContains('emails', $queriedLinks, 'Emails must not be queried when neither Account nor Opportunity target exists.');
        $this->assertNotContains('documents', $queriedLinks, 'Documents must not be queried when neither Account nor Opportunity target exists.');
    }

    public function testGetValuesAttachmentMultipleFileImageAndLinkMultipleEnforceFullAclAndFieldScope(): void
    {
        $lead = new Lead(Lead::ENTITY_TYPE, [
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'status' => ['type' => Entity::VARCHAR],
                'allowedLinksIds' => ['type' => Entity::JSON_ARRAY],
                'allowedLinksNames' => ['type' => Entity::JSON_OBJECT],
                'allowedLinksColumns' => ['type' => Entity::JSON_OBJECT],
                'forbiddenLinkOnlyIds' => ['type' => Entity::JSON_ARRAY],
            ],
            'relations' => [
                'leadSecretDocs' => ['type' => Entity::HAS_CHILDREN, 'entity' => Attachment::ENTITY_TYPE],
                'leadAllowedDocs' => ['type' => Entity::HAS_CHILDREN, 'entity' => Attachment::ENTITY_TYPE],
                'leadLinkForbiddenDocs' => ['type' => Entity::HAS_CHILDREN, 'entity' => Attachment::ENTITY_TYPE],
                'leadTargetReadOnlyDocs' => ['type' => Entity::HAS_CHILDREN, 'entity' => Attachment::ENTITY_TYPE],
                'leadSecretFile' => ['type' => Entity::BELONGS_TO, 'entity' => Attachment::ENTITY_TYPE],
                'leadAllowedImage' => ['type' => Entity::BELONGS_TO, 'entity' => Attachment::ENTITY_TYPE],
                'allowedLinks' => ['type' => Entity::MANY_MANY, 'entity' => 'Team'],
                'forbiddenLinkOnly' => ['type' => Entity::MANY_MANY, 'entity' => 'Team'],
            ],
        ], $this->entityManager, $this->createMock(Helper::class));
        $lead->setMultiple([
            'id' => 'lead-att',
            'status' => 'In Process',
            'allowedLinksIds' => ['team-1'],
            'allowedLinksNames' => (object) ['team-1' => 'Sales'],
            'allowedLinksColumns' => (object) [],
            'forbiddenLinkOnlyIds' => ['team-secret'],
        ]);
        $lead->setAsFetched();

        $leadService = $this->createMock(RecordService::class);
        $leadService->method('getEntity')->with('lead-att')->willReturn($lead);

        $this->recordServiceContainer->method('getByClass')->willReturnMap([
            [Lead::class, $leadService],
        ]);

        $this->acl->method('checkEntityEdit')->with($lead)->willReturn(true);
        $this->acl->method('checkScope')->willReturn(true);
        $this->acl->method('checkField')->willReturnCallback(
            function (string $scope, string $field, string $action = Table::ACTION_READ): bool {
                if ($scope === Lead::ENTITY_TYPE && in_array($field, ['leadSecretDocs', 'leadSecretFile'], true)) {
                    return false;
                }

                if ($scope === Account::ENTITY_TYPE && $field === 'targetReadOnlyDocs' && $action === Table::ACTION_EDIT) {
                    return false;
                }

                return true;
            }
        );
        $this->acl->method('checkLink')->willReturnCallback(
            function (string $scope, string $link, string $action = Table::ACTION_READ): bool {
                if ($scope === Lead::ENTITY_TYPE && in_array($link, ['leadLinkForbiddenDocs', 'forbiddenLinkOnly'], true)) {
                    return false;
                }

                return true;
            }
        );

        $this->metadata->method('get')->willReturnCallback(function (string|array $key, mixed $default = null) {
            $path = is_array($key) ? implode('.', $key) : $key;

            return match ($path) {
                'entityDefs.Lead.convertEntityList' => [Account::ENTITY_TYPE],
                'entityDefs.Lead.convertFields' => [
                    Account::ENTITY_TYPE => [
                        'targetSecretDocs' => 'leadSecretDocs',
                        'targetAllowedDocs' => 'leadAllowedDocs',
                        'targetLinkForbiddenDocs' => 'leadLinkForbiddenDocs',
                        'targetReadOnlyDocs' => 'leadTargetReadOnlyDocs',
                        'targetMissingRelDocs' => 'nonExistentLeadRel',
                        'targetSecretFile' => 'leadSecretFile',
                        'targetAllowedImage' => 'leadAllowedImage',
                        'targetAllowedLinks' => 'allowedLinks',
                        'targetForbiddenLinks' => 'forbiddenLinkOnly',
                    ],
                ],
                'entityDefs.Lead.fields' => [],
                'entityDefs.Account.fields.targetSecretDocs.type',
                'entityDefs.Account.fields.targetAllowedDocs.type',
                'entityDefs.Account.fields.targetLinkForbiddenDocs.type',
                'entityDefs.Account.fields.targetReadOnlyDocs.type',
                'entityDefs.Account.fields.targetMissingRelDocs.type' => FieldType::ATTACHMENT_MULTIPLE,
                'entityDefs.Account.fields.targetSecretFile.type' => FieldType::FILE,
                'entityDefs.Account.fields.targetAllowedImage.type' => FieldType::IMAGE,
                'entityDefs.Account.fields.targetAllowedLinks.type',
                'entityDefs.Account.fields.targetForbiddenLinks.type' => FieldType::LINK_MULTIPLE,
                default => $default,
            };
        });

        $allowedAttachment = $this->createAttachmentEntity('att-orig-ok', 'public.pdf', 'application/pdf');
        $copiedAttachment = $this->createAttachmentEntity('att-copy-ok', 'public.pdf', 'application/pdf');
        $allowedImage = $this->createAttachmentEntity('img-orig-ok', 'logo.png', 'image/png');
        $copiedImage = $this->createAttachmentEntity('img-copy-ok', 'logo.png', 'image/png');

        $allowedWhereBuilder = $this->createMock(RDBRelationSelectBuilder::class);
        $allowedWhereBuilder->expects($this->once())
            ->method('find')
            ->willReturn(new EntityCollection([$allowedAttachment], Attachment::ENTITY_TYPE));

        $allowedRel = $this->createMock(RDBRelation::class);
        $allowedRel->expects($this->once())
            ->method('where')
            ->with(['field' => 'leadAllowedDocs'])
            ->willReturn($allowedWhereBuilder);
        $allowedRel->expects($this->never())->method('find');

        $imageRel = $this->createMock(RDBRelation::class);
        $imageRel->expects($this->once())->method('findOne')->willReturn($allowedImage);

        $forbiddenRel = $this->createMock(RDBRelation::class);
        $forbiddenRel->expects($this->never())->method('where');
        $forbiddenRel->expects($this->never())->method('find');
        $forbiddenRel->expects($this->never())->method('findOne');

        $this->entityManager->method('getRelation')->willReturnCallback(
            function (Entity $entity, string $link) use ($allowedRel, $imageRel, $forbiddenRel): RDBRelation {
                return match ($link) {
                    'leadAllowedDocs' => $allowedRel,
                    'leadAllowedImage' => $imageRel,
                    default => $forbiddenRel,
                };
            }
        );

        $attachmentRepo = $this->createMock(AttachmentRepository::class);
        $attachmentRepo->expects($this->exactly(2))
            ->method('getCopiedAttachment')
            ->willReturnCallback(fn (Attachment $a): Attachment => $a === $allowedImage ? $copiedImage : $copiedAttachment);

        $this->entityManager->method('getRepository')
            ->with(Attachment::ENTITY_TYPE)
            ->willReturn($attachmentRepo);

        $values = $this->service->getValues('lead-att');
        $accountValues = $values->get(Account::ENTITY_TYPE);

        $this->assertFalse(property_exists($accountValues, 'targetSecretDocsIds'));
        $this->assertFalse(property_exists($accountValues, 'targetLinkForbiddenDocsIds'), 'Link-forbidden attachmentMultiple must not be cloned.');
        $this->assertFalse(property_exists($accountValues, 'targetReadOnlyDocsIds'), 'Target-read-only attachmentMultiple must not be eagerly cloned.');
        $this->assertFalse(property_exists($accountValues, 'targetMissingRelDocsIds'), 'Missing Lead relation must skip cleanly without throwing.');
        $this->assertFalse(property_exists($accountValues, 'targetSecretFileId'));
        $this->assertFalse(property_exists($accountValues, 'targetForbiddenLinksIds'), 'Link-forbidden linkMultiple must not be copied.');
        $this->assertSame(['att-copy-ok'], $accountValues->targetAllowedDocsIds ?? null);
        $this->assertSame('img-copy-ok', $accountValues->targetAllowedImageId ?? null);
        $this->assertSame(['team-1'], $accountValues->targetAllowedLinksIds ?? null);
    }

    /**
     * @param list<Meeting> $meetings
     * @param list<Call> $calls
     * @param list<Email> $emails
     * @param list<Document> $documents
     * @param array<string, Account> $selectedAccountById
     * @param list<string> $queriedLinks
     * @param array<string, list<string>> $selectedColumnsByLink
     */
    private function setupConvertMocks(
        Lead $lead,
        ?Account $createdAccount,
        ?Contact $createdContact,
        ?Opportunity $createdOpportunity,
        array $meetings,
        array $calls,
        array $emails,
        array $documents,
        array $selectedAccountById = [],
        ?stdClass &$capturedOpportunityData = null,
        array &$queriedLinks = [],
        array &$selectedColumnsByLink = [],
    ): void {
        $leadService = $this->createMock(RecordService::class);
        $leadService->method('getEntity')->with($lead->getId())->willReturn($lead);

        $accountService = $this->createMock(RecordService::class);
        if ($createdAccount !== null) {
            $accountService->method('create')->willReturn(new CreateResult($createdAccount));
        }

        $contactService = $this->createMock(RecordService::class);
        if ($createdContact !== null) {
            $contactService->method('create')->willReturn(new CreateResult($createdContact));
        }

        $opportunityService = $this->createMock(RecordService::class);
        if ($createdOpportunity !== null) {
            $opportunityService->method('create')->willReturnCallback(
                function (stdClass $data) use ($createdOpportunity, &$capturedOpportunityData): CreateResult {
                    $capturedOpportunityData = $data;

                    return new CreateResult($createdOpportunity);
                }
            );
        }

        $this->recordServiceContainer->method('getByClass')->willReturnMap([
            [Lead::class, $leadService],
            [Account::class, $accountService],
            [Contact::class, $contactService],
            [Opportunity::class, $opportunityService],
        ]);

        $leadRepo = $this->createMock(RDBRepository::class);
        $this->configureLeadLockMock($leadRepo, $lead);
        $leadRepo->method('getRelation')->willReturnCallback(
            function (Entity $entity, string $link) use ($meetings, $calls, $emails, $documents, &$queriedLinks, &$selectedColumnsByLink): RDBRelation {
                $queriedLinks[] = $link;

                $collection = match ($link) {
                    'meetings' => new EntityCollection($meetings, Meeting::ENTITY_TYPE),
                    'calls' => new EntityCollection($calls, Call::ENTITY_TYPE),
                    'emails' => new EntityCollection($emails, Email::ENTITY_TYPE),
                    'documents' => new EntityCollection($documents, Document::ENTITY_TYPE),
                    default => new EntityCollection([], $link),
                };

                $selectBuilder = $this->createMock(RDBRelationSelectBuilder::class);
                $selectBuilder->method('find')->willReturn($collection);

                $rel = $this->createMock(RDBRelation::class);
                $rel->method('select')->willReturnCallback(
                    function (array $cols) use ($selectBuilder, $link, &$selectedColumnsByLink): RDBRelationSelectBuilder {
                        $selectedColumnsByLink[$link] = $cols;

                        return $selectBuilder;
                    }
                );
                $rel->method('where')->willReturn($selectBuilder);
                $rel->method('find')->willReturn($collection);

                return $rel;
            }
        );

        $accountRepo = $this->createMock(RDBRepository::class);
        $accountRepo->method('getById')->willReturnCallback(
            fn (string $id): ?Account => $selectedAccountById[$id] ?? null
        );

        $this->entityManager->method('getRDBRepositoryByClass')->willReturnMap([
            [Lead::class, $leadRepo],
            [Account::class, $accountRepo],
        ]);

        $this->streamService->method('checkIsFollowed')->willReturn(false);
    }

    /**
     * @param list<string> $relatedOps
     */
    private function setupRelationRecorder(array &$relatedOps): void
    {
        $makeRel = function (Entity $entity, string $link) use (&$relatedOps): RDBRelation {
            $rel = $this->createMock(RDBRelation::class);
            $rel->method('relate')->willReturnCallback(
                function (Entity $foreign) use (&$relatedOps, $entity, $link): void {
                    $relatedOps[] = $entity->getEntityType() . ':' . $entity->getId() . ':' . $link . '->' . $foreign->getId();
                }
            );

            return $rel;
        };

        $meetingRepo = $this->createMock(RDBRepository::class);
        $meetingRepo->method('getRelation')->willReturnCallback($makeRel);

        $this->entityManager->method('getRDBRepository')
            ->with(Meeting::ENTITY_TYPE)
            ->willReturn($meetingRepo);

        $this->entityManager->method('getRelation')->willReturnCallback($makeRel);
    }

    /**
     * @param RDBRepository<Lead>&MockObject $leadRepo
     */
    private function configureLeadLockMock(RDBRepository&MockObject $leadRepo, Lead $lead): void
    {
        $selectBuilder = $this->createMock(RDBSelectBuilder::class);
        $selectBuilder->method('where')->willReturnSelf();
        $selectBuilder->method('forUpdate')->willReturnSelf();
        $selectBuilder->method('findOne')->willReturn($lead);

        $leadRepo->method('select')->willReturn($selectBuilder);
    }

    private function createLeadEntity(string $id): Lead
    {
        $lead = new Lead(Lead::ENTITY_TYPE, [
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'status' => ['type' => Entity::VARCHAR],
                'title' => ['type' => Entity::VARCHAR],
                'createdAccountId' => ['type' => Entity::FOREIGN_ID],
                'createdContactId' => ['type' => Entity::FOREIGN_ID],
                'createdOpportunityId' => ['type' => Entity::FOREIGN_ID],
            ],
            'relations' => [],
        ], $this->entityManager, $this->createMock(Helper::class));
        $lead->setMultiple(['id' => $id, 'status' => 'In Process']);
        $lead->setAsFetched();

        return $lead;
    }

    private function createAccountEntity(string $id): Account
    {
        $account = new Account(Account::ENTITY_TYPE, [
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'name' => ['type' => Entity::VARCHAR],
                'originalLeadId' => ['type' => Entity::FOREIGN_ID],
            ],
            'relations' => [],
        ], $this->entityManager);
        $account->setMultiple(['id' => $id, 'name' => 'Acc ' . $id]);
        $account->setAsFetched();

        return $account;
    }

    private function createContactEntity(string $id): Contact
    {
        $contact = new Contact(Contact::ENTITY_TYPE, [
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'accountId' => ['type' => Entity::FOREIGN_ID],
            ],
            'relations' => [],
        ], $this->entityManager, $this->createMock(Helper::class));
        $contact->setMultiple(['id' => $id]);
        $contact->setAsFetched();

        return $contact;
    }

    private function createOpportunityEntity(string $id): Opportunity
    {
        $opportunity = new Opportunity(Opportunity::ENTITY_TYPE, [
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'name' => ['type' => Entity::VARCHAR],
            ],
            'relations' => [],
        ], $this->entityManager);
        $opportunity->setMultiple(['id' => $id, 'name' => 'Opp ' . $id]);
        $opportunity->setAsFetched();

        return $opportunity;
    }

    /**
     * @template T of Entity
     * @param class-string<T> $class
     * @return T
     */
    private function createActivityEntity(
        string $class,
        string $entityType,
        string $id,
        ?string $parentType,
        ?string $parentId,
    ): Entity {
        /** @var T $entity */
        $entity = new $class($entityType, [
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'parentType' => ['type' => Entity::VARCHAR],
                'parentId' => ['type' => Entity::FOREIGN_ID],
            ],
            'relations' => [],
        ], $this->entityManager);
        $entity->setMultiple([
            'id' => $id,
            'parentType' => $parentType,
            'parentId' => $parentId,
        ]);
        $entity->setAsFetched();

        return $entity;
    }

    private function createDocumentEntity(string $id): Document
    {
        $doc = new Document(Document::ENTITY_TYPE, [
            'attributes' => ['id' => ['type' => Entity::ID]],
            'relations' => [],
        ], $this->entityManager);
        $doc->setMultiple(['id' => $id]);
        $doc->setAsFetched();

        return $doc;
    }

    private function createAttachmentEntity(string $id, string $name, string $type): Attachment
    {
        $att = new Attachment(Attachment::ENTITY_TYPE, [
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'name' => ['type' => Entity::VARCHAR],
                'type' => ['type' => Entity::VARCHAR],
            ],
            'relations' => [],
        ], $this->entityManager);
        $att->setMultiple(['id' => $id, 'name' => $name, 'type' => $type]);
        $att->setAsFetched();

        return $att;
    }

    public function testProcessLinksReparentingAvoidsNarrowSelectAndPushesEmailParentWhere(): void
    {
        $lead = $this->createLeadEntity('lead-reparent-perf');
        $opportunity = $this->createOpportunityEntity('opp-reparent-perf');

        $meeting = $this->createActivityEntity(Meeting::class, Meeting::ENTITY_TYPE, 'm-1', Lead::ENTITY_TYPE, $lead->getId());
        $call = $this->createActivityEntity(Call::class, Call::ENTITY_TYPE, 'c-1', Lead::ENTITY_TYPE, $lead->getId());
        $email = $this->createActivityEntity(Email::class, Email::ENTITY_TYPE, 'e-1', Lead::ENTITY_TYPE, $lead->getId());

        $this->acl->method('checkScope')->willReturn(true);
        $this->acl->method('checkField')->willReturn(true);
        $this->acl->method('checkLink')->willReturn(true);
        $this->acl->method('checkEntityEdit')->willReturn(true);

        $leadService = $this->createMock(RecordService::class);
        $leadService->method('getEntity')->with($lead->getId())->willReturn($lead);
        $opportunityService = $this->createMock(RecordService::class);
        $opportunityService->method('create')->willReturn(new CreateResult($opportunity));

        $this->recordServiceContainer->method('getByClass')->willReturnMap([
            [Lead::class, $leadService],
            [Opportunity::class, $opportunityService],
        ]);

        $capturedEmailWhere = null;
        $selectedLinks = [];

        $leadRepo = $this->createMock(RDBRepository::class);
        $this->configureLeadLockMock($leadRepo, $lead);
        $leadRepo->method('getRelation')->willReturnCallback(
            function (Entity $entity, string $link) use ($meeting, $call, $email, &$capturedEmailWhere, &$selectedLinks): RDBRelation {
                $collection = match ($link) {
                    'meetings' => new EntityCollection([$meeting], Meeting::ENTITY_TYPE),
                    'calls' => new EntityCollection([$call], Call::ENTITY_TYPE),
                    'emails' => new EntityCollection([$email], Email::ENTITY_TYPE),
                    default => new EntityCollection([], $link),
                };

                $builder = $this->createMock(RDBRelationSelectBuilder::class);
                $builder->method('find')->willReturn($collection);

                $rel = $this->createMock(RDBRelation::class);
                $rel->method('select')->willReturnCallback(
                    function (array $cols) use ($builder, $link, &$selectedLinks): RDBRelationSelectBuilder {
                        $selectedLinks[$link] = $cols;

                        return $builder;
                    }
                );
                $rel->method('where')->willReturnCallback(
                    function (array $where) use ($builder, $link, &$capturedEmailWhere): RDBRelationSelectBuilder {
                        if ($link === 'emails') {
                            $capturedEmailWhere = $where;
                        }

                        return $builder;
                    }
                );
                $rel->method('find')->willReturn($collection);

                return $rel;
            }
        );

        $this->entityManager->method('getRDBRepositoryByClass')->willReturnMap([
            [Lead::class, $leadRepo],
        ]);
        $this->streamService->method('checkIsFollowed')->willReturn(false);

        $this->service->convert(
            $lead->getId(),
            Values::create()->with(Opportunity::ENTITY_TYPE, (object) ['name' => 'Deal']),
            new Params(skipDuplicateCheck: true)
        );

        $this->assertArrayNotHasKey('meetings', $selectedLinks, 'Reparenting meetings must load full rows to avoid Event::beforeSave() 1+N reloads.');
        $this->assertArrayNotHasKey('calls', $selectedLinks, 'Reparenting calls must load full rows to avoid Event::beforeSave() 1+N reloads.');
        $this->assertArrayNotHasKey('emails', $selectedLinks, 'Reparenting emails must load full rows instead of narrow partial select.');
        $this->assertSame(
            [
                'parentType' => Lead::ENTITY_TYPE,
                'parentId' => $lead->getId(),
            ],
            $capturedEmailWhere,
            'Emails query must filter parentType/parentId in SQL.'
        );
    }

    public function testDuplicateCheckSkipsEmptyEmailAndPhonePlaceholdersAndAcceptsNumericPhoneItems(): void
    {
        $lead = $this->createLeadEntity('lead-placeholders');
        $leadService = $this->createMock(RecordService::class);
        $leadService->method('getEntity')->with('lead-placeholders')->willReturn($lead);

        $accountDefs = [
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'name' => ['type' => Entity::VARCHAR],
                'emailAddress' => ['type' => Entity::VARCHAR],
                'emailAddressData' => ['type' => Entity::JSON_ARRAY],
                'phoneNumber' => ['type' => Entity::VARCHAR],
                'phoneNumberData' => ['type' => Entity::JSON_ARRAY],
            ],
            'relations' => [],
        ];

        $this->metadata->method('get')->willReturnCallback(
            fn (string|array $key): mixed => match ($key) {
                ['entityDefs', Account::ENTITY_TYPE, 'fields'] => [
                    'name' => ['type' => FieldType::VARCHAR],
                    'emailAddress' => ['type' => FieldType::EMAIL],
                    'phoneNumber' => ['type' => FieldType::PHONE],
                ],
                default => null,
            }
        );

        $accountRepo = $this->createMock(RDBRepository::class);
        $accountRepo->method('getNew')->willReturnCallback(
            fn (): Account => new Account(Account::ENTITY_TYPE, $accountDefs, $this->entityManager)
        );

        $leadRepo = $this->createMock(RDBRepository::class);
        $this->configureLeadLockMock($leadRepo, $lead);
        $this->entityManager->method('getRDBRepositoryByClass')->willReturnMap([
            [Account::class, $accountRepo],
            [Lead::class, $leadRepo],
        ]);

        $capturedEntity = null;
        $createdAccount = $this->createAccountEntity('acc-placeholder-ok');
        $accountService = $this->createMock(RecordService::class);
        $accountService->method('findDuplicates')->willReturnCallback(
            function (Entity $e) use (&$capturedEntity): ?EntityCollection {
                $capturedEntity = $e;

                return null;
            }
        );
        $accountService->method('create')->willReturn(new CreateResult($createdAccount));

        $this->recordServiceContainer->method('getByClass')->willReturnMap([
            [Lead::class, $leadService],
            [Account::class, $accountService],
        ]);

        $this->acl->method('checkEntityEdit')->with($lead)->willReturn(true);
        $this->acl->method('checkScope')->willReturn(true);
        $this->acl->method('checkField')->willReturn(false);
        $this->acl->method('checkLink')->willReturn(false);
        $this->streamService->method('checkIsFollowed')->willReturn(false);

        $records = Values::create()->with(Account::ENTITY_TYPE, (object) [
            'name' => 'Acme',
            'emailAddressData' => [
                (object) ['emailAddress' => ''],
                (object) ['emailAddress' => '   '],
                (object) [],
                (object) ['emailAddress' => '  valid@example.com  ', 'primary' => true],
            ],
            'phoneNumberData' => [
                (object) ['phoneNumber' => ''],
                (object) ['phoneNumber' => '   '],
                (object) ['phoneNumber' => null],
                (object) ['phoneNumber' => 1234567890, 'type' => 'Office'],
            ],
        ]);

        $this->service->convert('lead-placeholders', $records, new Params(skipDuplicateCheck: false));

        $this->assertInstanceOf(Account::class, $capturedEntity);

        $emailData = $capturedEntity->get('emailAddressData');
        $this->assertIsArray($emailData);
        $this->assertCount(1, $emailData, 'Empty/whitespace/null email placeholders must be skipped rather than failing with 400.');
        $this->assertSame('valid@example.com', $emailData[0]->emailAddress);

        $phoneData = $capturedEntity->get('phoneNumberData');
        $this->assertIsArray($phoneData);
        $this->assertCount(1, $phoneData, 'Empty/whitespace/null phone placeholders must be skipped and numeric phone items accepted.');
        $this->assertSame('1234567890', $phoneData[0]->phoneNumber);
    }
}
