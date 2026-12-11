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

namespace tests\unit\Espo\Tools\LeadCapture;

use Closure;
use Espo\Core\Api\Request;
use Espo\Core\Api\RequestWrapper;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\Error;
use Espo\Core\Exceptions\NotFound;
use Espo\Core\Field\DateTime as DateTimeField;
use Espo\Core\FieldValidation\FieldValidationManager;
use Espo\Core\HookManager;
use Espo\Core\Job\JobScheduler;
use Espo\Core\Job\JobSchedulerFactory;
use Espo\Core\Name\Field;
use Espo\Core\ORM\EntityManager;
use Espo\Core\ORM\Helper as OrmHelper;
use Espo\Core\PhoneNumber\Sanitizer as PhoneNumberSanitizer;
use Espo\Core\Record\Service as RecordService;
use Espo\Core\Record\ServiceContainer;
use Espo\Core\Utils\FieldUtil;
use Espo\Core\Utils\Language;
use Espo\Core\Utils\Log;
use Espo\Entities\LeadCapture;
use Espo\Entities\LeadCaptureLogRecord;
use Espo\Entities\UniqueId;
use Espo\Modules\Crm\Entities\Lead;
use Espo\Modules\Crm\Tools\Campaign\LogService as CampaignService;
use Espo\ORM\Entity;
use Espo\ORM\Repository\RDBRepository;
use Espo\ORM\Repository\RDBSelectBuilder;
use Espo\ORM\TransactionManager;
use Espo\Tools\Captcha\Checker as CaptchaChecker;
use Espo\Tools\LeadCapture\Api\PostForm;
use Espo\Tools\LeadCapture\CaptureService;
use Espo\Tools\LeadCapture\ConfirmResult;
use Espo\Tools\LeadCapture\FormResult;
use Espo\Tools\Pipeline\MetadataProvider as PipelineMetadataProvider;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Factory\StreamFactory;
use stdClass;

class LeadCaptureSecurityTest extends TestCase
{
    private EntityManager&MockObject $entityManager;
    private FieldUtil&MockObject $fieldUtil;
    private Language&MockObject $defaultLanguage;
    private HookManager&MockObject $hookManager;
    private Log&MockObject $log;
    private FieldValidationManager&MockObject $fieldValidationManager;
    private JobSchedulerFactory&MockObject $jobSchedulerFactory;
    private CampaignService&MockObject $campaignService;
    private PhoneNumberSanitizer&MockObject $phoneNumberSanitizer;
    private ServiceContainer&MockObject $serviceContainer;
    private CaptchaChecker&MockObject $captchaChecker;
    private PipelineMetadataProvider&MockObject $pipelineMetadataProvider;
    private CaptureService $service;

    protected function setUp(): void
    {
        $this->entityManager = $this->createMock(EntityManager::class);
        $this->fieldUtil = $this->createMock(FieldUtil::class);
        $this->defaultLanguage = $this->createMock(Language::class);
        $this->hookManager = $this->createMock(HookManager::class);
        $this->log = $this->createMock(Log::class);
        $this->fieldValidationManager = $this->createMock(FieldValidationManager::class);
        $this->jobSchedulerFactory = $this->createMock(JobSchedulerFactory::class);
        $this->campaignService = $this->createMock(CampaignService::class);
        $this->phoneNumberSanitizer = $this->createMock(PhoneNumberSanitizer::class);
        $this->serviceContainer = $this->createMock(ServiceContainer::class);
        $this->captchaChecker = $this->createMock(CaptchaChecker::class);
        $this->pipelineMetadataProvider = $this->createMock(PipelineMetadataProvider::class);

        $this->service = new CaptureService(
            $this->entityManager,
            $this->fieldUtil,
            $this->defaultLanguage,
            $this->hookManager,
            $this->log,
            $this->fieldValidationManager,
            $this->jobSchedulerFactory,
            $this->campaignService,
            $this->phoneNumberSanitizer,
            $this->serviceContainer,
            $this->captchaChecker,
            $this->pipelineMetadataProvider,
        );
    }

    /**
     * @param array<string, mixed> $overrides
     */
    private function createLeadCaptureMock(array $overrides = []): LeadCapture&MockObject
    {
        $defaults = [
            'id' => 'lc-1',
            'name' => 'Web Lead Form',
            'isActive' => true,
            'formEnabled' => true,
            'formCaptcha' => false,
            'apiKey' => 'valid-api-key',
            'formId' => 'valid-form-id',
            'fieldList' => ['firstName', 'emailAddress'],
            'optInConfirmation' => false,
            'optInConfirmationEmailTemplateId' => 'tpl-1',
            'optInConfirmationLifetime' => 100,
            'optInConfirmationSuccessMessage' => 'Confirmed!',
            'createLeadBeforeOptInConfirmation' => false,
            'skipOptInConfirmationIfSubscribed' => false,
            'duplicateCheck' => false,
            'subscribeToTargetList' => false,
            'subscribeContactToTargetList' => false,
            'targetListId' => null,
            'targetTeamId' => null,
            'campaignId' => null,
            'leadSource' => null,
            'phoneNumberCountry' => null,
            'formSuccessRedirectUrl' => 'https://example.com/thanks',
            'pipeline' => null,
        ];

        $cfg = array_merge($defaults, $overrides);

        $leadCapture = $this->createMock(LeadCapture::class);
        $leadCapture->method('getId')->willReturn($cfg['id']);
        $leadCapture->method('getName')->willReturn($cfg['name']);
        $leadCapture->method('isActive')->willReturn($cfg['isActive']);
        $leadCapture->method('hasFormEnabled')->willReturn($cfg['formEnabled']);
        $leadCapture->method('hasFormCaptcha')->willReturn($cfg['formCaptcha']);
        $leadCapture->method('getApiKey')->willReturn($cfg['apiKey']);
        $leadCapture->method('getFormId')->willReturn($cfg['formId']);
        $leadCapture->method('getFieldList')->willReturn($cfg['fieldList']);
        $leadCapture->method('optInConfirmation')->willReturn($cfg['optInConfirmation']);
        $leadCapture->method('getOptInConfirmationEmailTemplateId')
            ->willReturn($cfg['optInConfirmationEmailTemplateId']);
        $leadCapture->method('getOptInConfirmationLifetime')->willReturn($cfg['optInConfirmationLifetime']);
        $leadCapture->method('getOptInConfirmationSuccessMessage')
            ->willReturn($cfg['optInConfirmationSuccessMessage']);
        $leadCapture->method('createLeadBeforeOptInConfirmation')
            ->willReturn($cfg['createLeadBeforeOptInConfirmation']);
        $leadCapture->method('skipOptInConfirmationIfSubscribed')
            ->willReturn($cfg['skipOptInConfirmationIfSubscribed']);
        $leadCapture->method('duplicateCheck')->willReturn($cfg['duplicateCheck']);
        $leadCapture->method('subscribeToTargetList')->willReturn($cfg['subscribeToTargetList']);
        $leadCapture->method('subscribeContactToTargetList')->willReturn($cfg['subscribeContactToTargetList']);
        $leadCapture->method('getTargetListId')->willReturn($cfg['targetListId']);
        $leadCapture->method('getTargetTeamId')->willReturn($cfg['targetTeamId']);
        $leadCapture->method('getCampaignId')->willReturn($cfg['campaignId']);
        $leadCapture->method('getLeadSource')->willReturn($cfg['leadSource']);
        $leadCapture->method('getPhoneNumberCountry')->willReturn($cfg['phoneNumberCountry']);
        $leadCapture->method('getFormSuccessRedirectUrl')->willReturn($cfg['formSuccessRedirectUrl']);
        $leadCapture->method('getPipeline')->willReturn($cfg['pipeline']);
        $leadCapture->method('isFieldRequired')->willReturn(false);

        return $leadCapture;
    }

    private function createJsonRequest(
        string $body,
        ?string $routeId = 'form-1',
        ?string $captchaToken = null,
        string $contentType = 'application/json',
    ): RequestWrapper {
        $psr7 = (new ServerRequestFactory())
            ->createServerRequest('POST', '/LeadCapture/form/' . ($routeId ?? ''))
            ->withHeader('Content-Type', $contentType)
            ->withBody((new StreamFactory())->createStream($body));

        if ($captchaToken !== null) {
            $psr7 = $psr7->withHeader('X-Captcha-Token', $captchaToken);
        }

        $routeParams = $routeId !== null ? ['id' => $routeId] : [];

        return new RequestWrapper($psr7, '', $routeParams);
    }

    private function createLeadMock(
        string $id = 'lead-1',
        ?string $emailAddress = null,
        bool $isNew = true,
    ): Lead&MockObject {
        $lead = $this->getMockBuilder(Lead::class)
            ->setConstructorArgs([
                Lead::ENTITY_TYPE,
                ['fields' => []],
                $this->entityManager,
                $this->createMock(OrmHelper::class),
            ])
            ->onlyMethods(['getId', 'hasId', 'isNew', 'set', 'getEmailAddress', 'getPhoneNumber'])
            ->getMock();

        $lead->method('getId')->willReturn($id);
        $lead->method('hasId')->willReturn(true);
        $lead->method('isNew')->willReturn($isNew);
        $lead->method('getEmailAddress')->willReturn($emailAddress);
        $lead->method('getPhoneNumber')->willReturn(null);

        return $lead;
    }

    private function createUniqueIdMock(
        mixed $data,
        ?string $targetType = null,
        ?DateTimeField $terminateAt = null,
    ): UniqueId&MockObject {
        $uniqueId = $this->createMock(UniqueId::class);
        $uniqueId->method('has')->willReturnCallback(fn (string $attr): bool => $attr === 'data');
        $uniqueId->method('get')->willReturnCallback(
            function (string $attr) use ($data, $targetType): mixed {
                if ($attr === 'data') {
                    return $data;
                }

                if ($attr === 'targetType') {
                    return $targetType;
                }

                return null;
            }
        );

        if ($data instanceof stdClass) {
            $uniqueId->method('getData')->willReturn($data);
        }

        $uniqueId->method('getTerminateAt')->willReturn($terminateAt ?? DateTimeField::createNow()->addHours(1));
        $uniqueId->method('set')->willReturnSelf();

        return $uniqueId;
    }

    private function configureLeadCreationPipeline(
        (Lead&MockObject)|null $lead = null,
        (LeadCaptureLogRecord&MockObject)|null $logRecord = null,
    ): void {
        $lead ??= $this->createLeadMock();

        $leadRepo = $this->createMock(RDBRepository::class);
        $leadRepo->method('getNew')->willReturn($lead);

        $recordService = $this->createMock(RecordService::class);
        $this->serviceContainer->method('getByClass')->with(Lead::class)->willReturn($recordService);

        $this->pipelineMetadataProvider->method('isEnabled')->willReturn(false);

        $logRecord ??= $this->createMock(LeadCaptureLogRecord::class);

        $this->entityManager->method('getNewEntity')
            ->willReturnCallback(function (string $entityType) use ($logRecord) {
                if ($entityType === LeadCaptureLogRecord::ENTITY_TYPE) {
                    return $logRecord;
                }

                return $this->createMock(UniqueId::class);
            });

        $this->entityManager->method('getRDBRepositoryByClass')
            ->willReturnCallback(function (string $className) use ($leadRepo) {
                if ($className === Lead::class) {
                    return $leadRepo;
                }

                return $this->createMock(RDBRepository::class);
            });
    }

    // -------------------------------------------------------------------------
    // Defect 1: Disabled Web Form Bypass, Empty/Untrimmed Keys, Error Messages
    // -------------------------------------------------------------------------

    public function testCaptureFormFiltersFormEnabledInQueryAndRejectsDisabledForm(): void
    {
        $disabledLeadCapture = $this->createLeadCaptureMock([
            'isActive' => true,
            'formEnabled' => false,
            'formCaptcha' => true,
        ]);

        $capturedWhere = null;

        $selectBuilder = $this->createMock(RDBSelectBuilder::class);
        $selectBuilder->expects($this->once())
            ->method('findOne')
            ->willReturn($disabledLeadCapture);

        $repo = $this->createMock(RDBRepository::class);
        $repo->expects($this->once())
            ->method('where')
            ->willReturnCallback(function (array $clause) use (&$capturedWhere, $selectBuilder) {
                $capturedWhere = $clause;

                return $selectBuilder;
            });

        $this->entityManager->expects($this->once())
            ->method('getRDBRepositoryByClass')
            ->with(LeadCapture::class)
            ->willReturn($repo);

        // Must fail BEFORE captcha and BEFORE lead creation/saving.
        $this->captchaChecker->expects($this->never())->method('check');
        $this->entityManager->expects($this->never())->method('saveEntity');

        try {
            $this->service->captureForm('disabled-form-id', (object) ['firstName' => 'Attacker'], 'tok');
            $this->fail('Expected NotFound for disabled web form.');
        } catch (NotFound $e) {
            $this->assertSame('Form ID is not valid.', $e->getMessage());
        }

        $this->assertSame(
            [
                'formId' => 'disabled-form-id',
                'isActive' => true,
                'formEnabled' => true,
            ],
            $capturedWhere,
        );
    }

    public function testCaptureFormRejectsInactiveLeadCaptureDefensively(): void
    {
        $inactiveLeadCapture = $this->createLeadCaptureMock([
            'isActive' => false,
            'formEnabled' => true,
            'formCaptcha' => true,
        ]);

        $selectBuilder = $this->createMock(RDBSelectBuilder::class);
        $selectBuilder->method('findOne')->willReturn($inactiveLeadCapture);

        $repo = $this->createMock(RDBRepository::class);
        $repo->method('where')->willReturn($selectBuilder);

        $this->entityManager->method('getRDBRepositoryByClass')
            ->with(LeadCapture::class)
            ->willReturn($repo);

        $this->captchaChecker->expects($this->never())->method('check');
        $this->entityManager->expects($this->never())->method('saveEntity');

        $this->expectException(NotFound::class);
        $this->expectExceptionMessage('Form ID is not valid.');

        $this->service->captureForm('inactive-form-id', (object) ['firstName' => 'Alice'], 'tok');
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidIdentifierProvider(): iterable
    {
        yield 'empty' => [''];
        yield 'spaces only' => ['   '];
        yield 'leading space' => [' valid-id'];
        yield 'trailing space' => ['valid-id '];
        yield 'surrounding whitespace' => ["\tvalid-id\n"];
    }

    #[DataProvider('invalidIdentifierProvider')]
    public function testCaptureFormRejectsEmptyOrUntrimmedFormIdBeforeDbQuery(string $badFormId): void
    {
        $this->entityManager->expects($this->never())->method('getRDBRepositoryByClass');
        $this->captchaChecker->expects($this->never())->method('check');

        $this->expectException(NotFound::class);
        $this->expectExceptionMessage('Form ID is not valid.');

        $this->service->captureForm($badFormId, (object) ['firstName' => 'Alice']);
    }

    #[DataProvider('invalidIdentifierProvider')]
    public function testCaptureRejectsEmptyOrUntrimmedApiKeyBeforeDbQuery(string $badApiKey): void
    {
        $this->entityManager->expects($this->never())->method('getRDBRepositoryByClass');

        $this->expectException(NotFound::class);
        $this->expectExceptionMessage('API key is not valid.');

        $this->service->capture($badApiKey, (object) ['firstName' => 'Alice']);
    }

    public function testGetLeadCaptureThrowsCorrectApiKeyNotFoundMessage(): void
    {
        $selectBuilder = $this->createMock(RDBSelectBuilder::class);
        $selectBuilder->method('findOne')->willReturn(null);

        $repo = $this->createMock(RDBRepository::class);
        $repo->method('where')->willReturn($selectBuilder);

        $this->entityManager->method('getRDBRepositoryByClass')
            ->with(LeadCapture::class)
            ->willReturn($repo);

        $this->expectException(NotFound::class);
        $this->expectExceptionMessage('API key is not valid.');

        $this->service->capture('nonexistent-api-key', (object) ['firstName' => 'Alice']);
    }

    public function testGetLeadCaptureByFormIdThrowsCorrectFormIdNotFoundMessage(): void
    {
        $selectBuilder = $this->createMock(RDBSelectBuilder::class);
        $selectBuilder->method('findOne')->willReturn(null);

        $repo = $this->createMock(RDBRepository::class);
        $repo->method('where')->willReturn($selectBuilder);

        $this->entityManager->method('getRDBRepositoryByClass')
            ->with(LeadCapture::class)
            ->willReturn($repo);

        $this->expectException(NotFound::class);
        $this->expectExceptionMessage('Form ID is not valid.');

        $this->service->captureForm('nonexistent-form-id', (object) ['firstName' => 'Alice']);
    }

    // -------------------------------------------------------------------------
    // Defect 2: Inactive LeadCapture Opt-In Bypass & Concurrent Double-Confirm
    // -------------------------------------------------------------------------

    #[DataProvider('invalidIdentifierProvider')]
    public function testConfirmOptInRejectsEmptyOrUntrimmedIdBeforeDbQuery(string $badId): void
    {
        $this->entityManager->expects($this->never())->method('getRDBRepository');

        $this->expectException(NotFound::class);

        $this->service->confirmOptIn($badId);
    }

    public function testConfirmOptInRejectsInactiveLeadCapture(): void
    {
        $uniqueIdData = (object) [
            'leadCaptureId' => 'lc-disabled',
            'data' => (object) ['firstName' => 'Alice', 'emailAddress' => 'alice@example.com'],
            'leadId' => null,
            'isLogged' => false,
        ];

        $uniqueId = $this->createUniqueIdMock($uniqueIdData);

        $selectBuilder = $this->createMock(RDBSelectBuilder::class);
        $selectBuilder->method('findOne')->willReturn($uniqueId);

        $uniqueIdRepo = $this->createMock(RDBRepository::class);
        $uniqueIdRepo->method('where')->with(['name' => 'valid-uid'])->willReturn($selectBuilder);

        $this->entityManager->method('getRDBRepository')
            ->with(UniqueId::ENTITY_TYPE)
            ->willReturn($uniqueIdRepo);

        $inactiveLeadCapture = $this->createLeadCaptureMock([
            'id' => 'lc-disabled',
            'isActive' => false,
        ]);

        $this->entityManager->method('getEntityById')
            ->with(LeadCapture::ENTITY_TYPE, 'lc-disabled')
            ->willReturn($inactiveLeadCapture);

        $this->entityManager->expects($this->never())->method('saveEntity');
        $this->hookManager->expects($this->never())->method('process');

        $this->expectException(NotFound::class);

        $this->service->confirmOptIn('valid-uid');
    }

    public function testConfirmOptInRejectsMissingLeadCaptureWithNotFound(): void
    {
        $uniqueIdData = (object) [
            'leadCaptureId' => 'lc-deleted',
            'data' => (object) ['firstName' => 'Alice'],
            'leadId' => null,
            'isLogged' => false,
        ];

        $uniqueId = $this->createUniqueIdMock($uniqueIdData);

        $selectBuilder = $this->createMock(RDBSelectBuilder::class);
        $selectBuilder->method('findOne')->willReturn($uniqueId);

        $uniqueIdRepo = $this->createMock(RDBRepository::class);
        $uniqueIdRepo->method('where')->with(['name' => 'valid-uid'])->willReturn($selectBuilder);

        $this->entityManager->method('getRDBRepository')
            ->with(UniqueId::ENTITY_TYPE)
            ->willReturn($uniqueIdRepo);

        $this->entityManager->method('getEntityById')
            ->with(LeadCapture::ENTITY_TYPE, 'lc-deleted')
            ->willReturn(null);

        $this->expectException(NotFound::class);

        $this->service->confirmOptIn('valid-uid');
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function malformedUniqueIdDataProvider(): iterable
    {
        yield 'raw data is string' => ['not-an-object'];
        yield 'raw data is array' => [['leadCaptureId' => 'lc-1']];
        yield 'raw data is int' => [42];
        yield 'nested data is array' => [(object) [
            'leadCaptureId' => 'lc-1',
            'data' => ['firstName' => 'Alice'],
            'leadId' => null,
            'isLogged' => false,
        ]];
        yield 'nested data is string' => [(object) [
            'leadCaptureId' => 'lc-1',
            'data' => 'bad',
            'leadId' => null,
            'isLogged' => false,
        ]];
        yield 'leadCaptureId is array' => [(object) [
            'leadCaptureId' => ['lc-1'],
            'data' => (object) ['firstName' => 'Alice'],
            'leadId' => null,
            'isLogged' => false,
        ]];
        yield 'leadCaptureId is int' => [(object) [
            'leadCaptureId' => 123,
            'data' => (object) ['firstName' => 'Alice'],
            'leadId' => null,
            'isLogged' => false,
        ]];
        yield 'leadCaptureId is untrimmed' => [(object) [
            'leadCaptureId' => ' lc-1 ',
            'data' => (object) ['firstName' => 'Alice'],
            'leadId' => null,
            'isLogged' => false,
        ]];
        yield 'leadId is empty string' => [(object) [
            'leadCaptureId' => 'lc-1',
            'data' => (object) ['firstName' => 'Alice'],
            'leadId' => '',
            'isLogged' => false,
        ]];
        yield 'leadId is array' => [(object) [
            'leadCaptureId' => 'lc-1',
            'data' => (object) ['firstName' => 'Alice'],
            'leadId' => ['lead-1'],
            'isLogged' => false,
        ]];
        yield 'leadId is untrimmed' => [(object) [
            'leadCaptureId' => 'lc-1',
            'data' => (object) ['firstName' => 'Alice'],
            'leadId' => ' lead-1 ',
            'isLogged' => false,
        ]];
        yield 'isLogged is string' => [(object) [
            'leadCaptureId' => 'lc-1',
            'data' => (object) ['firstName' => 'Alice'],
            'leadId' => null,
            'isLogged' => 'yes',
        ]];
        yield 'isLogged is int' => [(object) [
            'leadCaptureId' => 'lc-1',
            'data' => (object) ['firstName' => 'Alice'],
            'leadId' => null,
            'isLogged' => 1,
        ]];
        yield 'isProcessed is string' => [(object) [
            'leadCaptureId' => 'lc-1',
            'data' => (object) ['firstName' => 'Alice'],
            'leadId' => null,
            'isLogged' => false,
            'isProcessed' => 'yes',
        ]];
    }

    #[DataProvider('malformedUniqueIdDataProvider')]
    public function testConfirmOptInRejectsMalformedUniqueIdDataTypes(mixed $rawData): void
    {
        $uniqueId = $this->createUniqueIdMock($rawData);

        $selectBuilder = $this->createMock(RDBSelectBuilder::class);
        $selectBuilder->method('findOne')->willReturn($uniqueId);

        $uniqueIdRepo = $this->createMock(RDBRepository::class);
        $uniqueIdRepo->method('where')->with(['name' => 'uid-malformed'])->willReturn($selectBuilder);

        $this->entityManager->method('getRDBRepository')
            ->with(UniqueId::ENTITY_TYPE)
            ->willReturn($uniqueIdRepo);

        $this->entityManager->expects($this->never())->method('saveEntity');

        $this->expectException(Error::class);

        $this->service->confirmOptIn('uid-malformed');
    }

    public function testConfirmOptInReturnsExpiredUsingDateTimeTimestamp(): void
    {
        $uniqueIdData = (object) [
            'leadCaptureId' => 'lc-1',
            'data' => (object) ['firstName' => 'Alice'],
            'leadId' => null,
            'isLogged' => false,
        ];

        $uniqueId = $this->createUniqueIdMock(
            $uniqueIdData,
            null,
            DateTimeField::createNow()->addHours(-1),
        );

        $selectBuilder = $this->createMock(RDBSelectBuilder::class);
        $selectBuilder->method('findOne')->willReturn($uniqueId);

        $uniqueIdRepo = $this->createMock(RDBRepository::class);
        $uniqueIdRepo->method('where')->with(['name' => 'uid-expired'])->willReturn($selectBuilder);

        $this->entityManager->method('getRDBRepository')
            ->with(UniqueId::ENTITY_TYPE)
            ->willReturn($uniqueIdRepo);

        $this->defaultLanguage->method('translateLabel')
            ->with('optInConfirmationExpired', 'messages', LeadCapture::ENTITY_TYPE)
            ->willReturn('Expired');

        $this->entityManager->expects($this->never())->method('getTransactionManager');
        $this->entityManager->expects($this->never())->method('saveEntity');

        $result = $this->service->confirmOptIn('uid-expired');

        $this->assertSame(ConfirmResult::STATUS_EXPIRED, $result->getStatus());
        $this->assertSame('Expired', $result->getMessage());
    }

    public function testConfirmOptInPreventsConcurrentDoubleConfirmReplayWithTransactionAndForUpdate(): void
    {
        // Shared backing state representing the UniqueId row in the DB.
        $dbStateProcessed = false;

        $makeUniqueIdSnapshot = function (bool $isProcessed): UniqueId&MockObject {
            $dataObj = (object) [
                'leadCaptureId' => 'lc-1',
                'data' => (object) ['firstName' => 'Alice'],
                'leadId' => null,
                'isLogged' => false,
                'isProcessed' => $isProcessed,
            ];

            $uid = $this->createMock(UniqueId::class);
            $uid->method('has')->willReturnCallback(fn (string $attr): bool => $attr === 'data');
            $uid->method('get')->willReturnCallback(
                function (string $attr) use (&$dataObj): mixed {
                    if ($attr === 'data') {
                        return $dataObj;
                    }

                    if ($attr === 'targetType') {
                        return LeadCapture::ENTITY_TYPE;
                    }

                    return null;
                }
            );
            $uid->method('getData')->willReturnCallback(fn () => $dataObj);
            $uid->method('getTerminateAt')->willReturn(DateTimeField::createNow()->addHours(2));
            $uid->method('set')->willReturnCallback(function (string $attr, mixed $val) use (&$dataObj, $uid) {
                if ($attr === 'data' && $val instanceof stdClass) {
                    $dataObj = $val;
                }

                return $uid;
            });

            return $uid;
        };

        $forUpdateCalls = 0;
        $transactionRuns = 0;

        $transactionManager = $this->createMock(TransactionManager::class);
        $transactionManager->method('run')
            ->willReturnCallback(function (Closure $fn) use (&$transactionRuns) {
                $transactionRuns++;

                return $fn();
            });

        $this->entityManager->method('getTransactionManager')->willReturn($transactionManager);

        $uniqueIdRepo = $this->createMock(RDBRepository::class);
        $uniqueIdRepo->method('where')
            ->with(['name' => 'race-uid'])
            ->willReturnCallback(function () use (
                $makeUniqueIdSnapshot,
                &$dbStateProcessed,
                &$forUpdateCalls
            ) {
                // Non-locking read simulates stale snapshot before Request 1 commits!
                $unlockedBuilder = $this->createMock(RDBSelectBuilder::class);
                $unlockedBuilder->method('findOne')
                    ->willReturnCallback(fn () => $makeUniqueIdSnapshot(false));

                // Locking FOR UPDATE read always sees the latest committed state!
                $lockedBuilder = $this->createMock(RDBSelectBuilder::class);
                $lockedBuilder->method('findOne')
                    ->willReturnCallback(fn () => $makeUniqueIdSnapshot($dbStateProcessed));

                $unlockedBuilder->method('forUpdate')
                    ->willReturnCallback(function () use (&$forUpdateCalls, $lockedBuilder) {
                        $forUpdateCalls++;

                        return $lockedBuilder;
                    });

                return $unlockedBuilder;
            });

        $this->entityManager->method('getRDBRepository')
            ->with(UniqueId::ENTITY_TYPE)
            ->willReturn($uniqueIdRepo);

        $activeLeadCapture = $this->createLeadCaptureMock([
            'id' => 'lc-1',
            'name' => 'My Form',
            'isActive' => true,
            'fieldList' => ['firstName'],
            'optInConfirmationSuccessMessage' => 'Thank you!',
        ]);

        $this->entityManager->method('getEntityById')
            ->with(LeadCapture::ENTITY_TYPE, 'lc-1')
            ->willReturn($activeLeadCapture);

        $this->fieldUtil->method('getActualAttributeList')
            ->with(Lead::ENTITY_TYPE, 'firstName')
            ->willReturn(['firstName']);

        $lead = $this->createLeadMock();

        $logRecord = $this->createMock(LeadCaptureLogRecord::class);

        $this->configureLeadCreationPipeline($lead, $logRecord);

        $leadSaveCount = 0;
        $uniqueIdSaveCount = 0;

        $this->entityManager->method('saveEntity')
            ->willReturnCallback(function (object $entity) use (
                $lead,
                &$leadSaveCount,
                &$uniqueIdSaveCount,
                &$dbStateProcessed
            ) {
                if ($entity === $lead) {
                    $leadSaveCount++;
                } elseif ($entity instanceof UniqueId) {
                    $uniqueIdSaveCount++;
                    $savedData = $entity->get('data');

                    if ($savedData instanceof stdClass && !empty($savedData->isProcessed)) {
                        $dbStateProcessed = true;
                    }
                }

                return 'saved-id';
            });

        // Request 1 confirms first.
        $result1 = $this->service->confirmOptIn('race-uid');

        // Request 2 simulates a concurrent request whose pre-lock read also saw isProcessed=false,
        // then acquires the FOR UPDATE lock AFTER Request 1 committed isProcessed=true.
        $result2 = $this->service->confirmOptIn('race-uid');

        $this->assertSame(ConfirmResult::STATUS_SUCCESS, $result1->getStatus());
        $this->assertSame(ConfirmResult::STATUS_SUCCESS, $result2->getStatus());
        $this->assertSame(2, $transactionRuns, 'Both concurrent requests must enter transaction.');
        $this->assertSame(2, $forUpdateCalls, 'Both concurrent requests must lock UniqueId row via forUpdate().');
        $this->assertSame(1, $leadSaveCount, 'Lead must be created ONLY ONCE across concurrent replays.');
        $this->assertSame(1, $uniqueIdSaveCount, 'UniqueId must be marked processed ONLY ONCE.');
    }

    // -------------------------------------------------------------------------
    // Defect 3: filterData(), unsetAttributes(), captchaToken, emailAddress, description
    // -------------------------------------------------------------------------

    /**
     * @return iterable<string, array{?string}>
     */
    public static function blankCaptchaTokenProvider(): iterable
    {
        yield 'null token' => [null];
        yield 'empty token' => [''];
        yield 'spaces only token' => ['   '];
        yield 'tabs and newlines token' => ["\t\r\n "];
    }

    #[DataProvider('blankCaptchaTokenProvider')]
    public function testCaptureFormPassesEmptyStringToCaptchaCheckerForMissingOrWhitespaceToken(
        ?string $token,
    ): void {
        $leadCapture = $this->createLeadCaptureMock([
            'isActive' => true,
            'formEnabled' => true,
            'formCaptcha' => true,
            'apiKey' => 'api-key-1',
        ]);

        $selectBuilder = $this->createMock(RDBSelectBuilder::class);
        $selectBuilder->method('findOne')->willReturn($leadCapture);

        $repo = $this->createMock(RDBRepository::class);
        $repo->method('where')->willReturn($selectBuilder);

        $this->entityManager->method('getRDBRepositoryByClass')
            ->with(LeadCapture::class)
            ->willReturn($repo);

        $this->captchaChecker->expects($this->once())
            ->method('check')
            ->with('', 'leadCaptureSubmit')
            ->willThrowException(new BadRequest('No captcha token.'));

        $this->entityManager->expects($this->never())->method('saveEntity');

        $this->expectException(BadRequest::class);

        $this->service->captureForm('valid-form-id', (object) ['firstName' => 'Alice'], $token);
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function invalidOptInEmailProvider(): iterable
    {
        yield 'array payload' => [['evil@example.com']];
        yield 'object payload' => [(object) ['address' => 'evil@example.com']];
        yield 'int payload' => [12345];
        yield 'bool true payload' => [true];
        yield 'whitespace only' => ['   '];
        yield 'empty string' => [''];
    }

    #[DataProvider('invalidOptInEmailProvider')]
    public function testCaptureOptInRejectsNonStringOrWhitespaceEmailAddress(mixed $badEmail): void
    {
        $leadCapture = $this->createLeadCaptureMock([
            'isActive' => true,
            'optInConfirmation' => true,
            'optInConfirmationEmailTemplateId' => 'tpl-1',
            'fieldList' => ['firstName', 'emailAddress'],
        ]);

        $selectBuilder = $this->createMock(RDBSelectBuilder::class);
        $selectBuilder->method('findOne')->willReturn($leadCapture);

        $repo = $this->createMock(RDBRepository::class);
        $repo->method('where')->willReturn($selectBuilder);

        $this->entityManager->method('getRDBRepositoryByClass')
            ->with(LeadCapture::class)
            ->willReturn($repo);

        $this->fieldUtil->method('getActualAttributeList')
            ->willReturnMap([
                [Lead::ENTITY_TYPE, 'firstName', ['firstName']],
                [
                    Lead::ENTITY_TYPE,
                    'emailAddress',
                    ['emailAddressIsOptedOut', 'emailAddressIsInvalid', 'emailAddress', 'emailAddressData'],
                ],
            ]);

        $this->entityManager->expects($this->never())->method('saveEntity');
        $this->jobSchedulerFactory->expects($this->never())->method('create');

        $this->expectException(Error::class);
        $this->expectExceptionMessage('LeadCapture: No emailAddress passed in the payload.');

        $this->service->capture('valid-api-key', (object) [
            'firstName' => 'Alice',
            'emailAddress' => $badEmail,
        ]);
    }

    public function testFilterDataStripsUntrustedEmailAndPhoneAttributesBeforeStoringInUniqueIdAndLogs(): void
    {
        $leadCapture = $this->createLeadCaptureMock([
            'isActive' => true,
            'optInConfirmation' => true,
            'optInConfirmationEmailTemplateId' => 'tpl-1',
            'createLeadBeforeOptInConfirmation' => true,
            'fieldList' => ['firstName', 'emailAddress', 'phoneNumber'],
        ]);

        $lead = $this->createLeadMock('lead-1', 'alice@example.com');

        $leadRepo = $this->createMock(RDBRepository::class);
        $leadRepo->method('getNew')->willReturn($lead);

        $lcSelectBuilder = $this->createMock(RDBSelectBuilder::class);
        $lcSelectBuilder->method('findOne')->willReturn($leadCapture);

        $lcRepo = $this->createMock(RDBRepository::class);
        $lcRepo->method('where')->willReturn($lcSelectBuilder);

        $this->entityManager->method('getRDBRepositoryByClass')
            ->willReturnCallback(function (string $className) use ($lcRepo, $leadRepo) {
                if ($className === LeadCapture::class) {
                    return $lcRepo;
                }

                return $leadRepo;
            });

        $this->fieldUtil->method('getActualAttributeList')
            ->willReturnMap([
                [Lead::ENTITY_TYPE, 'firstName', ['firstName']],
                [
                    Lead::ENTITY_TYPE,
                    'emailAddress',
                    ['emailAddressIsOptedOut', 'emailAddressIsInvalid', 'emailAddress', 'emailAddressData'],
                ],
                [
                    Lead::ENTITY_TYPE,
                    'phoneNumber',
                    ['phoneNumberIsOptedOut', 'phoneNumberIsInvalid', 'phoneNumber', 'phoneNumberData'],
                ],
            ]);

        $this->phoneNumberSanitizer->method('sanitize')->willReturnArgument(0);

        // Verify sanitizeInput receives data ALREADY stripped of untrusted email/phone internal attributes!
        $sanitizedInputSnapshot = null;
        $recordService = $this->createMock(RecordService::class);
        $recordService->expects($this->once())
            ->method('sanitizeInput')
            ->willReturnCallback(function (stdClass $input) use (&$sanitizedInputSnapshot): void {
                $sanitizedInputSnapshot = clone $input;
            });

        $this->serviceContainer->method('getByClass')->with(Lead::class)->willReturn($recordService);
        $this->pipelineMetadataProvider->method('isEnabled')->willReturn(false);

        $capturedUniqueIdPayload = null;
        $capturedLogPayload = null;

        $uniqueId = $this->createMock(UniqueId::class);
        $uniqueId->method('getIdValue')->willReturn('uid-new');
        $uniqueId->method('set')->willReturnCallback(function (mixed $arg) use (&$capturedUniqueIdPayload, $uniqueId) {
            if (is_array($arg) && isset($arg['data']) && $arg['data'] instanceof stdClass) {
                $capturedUniqueIdPayload = clone $arg['data']->data;
            }

            return $uniqueId;
        });

        $logRecord = $this->createMock(LeadCaptureLogRecord::class);
        $logRecord->method('set')->willReturnCallback(function (mixed $arg) use (&$capturedLogPayload, $logRecord) {
            if (is_array($arg) && isset($arg['data']) && $arg['data'] instanceof stdClass) {
                $capturedLogPayload = clone $arg['data'];
            }

            return $logRecord;
        });

        $this->entityManager->method('getNewEntity')
            ->willReturnMap([
                [UniqueId::ENTITY_TYPE, $uniqueId],
                [LeadCaptureLogRecord::ENTITY_TYPE, $logRecord],
            ]);

        $scheduler = $this->createMock(JobScheduler::class);
        $scheduler->method('setClassName')->willReturnSelf();
        $scheduler->method('setData')->willReturnSelf();
        $scheduler->method('setQueue')->willReturnSelf();
        $this->jobSchedulerFactory->method('create')->willReturn($scheduler);

        $payload = (object) [
            'firstName' => 'Alice',
            'emailAddress' => 'alice@example.com',
            'emailAddressData' => [(object) ['emailAddress' => 'injected@evil.com', 'primary' => true]],
            'emailAddressIsInvalid' => true,
            'emailAddressIsOptedOut' => true,
            'phoneNumber' => '+15551234567',
            'phoneNumberData' => [(object) ['phoneNumber' => '+15559999999', 'primary' => true]],
            'phoneNumberIsInvalid' => true,
            'phoneNumberIsOptedOut' => true,
            'assignedUserId' => 'admin-id',
            '0' => 'numeric-key-trick',
        ];

        $this->service->capture('valid-api-key', $payload);

        $forbiddenKeys = [
            'emailAddressData',
            'emailAddressIsInvalid',
            'emailAddressIsOptedOut',
            'phoneNumberData',
            'phoneNumberIsInvalid',
            'phoneNumberIsOptedOut',
            'assignedUserId',
            '0',
        ];

        $this->assertInstanceOf(stdClass::class, $sanitizedInputSnapshot);
        $this->assertInstanceOf(stdClass::class, $capturedUniqueIdPayload);
        $this->assertInstanceOf(stdClass::class, $capturedLogPayload);

        foreach ($forbiddenKeys as $forbiddenKey) {
            $this->assertFalse(
                property_exists($sanitizedInputSnapshot, $forbiddenKey),
                "sanitizeInput must NOT receive untrusted attribute '$forbiddenKey'.",
            );
            $this->assertFalse(
                property_exists($capturedUniqueIdPayload, $forbiddenKey),
                "UniqueId.data must NOT store untrusted attribute '$forbiddenKey'.",
            );
            $this->assertFalse(
                property_exists($capturedLogPayload, $forbiddenKey),
                "LeadCaptureLogRecord.data must NOT store untrusted attribute '$forbiddenKey'.",
            );
        }

        $this->assertSame('Alice', $capturedUniqueIdPayload->firstName);
        $this->assertSame('alice@example.com', $capturedUniqueIdPayload->emailAddress);
        $this->assertSame('+15551234567', $capturedUniqueIdPayload->phoneNumber);
    }

    public function testCaptureSkipsNonStringDescriptionInSetFieldsAndLogWithoutCrashing(): void
    {
        $leadCapture = $this->createLeadCaptureMock([
            'isActive' => true,
            'optInConfirmation' => false,
            'fieldList' => ['firstName', 'description'],
        ]);

        $leadSetCalls = [];
        $lead = $this->createLeadMock();
        $lead->method('set')->willReturnCallback(function (mixed $attr, mixed $val = null) use (&$leadSetCalls, $lead) {
            if (is_string($attr)) {
                $leadSetCalls[$attr] = $val;
            }

            return $lead;
        });

        $leadRepo = $this->createMock(RDBRepository::class);
        $leadRepo->method('getNew')->willReturn($lead);

        $lcSelectBuilder = $this->createMock(RDBSelectBuilder::class);
        $lcSelectBuilder->method('findOne')->willReturn($leadCapture);

        $lcRepo = $this->createMock(RDBRepository::class);
        $lcRepo->method('where')->willReturn($lcSelectBuilder);

        $this->entityManager->method('getRDBRepositoryByClass')
            ->willReturnCallback(function (string $className) use ($lcRepo, $leadRepo) {
                if ($className === LeadCapture::class) {
                    return $lcRepo;
                }

                return $leadRepo;
            });

        $this->fieldUtil->method('getActualAttributeList')
            ->willReturnMap([
                [Lead::ENTITY_TYPE, 'firstName', ['firstName']],
                [Lead::ENTITY_TYPE, 'description', ['description']],
            ]);

        $recordService = $this->createMock(RecordService::class);
        $this->serviceContainer->method('getByClass')->with(Lead::class)->willReturn($recordService);
        $this->pipelineMetadataProvider->method('isEnabled')->willReturn(false);

        $logDescriptionSet = false;
        $logRecord = $this->createMock(LeadCaptureLogRecord::class);
        $logRecord->method('set')->willReturnCallback(function (mixed $attr, mixed $val = null) use (
            &$logDescriptionSet,
            $logRecord
        ) {
            if ($attr === 'description') {
                $logDescriptionSet = true;
            }

            return $logRecord;
        });

        $this->entityManager->method('getNewEntity')
            ->with(LeadCaptureLogRecord::ENTITY_TYPE)
            ->willReturn($logRecord);

        $this->service->capture('valid-api-key', (object) [
            'firstName' => 'Alice',
            'description' => ['evil', 'array'],
        ]);

        $this->assertSame('Alice', $leadSetCalls['firstName'] ?? null);
        $this->assertArrayNotHasKey('description', $leadSetCalls, 'Non-string description must not be set on Lead.');
        $this->assertFalse($logDescriptionSet, 'Non-string description must not be set on LeadCaptureLogRecord.');
    }

    // -------------------------------------------------------------------------
    // Defect 4: Api\PostForm Input Validation
    // -------------------------------------------------------------------------

    /**
     * @return iterable<string, array{?string}>
     */
    public static function invalidRouteIdProvider(): iterable
    {
        yield 'missing id' => [null];
        yield 'empty id' => [''];
        yield 'whitespace only id' => ['   '];
        yield 'leading space id' => [' form-1'];
        yield 'trailing space id' => ['form-1 '];
    }

    #[DataProvider('invalidRouteIdProvider')]
    public function testPostFormRejectsMissingEmptyOrUntrimmedRouteId(?string $badId): void
    {
        $captureService = $this->createMock(CaptureService::class);
        $captureService->expects($this->never())->method('captureForm');

        $request = $this->createMock(Request::class);
        $request->method('getRouteParam')->with('id')->willReturn($badId);
        $request->method('getParsedBody')->willReturn((object) ['firstName' => 'Alice']);

        $action = new PostForm($captureService);

        $this->expectException(BadRequest::class);

        $action->process($request);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidJsonBodyProvider(): iterable
    {
        yield 'json array' => ['["a", "b"]'];
        yield 'empty json array' => ['[]'];
        yield 'json string scalar' => ['"hello"'];
        yield 'json integer scalar' => ['123'];
        yield 'json boolean scalar' => ['true'];
        yield 'json null scalar' => ['null'];
        yield 'malformed json' => ['{broken'];
    }

    #[DataProvider('invalidJsonBodyProvider')]
    public function testPostFormRejectsNonObjectOrInvalidJsonBodyWithBadRequest(string $rawBody): void
    {
        $captureService = $this->createMock(CaptureService::class);
        $captureService->expects($this->never())->method('captureForm');

        $request = $this->createJsonRequest($rawBody, 'valid-form-id');

        $action = new PostForm($captureService);

        $this->expectException(BadRequest::class);

        $action->process($request);
    }

    public function testPostFormAcceptsValidJsonObjectAndReturnsRedirectUrl(): void
    {
        $captureService = $this->createMock(CaptureService::class);
        $captureService->expects($this->once())
            ->method('captureForm')
            ->with(
                'valid-form-id',
                $this->callback(fn (stdClass $d): bool => ($d->firstName ?? null) === 'Alice'),
                'captcha-token-123',
            )
            ->willReturn(new FormResult(redirectUrl: 'https://example.com/ok'));

        $request = $this->createJsonRequest(
            '{"firstName":"Alice"}',
            'valid-form-id',
            'captcha-token-123',
        );

        $action = new PostForm($captureService);
        $response = $action->process($request);

        $this->assertSame(
            ['redirectUrl' => 'https://example.com/ok'],
            json_decode((string) $response->getBody(), true),
        );
    }

    public function testConfirmOptInAlreadyProcessedSkipsTransactionAndProceed(): void
    {
        $uniqueIdData = (object) [
            'leadCaptureId' => 'lc-1',
            'data' => (object) ['firstName' => 'Alice'],
            'leadId' => null,
            'isLogged' => false,
            'isProcessed' => true,
        ];

        $uniqueId = $this->createUniqueIdMock($uniqueIdData);

        $selectBuilder = $this->createMock(RDBSelectBuilder::class);
        $selectBuilder->method('findOne')->willReturn($uniqueId);

        $uniqueIdRepo = $this->createMock(RDBRepository::class);
        $uniqueIdRepo->method('where')->with(['name' => 'uid-done'])->willReturn($selectBuilder);

        $this->entityManager->method('getRDBRepository')
            ->with(UniqueId::ENTITY_TYPE)
            ->willReturn($uniqueIdRepo);

        $activeLeadCapture = $this->createLeadCaptureMock([
            'id' => 'lc-1',
            'name' => 'My Form',
            'isActive' => true,
            'optInConfirmationSuccessMessage' => 'Already confirmed!',
        ]);

        $this->entityManager->method('getEntityById')
            ->with(LeadCapture::ENTITY_TYPE, 'lc-1')
            ->willReturn($activeLeadCapture);

        $this->entityManager->expects($this->never())->method('getTransactionManager');
        $this->entityManager->expects($this->never())->method('saveEntity');

        $result = $this->service->confirmOptIn('uid-done');

        $this->assertSame(ConfirmResult::STATUS_SUCCESS, $result->getStatus());
        $this->assertSame('Already confirmed!', $result->getMessage());
        $this->assertSame('lc-1', $result->getLeadCaptureId());
        $this->assertSame('My Form', $result->getLeadCaptureName());
    }

    public function testCaptureAllowsValidStringDescriptionInLeadAndLog(): void
    {
        $leadCapture = $this->createLeadCaptureMock([
            'isActive' => true,
            'optInConfirmation' => false,
            'fieldList' => ['firstName', 'description'],
        ]);

        $leadSetCalls = [];
        $lead = $this->createLeadMock();
        $lead->method('set')->willReturnCallback(function (mixed $attr, mixed $val = null) use (&$leadSetCalls, $lead) {
            if (is_string($attr)) {
                $leadSetCalls[$attr] = $val;
            }

            return $lead;
        });

        $leadRepo = $this->createMock(RDBRepository::class);
        $leadRepo->method('getNew')->willReturn($lead);

        $lcSelectBuilder = $this->createMock(RDBSelectBuilder::class);
        $lcSelectBuilder->method('findOne')->willReturn($leadCapture);

        $lcRepo = $this->createMock(RDBRepository::class);
        $lcRepo->method('where')->willReturn($lcSelectBuilder);

        $this->entityManager->method('getRDBRepositoryByClass')
            ->willReturnCallback(function (string $className) use ($lcRepo, $leadRepo) {
                if ($className === LeadCapture::class) {
                    return $lcRepo;
                }

                return $leadRepo;
            });

        $this->fieldUtil->method('getActualAttributeList')
            ->willReturnMap([
                [Lead::ENTITY_TYPE, 'firstName', ['firstName']],
                [Lead::ENTITY_TYPE, 'description', ['description']],
            ]);

        $recordService = $this->createMock(RecordService::class);
        $this->serviceContainer->method('getByClass')->with(Lead::class)->willReturn($recordService);
        $this->pipelineMetadataProvider->method('isEnabled')->willReturn(false);

        $logDescription = null;
        $logRecord = $this->createMock(LeadCaptureLogRecord::class);
        $logRecord->method('set')->willReturnCallback(function (mixed $attr, mixed $val = null) use (
            &$logDescription,
            $logRecord
        ) {
            if ($attr === 'description') {
                $logDescription = $val;
            }

            return $logRecord;
        });

        $this->entityManager->method('getNewEntity')
            ->with(LeadCaptureLogRecord::ENTITY_TYPE)
            ->willReturn($logRecord);

        $this->service->capture('valid-api-key', (object) [
            'firstName' => 'Alice',
            'description' => 'Interested in enterprise plan',
        ]);

        $this->assertSame('Alice', $leadSetCalls['firstName'] ?? null);
        $this->assertSame('Interested in enterprise plan', $leadSetCalls['description'] ?? null);
        $this->assertSame('Interested in enterprise plan', $logDescription);
    }

    public function testCaptureFormWithEnabledFormAndValidCaptchaTokenSucceeds(): void
    {
        $leadCapture = $this->createLeadCaptureMock([
            'isActive' => true,
            'formEnabled' => true,
            'formCaptcha' => true,
            'apiKey' => 'valid-api-key',
            'fieldList' => ['firstName'],
            'formSuccessRedirectUrl' => 'https://example.com/success',
        ]);

        $lead = $this->createLeadMock();
        $leadRepo = $this->createMock(RDBRepository::class);
        $leadRepo->method('getNew')->willReturn($lead);

        $lcSelectBuilder = $this->createMock(RDBSelectBuilder::class);
        $lcSelectBuilder->method('findOne')->willReturn($leadCapture);

        $lcRepo = $this->createMock(RDBRepository::class);
        $lcRepo->method('where')->willReturn($lcSelectBuilder);

        $this->entityManager->method('getRDBRepositoryByClass')
            ->willReturnCallback(function (string $className) use ($lcRepo, $leadRepo) {
                if ($className === LeadCapture::class) {
                    return $lcRepo;
                }

                return $leadRepo;
            });

        $this->fieldUtil->method('getActualAttributeList')
            ->with(Lead::ENTITY_TYPE, 'firstName')
            ->willReturn(['firstName']);

        $recordService = $this->createMock(RecordService::class);
        $this->serviceContainer->method('getByClass')->with(Lead::class)->willReturn($recordService);
        $this->pipelineMetadataProvider->method('isEnabled')->willReturn(false);

        $logRecord = $this->createMock(LeadCaptureLogRecord::class);
        $this->entityManager->method('getNewEntity')
            ->with(LeadCaptureLogRecord::ENTITY_TYPE)
            ->willReturn($logRecord);

        $this->captchaChecker->expects($this->once())
            ->method('check')
            ->with('valid-token', 'leadCaptureSubmit');

        $result = $this->service->captureForm(
            'valid-form-id',
            (object) ['firstName' => 'Alice'],
            'valid-token',
        );

        $this->assertSame('https://example.com/success', $result->redirectUrl);
    }

    public function testConfirmOptInStripsUntrustedEmailAndPhoneAttributesFromLegacyUniqueIdData(): void
    {
        $uniqueIdData = (object) [
            'leadCaptureId' => 'lc-1',
            'data' => (object) [
                'firstName' => 'Alice',
                'emailAddress' => 'alice@example.com',
                'emailAddressData' => [(object) ['emailAddress' => 'spoof@evil.com', 'primary' => true]],
                'emailAddressIsOptedOut' => true,
                'phoneNumberIsInvalid' => true,
            ],
            'leadId' => null,
            'isLogged' => false,
            'isProcessed' => false,
        ];

        $uniqueId = $this->createUniqueIdMock($uniqueIdData);

        $lockedBuilder = $this->createMock(RDBSelectBuilder::class);
        $lockedBuilder->method('findOne')->willReturn($uniqueId);

        $unlockedBuilder = $this->createMock(RDBSelectBuilder::class);
        $unlockedBuilder->method('findOne')->willReturn($uniqueId);
        $unlockedBuilder->method('forUpdate')->willReturn($lockedBuilder);

        $uniqueIdRepo = $this->createMock(RDBRepository::class);
        $uniqueIdRepo->method('where')->with(['name' => 'legacy-uid'])->willReturn($unlockedBuilder);

        $this->entityManager->method('getRDBRepository')
            ->with(UniqueId::ENTITY_TYPE)
            ->willReturn($uniqueIdRepo);

        $transactionManager = $this->createMock(TransactionManager::class);
        $transactionManager->method('run')->willReturnCallback(fn (Closure $fn) => $fn());
        $this->entityManager->method('getTransactionManager')->willReturn($transactionManager);

        $activeLeadCapture = $this->createLeadCaptureMock([
            'id' => 'lc-1',
            'isActive' => true,
            'fieldList' => ['firstName', 'emailAddress'],
        ]);

        $this->entityManager->method('getEntityById')
            ->with(LeadCapture::ENTITY_TYPE, 'lc-1')
            ->willReturn($activeLeadCapture);

        $this->fieldUtil->method('getActualAttributeList')
            ->willReturnMap([
                [Lead::ENTITY_TYPE, 'firstName', ['firstName']],
                [
                    Lead::ENTITY_TYPE,
                    'emailAddress',
                    ['emailAddressIsOptedOut', 'emailAddressIsInvalid', 'emailAddress', 'emailAddressData'],
                ],
            ]);

        $lead = $this->createLeadMock();
        $leadRepo = $this->createMock(RDBRepository::class);
        $leadRepo->method('getNew')->willReturn($lead);

        $this->entityManager->method('getRDBRepositoryByClass')
            ->with(Lead::class)
            ->willReturn($leadRepo);

        $sanitizedSnapshot = null;
        $recordService = $this->createMock(RecordService::class);
        $recordService->expects($this->once())
            ->method('sanitizeInput')
            ->willReturnCallback(function (stdClass $d) use (&$sanitizedSnapshot): void {
                $sanitizedSnapshot = clone $d;
            });

        $this->serviceContainer->method('getByClass')->with(Lead::class)->willReturn($recordService);
        $this->pipelineMetadataProvider->method('isEnabled')->willReturn(false);

        $loggedData = null;
        $logRecord = $this->createMock(LeadCaptureLogRecord::class);
        $logRecord->method('set')->willReturnCallback(function (mixed $arg) use (&$loggedData, $logRecord) {
            if (is_array($arg) && isset($arg['data']) && $arg['data'] instanceof stdClass) {
                $loggedData = clone $arg['data'];
            }

            return $logRecord;
        });

        $this->entityManager->method('getNewEntity')
            ->with(LeadCaptureLogRecord::ENTITY_TYPE)
            ->willReturn($logRecord);

        $result = $this->service->confirmOptIn('legacy-uid');

        $this->assertSame(ConfirmResult::STATUS_SUCCESS, $result->getStatus());
        $this->assertInstanceOf(stdClass::class, $sanitizedSnapshot);
        $this->assertInstanceOf(stdClass::class, $loggedData);
        $this->assertFalse(property_exists($sanitizedSnapshot, 'emailAddressData'));
        $this->assertFalse(property_exists($sanitizedSnapshot, 'emailAddressIsOptedOut'));
        $this->assertFalse(property_exists($sanitizedSnapshot, 'phoneNumberIsInvalid'));
        $this->assertFalse(property_exists($loggedData, 'emailAddressData'));
        $this->assertFalse(property_exists($loggedData, 'emailAddressIsOptedOut'));
        $this->assertFalse(property_exists($loggedData, 'phoneNumberIsInvalid'));
    }

    public function testCaptureRejectsPayloadContainingOnlyNonStringDescriptionWithBadRequest(): void
    {
        $leadCapture = $this->createLeadCaptureMock([
            'isActive' => true,
            'optInConfirmation' => false,
            'fieldList' => ['description'],
        ]);

        $lead = $this->createLeadMock();
        $leadRepo = $this->createMock(RDBRepository::class);
        $leadRepo->method('getNew')->willReturn($lead);

        $lcSelectBuilder = $this->createMock(RDBSelectBuilder::class);
        $lcSelectBuilder->method('findOne')->willReturn($leadCapture);

        $lcRepo = $this->createMock(RDBRepository::class);
        $lcRepo->method('where')->willReturn($lcSelectBuilder);

        $this->entityManager->method('getRDBRepositoryByClass')
            ->willReturnCallback(function (string $className) use ($lcRepo, $leadRepo) {
                if ($className === LeadCapture::class) {
                    return $lcRepo;
                }

                return $leadRepo;
            });

        $this->fieldUtil->method('getActualAttributeList')
            ->with(Lead::ENTITY_TYPE, 'description')
            ->willReturn(['description']);

        $recordService = $this->createMock(RecordService::class);
        $this->serviceContainer->method('getByClass')->with(Lead::class)->willReturn($recordService);

        $this->entityManager->expects($this->never())->method('saveEntity');

        $this->expectException(BadRequest::class);
        $this->expectExceptionMessage('empty');

        $this->service->capture('valid-api-key', (object) [
            'description' => ['not-a-string'],
        ]);
    }

    // -------------------------------------------------------------------------
    // Round-2 Finding 1: Non-String phoneNumber & Sanitizer TypeError Prevention
    // -------------------------------------------------------------------------

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function invalidPhoneNumberProvider(): iterable
    {
        yield 'array payload' => [['+15551234567']];
        yield 'object payload' => [(object) []];
        yield 'int payload' => [15551234567];
        yield 'bool true payload' => [true];
        yield 'bool false payload' => [false];
    }

    #[DataProvider('invalidPhoneNumberProvider')]
    public function testCaptureRejectsNonStringPhoneNumberWithBadRequestBeforeSanitizeInput(
        mixed $badPhoneNumber,
    ): void {
        $leadCapture = $this->createLeadCaptureMock([
            'isActive' => true,
            'optInConfirmation' => false,
            'fieldList' => ['firstName', 'phoneNumber'],
        ]);

        $lead = $this->createLeadMock();
        $leadRepo = $this->createMock(RDBRepository::class);
        $leadRepo->method('getNew')->willReturn($lead);

        $lcSelectBuilder = $this->createMock(RDBSelectBuilder::class);
        $lcSelectBuilder->method('findOne')->willReturn($leadCapture);

        $lcRepo = $this->createMock(RDBRepository::class);
        $lcRepo->method('where')->willReturn($lcSelectBuilder);

        $this->entityManager->method('getRDBRepositoryByClass')
            ->willReturnCallback(function (string $className) use ($lcRepo, $leadRepo) {
                if ($className === LeadCapture::class) {
                    return $lcRepo;
                }

                return $leadRepo;
            });

        $this->fieldUtil->method('getActualAttributeList')
            ->willReturnMap([
                [Lead::ENTITY_TYPE, 'firstName', ['firstName']],
                [
                    Lead::ENTITY_TYPE,
                    'phoneNumber',
                    ['phoneNumberIsOptedOut', 'phoneNumberIsInvalid', 'phoneNumber', 'phoneNumberData'],
                ],
            ]);

        $recordService = $this->createMock(RecordService::class);
        $recordService->expects($this->never())->method('sanitizeInput');
        $this->serviceContainer->method('getByClass')->with(Lead::class)->willReturn($recordService);

        $this->phoneNumberSanitizer->expects($this->never())->method('sanitize');
        $this->entityManager->expects($this->never())->method('saveEntity');

        $this->expectException(BadRequest::class);
        $this->expectExceptionMessage('Invalid phoneNumber.');

        $this->service->capture('valid-api-key', (object) [
            'firstName' => 'Alice',
            'phoneNumber' => $badPhoneNumber,
        ]);
    }

    public function testCaptureAllowsNullPhoneNumberAndSanitizesValidStringPhoneNumber(): void
    {
        $leadCapture = $this->createLeadCaptureMock([
            'isActive' => true,
            'optInConfirmation' => false,
            'fieldList' => ['firstName', 'phoneNumber'],
            'phoneNumberCountry' => 'US',
        ]);

        $lead = $this->createLeadMock();
        $leadRepo = $this->createMock(RDBRepository::class);
        $leadRepo->method('getNew')->willReturn($lead);

        $lcSelectBuilder = $this->createMock(RDBSelectBuilder::class);
        $lcSelectBuilder->method('findOne')->willReturn($leadCapture);

        $lcRepo = $this->createMock(RDBRepository::class);
        $lcRepo->method('where')->willReturn($lcSelectBuilder);

        $this->entityManager->method('getRDBRepositoryByClass')
            ->willReturnCallback(function (string $className) use ($lcRepo, $leadRepo) {
                if ($className === LeadCapture::class) {
                    return $lcRepo;
                }

                return $leadRepo;
            });

        $this->fieldUtil->method('getActualAttributeList')
            ->willReturnMap([
                [Lead::ENTITY_TYPE, 'firstName', ['firstName']],
                [
                    Lead::ENTITY_TYPE,
                    'phoneNumber',
                    ['phoneNumberIsOptedOut', 'phoneNumberIsInvalid', 'phoneNumber', 'phoneNumberData'],
                ],
            ]);

        $recordService = $this->createMock(RecordService::class);
        $recordService->expects($this->exactly(2))->method('sanitizeInput');
        $this->serviceContainer->method('getByClass')->with(Lead::class)->willReturn($recordService);
        $this->pipelineMetadataProvider->method('isEnabled')->willReturn(false);

        $logRecord = $this->createMock(LeadCaptureLogRecord::class);
        $this->entityManager->method('getNewEntity')
            ->with(LeadCaptureLogRecord::ENTITY_TYPE)
            ->willReturn($logRecord);

        $this->phoneNumberSanitizer->expects($this->once())
            ->method('sanitize')
            ->with('+1 555 123 4567', 'US')
            ->willReturn('+15551234567');

        $this->service->capture('valid-api-key', (object) [
            'firstName' => 'Alice',
            'phoneNumber' => null,
        ]);

        $payloadWithPhone = (object) [
            'firstName' => 'Bob',
            'phoneNumber' => '+1 555 123 4567',
        ];
        $this->service->capture('valid-api-key', $payloadWithPhone);

        $this->assertSame('+15551234567', $payloadWithPhone->phoneNumber);
    }

    /**
     * @return iterable<string, array{string, string, string, mixed}>
     */
    public static function invalidDateOrPhoneFieldProvider(): iterable
    {
        yield 'custom date array' => ['customDate', 'date', 'customDate', ['2026-01-01']];
        yield 'custom datetime object' => ['customDatetime', 'datetime', 'customDatetime', (object) []];
        yield 'custom datetimeOptional array' => [
            'customEventAt',
            'datetimeOptional',
            'customEventAt',
            ['2026-01-01 10:00:00'],
        ];
        yield 'custom datetimeOptional Date attribute array' => [
            'customEventAt',
            'datetimeOptional',
            'customEventAtDate',
            ['2026-01-01'],
        ];
        yield 'custom phone array' => ['customPhone', 'phone', 'customPhone', ['+15550001111']];
    }

    #[DataProvider('invalidDateOrPhoneFieldProvider')]
    public function testCaptureRejectsNonStringSanitizerVulnerableCustomFieldsBeforeSanitizeInput(
        string $fieldName,
        string $fieldType,
        string $attributeName,
        mixed $badValue,
    ): void {
        $leadCapture = $this->createLeadCaptureMock([
            'isActive' => true,
            'optInConfirmation' => false,
            'fieldList' => ['firstName', $fieldName],
        ]);

        $lead = $this->createLeadMock();
        $leadRepo = $this->createMock(RDBRepository::class);
        $leadRepo->method('getNew')->willReturn($lead);

        $lcSelectBuilder = $this->createMock(RDBSelectBuilder::class);
        $lcSelectBuilder->method('findOne')->willReturn($leadCapture);

        $lcRepo = $this->createMock(RDBRepository::class);
        $lcRepo->method('where')->willReturn($lcSelectBuilder);

        $this->entityManager->method('getRDBRepositoryByClass')
            ->willReturnCallback(function (string $className) use ($lcRepo, $leadRepo) {
                if ($className === LeadCapture::class) {
                    return $lcRepo;
                }

                return $leadRepo;
            });

        $actualAttributes = $fieldType === 'datetimeOptional'
            ? [$fieldName, $fieldName . 'Date']
            : [$fieldName];

        $this->fieldUtil->method('getActualAttributeList')
            ->willReturnMap([
                [Lead::ENTITY_TYPE, 'firstName', ['firstName']],
                [Lead::ENTITY_TYPE, $fieldName, $actualAttributes],
            ]);

        $this->fieldUtil->method('getFieldType')
            ->willReturnMap([
                [Lead::ENTITY_TYPE, 'firstName', 'varchar'],
                [Lead::ENTITY_TYPE, $fieldName, $fieldType],
            ]);

        $recordService = $this->createMock(RecordService::class);
        $recordService->expects($this->never())->method('sanitizeInput');
        $this->serviceContainer->method('getByClass')->with(Lead::class)->willReturn($recordService);

        $this->entityManager->expects($this->never())->method('saveEntity');

        $this->expectException(BadRequest::class);

        $payload = (object) [
            'firstName' => 'Alice',
            $attributeName => $badValue,
        ];

        $this->service->capture('valid-api-key', $payload);
    }

    // -------------------------------------------------------------------------
    // Round-2 Finding 2: PostForm Single Read & Reuse of Decoded JSON
    // -------------------------------------------------------------------------

    public function testPostFormWithCharsetJsonHeaderReadsBodyOnceAndNeverCallsGetParsedBody(): void
    {
        $captureService = $this->createMock(CaptureService::class);
        $captureService->expects($this->once())
            ->method('captureForm')
            ->with(
                'valid-form-id',
                $this->callback(fn (stdClass $d): bool => ($d->firstName ?? null) === 'Alice'),
                'captcha-token-xyz',
            )
            ->willReturn(new FormResult(redirectUrl: 'https://example.com/charset-ok'));

        $psr7 = (new ServerRequestFactory())
            ->createServerRequest('POST', '/LeadCapture/form/valid-form-id')
            ->withHeader('Content-Type', 'application/json; charset=utf-8')
            ->withHeader('X-Captcha-Token', 'captcha-token-xyz')
            ->withBody((new StreamFactory())->createStream('{"firstName":"Alice"}'));

        $request = $this->getMockBuilder(RequestWrapper::class)
            ->setConstructorArgs([$psr7, '', ['id' => 'valid-form-id']])
            ->onlyMethods(['getBodyContents', 'getParsedBody'])
            ->getMock();

        $request->expects($this->once())
            ->method('getBodyContents')
            ->willReturn('{"firstName":"Alice"}');
        $request->expects($this->never())
            ->method('getParsedBody');

        $action = new PostForm($captureService);
        $response = $action->process($request);

        $this->assertSame(
            ['redirectUrl' => 'https://example.com/charset-ok'],
            json_decode((string) $response->getBody(), true),
        );
    }

    public function testPostFormHandlesFormUrlEncodedContentType(): void
    {
        $captureService = $this->createMock(CaptureService::class);
        $captureService->expects($this->once())
            ->method('captureForm')
            ->with(
                'valid-form-id',
                $this->callback(
                    fn (stdClass $d): bool => ($d->firstName ?? null) === 'Alice'
                        && ($d->emailAddress ?? null) === 'alice@example.com',
                ),
                null,
            )
            ->willReturn(new FormResult(redirectUrl: 'https://example.com/form-ok'));

        $psr7 = (new ServerRequestFactory())
            ->createServerRequest('POST', '/LeadCapture/form/valid-form-id')
            ->withHeader('Content-Type', 'application/x-www-form-urlencoded')
            ->withBody((new StreamFactory())->createStream('firstName=Alice&emailAddress=alice%40example.com'))
            ->withParsedBody(['firstName' => 'Alice', 'emailAddress' => 'alice@example.com']);

        $request = new RequestWrapper($psr7, '', ['id' => 'valid-form-id']);

        $action = new PostForm($captureService);
        $response = $action->process($request);

        $this->assertSame(
            ['redirectUrl' => 'https://example.com/form-ok'],
            json_decode((string) $response->getBody(), true),
        );
    }

    public function testPostFormHandlesEmptyJsonBodyByFallingBackToGetParsedBody(): void
    {
        $captureService = $this->createMock(CaptureService::class);
        $captureService->expects($this->once())
            ->method('captureForm')
            ->with(
                'valid-form-id',
                $this->callback(fn (stdClass $d): bool => get_object_vars($d) === []),
                null,
            )
            ->willReturn(new FormResult(redirectUrl: null));

        $request = $this->createJsonRequest('', 'valid-form-id');

        $action = new PostForm($captureService);
        $response = $action->process($request);

        $this->assertSame(
            ['redirectUrl' => null],
            json_decode((string) $response->getBody(), true),
        );
    }

    // -------------------------------------------------------------------------
    // Round-2 Finding 3: Cross-Purpose UniqueId, targetType Tagging, Confirm filterData()
    // -------------------------------------------------------------------------

    public function testCaptureOptInTagsUniqueIdWithLeadCaptureTargetTypeAndTargetId(): void
    {
        $leadCapture = $this->createLeadCaptureMock([
            'id' => 'lc-tagged-42',
            'isActive' => true,
            'optInConfirmation' => true,
            'optInConfirmationEmailTemplateId' => 'tpl-1',
            'createLeadBeforeOptInConfirmation' => false,
            'fieldList' => ['firstName', 'emailAddress'],
        ]);

        $lead = $this->createLeadMock('lead-1', 'alice@example.com');
        $leadRepo = $this->createMock(RDBRepository::class);
        $leadRepo->method('getNew')->willReturn($lead);

        $lcSelectBuilder = $this->createMock(RDBSelectBuilder::class);
        $lcSelectBuilder->method('findOne')->willReturn($leadCapture);

        $lcRepo = $this->createMock(RDBRepository::class);
        $lcRepo->method('where')->willReturn($lcSelectBuilder);

        $this->entityManager->method('getRDBRepositoryByClass')
            ->willReturnCallback(function (string $className) use ($lcRepo, $leadRepo) {
                if ($className === LeadCapture::class) {
                    return $lcRepo;
                }

                return $leadRepo;
            });

        $this->fieldUtil->method('getActualAttributeList')
            ->willReturnMap([
                [Lead::ENTITY_TYPE, 'firstName', ['firstName']],
                [
                    Lead::ENTITY_TYPE,
                    'emailAddress',
                    ['emailAddressIsOptedOut', 'emailAddressIsInvalid', 'emailAddress', 'emailAddressData'],
                ],
            ]);

        $recordService = $this->createMock(RecordService::class);
        $this->serviceContainer->method('getByClass')->with(Lead::class)->willReturn($recordService);
        $this->pipelineMetadataProvider->method('isEnabled')->willReturn(false);

        /** @var array<string, mixed>|null $capturedUniqueIdAttrs */
        $capturedUniqueIdAttrs = null;

        $uniqueId = $this->createMock(UniqueId::class);
        $uniqueId->method('getIdValue')->willReturn('uid-tagged');
        $uniqueId->method('set')->willReturnCallback(function (mixed $arg) use (&$capturedUniqueIdAttrs, $uniqueId) {
            if (is_array($arg)) {
                $capturedUniqueIdAttrs = $arg;
            }

            return $uniqueId;
        });

        $this->entityManager->method('getNewEntity')
            ->with(UniqueId::ENTITY_TYPE)
            ->willReturn($uniqueId);

        $scheduler = $this->createMock(JobScheduler::class);
        $scheduler->method('setClassName')->willReturnSelf();
        $scheduler->method('setData')->willReturnSelf();
        $scheduler->method('setQueue')->willReturnSelf();
        $this->jobSchedulerFactory->method('create')->willReturn($scheduler);

        $this->service->capture('valid-api-key', (object) [
            'firstName' => 'Alice',
            'emailAddress' => 'alice@example.com',
        ]);

        $this->assertIsArray($capturedUniqueIdAttrs);
        $this->assertSame(LeadCapture::ENTITY_TYPE, $capturedUniqueIdAttrs['targetType'] ?? null);
        $this->assertSame('lc-tagged-42', $capturedUniqueIdAttrs['targetId'] ?? null);
    }

    public function testConfirmOptInRejectsCrossPurposeUniqueIdWithNonLeadCaptureTargetTypeAsNotFound(): void
    {
        $eventData = (object) [
            'eventType' => 'Meeting',
            'eventId' => 'meeting-1',
            'inviteeId' => 'contact-1',
            'inviteeType' => 'Contact',
            'link' => 'contacts',
            'dateStart' => '2026-12-12 10:00:00',
        ];

        $uniqueId = $this->createUniqueIdMock($eventData, 'Meeting');

        $selectBuilder = $this->createMock(RDBSelectBuilder::class);
        $selectBuilder->method('findOne')->willReturn($uniqueId);

        $uniqueIdRepo = $this->createMock(RDBRepository::class);
        $uniqueIdRepo->method('where')->with(['name' => 'meeting-uid'])->willReturn($selectBuilder);

        $this->entityManager->method('getRDBRepository')
            ->with(UniqueId::ENTITY_TYPE)
            ->willReturn($uniqueIdRepo);

        $this->entityManager->expects($this->never())->method('getEntityById');
        $this->entityManager->expects($this->never())->method('getTransactionManager');
        $this->entityManager->expects($this->never())->method('saveEntity');

        $this->expectException(NotFound::class);

        $this->service->confirmOptIn('meeting-uid');
    }

    /**
     * @return iterable<string, array{stdClass}>
     */
    public static function crossPurposeLegacyUniqueIdProvider(): iterable
    {
        yield 'event confirmation payload without targetType' => [(object) [
            'eventType' => 'Meeting',
            'eventId' => 'meeting-1',
            'inviteeId' => 'contact-1',
            'inviteeType' => 'Contact',
            'link' => 'contacts',
        ]];
        yield 'unrelated payload missing leadCaptureId and data' => [(object) [
            'token' => 'unrelated-token',
            'purpose' => 'other',
        ]];
        yield 'empty object payload without targetType' => [(object) []];
    }

    #[DataProvider('crossPurposeLegacyUniqueIdProvider')]
    public function testConfirmOptInRejectsLegacyCrossPurposeUniqueIdWithoutTargetTypeAsNotFound(
        stdClass $otherData,
    ): void {
        $uniqueId = $this->createUniqueIdMock($otherData, null);

        $selectBuilder = $this->createMock(RDBSelectBuilder::class);
        $selectBuilder->method('findOne')->willReturn($uniqueId);

        $uniqueIdRepo = $this->createMock(RDBRepository::class);
        $uniqueIdRepo->method('where')->with(['name' => 'other-uid'])->willReturn($selectBuilder);

        $this->entityManager->method('getRDBRepository')
            ->with(UniqueId::ENTITY_TYPE)
            ->willReturn($uniqueIdRepo);

        $this->entityManager->expects($this->never())->method('getTransactionManager');
        $this->entityManager->expects($this->never())->method('saveEntity');

        $this->expectException(NotFound::class);

        $this->service->confirmOptIn('other-uid');
    }

    public function testConfirmOptInAllowsLegacyOptInUniqueIdWithNullTargetType(): void
    {
        $uniqueIdData = (object) [
            'leadCaptureId' => 'lc-1',
            'data' => (object) ['firstName' => 'Alice', 'emailAddress' => 'alice@example.com'],
            'leadId' => null,
            'isLogged' => false,
            'isProcessed' => false,
        ];

        $uniqueId = $this->createUniqueIdMock($uniqueIdData, null);

        $lockedBuilder = $this->createMock(RDBSelectBuilder::class);
        $lockedBuilder->method('findOne')->willReturn($uniqueId);

        $unlockedBuilder = $this->createMock(RDBSelectBuilder::class);
        $unlockedBuilder->method('findOne')->willReturn($uniqueId);
        $unlockedBuilder->method('forUpdate')->willReturn($lockedBuilder);

        $uniqueIdRepo = $this->createMock(RDBRepository::class);
        $uniqueIdRepo->method('where')->with(['name' => 'legacy-optin-uid'])->willReturn($unlockedBuilder);

        $this->entityManager->method('getRDBRepository')
            ->with(UniqueId::ENTITY_TYPE)
            ->willReturn($uniqueIdRepo);

        $transactionManager = $this->createMock(TransactionManager::class);
        $transactionManager->method('run')->willReturnCallback(fn (Closure $fn) => $fn());
        $this->entityManager->method('getTransactionManager')->willReturn($transactionManager);

        $activeLeadCapture = $this->createLeadCaptureMock([
            'id' => 'lc-1',
            'name' => 'Legacy Form',
            'isActive' => true,
            'fieldList' => ['firstName', 'emailAddress'],
            'optInConfirmationSuccessMessage' => 'Legacy Confirmed!',
        ]);

        $this->entityManager->method('getEntityById')
            ->with(LeadCapture::ENTITY_TYPE, 'lc-1')
            ->willReturn($activeLeadCapture);

        $this->fieldUtil->method('getActualAttributeList')
            ->willReturnMap([
                [Lead::ENTITY_TYPE, 'firstName', ['firstName']],
                [
                    Lead::ENTITY_TYPE,
                    'emailAddress',
                    ['emailAddressIsOptedOut', 'emailAddressIsInvalid', 'emailAddress', 'emailAddressData'],
                ],
            ]);

        $lead = $this->createLeadMock('lead-1', 'alice@example.com');
        $logRecord = $this->createMock(LeadCaptureLogRecord::class);
        $this->configureLeadCreationPipeline($lead, $logRecord);

        $result = $this->service->confirmOptIn('legacy-optin-uid');

        $this->assertSame(ConfirmResult::STATUS_SUCCESS, $result->getStatus());
        $this->assertSame('Legacy Confirmed!', $result->getMessage());
        $this->assertTrue($uniqueIdData->isProcessed);
    }

    public function testConfirmOptInAppliesFilterDataToStripFieldsRemovedFromFieldList(): void
    {
        $uniqueIdData = (object) [
            'leadCaptureId' => 'lc-1',
            'data' => (object) [
                'firstName' => 'Alice',
                'emailAddress' => 'alice@example.com',
                'description' => 'Field removed before confirm',
                'accountName' => 'Removed Corp',
                'assignedUserId' => 'admin-1',
            ],
            'leadId' => null,
            'isLogged' => false,
            'isProcessed' => false,
        ];

        $uniqueId = $this->createUniqueIdMock($uniqueIdData, LeadCapture::ENTITY_TYPE);

        $lockedBuilder = $this->createMock(RDBSelectBuilder::class);
        $lockedBuilder->method('findOne')->willReturn($uniqueId);

        $unlockedBuilder = $this->createMock(RDBSelectBuilder::class);
        $unlockedBuilder->method('findOne')->willReturn($uniqueId);
        $unlockedBuilder->method('forUpdate')->willReturn($lockedBuilder);

        $uniqueIdRepo = $this->createMock(RDBRepository::class);
        $uniqueIdRepo->method('where')->with(['name' => 'filtered-confirm-uid'])->willReturn($unlockedBuilder);

        $this->entityManager->method('getRDBRepository')
            ->with(UniqueId::ENTITY_TYPE)
            ->willReturn($uniqueIdRepo);

        $transactionManager = $this->createMock(TransactionManager::class);
        $transactionManager->method('run')->willReturnCallback(fn (Closure $fn) => $fn());
        $this->entityManager->method('getTransactionManager')->willReturn($transactionManager);

        // Admin removed 'description' and 'accountName' from fieldList before user confirmed.
        $activeLeadCapture = $this->createLeadCaptureMock([
            'id' => 'lc-1',
            'isActive' => true,
            'fieldList' => ['firstName', 'emailAddress'],
        ]);

        $this->entityManager->method('getEntityById')
            ->with(LeadCapture::ENTITY_TYPE, 'lc-1')
            ->willReturn($activeLeadCapture);

        $this->fieldUtil->method('getActualAttributeList')
            ->willReturnMap([
                [Lead::ENTITY_TYPE, 'firstName', ['firstName']],
                [
                    Lead::ENTITY_TYPE,
                    'emailAddress',
                    ['emailAddressIsOptedOut', 'emailAddressIsInvalid', 'emailAddress', 'emailAddressData'],
                ],
            ]);

        $leadSetAttrs = [];
        $lead = $this->createLeadMock('lead-1', 'alice@example.com');
        $lead->method('set')->willReturnCallback(function (mixed $attr, mixed $val = null) use (&$leadSetAttrs, $lead) {
            if (is_string($attr)) {
                $leadSetAttrs[$attr] = $val;
            }

            return $lead;
        });

        $leadRepo = $this->createMock(RDBRepository::class);
        $leadRepo->method('getNew')->willReturn($lead);

        $this->entityManager->method('getRDBRepositoryByClass')
            ->with(Lead::class)
            ->willReturn($leadRepo);

        $sanitizedSnapshot = null;
        $recordService = $this->createMock(RecordService::class);
        $recordService->expects($this->once())
            ->method('sanitizeInput')
            ->willReturnCallback(function (stdClass $d) use (&$sanitizedSnapshot): void {
                $sanitizedSnapshot = clone $d;
            });

        $this->serviceContainer->method('getByClass')->with(Lead::class)->willReturn($recordService);
        $this->pipelineMetadataProvider->method('isEnabled')->willReturn(false);

        $loggedData = null;
        $logDescriptionSet = false;
        $logRecord = $this->createMock(LeadCaptureLogRecord::class);
        $logRecord->method('set')->willReturnCallback(function (mixed $arg) use (
            &$loggedData,
            &$logDescriptionSet,
            $logRecord
        ) {
            if (is_array($arg) && isset($arg['data']) && $arg['data'] instanceof stdClass) {
                $loggedData = clone $arg['data'];
            }

            if ($arg === 'description') {
                $logDescriptionSet = true;
            }

            return $logRecord;
        });

        $this->entityManager->method('getNewEntity')
            ->with(LeadCaptureLogRecord::ENTITY_TYPE)
            ->willReturn($logRecord);

        $result = $this->service->confirmOptIn('filtered-confirm-uid');

        $this->assertSame(ConfirmResult::STATUS_SUCCESS, $result->getStatus());
        $this->assertInstanceOf(stdClass::class, $sanitizedSnapshot);
        $this->assertInstanceOf(stdClass::class, $loggedData);

        foreach (['description', 'accountName', 'assignedUserId'] as $removedField) {
            $this->assertFalse(
                property_exists($sanitizedSnapshot, $removedField),
                "sanitizeInput must NOT receive removed/disallowed field '$removedField'.",
            );
            $this->assertFalse(
                property_exists($loggedData, $removedField),
                "LeadCaptureLogRecord.data must NOT store removed/disallowed field '$removedField'.",
            );
            $this->assertArrayNotHasKey($removedField, $leadSetAttrs);
        }

        $this->assertFalse($logDescriptionSet);
        $this->assertSame('Alice', $leadSetAttrs['firstName'] ?? null);
        $this->assertSame('alice@example.com', $leadSetAttrs['emailAddress'] ?? null);
    }

    public function testConfirmOptInWithCreateLeadBeforeOptInConfirmationLoadsExistingLeadAndSkipsDuplicateLog(): void
    {
        $uniqueIdData = (object) [
            'leadCaptureId' => 'lc-1',
            'data' => (object) [
                'firstName' => 'Alice',
                'emailAddress' => 'alice@example.com',
                'removedField' => 'ignored',
            ],
            'leadId' => 'lead-existing-1',
            'isLogged' => true,
            'isProcessed' => false,
        ];

        $uniqueId = $this->createUniqueIdMock($uniqueIdData, LeadCapture::ENTITY_TYPE);

        $lockedBuilder = $this->createMock(RDBSelectBuilder::class);
        $lockedBuilder->method('findOne')->willReturn($uniqueId);

        $unlockedBuilder = $this->createMock(RDBSelectBuilder::class);
        $unlockedBuilder->method('findOne')->willReturn($uniqueId);
        $unlockedBuilder->method('forUpdate')->willReturn($lockedBuilder);

        $uniqueIdRepo = $this->createMock(RDBRepository::class);
        $uniqueIdRepo->method('where')->with(['name' => 'precreated-lead-uid'])->willReturn($unlockedBuilder);

        $this->entityManager->method('getRDBRepository')
            ->with(UniqueId::ENTITY_TYPE)
            ->willReturn($uniqueIdRepo);

        $transactionManager = $this->createMock(TransactionManager::class);
        $transactionManager->method('run')->willReturnCallback(fn (Closure $fn) => $fn());
        $this->entityManager->method('getTransactionManager')->willReturn($transactionManager);

        $activeLeadCapture = $this->createLeadCaptureMock([
            'id' => 'lc-1',
            'name' => 'Pre-Create Form',
            'isActive' => true,
            'createLeadBeforeOptInConfirmation' => true,
            'fieldList' => ['firstName', 'emailAddress'],
            'optInConfirmationSuccessMessage' => 'Existing Lead Confirmed!',
        ]);

        $existingLead = $this->createLeadMock('lead-existing-1', 'alice@example.com', false);

        $this->entityManager->method('getEntityById')
            ->willReturnMap([
                [LeadCapture::ENTITY_TYPE, 'lc-1', $activeLeadCapture],
                [Lead::ENTITY_TYPE, 'lead-existing-1', $existingLead],
            ]);

        $this->fieldUtil->method('getActualAttributeList')
            ->willReturnMap([
                [Lead::ENTITY_TYPE, 'firstName', ['firstName']],
                [
                    Lead::ENTITY_TYPE,
                    'emailAddress',
                    ['emailAddressIsOptedOut', 'emailAddressIsInvalid', 'emailAddress', 'emailAddressData'],
                ],
            ]);

        // Must NOT create a duplicate Lead or duplicate LeadCaptureLogRecord since leadId is set and isLogged=true.
        $this->entityManager->expects($this->never())->method('getRDBRepositoryByClass');
        $this->entityManager->expects($this->never())->method('getNewEntity');

        $savedEntities = [];
        $this->entityManager->method('saveEntity')
            ->willReturnCallback(function (object $entity) use (&$savedEntities): string {
                $savedEntities[] = $entity;

                return 'saved-id';
            });

        $result = $this->service->confirmOptIn('precreated-lead-uid');

        $this->assertSame(ConfirmResult::STATUS_SUCCESS, $result->getStatus());
        $this->assertSame('Existing Lead Confirmed!', $result->getMessage());
        $this->assertTrue($uniqueIdData->isProcessed);
        $this->assertContains($existingLead, $savedEntities);
        $this->assertContains($uniqueId, $savedEntities);
        $this->assertFalse(property_exists($uniqueIdData->data, 'removedField'));
    }

    // -------------------------------------------------------------------------
    // Round-2 Finding 4: Unicode Whitespace NBSP & Post-Sanitization Email Check
    // -------------------------------------------------------------------------

    /**
     * @return iterable<string, array{string}>
     */
    public static function unicodeWhitespaceEmailProvider(): iterable
    {
        yield 'nbsp U+00A0' => ["\xC2\xA0"];
        yield 'nbsp with ASCII spaces' => [" \xC2\xA0 "];
        yield 'em space U+2003' => ["\u{2003}"];
        yield 'ideographic space U+3000' => ["\u{3000}"];
        yield 'nul byte' => ["\x00"];
    }

    #[DataProvider('unicodeWhitespaceEmailProvider')]
    public function testCaptureOptInRejectsUnicodeWhitespaceEmailAddressBeforeSavingLeadOrUniqueId(
        string $badEmail,
    ): void {
        $leadCapture = $this->createLeadCaptureMock([
            'isActive' => true,
            'optInConfirmation' => true,
            'optInConfirmationEmailTemplateId' => 'tpl-1',
            'createLeadBeforeOptInConfirmation' => true,
            'fieldList' => ['firstName', 'emailAddress'],
        ]);

        $selectBuilder = $this->createMock(RDBSelectBuilder::class);
        $selectBuilder->method('findOne')->willReturn($leadCapture);

        $repo = $this->createMock(RDBRepository::class);
        $repo->method('where')->willReturn($selectBuilder);

        $this->entityManager->method('getRDBRepositoryByClass')
            ->with(LeadCapture::class)
            ->willReturn($repo);

        $this->fieldUtil->method('getActualAttributeList')
            ->willReturnMap([
                [Lead::ENTITY_TYPE, 'firstName', ['firstName']],
                [
                    Lead::ENTITY_TYPE,
                    'emailAddress',
                    ['emailAddressIsOptedOut', 'emailAddressIsInvalid', 'emailAddress', 'emailAddressData'],
                ],
            ]);

        $this->entityManager->expects($this->never())->method('saveEntity');
        $this->entityManager->expects($this->never())->method('getNewEntity');
        $this->jobSchedulerFactory->expects($this->never())->method('create');

        $this->expectException(Error::class);
        $this->expectExceptionMessage('LeadCapture: No emailAddress passed in the payload.');

        $this->service->capture('valid-api-key', (object) [
            'firstName' => 'Alice',
            'emailAddress' => $badEmail,
        ]);
    }

    public function testCaptureOptInRejectsEmailAddressNulledBySanitizerBeforeSavingLeadOrUniqueId(): void
    {
        $leadCapture = $this->createLeadCaptureMock([
            'isActive' => true,
            'optInConfirmation' => true,
            'optInConfirmationEmailTemplateId' => 'tpl-1',
            'createLeadBeforeOptInConfirmation' => true,
            'fieldList' => ['firstName', 'emailAddress'],
        ]);

        // Lead mock has getEmailAddress() === null, simulating sanitizer clearing emailAddress to null.
        $lead = $this->createLeadMock('lead-1', null);
        $leadRepo = $this->createMock(RDBRepository::class);
        $leadRepo->method('getNew')->willReturn($lead);

        $lcSelectBuilder = $this->createMock(RDBSelectBuilder::class);
        $lcSelectBuilder->method('findOne')->willReturn($leadCapture);

        $lcRepo = $this->createMock(RDBRepository::class);
        $lcRepo->method('where')->willReturn($lcSelectBuilder);

        $this->entityManager->method('getRDBRepositoryByClass')
            ->willReturnCallback(function (string $className) use ($lcRepo, $leadRepo) {
                if ($className === LeadCapture::class) {
                    return $lcRepo;
                }

                return $leadRepo;
            });

        $this->fieldUtil->method('getActualAttributeList')
            ->willReturnMap([
                [Lead::ENTITY_TYPE, 'firstName', ['firstName']],
                [
                    Lead::ENTITY_TYPE,
                    'emailAddress',
                    ['emailAddressIsOptedOut', 'emailAddressIsInvalid', 'emailAddress', 'emailAddressData'],
                ],
            ]);

        $recordService = $this->createMock(RecordService::class);
        $recordService->expects($this->once())
            ->method('sanitizeInput')
            ->willReturnCallback(function (stdClass $d): void {
                $d->emailAddress = null;
            });

        $this->serviceContainer->method('getByClass')->with(Lead::class)->willReturn($recordService);
        $this->pipelineMetadataProvider->method('isEnabled')->willReturn(false);

        $this->entityManager->expects($this->never())->method('saveEntity');
        $this->entityManager->expects($this->never())->method('getNewEntity');
        $this->jobSchedulerFactory->expects($this->never())->method('create');

        $this->expectException(Error::class);
        $this->expectExceptionMessage('LeadCapture: No emailAddress passed in the payload.');

        $this->service->capture('valid-api-key', (object) [
            'firstName' => 'Alice',
            'emailAddress' => 'placeholder@example.com',
        ]);
    }

    // -------------------------------------------------------------------------
    // Round-2 Finding 5: Coverage Gaps (captureForm apiKey, setFields NAME,
    // confirmOptIn Locked Re-Checks for Expiration and Active State)
    // -------------------------------------------------------------------------

    /**
     * @return iterable<string, array{?string}>
     */
    public static function invalidLeadCaptureApiKeyProvider(): iterable
    {
        yield 'null apiKey' => [null];
        yield 'empty apiKey' => [''];
        yield 'whitespace only apiKey' => ['   '];
        yield 'leading space apiKey' => [' valid-key'];
        yield 'trailing space apiKey' => ['valid-key '];
    }

    #[DataProvider('invalidLeadCaptureApiKeyProvider')]
    public function testCaptureFormRejectsMissingOrUntrimmedLeadCaptureApiKey(?string $badApiKey): void
    {
        $leadCapture = $this->createLeadCaptureMock([
            'isActive' => true,
            'formEnabled' => true,
            'formCaptcha' => true,
            'apiKey' => $badApiKey,
        ]);

        $selectBuilder = $this->createMock(RDBSelectBuilder::class);
        $selectBuilder->method('findOne')->willReturn($leadCapture);

        $repo = $this->createMock(RDBRepository::class);
        $repo->method('where')->willReturn($selectBuilder);

        $this->entityManager->method('getRDBRepositoryByClass')
            ->with(LeadCapture::class)
            ->willReturn($repo);

        $this->captchaChecker->expects($this->never())->method('check');
        $this->entityManager->expects($this->never())->method('saveEntity');

        $this->expectException(Error::class);
        $this->expectExceptionMessage('No API key.');

        $this->service->captureForm('valid-form-id', (object) ['firstName' => 'Alice'], 'valid-token');
    }

    public function testSetFieldsRejectsWhitespaceOnlyNameWithBadRequest(): void
    {
        $leadCapture = $this->createLeadCaptureMock([
            'isActive' => true,
            'optInConfirmation' => false,
            'fieldList' => [Field::NAME],
        ]);

        $lead = $this->createLeadMock();
        $lead->expects($this->never())->method('set');

        $leadRepo = $this->createMock(RDBRepository::class);
        $leadRepo->method('getNew')->willReturn($lead);

        $lcSelectBuilder = $this->createMock(RDBSelectBuilder::class);
        $lcSelectBuilder->method('findOne')->willReturn($leadCapture);

        $lcRepo = $this->createMock(RDBRepository::class);
        $lcRepo->method('where')->willReturn($lcSelectBuilder);

        $this->entityManager->method('getRDBRepositoryByClass')
            ->willReturnCallback(function (string $className) use ($lcRepo, $leadRepo) {
                if ($className === LeadCapture::class) {
                    return $lcRepo;
                }

                return $leadRepo;
            });

        // Realistic EspoCRM FieldUtil::getActualAttributeList('Lead', 'name') for personName.
        $this->fieldUtil->method('getActualAttributeList')
            ->with(Lead::ENTITY_TYPE, Field::NAME)
            ->willReturn(['salutationName', 'firstName', 'lastName', 'middleName']);
        $this->fieldUtil->method('getFieldType')
            ->with(Lead::ENTITY_TYPE, Field::NAME)
            ->willReturn('personName');

        $recordService = $this->createMock(RecordService::class);
        $this->serviceContainer->method('getByClass')->with(Lead::class)->willReturn($recordService);

        $this->entityManager->expects($this->never())->method('saveEntity');

        $this->expectException(BadRequest::class);
        $this->expectExceptionMessage('empty');

        $this->service->capture('valid-api-key', (object) [
            Field::NAME => '   ',
        ]);
    }

    public function testConfirmOptInReChecksExpirationInsideForUpdateTransaction(): void
    {
        $uniqueIdData = (object) [
            'leadCaptureId' => 'lc-1',
            'data' => (object) ['firstName' => 'Alice'],
            'leadId' => null,
            'isLogged' => false,
            'isProcessed' => false,
        ];

        // Unlocked read sees valid future terminateAt; locked FOR UPDATE read sees expired terminateAt.
        $unlockedUniqueId = $this->createUniqueIdMock(
            $uniqueIdData,
            LeadCapture::ENTITY_TYPE,
            DateTimeField::createNow()->addHours(1),
        );
        $lockedExpiredUniqueId = $this->createUniqueIdMock(
            $uniqueIdData,
            LeadCapture::ENTITY_TYPE,
            DateTimeField::createNow()->addHours(-1),
        );

        $lockedBuilder = $this->createMock(RDBSelectBuilder::class);
        $lockedBuilder->expects($this->once())->method('findOne')->willReturn($lockedExpiredUniqueId);

        $unlockedBuilder = $this->createMock(RDBSelectBuilder::class);
        $unlockedBuilder->method('findOne')->willReturn($unlockedUniqueId);
        $unlockedBuilder->expects($this->once())->method('forUpdate')->willReturn($lockedBuilder);

        $uniqueIdRepo = $this->createMock(RDBRepository::class);
        $uniqueIdRepo->method('where')->with(['name' => 'race-expire-uid'])->willReturn($unlockedBuilder);

        $this->entityManager->method('getRDBRepository')
            ->with(UniqueId::ENTITY_TYPE)
            ->willReturn($uniqueIdRepo);

        $activeLeadCapture = $this->createLeadCaptureMock([
            'id' => 'lc-1',
            'isActive' => true,
        ]);

        $this->entityManager->method('getEntityById')
            ->with(LeadCapture::ENTITY_TYPE, 'lc-1')
            ->willReturn($activeLeadCapture);

        $transactionManager = $this->createMock(TransactionManager::class);
        $transactionManager->expects($this->once())
            ->method('run')
            ->willReturnCallback(fn (Closure $fn) => $fn());
        $this->entityManager->method('getTransactionManager')->willReturn($transactionManager);

        $this->defaultLanguage->method('translateLabel')
            ->with('optInConfirmationExpired', 'messages', LeadCapture::ENTITY_TYPE)
            ->willReturn('Expired inside transaction');

        $this->entityManager->expects($this->never())->method('saveEntity');

        $result = $this->service->confirmOptIn('race-expire-uid');

        $this->assertSame(ConfirmResult::STATUS_EXPIRED, $result->getStatus());
        $this->assertSame('Expired inside transaction', $result->getMessage());
    }

    public function testConfirmOptInReChecksLeadCaptureActiveStateInsideForUpdateTransaction(): void
    {
        $uniqueIdData = (object) [
            'leadCaptureId' => 'lc-1',
            'data' => (object) ['firstName' => 'Alice'],
            'leadId' => null,
            'isLogged' => false,
            'isProcessed' => false,
        ];

        $uniqueId = $this->createUniqueIdMock(
            $uniqueIdData,
            LeadCapture::ENTITY_TYPE,
            DateTimeField::createNow()->addHours(1),
        );

        $lockedBuilder = $this->createMock(RDBSelectBuilder::class);
        $lockedBuilder->expects($this->once())->method('findOne')->willReturn($uniqueId);

        $unlockedBuilder = $this->createMock(RDBSelectBuilder::class);
        $unlockedBuilder->method('findOne')->willReturn($uniqueId);
        $unlockedBuilder->expects($this->once())->method('forUpdate')->willReturn($lockedBuilder);

        $uniqueIdRepo = $this->createMock(RDBRepository::class);
        $uniqueIdRepo->method('where')->with(['name' => 'race-deactivate-uid'])->willReturn($unlockedBuilder);

        $this->entityManager->method('getRDBRepository')
            ->with(UniqueId::ENTITY_TYPE)
            ->willReturn($uniqueIdRepo);

        // Pre-lock check sees active LeadCapture; inside FOR UPDATE transaction it was deactivated.
        $activeLeadCapture = $this->createLeadCaptureMock(['id' => 'lc-1', 'isActive' => true]);
        $inactiveLeadCapture = $this->createLeadCaptureMock(['id' => 'lc-1', 'isActive' => false]);

        $this->entityManager->expects($this->exactly(2))
            ->method('getEntityById')
            ->with(LeadCapture::ENTITY_TYPE, 'lc-1')
            ->willReturnOnConsecutiveCalls($activeLeadCapture, $inactiveLeadCapture);

        $transactionManager = $this->createMock(TransactionManager::class);
        $transactionManager->expects($this->once())
            ->method('run')
            ->willReturnCallback(fn (Closure $fn) => $fn());
        $this->entityManager->method('getTransactionManager')->willReturn($transactionManager);

        $this->entityManager->expects($this->never())->method('saveEntity');
        $this->hookManager->expects($this->never())->method('process');

        $this->expectException(NotFound::class);

        $this->service->confirmOptIn('race-deactivate-uid');
    }

    // -------------------------------------------------------------------------
    // Audit Fix #34: General Input Field Type Validation, Null UniqueId 404,
    // UTC terminateAt, and Realistic personName Whitespace Handling
    // -------------------------------------------------------------------------

    /**
     * @return iterable<string, array{string, string, string[], string, mixed}>
     */
    public static function invalidInputFieldTypeProvider(): iterable
    {
        yield 'link Id is array' => [
            'assignedUser',
            'link',
            ['assignedUserId'],
            'assignedUserId',
            ['bad'],
        ];
        yield 'link Id is object' => [
            'assignedUser',
            'link',
            ['assignedUserId'],
            'assignedUserId',
            (object) ['x' => 1],
        ];
        yield 'link Name is array' => [
            'assignedUser',
            'link',
            ['assignedUserId', 'assignedUserName'],
            'assignedUserName',
            ['bad'],
        ];
        yield 'linkOne Id is array' => [
            'customLinkOne',
            'linkOne',
            ['customLinkOneId'],
            'customLinkOneId',
            ['bad'],
        ];
        yield 'file Id is array' => [
            'customFile',
            'file',
            ['customFileId'],
            'customFileId',
            ['bad'],
        ];
        yield 'image Id is object' => [
            'customImage',
            'image',
            ['customImageId'],
            'customImageId',
            (object) ['x' => 1],
        ];
        yield 'linkParent Id is array' => [
            'parent',
            'linkParent',
            ['parentId', 'parentType'],
            'parentId',
            ['bad'],
        ];
        yield 'linkParent Type is array' => [
            'parent',
            'linkParent',
            ['parentId', 'parentType'],
            'parentType',
            ['bad'],
        ];
        yield 'varchar firstName is array' => [
            'firstName',
            'varchar',
            ['firstName'],
            'firstName',
            ['evil'],
        ];
        yield 'personName firstName is array' => [
            Field::NAME,
            'personName',
            ['salutationName', 'firstName', 'lastName', 'middleName'],
            'firstName',
            ['evil'],
        ];
        yield 'address street is array' => [
            'address',
            'address',
            ['addressStreet', 'addressCity', 'addressState', 'addressCountry', 'addressPostalCode'],
            'addressStreet',
            ['evil'],
        ];
        yield 'currency opportunityAmount is object' => [
            'opportunityAmount',
            'currency',
            ['opportunityAmount', 'opportunityAmountCurrency'],
            'opportunityAmount',
            (object) ['x' => 1],
        ];
        yield 'currency opportunityAmount is array' => [
            'opportunityAmount',
            'currency',
            ['opportunityAmount', 'opportunityAmountCurrency'],
            'opportunityAmount',
            ['100'],
        ];
        yield 'currency code is array' => [
            'opportunityAmount',
            'currency',
            ['opportunityAmount', 'opportunityAmountCurrency'],
            'opportunityAmountCurrency',
            ['USD'],
        ];
        yield 'int field is object' => [
            'customInt',
            'int',
            ['customInt'],
            'customInt',
            (object) ['x' => 1],
        ];
        yield 'float field is array' => [
            'customFloat',
            'float',
            ['customFloat'],
            'customFloat',
            ['1.5'],
        ];
        yield 'currency field overflows float (+1e500)' => [
            'opportunityAmount',
            'currency',
            ['opportunityAmount', 'opportunityAmountCurrency'],
            'opportunityAmount',
            '1e500',
        ];
        yield 'currency field overflows float (-1e500)' => [
            'opportunityAmount',
            'currency',
            ['opportunityAmount', 'opportunityAmountCurrency'],
            'opportunityAmount',
            '-1e500',
        ];
        yield 'float field overflows float (1e500)' => [
            'customFloat',
            'float',
            ['customFloat'],
            'customFloat',
            '1e500',
        ];
    }

    /**
     * @param string[] $actualAttributes
     */
    #[DataProvider('invalidInputFieldTypeProvider')]
    public function testCaptureRejectsInvalidInputFieldTypesWithBadRequestBeforeSetAndValidation(
        string $fieldName,
        string $fieldType,
        array $actualAttributes,
        string $attributeName,
        mixed $badValue,
    ): void {
        $fieldList = $fieldName === 'firstName' || $fieldName === Field::NAME
            ? [$fieldName]
            : ['firstName', $fieldName];

        $leadCapture = $this->createLeadCaptureMock([
            'isActive' => true,
            'optInConfirmation' => false,
            'fieldList' => $fieldList,
        ]);

        $lead = $this->createLeadMock();
        $lead->expects($this->never())->method('set');

        $leadRepo = $this->createMock(RDBRepository::class);
        $leadRepo->method('getNew')->willReturn($lead);

        $lcSelectBuilder = $this->createMock(RDBSelectBuilder::class);
        $lcSelectBuilder->method('findOne')->willReturn($leadCapture);

        $lcRepo = $this->createMock(RDBRepository::class);
        $lcRepo->method('where')->willReturn($lcSelectBuilder);

        $this->entityManager->method('getRDBRepositoryByClass')
            ->willReturnCallback(function (string $className) use ($lcRepo, $leadRepo) {
                if ($className === LeadCapture::class) {
                    return $lcRepo;
                }

                return $leadRepo;
            });

        $actualMap = [
            [Lead::ENTITY_TYPE, $fieldName, $actualAttributes],
        ];
        $typeMap = [
            [Lead::ENTITY_TYPE, $fieldName, $fieldType],
        ];

        if ($fieldName !== 'firstName' && $fieldName !== Field::NAME) {
            $actualMap[] = [Lead::ENTITY_TYPE, 'firstName', ['firstName']];
            $typeMap[] = [Lead::ENTITY_TYPE, 'firstName', 'varchar'];
        }

        $this->fieldUtil->method('getActualAttributeList')->willReturnMap($actualMap);
        $this->fieldUtil->method('getFieldType')->willReturnMap($typeMap);

        $recordService = $this->createMock(RecordService::class);
        $recordService->expects($this->never())->method('sanitizeInput');
        $this->serviceContainer->method('getByClass')->with(Lead::class)->willReturn($recordService);

        $this->fieldValidationManager->expects($this->never())->method('process');
        $this->entityManager->expects($this->never())->method('saveEntity');

        $payload = (object) [
            $attributeName => $badValue,
        ];

        if ($attributeName !== 'firstName' && $fieldName !== Field::NAME) {
            $payload->firstName = 'Alice';
        }

        $this->expectException(BadRequest::class);

        $this->service->capture('valid-api-key', $payload);
    }

    public function testCaptureAllowsArraysForArrayMultiEnumChecklistLinkMultipleAndAttachmentMultiple(): void
    {
        $leadCapture = $this->createLeadCaptureMock([
            'isActive' => true,
            'optInConfirmation' => false,
            'fieldList' => ['tags', 'categories', 'checklistField', 'teams', 'attachments'],
        ]);

        $leadSetCalls = [];
        $lead = $this->createLeadMock();
        $lead->method('set')->willReturnCallback(function (mixed $attr, mixed $val = null) use (&$leadSetCalls, $lead) {
            if (is_string($attr)) {
                $leadSetCalls[$attr] = $val;
            }

            return $lead;
        });

        $leadRepo = $this->createMock(RDBRepository::class);
        $leadRepo->method('getNew')->willReturn($lead);

        $lcSelectBuilder = $this->createMock(RDBSelectBuilder::class);
        $lcSelectBuilder->method('findOne')->willReturn($leadCapture);

        $lcRepo = $this->createMock(RDBRepository::class);
        $lcRepo->method('where')->willReturn($lcSelectBuilder);

        $this->entityManager->method('getRDBRepositoryByClass')
            ->willReturnCallback(function (string $className) use ($lcRepo, $leadRepo) {
                if ($className === LeadCapture::class) {
                    return $lcRepo;
                }

                return $leadRepo;
            });

        $this->fieldUtil->method('getActualAttributeList')->willReturnMap([
            [Lead::ENTITY_TYPE, 'tags', ['tags']],
            [Lead::ENTITY_TYPE, 'categories', ['categories']],
            [Lead::ENTITY_TYPE, 'checklistField', ['checklistField']],
            [Lead::ENTITY_TYPE, 'teams', ['teamsIds']],
            [Lead::ENTITY_TYPE, 'attachments', ['attachmentsIds']],
        ]);
        $this->fieldUtil->method('getFieldType')->willReturnMap([
            [Lead::ENTITY_TYPE, 'tags', 'array'],
            [Lead::ENTITY_TYPE, 'categories', 'multiEnum'],
            [Lead::ENTITY_TYPE, 'checklistField', 'checklist'],
            [Lead::ENTITY_TYPE, 'teams', 'linkMultiple'],
            [Lead::ENTITY_TYPE, 'attachments', 'attachmentMultiple'],
        ]);

        $recordService = $this->createMock(RecordService::class);
        $recordService->expects($this->once())->method('sanitizeInput');
        $this->serviceContainer->method('getByClass')->with(Lead::class)->willReturn($recordService);
        $this->pipelineMetadataProvider->method('isEnabled')->willReturn(false);
        $this->entityManager->method('getNewEntity')
            ->with(LeadCaptureLogRecord::ENTITY_TYPE)
            ->willReturn($this->createMock(LeadCaptureLogRecord::class));

        $this->service->capture('valid-api-key', (object) [
            'tags' => ['vip', 'web'],
            'categories' => ['enterprise'],
            'checklistField' => ['item1'],
            'teamsIds' => ['team-1'],
            'attachmentsIds' => ['att-1'],
        ]);

        $this->assertSame(['vip', 'web'], $leadSetCalls['tags'] ?? null);
        $this->assertSame(['enterprise'], $leadSetCalls['categories'] ?? null);
        $this->assertSame(['item1'], $leadSetCalls['checklistField'] ?? null);
        $this->assertSame(['team-1'], $leadSetCalls['teamsIds'] ?? null);
        $this->assertSame(['att-1'], $leadSetCalls['attachmentsIds'] ?? null);
    }

    public function testConfirmOptInRejectsNullTargetTypeAndNullDataAsNotFound(): void
    {
        $uniqueId = $this->createUniqueIdMock(null, null);

        $selectBuilder = $this->createMock(RDBSelectBuilder::class);
        $selectBuilder->method('findOne')->willReturn($uniqueId);

        $uniqueIdRepo = $this->createMock(RDBRepository::class);
        $uniqueIdRepo->method('where')->with(['name' => 'null-data-uid'])->willReturn($selectBuilder);

        $this->entityManager->method('getRDBRepository')
            ->with(UniqueId::ENTITY_TYPE)
            ->willReturn($uniqueIdRepo);

        $this->entityManager->expects($this->never())->method('getTransactionManager');
        $this->entityManager->expects($this->never())->method('saveEntity');

        $this->expectException(NotFound::class);

        $this->service->confirmOptIn('null-data-uid');
    }

    public function testCaptureOptInComputesTerminateAtInUtcRegardlessOfDefaultTimezone(): void
    {
        $previousTz = date_default_timezone_get();
        date_default_timezone_set('Asia/Tokyo');

        try {
            $leadCapture = $this->createLeadCaptureMock([
                'id' => 'lc-tz-1',
                'isActive' => true,
                'optInConfirmation' => true,
                'optInConfirmationEmailTemplateId' => 'tpl-1',
                'optInConfirmationLifetime' => 1,
                'createLeadBeforeOptInConfirmation' => false,
                'fieldList' => ['firstName', 'emailAddress'],
            ]);

            $lead = $this->createLeadMock('lead-1', 'alice@example.com');
            $leadRepo = $this->createMock(RDBRepository::class);
            $leadRepo->method('getNew')->willReturn($lead);

            $lcSelectBuilder = $this->createMock(RDBSelectBuilder::class);
            $lcSelectBuilder->method('findOne')->willReturn($leadCapture);

            $lcRepo = $this->createMock(RDBRepository::class);
            $lcRepo->method('where')->willReturn($lcSelectBuilder);

            $this->entityManager->method('getRDBRepositoryByClass')
                ->willReturnCallback(function (string $className) use ($lcRepo, $leadRepo) {
                    if ($className === LeadCapture::class) {
                        return $lcRepo;
                    }

                    return $leadRepo;
                });

            $this->fieldUtil->method('getActualAttributeList')->willReturnMap([
                [Lead::ENTITY_TYPE, 'firstName', ['firstName']],
                [
                    Lead::ENTITY_TYPE,
                    'emailAddress',
                    ['emailAddressIsOptedOut', 'emailAddressIsInvalid', 'emailAddress', 'emailAddressData'],
                ],
            ]);
            $this->fieldUtil->method('getFieldType')->willReturnMap([
                [Lead::ENTITY_TYPE, 'firstName', 'varchar'],
                [Lead::ENTITY_TYPE, 'emailAddress', 'email'],
            ]);

            $recordService = $this->createMock(RecordService::class);
            $this->serviceContainer->method('getByClass')->with(Lead::class)->willReturn($recordService);
            $this->pipelineMetadataProvider->method('isEnabled')->willReturn(false);

            $capturedTerminateAt = null;
            $uniqueId = $this->createMock(UniqueId::class);
            $uniqueId->method('getIdValue')->willReturn('uid-tz');
            $uniqueId->method('set')->willReturnCallback(function (mixed $arg) use (&$capturedTerminateAt, $uniqueId) {
                if (is_array($arg) && isset($arg['terminateAt']) && is_string($arg['terminateAt'])) {
                    $capturedTerminateAt = $arg['terminateAt'];
                }

                return $uniqueId;
            });

            $this->entityManager->method('getNewEntity')
                ->with(UniqueId::ENTITY_TYPE)
                ->willReturn($uniqueId);

            $scheduler = $this->createMock(JobScheduler::class);
            $scheduler->method('setClassName')->willReturnSelf();
            $scheduler->method('setData')->willReturnSelf();
            $scheduler->method('setQueue')->willReturnSelf();
            $this->jobSchedulerFactory->method('create')->willReturn($scheduler);

            $beforeTs = time();

            $this->service->capture('valid-api-key', (object) [
                'firstName' => 'Alice',
                'emailAddress' => 'alice@example.com',
            ]);

            $afterTs = time();

            $this->assertIsString($capturedTerminateAt);

            $terminateAtTs = DateTimeField::fromString($capturedTerminateAt)->toTimestamp();
            $this->assertGreaterThanOrEqual($beforeTs + 3595, $terminateAtTs);
            $this->assertLessThanOrEqual($afterTs + 3605, $terminateAtTs);
        } finally {
            date_default_timezone_set($previousTz);
        }
    }

    public function testSetFieldsRejectsWhitespaceOnlyPersonNameAttributesWithBadRequest(): void
    {
        $leadCapture = $this->createLeadCaptureMock([
            'isActive' => true,
            'optInConfirmation' => false,
            'fieldList' => [Field::NAME],
        ]);

        $lead = $this->createLeadMock();
        $lead->expects($this->never())->method('set');

        $leadRepo = $this->createMock(RDBRepository::class);
        $leadRepo->method('getNew')->willReturn($lead);

        $lcSelectBuilder = $this->createMock(RDBSelectBuilder::class);
        $lcSelectBuilder->method('findOne')->willReturn($leadCapture);

        $lcRepo = $this->createMock(RDBRepository::class);
        $lcRepo->method('where')->willReturn($lcSelectBuilder);

        $this->entityManager->method('getRDBRepositoryByClass')
            ->willReturnCallback(function (string $className) use ($lcRepo, $leadRepo) {
                if ($className === LeadCapture::class) {
                    return $lcRepo;
                }

                return $leadRepo;
            });

        // Realistic EspoCRM FieldUtil::getActualAttributeList('Lead', 'name') for personName!
        $this->fieldUtil->method('getActualAttributeList')
            ->with(Lead::ENTITY_TYPE, Field::NAME)
            ->willReturn(['salutationName', 'firstName', 'lastName', 'middleName']);
        $this->fieldUtil->method('getFieldType')
            ->with(Lead::ENTITY_TYPE, Field::NAME)
            ->willReturn('personName');

        $recordService = $this->createMock(RecordService::class);
        $this->serviceContainer->method('getByClass')->with(Lead::class)->willReturn($recordService);

        $this->entityManager->expects($this->never())->method('saveEntity');

        $this->expectException(BadRequest::class);
        $this->expectExceptionMessage('empty');

        $this->service->capture('valid-api-key', (object) [
            'firstName' => '   ',
            'lastName' => " \t\xC2\xA0 ",
        ]);
    }

    public function testCapturePreservesCombinedNameAttributeAndSplitsIntoFirstAndLastName(): void
    {
        $leadCapture = $this->createLeadCaptureMock([
            'isActive' => true,
            'optInConfirmation' => false,
            'fieldList' => [Field::NAME],
        ]);

        $setAttributes = [];
        $lead = $this->createLeadMock();
        $lead->method('set')
            ->willReturnCallback(function (string|array $attr, mixed $value = null) use ($lead, &$setAttributes): Lead {
                if (is_array($attr)) {
                    foreach ($attr as $k => $v) {
                        $setAttributes[$k] = $v;
                    }
                } else {
                    $setAttributes[$attr] = $value;
                }

                return $lead;
            });

        $leadRepo = $this->createMock(RDBRepository::class);
        $leadRepo->method('getNew')->willReturn($lead);

        $lcSelectBuilder = $this->createMock(RDBSelectBuilder::class);
        $lcSelectBuilder->method('findOne')->willReturn($leadCapture);

        $lcRepo = $this->createMock(RDBRepository::class);
        $lcRepo->method('where')->willReturn($lcSelectBuilder);

        $this->entityManager->method('getRDBRepositoryByClass')
            ->willReturnCallback(function (string $className) use ($lcRepo, $leadRepo) {
                if ($className === LeadCapture::class) {
                    return $lcRepo;
                }

                return $leadRepo;
            });

        // Realistic EspoCRM FieldUtil::getActualAttributeList('Lead', 'name') omits 'name'.
        $this->fieldUtil->method('getActualAttributeList')
            ->with(Lead::ENTITY_TYPE, Field::NAME)
            ->willReturn(['salutationName', 'firstName', 'lastName', 'middleName']);
        $this->fieldUtil->method('getFieldType')
            ->with(Lead::ENTITY_TYPE, Field::NAME)
            ->willReturn('personName');

        $recordService = $this->createMock(RecordService::class);
        $this->serviceContainer->method('getByClass')->with(Lead::class)->willReturn($recordService);

        $logRecord = $this->createMock(LeadCaptureLogRecord::class);
        $this->entityManager->method('getNewEntity')
            ->with(LeadCaptureLogRecord::ENTITY_TYPE)
            ->willReturn($logRecord);

        $savedEntities = [];
        $this->entityManager->expects($this->exactly(2))
            ->method('saveEntity')
            ->willReturnCallback(function (Entity $entity) use (&$savedEntities): void {
                $savedEntities[] = $entity;
            });

        $this->service->capture('valid-api-key', (object) [
            Field::NAME => 'John Doe',
            'assignedUserId' => 'evil-admin',
        ]);

        $this->assertSame(['firstName' => 'John', 'lastName' => 'Doe'], $setAttributes);
        $this->assertCount(2, $savedEntities);
        $this->assertSame($lead, $savedEntities[0]);
    }

    public function testCaptureValidatesCombinedNameTypeInsteadOfSilentlyStrippingIt(): void
    {
        $leadCapture = $this->createLeadCaptureMock([
            'isActive' => true,
            'optInConfirmation' => false,
            'fieldList' => [Field::NAME],
        ]);

        $lead = $this->createLeadMock();
        $lead->expects($this->never())->method('set');

        $leadRepo = $this->createMock(RDBRepository::class);
        $leadRepo->method('getNew')->willReturn($lead);

        $lcSelectBuilder = $this->createMock(RDBSelectBuilder::class);
        $lcSelectBuilder->method('findOne')->willReturn($leadCapture);

        $lcRepo = $this->createMock(RDBRepository::class);
        $lcRepo->method('where')->willReturn($lcSelectBuilder);

        $this->entityManager->method('getRDBRepositoryByClass')
            ->willReturnCallback(function (string $className) use ($lcRepo, $leadRepo) {
                if ($className === LeadCapture::class) {
                    return $lcRepo;
                }

                return $leadRepo;
            });

        $this->fieldUtil->method('getActualAttributeList')
            ->with(Lead::ENTITY_TYPE, Field::NAME)
            ->willReturn(['salutationName', 'firstName', 'lastName', 'middleName']);
        $this->fieldUtil->method('getFieldType')
            ->with(Lead::ENTITY_TYPE, Field::NAME)
            ->willReturn('personName');

        $recordService = $this->createMock(RecordService::class);
        $recordService->expects($this->never())->method('sanitizeInput');
        $this->serviceContainer->method('getByClass')->with(Lead::class)->willReturn($recordService);

        $this->entityManager->expects($this->never())->method('saveEntity');

        $this->expectException(BadRequest::class);
        $this->expectExceptionMessage('Invalid name.');

        $this->service->capture('valid-api-key', (object) [
            Field::NAME => ['evil'],
            'firstName' => 'Alice',
        ]);
    }
}
