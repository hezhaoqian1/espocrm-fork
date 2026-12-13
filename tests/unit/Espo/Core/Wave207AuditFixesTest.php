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

use Closure;
use Espo\Core\Acl;
use Espo\Core\Acl\AssignmentChecker\AssignmentCheckerManager;
use Espo\Core\Acl\AssignmentChecker\Helper as AssignmentCheckerHelper;
use Espo\Core\Acl\Cache\Clearer as AclCacheClearer;
use Espo\Core\Acl\SystemRestriction;
use Espo\Core\Acl\Table;
use Espo\Core\AclManager;
use Espo\Core\Currency\ConfigDataProvider as CurrencyConfig;
use Espo\Core\DataManager;
use Espo\Core\FieldValidation\Exceptions\ValidationError;
use Espo\Core\FieldValidation\FieldValidationManager;
use Espo\Core\FileStorage\Manager as FileStorageManager;
use Espo\Core\Hook\Hook\AfterSave;
use Espo\Core\Htmlizer\Htmlizer;
use Espo\Core\Htmlizer\HtmlizerFactory;
use Espo\Core\InjectableFactory;
use Espo\Core\Job\JobSchedulerFactory;
use Espo\Core\Mail\EmailSender;
use Espo\Core\ORM\Entity as CoreEntity;
use Espo\Core\ORM\EntityManager;
use Espo\Core\ORM\Helper as OrmHelper;
use Espo\Core\PhoneNumber\Sanitizer as PhoneNumberSanitizer;
use Espo\Core\Record\Collection as RecordCollection;
use Espo\Core\Record\ServiceContainer as RecordServiceContainer;
use Espo\Core\Select\SelectBuilder as CoreSelectBuilder;
use Espo\Core\Select\SelectBuilderFactory;
use Espo\Core\Select\Where\ConverterFactory as WhereConverterFactory;
use Espo\Core\Utils\Config;
use Espo\Core\Utils\Config\ApplicationConfig;
use Espo\Core\Utils\Language;
use Espo\Core\Utils\Language\LanguageFactory;
use Espo\Core\Utils\Log;
use Espo\Core\Utils\Metadata;
use Espo\Core\Utils\TemplateFileManager;
use Espo\Entities\Email;
use Espo\Entities\Import as ImportEntity;
use Espo\Entities\ImportError;
use Espo\Entities\Note;
use Espo\Entities\PortalRole;
use Espo\Entities\Preferences;
use Espo\Entities\Role;
use Espo\Entities\User;
use Espo\Hooks\PortalRole\ClearAclCache as PortalRoleClearAclCache;
use Espo\Hooks\Role\ClearAclCache as RoleClearAclCache;
use Espo\Hooks\User\ClearAclCache as UserClearAclCache;
use Espo\Modules\Crm\Entities\Account;
use Espo\Modules\Crm\Entities\Contact;
use Espo\Modules\Crm\Entities\Meeting;
use Espo\Modules\Crm\Tools\Activities\Upcoming\Params as UpcomingParams;
use Espo\Modules\Crm\Tools\Activities\UpcomingService;
use Espo\ORM\Defs;
use Espo\ORM\Defs\EntityDefs;
use Espo\ORM\Entity;
use Espo\ORM\EntityCollection;
use Espo\ORM\Name\Attribute;
use Espo\ORM\Query\Select;
use Espo\ORM\Query\SelectBuilder;
use Espo\ORM\Relation\RDBRelations;
use Espo\ORM\Relation\RelationsMap;
use Espo\ORM\Repository\Option\SaveOptions;
use Espo\ORM\Repository\RDBRepository;
use Espo\ORM\Repository\RDBSelectBuilder;
use Espo\ORM\TransactionManager;
use Espo\Tools\EmailNotification\AssignmentProcessor;
use Espo\Tools\EmailNotification\AssignmentProcessorData;
use Espo\Tools\Import\Import;
use Espo\Tools\Import\Params as ImportParams;
use PDOException;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

/**
 * Wave #207 TDD regressions closing QA [02:35] Wave #205 audit (2 HIGH / 3 MEDIUM)
 * and Deep Quality Auditor 48516a86 (5 findings):
 * 1. BaseEntity::__clone() registers cloned RDBRelations in RelationsMap; BaseEntity::clear()
 *    resets cached relation on FOREIGN_ID / FOREIGN_TYPE / hasOne attributes.
 * 2. AssignmentProcessor: checkLink()/getScopeForbiddenLinkList(), clears {field}Id/Type on
 *    unreadable parent, and guards null siteUrl against PHP 8.4 TypeError.
 * 3. Import: multi-byte UTF-8 %XX URL truncation without corrupting UTF-8 sequences; whitespace-only
 *    URL normalizes to null; whitespace-only typed/JSON/URL cells preserve new-entity defaults;
 *    JSON_OBJECT/JSON_ARRAY updateBy lookup handling.
 * 4. Import (48516a86 #1 HIGH): createAndUpdate with updateBy=['id'] and blank id cell skips
 *    WHERE id='' and never writes empty string '' into entity.id.
 * 5. Import (48516a86 #2 HIGH): processForeignNames/processForeignFields data PDOException
 *    becomes per-row TYPE_VALIDATION instead of aborting entire import.
 * 6. Import (48516a86 #3 MEDIUM): non-existent DST spring-forward local timestamp throws
 *    ValidationError instead of silently shifting +1 hour.
 * 7. UpcomingService (48516a86 #4 MEDIUM): built-in !$hasCustomAccessChecker with offset<=100
 *    and offset+maxSize>=400 returns TOTAL_HAS_MORE (not TOTAL_HAS_NO_MORE).
 * 8. Hooks/{PortalRole,Role,User}/ClearAclCache (48516a86 #5 MEDIUM): implement AfterSave for
 *    ORM-level permission/type/contactId/isActive saves.
 */
class Wave207AuditFixesTest extends TestCase
{
    public function testBaseEntityCloneRegistersInRelationsMapAndClearResetsCachedRelation(): void
    {
        $defs = $this->createMock(Defs::class);
        $defs->method('getEntity')->willReturn(EntityDefs::fromRaw([
            'attributes' => [
                Attribute::ID => ['type' => Entity::ID],
                'superParentId' => ['type' => Entity::FOREIGN_ID],
                'superParentType' => ['type' => Entity::FOREIGN_TYPE],
                'superParentName' => ['type' => Entity::FOREIGN],
            ],
            'relations' => [
                'superParent' => ['type' => Entity::BELONGS_TO_PARENT, 'entityList' => [Account::ENTITY_TYPE]],
            ],
        ], Note::ENTITY_TYPE));

        $em = $this->createMock(EntityManager::class);
        $em->method('getDefs')->willReturn($defs);

        $relationsMap = new RelationsMap();
        $relations = new RDBRelations($em);

        $noteDefs = [
            'attributes' => [
                Attribute::ID => ['type' => Entity::ID],
                'superParentId' => ['type' => Entity::FOREIGN_ID],
                'superParentType' => ['type' => Entity::FOREIGN_TYPE],
                'superParentName' => ['type' => Entity::FOREIGN],
            ],
            'relations' => [
                'superParent' => ['type' => Entity::BELONGS_TO_PARENT, 'entityList' => [Account::ENTITY_TYPE]],
            ],
        ];

        $note = new Note(Note::ENTITY_TYPE, $noteDefs, $em, null, $relations);
        $relations->setEntity($note);
        $relationsMap->set($note, $relations);
        if (method_exists($relations, 'setRelationsMap')) {
            $relations->setRelationsMap($relationsMap);
        }

        // 1. QA HIGH-1: Cloning $note must register the cloned RDBRelations in RelationsMap.
        $cloned = clone $note;
        $mappedClonedRels = $relationsMap->get($cloned);

        $this->assertInstanceOf(
            RDBRelations::class,
            $mappedClonedRels,
            'QA [02:35] HIGH-1: BaseEntity::__clone() must register cloned RDBRelations in EntityManager RelationsMap.'
        );
        $this->assertNotSame($relations, $mappedClonedRels, 'Cloned entity must have its own RDBRelations instance in RelationsMap.');

        // 2. QA HIGH-2b: BaseEntity::clear('superParentId') must reset cached relation so stale entity is evicted.
        $secretAccount = new Account(Account::ENTITY_TYPE, [
            'attributes' => [
                Attribute::ID => ['type' => Entity::ID],
                'name' => ['type' => Entity::VARCHAR],
            ],
        ], $em);
        $secretAccount->set([Attribute::ID => 'acc-secret', 'name' => 'Secret Corp']);

        $mappedClonedRels->set('superParent', $secretAccount);
        $this->assertTrue($mappedClonedRels->isSet('superParent'));

        $cloned->clear('superParentId');

        $this->assertFalse(
            $mappedClonedRels->isSet('superParent'),
            'QA [02:35] HIGH-2b: BaseEntity::clear("superParentId") must reset cached superParent relation.'
        );
    }

    public function testAssignmentProcessorEnforcesCheckLinkClearsUnreadableParentIdTypeAndGuardsNullSiteUrl(): void
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('u-recip');
        $user->method('isActive')->willReturn(true);
        $user->method('isPortal')->willReturn(false);
        $user->method('get')->willReturnCallback(static fn (string $a): mixed => match ($a) {
            'emailAddress' => 'recip@example.com',
            'name' => 'Recip User',
            default => null,
        });

        $assigner = $this->createMock(User::class);
        $assigner->method('getId')->willReturn('u-assign');
        $assigner->method('get')->willReturn('Assigner');

        $prefs = $this->createMock(Preferences::class);
        $prefs->method('get')->willReturnCallback(static fn (string $a): mixed => match ($a) {
            'receiveAssignmentEmailNotifications' => true,
            'assignmentEmailNotificationsIgnoreEntityTypeList' => [],
            default => null,
        });

        $em = $this->createMock(EntityManager::class);

        $task = new CoreEntity('Task', [
            'attributes' => [
                Attribute::ID => ['type' => Entity::ID],
                'assignedUserId' => ['type' => Entity::FOREIGN_ID],
                'parentId' => ['type' => Entity::FOREIGN_ID],
                'parentType' => ['type' => Entity::FOREIGN_TYPE],
                'parentName' => ['type' => Entity::FOREIGN],
            ],
        ], $em);
        $task->set([
            Attribute::ID => 'task-207',
            'assignedUserId' => 'u-recip',
            'parentId' => 'acc-secret-1',
            'parentType' => Account::ENTITY_TYPE,
            'parentName' => 'Secret Account',
        ]);

        $secretParent = new Account(Account::ENTITY_TYPE, [
            'attributes' => [
                Attribute::ID => ['type' => Entity::ID],
                'name' => ['type' => Entity::VARCHAR],
            ],
        ], $em);
        $secretParent->set([Attribute::ID => 'acc-secret-1', 'name' => 'Secret Account']);

        $userRepo = $this->createMock(RDBRepository::class);
        $userRepo->method('getById')->with('u-recip')->willReturn($user);

        $em->method('getRDBRepositoryByClass')->with(User::class)->willReturn($userRepo);
        $em->method('hasRepository')->willReturn(true);
        $em->method('getEntityById')->willReturnCallback(static fn (string $type, string $id): ?Entity => match ([$type, $id]) {
            [Preferences::ENTITY_TYPE, 'u-recip'] => $prefs,
            [User::ENTITY_TYPE, 'u-assign'] => $assigner,
            ['Task', 'task-207'] => $task,
            [Account::ENTITY_TYPE, 'acc-secret-1'] => $secretParent,
            default => null,
        });
        $em->method('getNewEntity')->with(Email::ENTITY_TYPE)->willReturn($this->createMock(Email::class));

        $aclMgr = $this->createMock(AclManager::class);
        $aclMgr->method('checkEntityRead')->willReturn(true);
        $aclMgr->method('checkField')->willReturn(true);
        $aclMgr->method('checkLink')->willReturn(true);
        $aclMgr->method('getScopeForbiddenFieldList')->willReturn([]);
        $aclMgr->method('getScopeForbiddenLinkList')->willReturn([]);
        $aclMgr->method('getScopeForbiddenAttributeList')->willReturn([]);
        // Parent entity is UNREADABLE by recipient:
        $aclMgr->method('tryCheck')->willReturnCallback(
            static fn (User $u, mixed $target): bool => $target !== $secretParent
        );

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')->willReturnCallback(static function (array $path, mixed $default = null): mixed {
            if ($path === ['entityDefs', 'Task', 'fields']) {
                return ['parent' => ['type' => 'linkParent']];
            }

            return $default;
        });

        // siteUrl is NULL -> must NOT throw PHP 8.4 TypeError on rtrim(null, '/')!
        $config = $this->createMock(Config::class);
        $config->method('get')->willReturn(null);

        $htmlizer = $this->createMock(Htmlizer::class);
        $htmlizer->method('render')->willReturn('rendered');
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

        $typeError = null;
        try {
            $proc->process(
                AssignmentProcessorData::create()
                    ->withUserId('u-recip')
                    ->withAssignerUserId('u-assign')
                    ->withEntityType('Task')
                    ->withEntityId('task-207')
            );
        } catch (\TypeError $e) {
            $typeError = $e;
        }

        $this->assertNull($typeError, 'QA [02:35] MEDIUM-1: AssignmentProcessor must guard null siteUrl against PHP 8.4 TypeError.');
        $this->assertFalse($task->has('parentName'), 'Unreadable parent must clear parentName.');
        $this->assertFalse($task->has('parentId'), 'QA [02:35] MEDIUM-1: Unreadable parent must ALSO clear parentId.');
        $this->assertFalse($task->has('parentType'), 'QA [02:35] MEDIUM-1: Unreadable parent must ALSO clear parentType.');
    }

    public function testImportMultiByteUtf8UrlTruncationWhitespaceUrlDefaultsAndJsonUpdateBy(): void
    {
        $entityDefs = EntityDefs::fromRaw([
            'attributes' => [
                Attribute::ID => ['type' => Entity::ID],
                'website' => ['type' => Entity::VARCHAR, 'len' => 24],
                'count' => ['type' => Entity::INT],
                'meta' => ['type' => Entity::JSON_OBJECT],
            ],
            'fields' => [
                'website' => ['type' => 'url'],
                'count' => ['type' => 'int'],
                'meta' => ['type' => 'jsonObject'],
            ],
        ], 'Account');

        $defs = $this->createMock(Defs::class);
        $defs->method('getEntity')->with('Account')->willReturn($entityDefs);

        $em = $this->createMock(EntityManager::class);
        $em->method('getDefs')->willReturn($defs);

        $import = $this->createImportInstance($em);
        $entity = new CoreEntity('Account', [
            'attributes' => [
                Attribute::ID => ['type' => Entity::ID],
                'website' => ['type' => Entity::VARCHAR, 'len' => 24],
                'count' => ['type' => Entity::INT],
                'meta' => ['type' => Entity::JSON_OBJECT],
            ],
        ], $em);
        $entity->set('count', 42); // pre-populated default value

        $parseValue = new ReflectionMethod(Import::class, 'parseValue');
        $parseLookup = new ReflectionMethod(Import::class, 'parseUpdateByLookupValue');
        $truncate = new ReflectionMethod(Import::class, 'truncateVarcharString');
        $processRowItem = new ReflectionMethod(Import::class, 'processRowItem');

        // 1. QA MEDIUM-2a: Multi-byte UTF-8 URL truncation ('https://a.co/' = 13 chars + '%E4%B8%AD' = 9 chars = 22 chars;
        //    next '中' adds '%E4%B8%AD' -> maxLength=24 cuts inside 2nd '中' leaving trailing '%E4'!).
        $encoded = 'https://a.co/%E4%B8%AD%E4%B8%AD';
        $truncated = $truncate->invoke($import, $encoded, 24, true);
        $this->assertSame(
            'https://a.co/%E4%B8%AD',
            $truncated,
            'QA [02:35] MEDIUM-2: URL truncation must not split multi-byte UTF-8 %XX sequences into invalid UTF-8.'
        );
        $this->assertTrue(mb_check_encoding(rawurldecode($truncated), 'UTF-8'));

        // Also 2-byte UTF-8 'é' (%C3%A9) cut at %C3:
        $encoded2Byte = 'https://a.co/12345678%C3%A9';
        $truncated2Byte = $truncate->invoke($import, $encoded2Byte, 24, true);
        $this->assertSame('https://a.co/12345678', $truncated2Byte);

        // 2. QA MEDIUM-2b: Whitespace-only URL cell normalizes to null (never '%20%20%20').
        $this->assertNull(
            $parseValue->invoke($import, $entity, 'website', '   '),
            'QA [02:35] MEDIUM-2: Whitespace-only URL cell must normalize to null instead of %20%20%20.'
        );
        $this->assertNull(
            $parseLookup->invoke($import, 'website', '   '),
            'QA [02:35] MEDIUM-2: Whitespace-only URL updateBy lookup must return null.'
        );

        // 3. QA MEDIUM-3a: Whitespace-only typed cell on new entity must preserve default value (42), not overwrite with null.
        $processRowItem->invoke($import, $entity, 'count', '   ', (object) ['count' => '   '], []);
        $this->assertSame(
            42,
            $entity->get('count'),
            'QA [02:35] MEDIUM-3: Whitespace-only INT cell on new entity must preserve default value.'
        );

        // 4. QA MEDIUM-3b: JSON_OBJECT whitespace-only updateBy lookup returns null; malformed JSON throws ValidationError.
        $this->assertNull(
            $parseLookup->invoke($import, 'meta', '   '),
            'QA [02:35] MEDIUM-3: Whitespace-only JSON_OBJECT updateBy lookup must return null.'
        );
        $jsonErr = false;
        try {
            $parseLookup->invoke($import, 'meta', '{not-valid-json');
        } catch (ValidationError) {
            $jsonErr = true;
        }
        $this->assertTrue($jsonErr, 'QA [02:35] MEDIUM-3: Malformed JSON_OBJECT updateBy lookup must throw ValidationError.');
    }

    public function testImportCreateAndUpdateBlankIdDoesNotSetEmptyStringPkAndSkipsWhereIdEmpty(): void
    {
        $entityDefs = EntityDefs::fromRaw([
            'attributes' => [
                Attribute::ID => ['type' => Entity::ID],
                'name' => ['type' => Entity::VARCHAR],
            ],
            'fields' => [
                'name' => ['type' => 'varchar'],
            ],
        ], 'Account');
        $defs = $this->createMock(Defs::class);
        $defs->method('getEntity')->with('Account')->willReturn($entityDefs);

        $idLookupCalled = false;
        $repoSb = $this->createMock(RDBSelectBuilder::class);
        $repoSb->method('where')->willReturnCallback(static function () use (&$idLookupCalled, $repoSb): RDBSelectBuilder {
            $idLookupCalled = true;

            return $repoSb;
        });
        $repoSb->method('findOne')->willReturn(null);

        $repo = $this->createMock(RDBRepository::class);
        $repo->method('clone')->willReturn($repoSb);

        $createdAccount = null;
        $em = $this->createMock(EntityManager::class);
        $em->method('getDefs')->willReturn($defs);
        $em->method('getRDBRepository')->with('Account')->willReturn($repo);
        $em->method('getNewEntity')->with('Account')->willReturnCallback(
            static function () use (&$createdAccount, $em): CoreEntity {
                $createdAccount = new CoreEntity('Account', [
                    'attributes' => [
                        Attribute::ID => ['type' => Entity::ID],
                        'name' => ['type' => Entity::VARCHAR],
                    ],
                ], $em);

                return $createdAccount;
            }
        );
        $em->method('saveEntity')->willReturnCallback(static function (Entity $e): void {
            if (!$e->has(Attribute::ID)) {
                $e->set(Attribute::ID, 'generated-id-1');
            }
        });

        $import = $this->createImportInstance($em);
        $import->setParams(
            ImportParams::create()
                ->withAction(ImportParams::ACTION_CREATE_AND_UPDATE)
                ->withUpdateBy([0])
                ->withSkipDuplicateChecking()
        );

        $importEntity = $this->createMock(ImportEntity::class);
        $importEntity->method('getId')->willReturn('imp-blank-id');
        $importRow = new ReflectionMethod(Import::class, 'importRow');
        $errorIndex = 0;

        $res = $importRow->invokeArgs($import, [['id', 'name'], ['', 'Brand New Account'], 0, $importEntity, &$errorIndex]);

        $this->assertFalse($idLookupCalled, 'Auditor 48516a86 #1 HIGH: Blank id cell under createAndUpdate must skip WHERE id = "" lookup.');
        $this->assertInstanceOf(CoreEntity::class, $createdAccount);
        $this->assertSame(
            'generated-id-1',
            $createdAccount->get(Attribute::ID),
            'Auditor 48516a86 #1 HIGH: Blank id cell must NOT set entity.id to empty string "".'
        );
        $this->assertTrue($res['isImported'] ?? false);
    }

    public function testImportForeignLookupDataPdoExceptionBecomesRowValidationErrorInsteadOfAbortingImport(): void
    {
        $contactDefs = EntityDefs::fromRaw([
            'attributes' => [
                Attribute::ID => ['type' => Entity::ID],
                'lastName' => ['type' => Entity::VARCHAR],
                'accountId' => ['type' => Entity::FOREIGN_ID],
                'accountName' => ['type' => Entity::FOREIGN, 'relation' => 'account', 'foreign' => 'name'],
            ],
            'fields' => [
                'lastName' => ['type' => 'varchar'],
                'account' => ['type' => 'link'],
            ],
            'relations' => [
                'account' => ['type' => Entity::BELONGS_TO, 'entity' => Account::ENTITY_TYPE, 'key' => 'accountId'],
            ],
        ], Contact::ENTITY_TYPE);

        $accountDefs = EntityDefs::fromRaw([
            'attributes' => [
                Attribute::ID => ['type' => Entity::ID],
                'name' => ['type' => Entity::VARCHAR],
            ],
            'fields' => [
                'name' => ['type' => 'varchar'],
            ],
        ], Account::ENTITY_TYPE);

        $defs = $this->createMock(Defs::class);
        $defs->method('getEntity')->willReturnCallback(static fn (string $t): EntityDefs => $t === Account::ENTITY_TYPE ? $accountDefs : $contactDefs);

        $pdoErr = new PDOException('SQLSTATE[22021]: Character not in repertoire');
        $pdoErr->errorInfo = ['22021', 7, 'invalid byte sequence for encoding UTF8'];

        $accSb = $this->createMock(RDBSelectBuilder::class);
        $accSb->method('select')->willReturnSelf();
        $accSb->method('where')->willReturnSelf();
        $accSb->method('findOne')->willThrowException($pdoErr);

        $accRepo = $this->createMock(RDBRepository::class);
        $accRepo->method('clone')->willReturn($accSb);

        $createdErrors = [];
        $em = $this->createMock(EntityManager::class);
        $em->method('getDefs')->willReturn($defs);
        $em->method('getRDBRepository')->with(Account::ENTITY_TYPE)->willReturn($accRepo);
        $em->method('getNewEntity')->with(Contact::ENTITY_TYPE)->willReturnCallback(
            fn (): CoreEntity => new CoreEntity(Contact::ENTITY_TYPE, [
                'attributes' => [
                    Attribute::ID => ['type' => Entity::ID],
                    'lastName' => ['type' => Entity::VARCHAR],
                    'accountId' => ['type' => Entity::FOREIGN_ID],
                    'accountName' => ['type' => Entity::FOREIGN, 'relation' => 'account', 'foreign' => 'name'],
                ],
                'relations' => [
                    'account' => ['type' => Entity::BELONGS_TO, 'entity' => Account::ENTITY_TYPE, 'key' => 'accountId'],
                ],
            ], $em)
        );
        $em->method('createEntity')->willReturnCallback(
            function (string $type, array $values) use (&$createdErrors, $em): CoreEntity {
                $e = new CoreEntity($type, [
                    'attributes' => [
                        Attribute::ID => ['type' => Entity::ID],
                        'type' => ['type' => Entity::VARCHAR],
                    ],
                ], $em);
                $e->set($values);
                if ($type === ImportError::ENTITY_TYPE) {
                    $createdErrors[] = $e;
                }

                return $e;
            }
        );

        $import = $this->createImportInstance($em, Contact::ENTITY_TYPE);
        $import->setParams(
            ImportParams::create()
                ->withAction(ImportParams::ACTION_CREATE)
                ->withSkipDuplicateChecking()
        );

        $importEntity = $this->createMock(ImportEntity::class);
        $importEntity->method('getId')->willReturn('imp-foreign-pdo');
        $importRow = new ReflectionMethod(Import::class, 'importRow');
        $errorIndex = 0;

        $uncaughtPdo = false;
        $res = null;
        try {
            $res = $importRow->invokeArgs($import, [['lastName', 'accountName'], ['Smith', "Bad\xFFUtf8"], 0, $importEntity, &$errorIndex]);
        } catch (PDOException) {
            $uncaughtPdo = true;
        }

        $this->assertFalse($uncaughtPdo, 'Auditor 48516a86 #2 HIGH: Data PDOException during foreign lookup must NOT escape importRow() and abort import.');
        $this->assertTrue($res['isError'] ?? false);
        $this->assertCount(1, $createdErrors);
        $this->assertSame(ImportError::TYPE_VALIDATION, $createdErrors[0]->get('type'));
    }

    public function testImportRejectsNonExistentDstSpringForwardLocalTimestamp(): void
    {
        $entityDefs = EntityDefs::fromRaw([
            'attributes' => [
                Attribute::ID => ['type' => Entity::ID],
                'dateStart' => ['type' => Entity::DATETIME],
            ],
            'fields' => [
                'dateStart' => ['type' => 'datetime'],
            ],
        ], Meeting::ENTITY_TYPE);

        $defs = $this->createMock(Defs::class);
        $defs->method('getEntity')->with(Meeting::ENTITY_TYPE)->willReturn($entityDefs);
        $em = $this->createMock(EntityManager::class);
        $em->method('getDefs')->willReturn($defs);

        $import = $this->createImportInstance($em, Meeting::ENTITY_TYPE);
        $import->setParams(
            ImportParams::create()
                ->withDateFormat('YYYY-MM-DD')
                ->withTimeFormat('HH:mm')
                ->withTimezone('America/New_York')
        );

        $entity = new CoreEntity(Meeting::ENTITY_TYPE, [
            'attributes' => [
                'dateStart' => ['type' => Entity::DATETIME],
            ],
        ], $em);

        $parseValue = new ReflectionMethod(Import::class, 'parseValue');

        // 2026-03-08 02:30 does NOT exist in America/New_York (DST spring-forward 02:00 -> 03:00).
        $validationThrown = false;
        try {
            $parseValue->invoke($import, $entity, 'dateStart', '2026-03-08 02:30');
        } catch (ValidationError) {
            $validationThrown = true;
        }

        $this->assertTrue(
            $validationThrown,
            'Auditor 48516a86 #3 MEDIUM: Non-existent DST spring-forward local time must throw ValidationError instead of silently shifting +1 hour.'
        );

        // Positive control: valid time after DST jump succeeds cleanly (03:30 EDT = 07:30:00 UTC).
        $this->assertSame(
            '2026-03-08 07:30:00',
            $parseValue->invoke($import, $entity, 'dateStart', '2026-03-08 03:30')
        );
    }

    public function testUpcomingServiceBuiltInEntitiesAt400RowsReturnTotalHasMore(): void
    {
        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')->willReturnCallback(static function (array $path, mixed $default = null): mixed {
            if ($path === ['scopes', 'Meeting', 'activity']) {
                return true;
            }
            if ($path === ['entityDefs', 'Meeting', 'fields', 'dateStart'] || $path === ['entityDefs', 'Meeting', 'fields', 'dateEnd'] || $path === ['entityDefs', 'Meeting', 'fields', 'assignedUser']) {
                return ['type' => 'datetime'];
            }
            if ($path === ['aclDefs', 'Meeting', 'accessCheckerClassName']) {
                return 'Espo\\Modules\\Crm\\Classes\\Acl\\Meeting\\AccessChecker';
            }

            return $default;
        });

        $acl = $this->createMock(Acl::class);
        $acl->method('check')->willReturn(true);
        $acl->method('checkScope')->willReturn(true);
        $acl->method('checkField')->willReturn(true);
        $acl->method('checkLink')->willReturn(true);
        $acl->method('checkEntityRead')->willReturn(true);
        $acl->method('tryCheck')->willReturn(true);
        $acl->method('checkUserPermission')->willReturn(true);
        $acl->method('getScopeForbiddenFieldList')->willReturn([]);
        $acl->method('getScopeForbiddenAttributeList')->willReturn([]);

        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('u-upcoming-1');

        $config = $this->createMock(Config::class);
        $config->method('get')->willReturnCallback(static fn (string $k, mixed $d = null): mixed => match ($k) {
            'activitiesEntityList' => ['Meeting'],
            default => $d,
        });

        // Build 400 rows in batches of 50 (totalCount = 500 > 400).
        $allRows = [];
        for ($i = 1; $i <= 400; $i++) {
            $allRows[] = [
                'id' => sprintf('m-%04d', $i),
                'entityType' => 'Meeting',
                'dateStart' => '2026-12-20 10:00:00',
                'dateEnd' => '2026-12-20 11:00:00',
                'name' => 'Meeting ' . $i,
                'status' => 'Planned',
            ];
        }

        $execCall = 0;
        $batchIdx = 0;
        $queryExecutor = $this->createMock(\Espo\ORM\Executor\QueryExecutor::class);
        $queryExecutor->method('execute')->willReturnCallback(function () use (&$execCall, &$batchIdx, $allRows): \PDOStatement {
            $execCall++;
            if ($execCall === 1) {
                $stmtCount = $this->createMock(\PDOStatement::class);
                $stmtCount->method('fetch')->willReturn(['count' => 500]);

                return $stmtCount;
            }

            $slice = array_slice($allRows, $batchIdx * 50, 50);
            $batchIdx++;
            $stmtData = $this->createMock(\PDOStatement::class);
            $stmtData->method('fetchAll')->willReturn($slice);

            return $stmtData;
        });

        $meetingRepo = $this->createMock(RDBRepository::class);
        $meetingRepo->method('select')->willReturnCallback(function () use ($allRows): RDBSelectBuilder {
            $whereIds = [];
            $sb = $this->createMock(RDBSelectBuilder::class);
            $sb->method('where')->willReturnCallback(static function (mixed $w) use (&$whereIds, $sb): RDBSelectBuilder {
                if (is_array($w) && isset($w['id']) && is_array($w['id'])) {
                    $whereIds = $w['id'];
                }

                return $sb;
            });
            $sb->method('find')->willReturnCallback(function () use (&$whereIds, $allRows): EntityCollection {
                $ids = $whereIds !== [] ? $whereIds : array_column($allRows, 'id');
                $entities = [];
                foreach ($ids as $id) {
                    $m = $this->createMock(Meeting::class);
                    $m->method('getId')->willReturn((string) $id);
                    $entities[] = $m;
                }

                return new EntityCollection($entities, 'Meeting');
            });

            return $sb;
        });

        $em = $this->createMock(EntityManager::class);
        $em->method('getQueryExecutor')->willReturn($queryExecutor);
        $em->method('getQueryBuilder')->willReturn(new \Espo\ORM\QueryBuilder());
        $em->method('getRDBRepository')->with('Meeting')->willReturn($meetingRepo);
        $em->method('getEntityById')->willReturnCallback(
            function (string $t, string $id) use ($user): ?Entity {
                if ($t === User::ENTITY_TYPE && $id === 'u-upcoming-1') {
                    return $user;
                }
                if ($t === 'Meeting') {
                    $m = $this->createMock(Meeting::class);
                    $m->method('getId')->willReturn($id);

                    return $m;
                }

                return null;
            }
        );

        $sb = $this->createMock(CoreSelectBuilder::class);
        $sb->method('from')->willReturnSelf();
        $sb->method('forUser')->willReturnSelf();
        $sb->method('withStrictAccessControl')->willReturnSelf();
        $sb->method('withAccessControlFilter')->willReturnSelf();
        $sb->method('withTextFilter')->willReturnSelf();
        $sb->method('withPrimaryFilter')->willReturnSelf();
        $sb->method('buildQueryBuilder')->willReturnCallback(
            static fn (): SelectBuilder => SelectBuilder::create()->from('Meeting')
        );

        $sbf = $this->createMock(SelectBuilderFactory::class);
        $sbf->method('create')->willReturn($sb);

        $recordSvc = $this->createMock(\Espo\Core\Record\Service::class);
        $svcContainer = $this->createMock(RecordServiceContainer::class);
        $svcContainer->method('get')->willReturn($recordSvc);

        $svc = new UpcomingService(
            $this->createMock(WhereConverterFactory::class),
            $sbf,
            $config,
            $metadata,
            $acl,
            $em,
            $svcContainer,
            $this->createMock(ApplicationConfig::class),
        );

        // Request offset=0, maxSize=400 out of 500 total -> must return TOTAL_HAS_MORE (-1), NOT TOTAL_HAS_NO_MORE (-2)!
        $result = $svc->get(
            'u-upcoming-1',
            new UpcomingParams(
                offset: 0,
                maxSize: 400,
                futureDays: 7,
                entityTypeList: ['Meeting'],
            )
        );

        $this->assertCount(400, $result->getCollection());
        $this->assertSame(
            RecordCollection::TOTAL_HAS_MORE,
            $result->getTotal(),
            'Auditor 48516a86 #4 MEDIUM: Built-in activities at offset=0, maxSize=400 with total=500 must return TOTAL_HAS_MORE (not truncate at 400).'
        );
    }

    public function testPortalRoleRoleAndUserClearAclCacheHooksImplementAfterSave(): void
    {
        $this->assertTrue(
            is_subclass_of(PortalRoleClearAclCache::class, AfterSave::class),
            'Auditor 48516a86 #5 MEDIUM: Hooks\\PortalRole\\ClearAclCache must implement AfterSave for ORM-level permission saves.'
        );
        $this->assertTrue(
            is_subclass_of(RoleClearAclCache::class, AfterSave::class),
            'Auditor 48516a86 #5 MEDIUM: Hooks\\Role\\ClearAclCache must implement AfterSave for ORM-level permission saves.'
        );
        $this->assertTrue(
            is_subclass_of(UserClearAclCache::class, AfterSave::class),
            'Auditor 48516a86 #5 MEDIUM: Hooks\\User\\ClearAclCache must implement AfterSave for ORM-level type/contactId/isActive saves.'
        );
    }

    private function createImportInstance(EntityManager $em, string $entityType = 'Account'): Import
    {
        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('getScopeForbiddenAttributeList')->willReturn([]);
        $aclManager->method('getScopeForbiddenFieldList')->willReturn([]);
        $aclManager->method('check')->willReturn(true);
        $aclManager->method('tryCheck')->willReturn(true);

        $selectBuilder = $this->createMock(CoreSelectBuilder::class);
        $selectBuilder->method('from')->willReturnSelf();
        $selectBuilder->method('forUser')->willReturnSelf();
        $selectBuilder->method('withAccessControlFilter')->willReturnSelf();
        $selectBuilder->method('build')->willReturn(Select::fromRaw(['from' => $entityType]));
        $selectBuilder->method('buildQueryBuilder')->willReturn(SelectBuilder::create()->from($entityType));

        $selectBuilderFactory = $this->createMock(SelectBuilderFactory::class);
        $selectBuilderFactory->method('create')->willReturn($selectBuilder);

        $valMgr = $this->createMock(FieldValidationManager::class);
        $valMgr->method('processAll')->willReturn([]);
        $linkCheck = $this->createMock(\Espo\Core\Record\Access\LinkCheck::class);
        $injectableFactory = $this->createMock(InjectableFactory::class);
        $injectableFactory->method('createWithBinding')->willReturnCallback(
            static fn (string $cls): object => $cls === FieldValidationManager::class ? $valMgr : $linkCheck
        );

        $assignmentCheckerManager = $this->createMock(AssignmentCheckerManager::class);
        $assignmentCheckerManager->method('check')->willReturn(true);

        $import = new Import(
            $aclManager,
            $em,
            $this->createMock(Metadata::class),
            $this->createMock(User::class),
            $this->createMock(FileStorageManager::class),
            $this->createMock(RecordServiceContainer::class),
            $this->createMock(JobSchedulerFactory::class),
            $this->createMock(Log::class),
            $valMgr,
            $this->createMock(PhoneNumberSanitizer::class),
            $this->createMock(CurrencyConfig::class),
            $this->createMock(SystemRestriction::class),
            $assignmentCheckerManager,
            $this->createMock(AssignmentCheckerHelper::class),
            $injectableFactory,
            $selectBuilderFactory,
        );
        $import->setEntityType($entityType);
        $import->setParams(ImportParams::create());

        return $import;
    }
}
