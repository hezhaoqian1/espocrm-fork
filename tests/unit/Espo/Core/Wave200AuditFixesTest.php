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

namespace tests\unit\Espo\Core;

use Espo\Core\Acl\AssignmentChecker\AssignmentCheckerManager;
use Espo\Core\Acl\AssignmentChecker\Helper as AssignmentCheckerHelper;
use Espo\Core\Acl\SystemRestriction;
use Espo\Core\Acl\Table;
use Espo\Core\AclManager;
use Espo\Core\Currency\ConfigDataProvider as CurrencyConfig;
use Espo\Core\Field\LinkParent;
use Espo\Core\FieldValidation\FieldValidationManager;
use Espo\Core\FileStorage\Manager as FileStorageManager;
use Espo\Core\Htmlizer\Htmlizer;
use Espo\Core\Htmlizer\HtmlizerFactory;
use Espo\Core\InjectableFactory;
use Espo\Core\Job\JobSchedulerFactory;
use Espo\Core\Mail\EmailSender;
use Espo\Core\Mail\Sender as MailSender;
use Espo\Core\Name\Field;
use Espo\Core\ORM\Entity as CoreEntity;
use Espo\Core\ORM\EntityManager;
use Espo\Core\PhoneNumber\Sanitizer as PhoneNumberSanitizer;
use Espo\Core\Portal\Acl as PortalAcl;
use Espo\Core\Record\Deleted\DefaultRestorer;
use Espo\Core\Record\Deleted\Restorer;
use Espo\Core\Record\Deleted\RestorerFactory;
use Espo\Core\Record\Service as RecordService;
use Espo\Core\Record\ServiceContainer;
use Espo\Core\Select\SelectBuilder;
use Espo\Core\Select\SelectBuilderFactory;
use Espo\Core\Utils\Acl\UserAclManagerProvider;
use Espo\Core\Utils\Config;
use Espo\Core\Utils\Config\ApplicationConfig;
use Espo\Core\Utils\Language;
use Espo\Core\Utils\Language\LanguageFactory;
use Espo\Core\Utils\Log;
use Espo\Core\Utils\Metadata;
use Espo\Core\Utils\TemplateFileManager;
use Espo\Entities\Email;
use Espo\Entities\Import as ImportEntity;
use Espo\Entities\Note;
use Espo\Entities\Notification;
use Espo\Entities\Pipeline;
use Espo\Entities\PipelineStage;
use Espo\Entities\Preferences;
use Espo\Entities\User;
use Espo\Hooks\PipelineStage\Order as PipelineStageOrderHook;
use Espo\Modules\Crm\Entities\Contact;
use Espo\ORM\Defs;
use Espo\ORM\Defs\EntityDefs;
use Espo\ORM\Defs\Params\RelationParam;
use Espo\ORM\Defs\RelationDefs;
use Espo\ORM\Entity;
use Espo\ORM\EntityCollection;
use Espo\ORM\Name\Attribute;
use Espo\ORM\Query\Select;
use Espo\ORM\Repository\Option\RemoveOptions;
use Espo\ORM\Repository\RDBRelation;
use Espo\ORM\Repository\RDBRelationSelectBuilder;
use Espo\ORM\Repository\RDBRepository;
use Espo\ORM\Repository\RDBSelectBuilder;
use Espo\ORM\TransactionManager;
use Espo\Tools\EmailNotification\Processor as EmailNotificationProcessor;
use Espo\Tools\Import\Import;
use Espo\Tools\Import\Params as ImportParams;
use Espo\Tools\Notification\RecordService as NotificationRecordService;
use Espo\Tools\OpenApi\Util\EnumOptionsProvider;
use Espo\Tools\Pipeline\CacheClearer as PipelineCacheClearer;
use Espo\Tools\Pipeline\MoveService as PipelineMoveService;
use Espo\Tools\Stream\NoteAccessControl;
use Espo\Tools\User\PreferencesProvider;
use PDOException;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

/**
 * Wave #200: Closure of Adversarial Bug Hunter 495e8450 verified HIGH defects (#1, #2, #3)
 * plus QA live-radar BUG-19 (Pipeline cascade restore order & cache).
 */
class Wave200AuditFixesTest extends TestCase
{
    public function testEmailNotificationProcessorAppliesNoteAccessControlAndCanReadEntityNameOnMentionPostAndEmailReceived(): void
    {
        $recipient = $this->createMock(User::class);
        $recipient->method('getId')->willReturn('u-portal');
        $recipient->method('isActive')->willReturn(true);
        $recipient->method('isPortal')->willReturn(false);
        $recipient->method('getEmailAddress')->willReturn('recipient@example.com');
        $recipient->method('get')->willReturnCallback(static fn (string $k): mixed => match ($k) {
            'emailAddress' => 'recipient@example.com',
            default => null,
        });

        $preferences = $this->createMock(Preferences::class);
        $preferences->method('get')->willReturnCallback(static fn (string $k): mixed => match ($k) {
            'receiveMentionEmailNotifications' => true,
            default => null,
        });

        // User can read Contact scope & 'name' field superficially, but Contact.firstName is FORBIDDEN!
        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('tryCheck')->willReturn(true);
        $aclManager->method('check')->willReturn(true);
        $aclManager->method('checkEntityRead')->willReturn(true);
        $aclManager->method('checkEntityStream')->willReturn(true);
        $aclManager->method('checkField')->willReturnCallback(
            static fn (User $u, string $scope, string $field): bool => !(
                ($scope === Contact::ENTITY_TYPE && $field === 'firstName') ||
                ($scope === Email::ENTITY_TYPE && $field === 'subject')
            )
        );
        $aclManager->method('getScopeForbiddenFieldList')->willReturn([]);
        $aclManager->method('getScopeForbiddenAttributeList')->willReturn([]);

        $aclProvider = $this->createMock(UserAclManagerProvider::class);
        $aclProvider->method('get')->with($recipient)->willReturn($aclManager);

        $contactParent = new CoreEntity(Contact::ENTITY_TYPE, [
            'attributes' => [
                Attribute::ID => ['type' => Entity::VARCHAR],
                Field::NAME => ['type' => Entity::VARCHAR],
            ],
        ], $this->createMock(EntityManager::class));
        $contactParent->set(Attribute::ID, 'c-1');
        $contactParent->set(Field::NAME, 'Secret Person Name');

        $note = new Note(Note::ENTITY_TYPE, [
            'attributes' => [
                Attribute::ID => ['type' => Entity::VARCHAR],
                'type' => ['type' => Entity::VARCHAR],
                'parentType' => ['type' => Entity::VARCHAR],
                'parentId' => ['type' => Entity::VARCHAR],
                'createdById' => ['type' => Entity::FOREIGN_ID],
                'createdByName' => ['type' => Entity::FOREIGN],
                'post' => ['type' => Entity::TEXT],
                'isInternal' => ['type' => Entity::BOOL],
                'data' => ['type' => Entity::JSON_OBJECT],
            ],
        ], $this->createMock(EntityManager::class));
        $note->set([
            Attribute::ID => 'n-1',
            'type' => Note::TYPE_POST,
            'parentType' => Contact::ENTITY_TYPE,
            'parentId' => 'c-1',
            'createdById' => 'u-author',
            'createdByName' => 'Hidden Author',
            'post' => 'Hello @recipient',
            'isInternal' => false,
        ]);

        $emailEntity = $this->createMock(Email::class);
        $emailEntity->method('setSubject')->willReturnSelf();
        $emailEntity->method('setBody')->willReturnSelf();
        $emailEntity->method('setIsHtml')->willReturnSelf();
        $emailEntity->method('addToAddress')->willReturnSelf();
        $emailEntity->method('setParent')->willReturnSelf();

        $emailRepo = $this->createMock(RDBRepository::class);
        $emailRepo->method('getNew')->willReturn($emailEntity);

        $em = $this->createMock(EntityManager::class);
        $em->method('hasRepository')->willReturn(true);
        $em->method('getRDBRepositoryByClass')->with(Email::class)->willReturn($emailRepo);
        $em->method('getNewEntity')->with(Email::ENTITY_TYPE)->willReturn($emailEntity);
        $em->method('getEntityById')->willReturnCallback(static fn (string $type, string $id): ?Entity => match ($type) {
            Note::ENTITY_TYPE => $note,
            Contact::ENTITY_TYPE => $contactParent,
            User::ENTITY_TYPE => $recipient,
            Preferences::ENTITY_TYPE => $preferences,
            default => null,
        });

        $renderedDataCalls = [];
        $htmlizer = $this->createMock(Htmlizer::class);
        $htmlizer->method('render')->willReturnCallback(
            static function (Entity $e, string $tpl, array $data) use (&$renderedDataCalls): string {
                $renderedDataCalls[] = [
                    'data' => $data,
                    'createdByName' => $e->get('createdByName'),
                ];

                return 'rendered';
            }
        );

        $htmlizerFactory = $this->createMock(HtmlizerFactory::class);
        $htmlizerFactory->method('create')->willReturn($htmlizer);
        $htmlizerFactory->method('createForUser')->willReturn($htmlizer);

        $mailSender = $this->createMock(MailSender::class);
        $mailSender->method('withAddedHeader')->willReturnSelf();
        $emailSender = $this->createMock(EmailSender::class);
        $emailSender->method('withParams')->willReturn($mailSender);

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')->willReturnCallback(static fn (mixed $path): mixed => match ($path) {
            ['entityDefs', Contact::ENTITY_TYPE, 'fields', Field::NAME, 'type'] => 'personName',
            default => null,
        });

        $tplMgr = $this->createMock(TemplateFileManager::class);
        $tplMgr->method('getTemplate')->willReturn('tpl');

        $lang = $this->createMock(Language::class);
        $lang->method('translateLabel')->willReturn('Contact');
        $langFactory = $this->createMock(LanguageFactory::class);
        $langFactory->method('create')->willReturn($lang);

        $config = $this->createMock(Config::class);
        $config->method('get')->willReturnCallback(static fn (string $k): mixed => match ($k) {
            'personNameFormat' => 'firstLast',
            default => null,
        });

        $appConfig = $this->createMock(ApplicationConfig::class);
        $appConfig->method('getSiteUrl')->willReturn('https://crm.example.com');

        // NoteAccessControl scrubs createdByName when recipient cannot read author!
        $nacApplyCalls = 0;
        $noteAccessControl = $this->createMock(NoteAccessControl::class);
        $noteAccessControl->method('apply')->willReturnCallback(
            static function (Note $n) use (&$nacApplyCalls): void {
                $nacApplyCalls++;
                $n->clear('createdById');
                $n->clear('createdByName');
            }
        );

        $processor = new EmailNotificationProcessor(
            $em,
            $htmlizerFactory,
            $emailSender,
            $config,
            $this->createMock(InjectableFactory::class),
            $tplMgr,
            $metadata,
            $lang,
            $this->createMock(Log::class),
            $noteAccessControl,
            $appConfig,
            $aclProvider,
            $langFactory,
        );

        $notification = $this->getMockBuilder(Notification::class)
            ->setConstructorArgs([
                Notification::ENTITY_TYPE,
                [
                    'attributes' => [
                        Attribute::ID => ['type' => Entity::VARCHAR],
                        'userId' => ['type' => Entity::VARCHAR],
                        'relatedId' => ['type' => Entity::VARCHAR],
                        'relatedType' => ['type' => Entity::VARCHAR],
                    ],
                ],
                $em,
            ])
            ->onlyMethods(['getRelated'])
            ->getMock();
        $notification->method('getRelated')->willReturn(LinkParent::create(Note::ENTITY_TYPE, 'n-1'));
        $notification->set([
            Attribute::ID => 'notif-1',
            'userId' => 'u-portal',
            'relatedId' => 'n-1',
            'relatedType' => Note::ENTITY_TYPE,
        ]);

        // 1. Mention in post: MUST apply NoteAccessControl (scrubbing userName & $note) AND scrub parentName via canReadEntityName!
        $mentionMethod = new ReflectionMethod(EmailNotificationProcessor::class, 'processNotificationMentionInPost');
        $mentionMethod->invoke($processor, $notification);

        $this->assertGreaterThanOrEqual(
            1,
            $nacApplyCalls,
            'Auditor 495e8450 #1 HIGH: processNotificationMentionInPost() must invoke NoteAccessControl::apply() on a cloned Note.'
        );
        $this->assertNotEmpty($renderedDataCalls);
        $this->assertSame('', $renderedDataCalls[0]['data']['userName'] ?? null, 'processNotificationMentionInPost() must not leak scrubbed createdByName.');
        $this->assertSame('', $renderedDataCalls[0]['data']['parentName'] ?? null, 'processNotificationMentionInPost() must enforce canReadEntityName() for Contact.firstName.');
        $this->assertNull($renderedDataCalls[0]['createdByName'], 'Htmlizer must receive scrubbed cloned Note.');

        // 2. Note post: MUST also apply NoteAccessControl AND enforce canReadEntityName!
        $renderedDataCalls = [];
        $beforePostCalls = $nacApplyCalls;
        $notePostMethod = new ReflectionMethod(EmailNotificationProcessor::class, 'processNotificationNotePost');
        $notePostMethod->invoke($processor, $note, $recipient);

        $this->assertGreaterThan(
            $beforePostCalls,
            $nacApplyCalls,
            'Auditor 495e8450 #1 HIGH: processNotificationNotePost() must invoke NoteAccessControl::apply() on a cloned Note.'
        );
        $this->assertNotEmpty($renderedDataCalls);
        $this->assertSame('', $renderedDataCalls[0]['data']['userName'] ?? null, 'processNotificationNotePost() must not leak scrubbed createdByName.');
        $this->assertSame('', $renderedDataCalls[0]['data']['parentName'] ?? null, 'processNotificationNotePost() must enforce canReadEntityName() for Contact.firstName.');
    }

    public function testNotificationRecordServiceGetRestrictedRelatedScopesIsPortalAwareForPortalResolver(): void
    {
        $portalUser = $this->createMock(User::class);
        $portalUser->method('isPortal')->willReturn(true);
        $portalUser->method('isAdmin')->willReturn(false);
        $portalUser->method('isEffectiveAdmin')->willReturn(false);
        $portalUser->method('isSuperAdmin')->willReturn(false);

        $portalAcl = $this->createMock(PortalAcl::class);
        $portalAcl->method('checkAdmin')->willReturn(false);
        $portalAcl->method('checkScope')->with('PortalGuarded', Table::ACTION_READ)->willReturn(true);
        $portalAcl->method('getLevel')->with('PortalGuarded', Table::ACTION_READ)->willReturn(Table::LEVEL_NO);

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')->willReturnCallback(static fn (mixed $path, mixed $default = null): mixed => match ($path) {
            'scopes' => [
                'PortalGuarded' => ['entity' => true, 'acl' => 'boolean'],
            ],
            ['scopes', 'PortalGuarded', 'acl'] => 'boolean',
            ['selectDefs', 'PortalGuarded', 'portalAccessControlFilterResolverClassName'] => 'Espo\\Custom\\PortalResolver',
            default => $default,
        });

        $em = $this->createMock(EntityManager::class);
        $em->method('hasRepository')->with('PortalGuarded')->willReturn(true);
        $em->method('getRepository')->with('PortalGuarded')->willReturn($this->createMock(RDBRepository::class));

        $recSvc = new NotificationRecordService(
            $em,
            $portalAcl,
            $metadata,
            $this->createMock(NoteAccessControl::class),
            $this->createMock(SelectBuilderFactory::class),
            $this->createMock(Config::class),
            $this->createMock(PreferencesProvider::class),
        );
        $recSvc->setUser($portalUser);

        $method = new ReflectionMethod(NotificationRecordService::class, 'getRestrictedRelatedScopes');
        /** @var string[] $restricted */
        $restricted = $method->invoke($recSvc, $portalUser);

        $this->assertContains(
            'PortalGuarded',
            $restricted,
            'Auditor 495e8450 #2 HIGH: getRestrictedRelatedScopes() must inspect portalAccessControlFilterResolverClassName when ACL is PortalAcl.'
        );
    }

    public function testImportUpdateByParsesLocaleTypedLookupValuesAndCatchesLookupPdoExceptionPerRow(): void
    {
        $rawDefs = [
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'closeDate' => ['type' => Entity::DATE],
                'amount' => ['type' => Entity::FLOAT],
                'employees' => ['type' => Entity::INT],
            ],
            'fields' => [
                'closeDate' => ['type' => 'date'],
                'amount' => ['type' => 'float'],
                'employees' => ['type' => 'int'],
            ],
            'relations' => [],
        ];
        $entityDefs = EntityDefs::fromRaw($rawDefs, 'Opportunity');

        $defs = $this->createMock(Defs::class);
        $defs->method('getEntity')->with('Opportunity')->willReturn($entityDefs);

        $capturedWhere = null;
        $throwPdo = false;

        $sb = $this->createMock(RDBSelectBuilder::class);
        $sb->method('where')->willReturnCallback(static function (array $where) use (&$capturedWhere, $sb): RDBSelectBuilder {
            $capturedWhere = $where;

            return $sb;
        });
        $sb->method('findOne')->willReturnCallback(static function () use (&$throwPdo): ?Entity {
            if ($throwPdo) {
                throw new PDOException('SQLSTATE[22P02]: Invalid text representation');
            }

            return null;
        });

        $repo = $this->createMock(RDBRepository::class);
        $repo->method('clone')->willReturn($sb);

        $em = $this->createMock(EntityManager::class);
        $em->method('getDefs')->willReturn($defs);
        $em->method('getRDBRepository')->with('Opportunity')->willReturn($repo);
        $em->method('getNewEntity')->with('Opportunity')->willReturnCallback(
            static fn (): CoreEntity => new CoreEntity('Opportunity', $rawDefs, $em)
        );

        $selectBuilder = $this->createMock(SelectBuilder::class);
        $selectBuilder->method('forUser')->willReturnSelf();
        $selectBuilder->method('from')->willReturnSelf();
        $selectBuilder->method('withAccessControlFilter')->willReturnSelf();
        $selectBuilder->method('build')->willReturn(Select::fromRaw(['from' => 'Opportunity']));

        $sbf = $this->createMock(SelectBuilderFactory::class);
        $sbf->method('create')->willReturn($selectBuilder);

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('getScopeForbiddenAttributeList')->willReturn([]);

        $svcContainer = $this->createMock(ServiceContainer::class);
        $svcContainer->method('get')->willReturn($this->createMock(RecordService::class));

        $import = new Import(
            $aclManager,
            $em,
            $this->createMock(Metadata::class),
            $this->createMock(User::class),
            $this->createMock(FileStorageManager::class),
            $svcContainer,
            $this->createMock(JobSchedulerFactory::class),
            $this->createMock(Log::class),
            $this->createMock(FieldValidationManager::class),
            $this->createMock(PhoneNumberSanitizer::class),
            $this->createMock(CurrencyConfig::class),
            $this->createMock(SystemRestriction::class),
            $this->createMock(AssignmentCheckerManager::class),
            $this->createMock(AssignmentCheckerHelper::class),
            $this->createMock(InjectableFactory::class),
            $sbf,
        );

        $import->setEntityType('Opportunity');
        $import->setParams(
            ImportParams::create()
                ->withAction(ImportParams::ACTION_UPDATE)
                ->withDateFormat('MM/DD/YYYY')
                ->withDecimalMark(',')
                ->withUpdateBy([0, 1, 2])
        );

        $importEntity = $this->createMock(ImportEntity::class);
        $importEntity->method('getId')->willReturn('imp-1');

        $importRow = new ReflectionMethod(Import::class, 'importRow');
        $errorIndex = 0;

        // Part A: Locale-formatted DATE ('12/13/2026'), FLOAT ('10,50'), INT ('1.234') must be normalized before SQL lookup!
        $importRow->invokeArgs($import, [['closeDate', 'amount', 'employees'], ['12/13/2026', '10,50', '1.234'], 0, $importEntity, &$errorIndex]);

        $this->assertSame(
            [
                'closeDate' => '2026-12-13',
                'amount' => 10.5,
                'employees' => 1234,
            ],
            $capturedWhere,
            'Auditor 495e8450 #3 HIGH: updateBy lookup must normalize locale-formatted DATE/FLOAT/INT values via parseValue() before querying DB.'
        );

        // Part B: Invalid DATE in updateBy must record row error without executing lookup query!
        $capturedWhere = null;
        $resBadDate = $importRow->invokeArgs($import, [['closeDate', 'amount', 'employees'], ['not-a-date', '10,50', '1.234'], 1, $importEntity, &$errorIndex]);
        $this->assertSame(['isError' => true], $resBadDate);
        $this->assertNull($capturedWhere, 'Invalid typed updateBy value must fail row validation without running SQL lookup.');

        // Part C: PDOException during updateBy lookup must be caught per-row (not abort entire import)!
        $throwPdo = true;
        $resPdo = $importRow->invokeArgs($import, [['closeDate', 'amount', 'employees'], ['12/13/2026', '10,50', '1.234'], 2, $importEntity, &$errorIndex]);
        $this->assertSame(
            ['isError' => true],
            $resPdo,
            'Auditor 495e8450 #3 HIGH: PDOException in updateBy lookup must be caught per-row instead of aborting the entire import.'
        );
    }

    public function testPipelineCascadeDeletePreservesStageOrderAndRestorersClearPipelineCacheAndDrainCursor(): void
    {
        // Part A: Hooks\PipelineStage\Order::afterRemove() skips reOrder() when parent Pipeline is already soft-deleted!
        $pipelineSb = $this->createMock(RDBSelectBuilder::class);
        $pipelineSb->method('findOne')->willReturn(null); // Parent Pipeline already deleted!
        $pipelineRepo = $this->createMock(RDBRepository::class);
        $pipelineRepo->method('where')->with([Attribute::ID => 'pipe-deleted'])->willReturn($pipelineSb);

        $em = $this->createMock(EntityManager::class);
        $em->method('getRDBRepositoryByClass')->with(Pipeline::class)->willReturn($pipelineRepo);

        $moveService = $this->createMock(PipelineMoveService::class);
        $moveService->expects($this->never())->method('reOrder');

        $orderHook = new PipelineStageOrderHook(
            $em,
            $moveService,
            $this->createMock(Defs::class),
            $this->createMock(EnumOptionsProvider::class),
        );

        $stage = $this->createMock(PipelineStage::class);
        $stage->method('get')->with(PipelineStage::ATTR_PIPELINE_ID)->willReturn('pipe-deleted');

        $orderHook->afterRemove($stage, RemoveOptions::fromAssoc([]));

        // Part B: recordDefs/Pipeline.json & recordDefs/PipelineStage.json must declare deletedRestorerClassName
        // and restoring must invoke Pipeline\CacheClearer::clear()!
        foreach (['Pipeline', 'PipelineStage'] as $type) {
            $json = file_get_contents("application/Espo/Resources/metadata/recordDefs/{$type}.json");
            $this->assertIsString($json);
            $decoded = json_decode($json, true);
            $this->assertIsArray($decoded);
            $restorerClass = $decoded['deletedRestorerClassName'] ?? null;
            $this->assertNotEmpty(
                $restorerClass,
                "QA BUG-19: recordDefs/{$type}.json must declare deletedRestorerClassName to clear Pipeline cache on restore."
            );
            $this->assertTrue(class_exists($restorerClass));
        }

        // Part C: DefaultRestorer::restoreRelatedLink() drains sth() collection BEFORE calling nested restorer->restore().
        $events = [];
        $stageEntity = $this->createMock(Entity::class);
        $stageEntity->method('getEntityType')->willReturn(PipelineStage::ENTITY_TYPE);
        $stageEntity->method('hasAttribute')->with(Attribute::DELETED)->willReturn(true);
        $stageEntity->method('get')->with(Attribute::DELETED)->willReturn(true);

        $drainingCollection = new class ([$stageEntity], $events) extends EntityCollection {
            /** @var array<int, string> */
            private array $log;
            private bool $drained = false;

            /**
             * @param Entity[] $data
             * @param array<int, string> $log
             */
            public function __construct(array $data, array &$log)
            {
                parent::__construct($data, PipelineStage::ENTITY_TYPE);
                $this->log = &$log;
            }

            public function valid(): bool
            {
                $valid = parent::valid();

                if (!$valid && !$this->drained) {
                    $this->drained = true;
                    $this->log[] = 'cursor_drained';
                }

                return $valid;
            }
        };

        $relSb = $this->createMock(RDBRelationSelectBuilder::class);
        $relSb->method('sth')->willReturnSelf();
        $relSb->method('where')->willReturnSelf();
        $relSb->method('find')->willReturn($drainingCollection);

        $rel = $this->createMock(RDBRelation::class);
        $rel->method('clone')->willReturn($relSb);

        $relDefs = $this->createMock(RelationDefs::class);
        $relDefs->method('getParam')->willReturnCallback(
            static fn (string $param): mixed => $param === RelationParam::CASCADE_REMOVAL ? true : null
        );
        $relDefs->method('tryGetForeignEntityType')->willReturn(PipelineStage::ENTITY_TYPE);
        $relDefs->method('tryGetForeignRelationName')->willReturn('pipeline');
        $relDefs->method('getType')->willReturn(Entity::HAS_MANY);
        $relDefs->method('getName')->willReturn('stages');

        $foreignRelDefs = $this->createMock(RelationDefs::class);
        $foreignRelDefs->method('getType')->willReturn(Entity::BELONGS_TO);

        $pipeDefs = $this->createMock(EntityDefs::class);
        $pipeDefs->method('getRelationList')->willReturn([$relDefs]);
        $stageDefs = $this->createMock(EntityDefs::class);
        $stageDefs->method('tryGetRelation')->with('pipeline')->willReturn($foreignRelDefs);

        $ormDefs = $this->createMock(Defs::class);
        $ormDefs->method('getEntity')->with(Pipeline::ENTITY_TYPE)->willReturn($pipeDefs);
        $ormDefs->method('tryGetEntity')->with(PipelineStage::ENTITY_TYPE)->willReturn($stageDefs);

        $tx = $this->createMock(TransactionManager::class);
        $tx->method('run')->willReturnCallback(static fn (\Closure $fn): mixed => $fn());

        $pipeRepo = $this->createMock(RDBRepository::class);
        $emRestore = $this->createMock(EntityManager::class);
        $emRestore->method('getTransactionManager')->willReturn($tx);
        $emRestore->method('getRDBRepository')->with(Pipeline::ENTITY_TYPE)->willReturn($pipeRepo);
        $emRestore->method('getDefs')->willReturn($ormDefs);
        $emRestore->method('getRelation')->willReturn($rel);

        $childRestorer = $this->createMock(Restorer::class);
        $childRestorer->expects($this->once())->method('restore')->willReturnCallback(static function () use (&$events): void {
            $events[] = 'restore_child';
        });

        $restorerFactory = $this->createMock(RestorerFactory::class);
        $restorerFactory->method('create')->with(PipelineStage::ENTITY_TYPE)->willReturn($childRestorer);

        $pipeEntity = $this->createMock(Entity::class);
        $pipeEntity->method('getEntityType')->willReturn(Pipeline::ENTITY_TYPE);
        $pipeEntity->method('getId')->willReturn('pipe-1');
        $pipeEntity->method('hasAttribute')->willReturn(false);
        $pipeEntity->method('get')->willReturnCallback(static fn (string $k): mixed => match ($k) {
            Attribute::DELETED => true,
            Field::MODIFIED_AT => '2026-12-13 10:00:00',
            default => null,
        });

        $defaultRestorer = new DefaultRestorer($emRestore, $this->createMock(Metadata::class), $restorerFactory);
        $defaultRestorer->restore($pipeEntity);

        $this->assertSame(
            ['cursor_drained', 'restore_child'],
            $events,
            'QA BUG-19: DefaultRestorer::restoreRelatedLink() must drain sth() cursor BEFORE calling nested child restore().'
        );
    }
}
