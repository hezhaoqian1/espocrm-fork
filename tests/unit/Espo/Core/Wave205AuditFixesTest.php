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
use Espo\Core\Utils\Config\ApplicationConfig;
use Espo\Core\Currency\ConfigDataProvider as CurrencyConfig;
use Espo\Core\Field\LinkParent;
use Espo\Core\FieldValidation\FieldValidationManager;
use Espo\Core\FileStorage\Manager as FileStorageManager;
use Espo\Core\Htmlizer\Htmlizer;
use Espo\Core\Htmlizer\HtmlizerFactory;
use Espo\Core\InjectableFactory;
use Espo\Core\Job\JobSchedulerFactory;
use Espo\Core\Mail\EmailSender;
use Espo\Core\Name\Field;
use Espo\Core\ORM\Entity as CoreEntity;
use Espo\Core\ORM\EntityManager;
use Espo\Core\PhoneNumber\Sanitizer as PhoneNumberSanitizer;
use Espo\Core\Record\ServiceContainer as RecordServiceContainer;
use Espo\Core\FieldValidation\Exceptions\ValidationError;
use Espo\Core\Select\SelectBuilderFactory;
use Espo\Core\Utils\Acl\UserAclManagerProvider;
use Espo\Core\Utils\Config;
use Espo\Core\Utils\Language;
use Espo\Core\Utils\Language\LanguageFactory;
use Espo\Core\Utils\Log;
use Espo\Core\Utils\Metadata;
use Espo\Core\Utils\TemplateFileManager;
use Espo\Entities\Email;
use Espo\Entities\Note;
use Espo\Entities\Portal;
use Espo\Entities\Preferences;
use Espo\Entities\User;
use Espo\ORM\BaseEntity;
use Espo\ORM\Defs;
use Espo\ORM\Defs\EntityDefs;
use Espo\ORM\Entity;
use Espo\ORM\Name\Attribute;
use Espo\ORM\Relation\RDBRelations;
use Espo\ORM\Repository\RDBRepository;
use Espo\ORM\Value\GeneralAttributeExtractor;
use Espo\ORM\Value\GeneralValueFactory;
use Espo\ORM\Value\ValueAccessor;
use Espo\ORM\Value\ValueAccessorFactory;
use Espo\Repositories\Portal as PortalRepository;
use Espo\Tools\EmailNotification\AssignmentProcessor;
use Espo\Tools\EmailNotification\AssignmentProcessorData;
use Espo\Tools\EmailNotification\Processor as EmailNotificationProcessor;
use Espo\Tools\Import\Import;
use Espo\Tools\Import\Params as ImportParams;
use Espo\Tools\Stream\NoteAccessControl;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use ReflectionProperty;

/**
 * Wave #205 TDD regressions closing all 6 concrete bugs from Waves #200-#203 Quality Audit (ce25731b) & QA [00:25] M3/M4:
 * 1. [HIGH] BaseEntity::__clone() & RDBRelations::__clone() rebinding $valueAccessor, $relations & deep-cloning containers
 * 2. [HIGH] AssignmentProcessor::canReadEntityName() & loadParentNameFields() checking forbidden*List & honoring personNameFormat
 * 3. [HIGH] Import::parseValue() DateTime::createFromFormat('!' . ...) deterministic DATE/DATETIME parsing
 * 4. [MEDIUM] Import VARCHAR/URL truncation parity in parseUpdateByLookupValue() & no bisected %XX URL escapes
 * 5. [MEDIUM] Import::parseValue() whitespace-only typed/JSON cells -> null & guarded Json::decode() -> ValidationError
 * 6. [MEDIUM] EmailNotification\Processor superParentName post-ACL guard & null Portal URL TypeError fix
 */
class Wave205AuditFixesTest extends TestCase
{
    public function testBaseEntityCloneRebindsValueAccessorRelationsAndDeepClonesContainers(): void
    {
        $defs = [
            'attributes' => [
                Attribute::ID => ['type' => Entity::ID],
                'parentId' => ['type' => Entity::FOREIGN_ID],
                'parentType' => ['type' => Entity::VARCHAR],
                'parentName' => ['type' => Entity::FOREIGN],
                'data' => ['type' => Entity::JSON_OBJECT],
            ],
            'fields' => [
                'parent' => ['type' => 'linkParent'],
            ],
        ];

        $em = $this->createMock(EntityManager::class);
        $em->method('getDefs')->willReturn($this->createMock(Defs::class));

        $createdForEntities = [];
        $vaFactory = $this->createMock(ValueAccessorFactory::class);
        $vaFactory->method('create')->willReturnCallback(
            function (Entity $entity) use (&$createdForEntities): ValueAccessor {
                $createdForEntities[] = $entity;

                $genValFactory = $this->createMock(GeneralValueFactory::class);
                $genValFactory->method('isCreatableFromEntity')->willReturnCallback(
                    static fn (Entity $e, string $field): bool => $e->get('parentId') !== null && $e->get('parentType') !== null
                );
                $genValFactory->method('createFromEntity')->willReturnCallback(
                    static fn (Entity $e, string $field): LinkParent => LinkParent::create(
                        (string) $e->get('parentType'),
                        (string) $e->get('parentId')
                    )
                );

                return new ValueAccessor(
                    $entity,
                    $genValFactory,
                    $this->createMock(GeneralAttributeExtractor::class)
                );
            }
        );

        $relations = new RDBRelations($em);

        $orig = new BaseEntity(
            Note::ENTITY_TYPE,
            $defs,
            $em,
            $vaFactory,
            $relations,
        );
        $relations->setEntity($orig);
        $orig->set([
            Attribute::ID => 'note-1',
            'parentType' => 'Account',
            'parentId' => 'secret-acc',
            'data' => (object) ['value' => 'SecretStatus'],
        ]);

        $cloned = clone $orig;
        $cloned->clear('parentId');
        $cloned->clear('parentType');

        // 1. ValueAccessor on cloned entity must read from $cloned (returning null), NOT $orig!
        $this->assertNull(
            $cloned->getValueObject('parent'),
            'Auditor ce25731b #1 HIGH: BaseEntity::__clone() must rebind $valueAccessor to the cloned entity so cleared attributes cannot be read back from the original entity.'
        );
        $this->assertNotNull($orig->getValueObject('parent'), 'Original entity parent must remain intact.');

        // 2. RDBRelations on cloned entity must be a distinct instance bound to $cloned (NOT $orig)!
        $relProp = new ReflectionProperty(BaseEntity::class, 'relations');
        $clonedRelations = $relProp->getValue($cloned);
        $this->assertInstanceOf(RDBRelations::class, $clonedRelations);
        $this->assertNotSame($relations, $clonedRelations, 'Cloned entity must not share RDBRelations instance with original.');
        $this->assertSame($cloned, $clonedRelations->getEntity(), 'Cloned RDBRelations must point to the cloned entity.');
        $this->assertSame($orig, $relations->getEntity(), 'Original RDBRelations must remain bound to original entity.');

        // 3. Raw valuesContainer stdClass must be deep-cloned (not shared object reference).
        $vcProp = new ReflectionProperty(BaseEntity::class, 'valuesContainer');
        $origVc = $vcProp->getValue($orig);
        $clonedVc = $vcProp->getValue($cloned);
        $this->assertNotSame(
            $origVc['data'],
            $clonedVc['data'],
            'BaseEntity::__clone() must deep-clone valuesContainer stdClass objects.'
        );
    }

    public function testAssignmentProcessorChecksForbiddenFieldAndAttributeListsAndHonorsPersonNameFormat(): void
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('u-recip');
        $user->method('isActive')->willReturn(true);
        $user->method('isPortal')->willReturn(false);
        $user->method('get')->willReturnCallback(static fn (string $k): mixed => match ($k) {
            'emailAddress' => 'recip@example.test',
            Field::NAME => 'Recipient',
            default => null,
        });
        $user->method('getEmailAddress')->willReturn('recip@example.test');

        $assigner = $this->createMock(User::class);
        $assigner->method('getId')->willReturn('u-assigner');
        $assigner->method('get')->willReturnCallback(static fn (string $k): mixed => match ($k) {
            Field::NAME => 'Secret Assigner',
            default => null,
        });

        $prefs = $this->createMock(Preferences::class);
        $prefs->method('get')->willReturnCallback(static fn (string $k): mixed => match ($k) {
            'receiveAssignmentEmailNotifications' => true,
            'language' => 'en_US',
            default => null,
        });

        $em = $this->createMock(EntityManager::class);
        $em->method('hasRepository')->willReturn(true);
        $task = new CoreEntity('Task', [
            'attributes' => [
                Attribute::ID => ['type' => Entity::ID],
                Field::NAME => ['type' => Entity::VARCHAR],
                'assignedUserId' => ['type' => Entity::FOREIGN_ID],
                'parentType' => ['type' => Entity::VARCHAR],
                'parentId' => ['type' => Entity::FOREIGN_ID],
                'parentName' => ['type' => Entity::FOREIGN],
            ],
        ], $em);
        $task->set([
            Attribute::ID => 't-205',
            Field::NAME => 'Task Name',
            'assignedUserId' => 'u-recip',
            'parentType' => 'Account',
            'parentId' => 'acc-secret',
            'parentName' => 'Secret Account',
        ]);

        $emailEntity = $this->createMock(Email::class);
        $emailRepo = $this->createMock(RDBRepository::class);
        $emailRepo->method('getNew')->willReturn($emailEntity);
        $em->method('getNewEntity')->with(Email::ENTITY_TYPE)->willReturn($emailEntity);

        $userRepo = $this->createMock(RDBRepository::class);
        $userRepo->method('getById')->willReturnCallback(static fn (string $id): ?Entity => match ($id) {
            'u-recip' => $user,
            'u-assigner' => $assigner,
            default => null,
        });

        $em->method('getEntityById')->willReturnCallback(static fn (string $type, string $id): ?Entity => match ([$type, $id]) {
            [User::ENTITY_TYPE, 'u-recip'] => $user,
            [User::ENTITY_TYPE, 'u-assigner'] => $assigner,
            [Preferences::ENTITY_TYPE, 'u-recip'] => $prefs,
            ['Task', 't-205'] => $task,
            default => null,
        });
        $em->method('getRDBRepositoryByClass')->willReturnCallback(
            static fn (string $cls): RDBRepository => $cls === User::class ? $userRepo : $emailRepo
        );

        // Case A: checkField() returns true for User.name, but getScopeForbiddenAttributeList() forbids 'name',
        // AND getScopeForbiddenFieldList() forbids 'parent' on Task!
        $aclMgr = $this->createMock(AclManager::class);
        $aclMgr->method('tryCheck')->willReturn(true);
        $aclMgr->method('check')->willReturn(true);
        $aclMgr->method('checkEntityRead')->willReturn(true);
        $aclMgr->method('checkField')->willReturn(true);
        $aclMgr->method('getScopeForbiddenAttributeList')->willReturnCallback(
            static fn (User $u, string $scope): array => $scope === User::ENTITY_TYPE ? [Field::NAME] : []
        );
        $aclMgr->method('getScopeForbiddenFieldList')->willReturnCallback(
            static fn (User $u, string $scope): array => $scope === 'Task' ? ['parent'] : []
        );

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')->willReturnCallback(static fn (array $path): mixed => match ($path) {
            ['entityDefs', 'Task', 'fields'] => ['parent' => ['type' => 'linkParent']],
            ['entityDefs', User::ENTITY_TYPE, 'fields', Field::NAME, 'type'] => 'personName',
            default => null,
        });

        $config = $this->createMock(Config::class);
        $config->method('get')->willReturnCallback(static fn (string $k): mixed => match ($k) {
            'siteUrl' => 'https://crm.test',
            'personNameFormat' => 'firstLast',
            'assignmentEmailNotifications' => true,
            'assignmentEmailNotificationsEntityList' => ['Task'],
            default => null,
        });

        $capturedTemplateData = null;
        $htmlizer = $this->createMock(Htmlizer::class);
        $htmlizer->method('render')->willReturnCallback(
            static function (mixed ...$args) use (&$capturedTemplateData): string {
                foreach ($args as $arg) {
                    if (is_array($arg)) {
                        $capturedTemplateData = $arg;
                    }
                }

                return 'rendered';
            }
        );
        $htmlizerFactory = $this->createMock(HtmlizerFactory::class);
        $htmlizerFactory->method('createForUser')->willReturn($htmlizer);

        $tplMgr = $this->createMock(TemplateFileManager::class);
        $tplMgr->method('getTemplate')->willReturn('tpl');

        $lang = $this->createMock(Language::class);
        $lang->method('translateLabel')->willReturn('Task');
        $langFactory = $this->createMock(LanguageFactory::class);
        $langFactory->method('create')->willReturn($lang);

        $proc = new AssignmentProcessor(
            $em,
            $htmlizerFactory,
            $this->createMock(EmailSender::class),
            $config,
            $tplMgr,
            $metadata,
            $lang,
            $this->createMock(Log::class),
            $aclMgr,
            $langFactory,
        );

        $proc->process(
            AssignmentProcessorData::create()
                ->withUserId('u-recip')
                ->withAssignerUserId('u-assigner')
                ->withEntityType('Task')
                ->withEntityId('t-205')
        );

        $this->assertSame(
            '',
            $capturedTemplateData['assignerUserName'] ?? null,
            'Auditor ce25731b #2 HIGH: AssignmentProcessor::canReadEntityName() must enforce getScopeForbiddenAttributeList() so forbidden User.name is never leaked.'
        );
        $this->assertFalse($task->has('parentName'), 'Forbidden parent field must clear parentName.');
        $this->assertFalse(
            $task->has('parentId'),
            'Auditor ce25731b #2: Forbidden parent field in loadParentNameFields() must also clear parentId.'
        );
        $this->assertFalse(
            $task->has('parentType'),
            'Auditor ce25731b #2: Forbidden parent field in loadParentNameFields() must also clear parentType.'
        );

        // Case B: Under default personNameFormat='firstLast', denying salutationName & middleName must NOT falsely deny User name!
        $aclMgrFormat = $this->createMock(AclManager::class);
        $aclMgrFormat->method('getScopeForbiddenFieldList')->willReturn([]);
        $aclMgrFormat->method('getScopeForbiddenAttributeList')->willReturn([]);
        $aclMgrFormat->method('checkField')->willReturnCallback(
            static fn (User $u, string $scope, string $field): bool => !in_array($field, ['salutationName', 'middleName'], true)
        );

        $procFormat = new AssignmentProcessor(
            $em,
            $htmlizerFactory,
            $this->createMock(EmailSender::class),
            $config,
            $tplMgr,
            $metadata,
            $lang,
            $this->createMock(Log::class),
            $aclMgrFormat,
            $langFactory,
        );
        $canReadName = new ReflectionMethod(AssignmentProcessor::class, 'canReadEntityName');
        $this->assertTrue(
            $canReadName->invoke($procFormat, $user, User::ENTITY_TYPE),
            'Auditor ce25731b #2 / QA M4: Under personNameFormat=firstLast, denying salutationName/middleName must NOT falsely block User name.'
        );

        // Case C (R1 Blocker #1): parentId in getScopeForbiddenAttributeList() without parent in forbiddenFieldList
        // must clear parentId and parentName and never resolve $parentEntity.
        $taskAttr = new CoreEntity('Task', [
            'attributes' => [
                Attribute::ID => ['type' => Entity::ID],
                'parentType' => ['type' => Entity::VARCHAR],
                'parentId' => ['type' => Entity::FOREIGN_ID],
                'parentName' => ['type' => Entity::FOREIGN],
            ],
        ], $em);
        $taskAttr->set([
            Attribute::ID => 't-attr',
            'parentType' => 'Account',
            'parentId' => 'acc-secret-2',
            'parentName' => 'Secret Attr Account',
        ]);

        $aclMgrAttr = $this->createMock(AclManager::class);
        $aclMgrAttr->method('checkField')->willReturn(true);
        $aclMgrAttr->method('getScopeForbiddenFieldList')->willReturn([]);
        $aclMgrAttr->method('getScopeForbiddenAttributeList')->willReturnCallback(
            static fn (User $u, string $scope): array => $scope === 'Task' ? ['parentId'] : []
        );

        $emAttr = $this->createMock(EntityManager::class);
        $emAttr->expects($this->never())->method('getEntityById');

        $procAttr = new AssignmentProcessor(
            $emAttr,
            $htmlizerFactory,
            $this->createMock(EmailSender::class),
            $config,
            $tplMgr,
            $metadata,
            $lang,
            $this->createMock(Log::class),
            $aclMgrAttr,
            $langFactory,
        );
        $loadParent = new ReflectionMethod(AssignmentProcessor::class, 'loadParentNameFields');
        $loadParent->invoke($procAttr, $taskAttr, $user);

        $this->assertFalse($taskAttr->has('parentId'), 'R1 Blocker #1: Forbidden parentId attribute must be cleared.');
        $this->assertFalse($taskAttr->has('parentName'), 'R1 Blocker #1: Forbidden parentId attribute must also clear parentName.');
    }

    public function testImportDateAndDateTimeCreateFromFormatResetsOmittedTimeComponentsDeterministically(): void
    {
        $import = $this->createImportForUnitTests([
            'attributes' => [
                'dateOnly' => ['type' => Entity::DATE],
                'dateStart' => ['type' => Entity::DATETIME],
            ],
            'fields' => [
                'dateOnly' => ['type' => 'date'],
                'dateStart' => ['type' => 'datetime'],
            ],
        ], $em);

        $entity = new CoreEntity('Account', [
            'attributes' => [
                'dateOnly' => ['type' => Entity::DATE],
                'dateStart' => ['type' => Entity::DATETIME],
            ],
        ], $em);

        $parseValue = new ReflectionMethod(Import::class, 'parseValue');

        // 1. DATE with YYYY-MM (omitted day): without '!' prefix, PHP injects current wall-clock day-of-month (or overflows Feb 31 -> Mar 3)!
        $import->setParams(
            ImportParams::create()
                ->withDateFormat('YYYY-MM')
                ->withTimeFormat('HH:mm')
                ->withTimezone('UTC')
        );
        $this->assertSame(
            '2026-02-01',
            $parseValue->invoke($import, $entity, 'dateOnly', '2026-02'),
            'Auditor ce25731b #3 HIGH: DATE DateTime::createFromFormat() must use "!" prefix and UTC timezone so omitted date components reset to epoch instead of current wall clock.'
        );

        // 2. DATETIME with HH:mm (omitted seconds): without '!' prefix, PHP injects current wall-clock second (breaking updateBy 59/60 times!).
        $import->setParams(
            ImportParams::create()
                ->withDateFormat('YYYY-MM-DD')
                ->withTimeFormat('HH:mm')
                ->withTimezone('UTC')
        );
        $parsedDt = $parseValue->invoke($import, $entity, 'dateStart', '2026-06-15 14:30');
        $this->assertSame(
            '2026-06-15 14:30:00',
            $parsedDt,
            'Auditor ce25731b #3 HIGH: DATETIME DateTime::createFromFormat() must use "!" prefix so omitted seconds are deterministically :00.'
        );

        // 3. Non-UTC timezone (America/New_York EDT = UTC-4) + 12-hour hh:mm A format under "!" prefix
        $import->setParams(
            ImportParams::create()
                ->withDateFormat('YYYY-MM-DD')
                ->withTimeFormat('hh:mm A')
                ->withTimezone('America/New_York')
        );
        $this->assertSame(
            '2026-06-15 18:30:00',
            $parseValue->invoke($import, $entity, 'dateStart', '2026-06-15 02:30 PM'),
            'Non-UTC timezone + 12-hour AM/PM under "!" prefix must convert accurately to UTC with :00 seconds.'
        );
    }

    public function testImportVarcharAndUrlTruncationMatchesUpdateByLookupAndNeverBisectsPercentEscape(): void
    {
        $import = $this->createImportForUnitTests([
            'attributes' => [
                'name' => ['type' => Entity::VARCHAR, 'len' => 10],
                'website' => ['type' => Entity::VARCHAR, 'len' => 29],
            ],
            'fields' => [
                'name' => ['type' => 'varchar'],
                'website' => ['type' => 'url'],
            ],
        ], $em);

        $entity = new CoreEntity('Account', [
            'attributes' => [
                'name' => ['type' => Entity::VARCHAR, 'len' => 10],
                'website' => ['type' => Entity::VARCHAR, 'len' => 29],
            ],
        ], $em);

        $parseValue = new ReflectionMethod(Import::class, 'parseValue');
        $parseLookup = new ReflectionMethod(Import::class, 'parseUpdateByLookupValue');

        // 1. Overlong VARCHAR must match between parseValue() and parseUpdateByLookupValue()
        $storedName = $parseValue->invoke($import, $entity, 'name', 'abcdefghijklmno');
        $lookupName = $parseLookup->invoke($import, 'name', 'abcdefghijklmno');
        $this->assertSame('abcdefghij', $storedName);
        $this->assertSame(
            $storedName,
            $lookupName,
            'Auditor ce25731b #4 MEDIUM: parseUpdateByLookupValue() must truncate VARCHAR identically to prepareAttributeValue() so updateBy re-imports match instead of creating duplicates.'
        );

        // 2. Overlong URL whose encodeUrl() puts "%20" across the maxLength=29 boundary ('https://example.com/1234567' is 27 chars, + '%20' = 30 chars; truncating to 29 chars leaves broken '%2'!).
        $rawUrl = 'https://example.com/1234567 a';
        $storedUrl = $parseValue->invoke($import, $entity, 'website', $rawUrl);
        $lookupUrl = $parseLookup->invoke($import, 'website', $rawUrl);

        $this->assertSame(
            'https://example.com/1234567',
            $storedUrl,
            'Auditor ce25731b #4 MEDIUM: URL truncation must not bisect a %XX percent-escape sequence.'
        );
        $this->assertSame(
            $storedUrl,
            $lookupUrl,
            'Auditor ce25731b #4 MEDIUM: URL updateBy lookup must match stored truncated URL.'
        );
    }

    public function testImportParseValueHandlesWhitespaceEmptyTypedAndJsonCellsAndGuardsMalformedJson(): void
    {
        $import = $this->createImportForUnitTests([
            'attributes' => [
                'tags' => ['type' => Entity::JSON_ARRAY],
                'meta' => ['type' => Entity::JSON_OBJECT],
                'count' => ['type' => Entity::INT],
                'score' => ['type' => Entity::FLOAT],
                'dueDate' => ['type' => Entity::DATE],
            ],
            'fields' => [
                'tags' => ['type' => 'multiEnum'],
                'meta' => ['type' => 'jsonObject'],
                'count' => ['type' => 'int'],
                'score' => ['type' => 'float'],
                'dueDate' => ['type' => 'date'],
            ],
        ], $em);

        $entity = new CoreEntity('Account', [
            'attributes' => [
                'tags' => ['type' => Entity::JSON_ARRAY],
                'meta' => ['type' => Entity::JSON_OBJECT],
                'count' => ['type' => Entity::INT],
                'score' => ['type' => Entity::FLOAT],
                'dueDate' => ['type' => Entity::DATE],
            ],
        ], $em);

        $parseValue = new ReflectionMethod(Import::class, 'parseValue');

        // 1. Whitespace-only cells must return null (NOT [''] for JSON_ARRAY, NOT JsonException for JSON_OBJECT)
        $this->assertNull(
            $parseValue->invoke($import, $entity, 'tags', '   '),
            'Auditor ce25731b #5 MEDIUM: Whitespace-only JSON_ARRAY cell must return null instead of [""].'
        );
        $this->assertNull($parseValue->invoke($import, $entity, 'meta', '   '));
        $this->assertNull($parseValue->invoke($import, $entity, 'count', '   '));
        $this->assertNull($parseValue->invoke($import, $entity, 'score', '   '));
        $this->assertNull($parseValue->invoke($import, $entity, 'dueDate', '   '));

        // 2. Malformed JSON or wrong JSON type must throw ValidationError (never raw JsonException or non-object)
        $threwArray = false;
        try {
            $parseValue->invoke($import, $entity, 'tags', '[High], [Low]');
        } catch (ValidationError) {
            $threwArray = true;
        }
        $this->assertTrue(
            $threwArray,
            'Auditor ce25731b #5 MEDIUM: Invalid JSON starting with "[" in JSON_ARRAY must throw ValidationError instead of uncaught JsonException.'
        );

        $threwScalarObj = false;
        try {
            $parseValue->invoke($import, $entity, 'meta', '123');
        } catch (ValidationError) {
            $threwScalarObj = true;
        }
        $this->assertTrue(
            $threwScalarObj,
            'Auditor ce25731b #5 MEDIUM: Scalar JSON "123" in JSON_OBJECT must throw ValidationError instead of returning int.'
        );
    }

    public function testEmailNotificationProcessorGuardsSuperParentNameReloadAndNullPortalUrl(): void
    {
        $em = $this->createMock(EntityManager::class);

        $caseParent = new CoreEntity('Case', [
            'attributes' => [
                Attribute::ID => ['type' => Entity::ID],
                Field::NAME => ['type' => Entity::VARCHAR],
            ],
        ], $em);
        $caseParent->set([Attribute::ID => 'case-1', Field::NAME => 'Public Case']);

        $secretAccount = new CoreEntity('Account', [
            'attributes' => [
                Attribute::ID => ['type' => Entity::ID],
                Field::NAME => ['type' => Entity::VARCHAR],
            ],
        ], $em);
        $secretAccount->set([Attribute::ID => 'acc-secret', Field::NAME => 'Top Secret Corp']);

        $loadSuperParentCalled = false;
        $note = $this->getMockBuilder(Note::class)
            ->setConstructorArgs([
                Note::ENTITY_TYPE,
                [
                    'attributes' => [
                        Attribute::ID => ['type' => Entity::ID],
                        'type' => ['type' => Entity::VARCHAR],
                        'parentType' => ['type' => Entity::VARCHAR],
                        'parentId' => ['type' => Entity::FOREIGN_ID],
                        'superParentType' => ['type' => Entity::VARCHAR],
                        'superParentId' => ['type' => Entity::FOREIGN_ID],
                        'superParentName' => ['type' => Entity::FOREIGN],
                        'data' => ['type' => Entity::JSON_OBJECT],
                        'isInternal' => ['type' => Entity::BOOL],
                    ],
                ],
                $em,
            ])
            ->onlyMethods(['loadParentNameField', 'getSuperParent'])
            ->getMock();
        $note->set([
            Attribute::ID => 'n-status-205',
            'type' => Note::TYPE_STATUS,
            'parentType' => 'Case',
            'parentId' => 'case-1',
            'superParentType' => 'Account',
            'superParentId' => 'acc-secret',
            'superParentName' => 'Top Secret Corp',
            'data' => (object) ['value' => 'Closed'],
            'isInternal' => false,
        ]);
        $note->method('getSuperParent')->willReturn($secretAccount);
        $note->method('loadParentNameField')->willReturnCallback(
            static function (string $field) use (&$loadSuperParentCalled): void {
                if ($field === 'superParent') {
                    $loadSuperParentCalled = true;
                }
            }
        );

        $portalUser = $this->createMock(User::class);
        $portalUser->method('getId')->willReturn('u-portal-205');
        $portalUser->method('isActive')->willReturn(true);
        $portalUser->method('isPortal')->willReturn(true);
        $portalUser->method('getEmailAddress')->willReturn('portal@example.test');

        // Portal has url === null after loadUrlField()!
        $portal = $this->createMock(Portal::class);
        $portal->method('get')->willReturn(null);

        $portalRepo = $this->createMock(PortalRepository::class);
        $emailEntity = $this->createMock(Email::class);
        $emailEntity->method('setSubject')->willReturnSelf();
        $emailEntity->method('setBody')->willReturnSelf();
        $emailEntity->method('setIsHtml')->willReturnSelf();
        $emailEntity->method('addToAddress')->willReturnSelf();
        $emailEntity->method('setParent')->willReturnSelf();
        $emailEntity->method('set')->willReturnSelf();
        $emailRepo = $this->createMock(RDBRepository::class);
        $emailRepo->method('getNew')->willReturn($emailEntity);

        $em->method('hasRepository')->willReturn(true);
        $em->method('getEntityById')->willReturnCallback(static fn (string $t, string $id): ?Entity => match ([$t, $id]) {
            ['Case', 'case-1'] => $caseParent,
            ['Account', 'acc-secret'] => $secretAccount,
            default => null,
        });
        $em->method('getRepository')->willReturnCallback(
            static fn (string $type): RDBRepository => $type === Portal::ENTITY_TYPE ? $portalRepo : $emailRepo
        );
        $em->method('getRDBRepositoryByClass')->willReturnCallback(
            static fn (string $cls): RDBRepository => $cls === Portal::class ? $portalRepo : $emailRepo
        );

        $aclMgr = $this->createMock(AclManager::class);
        $aclMgr->method('checkScope')->willReturn(true);
        $aclMgr->method('checkField')->willReturn(true);
        $aclMgr->method('checkEntityStream')->willReturnCallback(
            static fn (User $u, Entity $target): bool => $target === $caseParent
        );
        $aclMgr->method('checkEntityRead')->willReturnCallback(
            static fn (User $u, Entity $target): bool => $target === $caseParent
        );
        $aclMgr->method('getScopeForbiddenFieldList')->willReturn([]);
        $aclMgr->method('getScopeForbiddenAttributeList')->willReturn([]);
        $aclMgr->method('tryCheck')->willReturnCallback(
            static fn (User $u, Entity|string $target): bool => $target === $caseParent
        );

        $aclProvider = $this->createMock(UserAclManagerProvider::class);
        $aclProvider->method('get')->willReturn($aclMgr);
        $aclProvider->method('resolveActivePortal')->willReturn($portal);

        $capturedRenderedNote = null;
        $htmlizer = $this->createMock(Htmlizer::class);
        $htmlizer->method('render')->willReturnCallback(
            static function (Entity $entity) use (&$capturedRenderedNote): string {
                $capturedRenderedNote = $entity;

                return 'ok';
            }
        );
        $htmlizerFactory = $this->createMock(HtmlizerFactory::class);
        $htmlizerFactory->method('createForUser')->willReturn($htmlizer);

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')->willReturnCallback(
            static fn (string|array $path): mixed => $path === 'scopes.Case.statusField' ? 'status' : null
        );

        $tplMgr = $this->createMock(TemplateFileManager::class);
        $tplMgr->method('getTemplate')->willReturn('tpl');

        $appConfig = $this->createMock(ApplicationConfig::class);
        $appConfig->method('getSiteUrl')->willReturn('https://fallback.crm.test');

        $lang = $this->createMock(Language::class);
        $lang->method('translateLabel')->willReturn('Case');
        $lang->method('translateOption')->willReturn('Closed');
        $langFactory = $this->createMock(LanguageFactory::class);
        $langFactory->method('create')->willReturn($lang);

        $config = $this->createMock(Config::class);
        $config->method('get')->willReturn(null);

        $processor = new EmailNotificationProcessor(
            $em,
            $htmlizerFactory,
            $this->createMock(EmailSender::class),
            $config,
            $this->createMock(InjectableFactory::class),
            $tplMgr,
            $metadata,
            $lang,
            $this->createMock(Log::class),
            $this->createMock(NoteAccessControl::class),
            $appConfig,
            $aclProvider,
            $langFactory,
        );

        $method = new ReflectionMethod(EmailNotificationProcessor::class, 'processNotificationNoteStatus');

        try {
            $method->invoke($processor, $note, $portalUser);
        } catch (\TypeError $e) {
            $this->fail('Auditor ce25731b #6b MEDIUM: getSiteUrl() threw TypeError on null portal URL: ' . $e->getMessage());
        }

        $this->assertFalse(
            $loadSuperParentCalled,
            'Auditor ce25731b #6a MEDIUM: processNotificationNoteStatus() must NOT call loadParentNameField("superParent") when recipient cannot read superParent.'
        );
        $this->assertInstanceOf(Note::class, $capturedRenderedNote);
        $this->assertFalse(
            $capturedRenderedNote->has('superParentName'),
            'Auditor ce25731b #6a MEDIUM: Forbidden superParentName must be cleared from $noteForUser before htmlizer->render().'
        );
        $this->assertFalse($capturedRenderedNote->has('superParentId'));
        $this->assertFalse($capturedRenderedNote->has('superParentType'));
    }

    /**
     * @param array<string, mixed> $rawEntityDefs
     */
    private function createImportForUnitTests(array $rawEntityDefs, ?EntityManager &$emOut = null): Import
    {
        $entityDefs = EntityDefs::fromRaw($rawEntityDefs, 'Account');
        $defs = $this->createMock(Defs::class);
        $defs->method('getEntity')->with('Account')->willReturn($entityDefs);

        $em = $this->createMock(EntityManager::class);
        $em->method('getDefs')->willReturn($defs);
        $emOut = $em;

        $import = new Import(
            $this->createMock(AclManager::class),
            $em,
            $this->createMock(Metadata::class),
            $this->createMock(User::class),
            $this->createMock(FileStorageManager::class),
            $this->createMock(RecordServiceContainer::class),
            $this->createMock(JobSchedulerFactory::class),
            $this->createMock(Log::class),
            $this->createMock(FieldValidationManager::class),
            $this->createMock(PhoneNumberSanitizer::class),
            $this->createMock(CurrencyConfig::class),
            $this->createMock(SystemRestriction::class),
            $this->createMock(AssignmentCheckerManager::class),
            $this->createMock(AssignmentCheckerHelper::class),
            $this->createMock(InjectableFactory::class),
            $this->createMock(SelectBuilderFactory::class),
        );
        $import->setEntityType('Account');
        $import->setParams(ImportParams::create());

        return $import;
    }
}
