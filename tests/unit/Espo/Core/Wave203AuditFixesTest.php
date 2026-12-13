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
use Espo\Classes\Acl\Note\AccessChecker as NoteAccessChecker;
use Espo\Core\Acl;
use Espo\Core\Acl\DefaultAccessChecker;
use Espo\Core\Acl\Exceptions\NotAvailable;
use Espo\Core\Acl\Table;
use Espo\Core\AclManager;
use Espo\Core\Authentication\AuthToken\Manager as AuthTokenManager;
use Espo\Core\Authentication\Jwt\Validator as JwtValidator;
use Espo\Core\Authentication\Oidc\BackchannelLogout;
use Espo\Core\Authentication\Oidc\ConfigDataProvider as OidcConfigDataProvider;
use Espo\Core\Authentication\Oidc\TokenValidator as OidcTokenValidator;
use Espo\Core\Authentication\Oidc\UserProvider\UserRepository as OidcUserRepository;
use Espo\Core\Di\InjectableFactoryAware;
use Espo\Core\Duplicate\Finder as DuplicateFinder;
use Espo\Core\Duplicate\WhereBuilderFactory;
use Espo\Core\Htmlizer\Htmlizer;
use Espo\Core\Htmlizer\HtmlizerFactory;
use Espo\Core\InjectableFactory;
use Espo\Core\Mail\EmailSender;
use Espo\Core\Name\Field;
use Espo\Core\ORM\Entity as CoreEntity;
use Espo\Core\ORM\EntityManager as CoreEntityManager;
use Espo\Core\ORM\Helper as OrmHelper;
use Espo\Core\Select\Where\ConverterFactory as WhereConverterFactory;
use Espo\Core\Utils\Config\ApplicationConfig;
use Espo\Core\Portal\Acl as PortalAcl;
use Espo\Core\Portal\AclManager as PortalAclManager;
use Espo\Core\Record\Collection as RecordCollection;
use Espo\Core\Record\ServiceContainer;
use Espo\Core\Select\SelectBuilder;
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
use Espo\Entities\Preferences;
use Espo\Entities\User;
use Espo\Modules\Crm\Entities\Contact;
use Espo\Modules\Crm\Entities\Meeting;
use Espo\Modules\Crm\Tools\Activities\Upcoming\Params as UpcomingParams;
use Espo\Modules\Crm\Tools\Activities\UpcomingService;
use Espo\ORM\Defs;
use Espo\ORM\Defs\EntityDefs;
use Espo\ORM\Entity;
use Espo\ORM\EntityCollection;
use Espo\ORM\EntityManager;
use Espo\ORM\Executor\QueryExecutor;
use Espo\ORM\Name\Attribute;
use Espo\ORM\Query\Part\WhereClause;
use Espo\ORM\Query\Select;
use Espo\ORM\QueryBuilder;
use Espo\ORM\Repository\RDBRepository;
use Espo\ORM\Repository\RDBSelectBuilder;
use Espo\ORM\TransactionManager;
use Espo\Tools\EmailNotification\AssignmentProcessor;
use Espo\Tools\EmailNotification\AssignmentProcessorData;
use Espo\Tools\EmailNotification\Processor as EmailNotificationProcessor;
use Espo\Tools\Notification\AccessChecker as NotificationAccessChecker;
use Espo\Tools\Notification\RecordService as NotificationRecordService;
use Espo\Tools\OAuthServer\Record\RevokeService;
use Espo\Tools\OAuthServer\Record\RevokeService\Params as RevokeParams;
use Espo\Tools\Stream\NoteAccessControl;
use Espo\Tools\User\PreferencesProvider;
use Espo\Tools\UserSecurity\RevokeAuthenticationTokensService;
use PDOStatement;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;

/**
 * Wave #203 TDD regressions closing QA #198, #197, and #200 remaining security items:
 * - QA 198-HIGH-1, 198-HIGH-2, 198-HIGH-4 (Duplicate\Finder)
 * - QA 198-HIGH-3, 198-MED-1, 198-MED-4, 200-HIGH-5, Auditor 5518d0a3 #2 (Notification & Note ACL)
 * - QA 200-HIGH-4 (EmailNotification\Processor & AssignmentProcessor)
 * - QA 197-MED-1, 197-MED-2 (UpcomingService)
 * - QA 197-MED-3, 197-LOW (BackchannelLogout, RevokeService, RevokeAuthenticationTokensService)
 */
class Wave203AuditFixesTest extends TestCase
{
    public function testDuplicateFinderBlocksIntKeyedExpressionsSnakeCaseUnknownColsAndPortalDiOverwrite(): void
    {
        // 198-HIGH-4: Di\UserAware MUST come AFTER Di\AclAware in implements order so host Acl never overwrites bound User Acl
        $ref = new ReflectionClass(DuplicateFinder::class);
        $interfaces = $ref->getInterfaceNames();
        $aclIdx = array_search(\Espo\Core\Di\AclAware::class, $interfaces, true);
        $userIdx = array_search(\Espo\Core\Di\UserAware::class, $interfaces, true);
        $this->assertNotFalse($aclIdx);
        $this->assertNotFalse($userIdx);
        $this->assertGreaterThan(
            $aclIdx,
            $userIdx,
            'QA 198-HIGH-4: Duplicate\\Finder must declare Di\\UserAware AFTER Di\\AclAware so container host Acl never overwrites bound User ACL.'
        );
        $this->assertContains(
            InjectableFactoryAware::class,
            $interfaces,
            'QA 198-HIGH-4: Duplicate\\Finder must implement Di\\InjectableFactoryAware to resolve UserAclManagerProvider for portal users.'
        );

        $contactDefs = EntityDefs::fromRaw([
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'name' => ['type' => Entity::VARCHAR],
                'description' => ['type' => Entity::TEXT],
                'secretTaxId' => ['type' => Entity::VARCHAR],
            ],
            'fields' => [
                'name' => ['type' => 'varchar'],
                'description' => ['type' => 'text'],
                'secretTaxId' => ['type' => 'varchar'],
            ],
            'relations' => [
                'account' => ['type' => Entity::BELONGS_TO, 'entity' => 'Account'],
            ],
        ], 'Contact');

        $accountDefs = EntityDefs::fromRaw([
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'name' => ['type' => Entity::VARCHAR],
                'secretRevenue' => ['type' => Entity::FLOAT],
            ],
            'fields' => [
                'name' => ['type' => 'varchar'],
                'secretRevenue' => ['type' => 'float'],
            ],
            'relations' => [],
        ], 'Account');

        $defs = $this->createMock(Defs::class);
        $defs->method('tryGetEntity')->willReturnCallback(static fn (string $t): ?EntityDefs => match ($t) {
            'Contact' => $contactDefs,
            'Account' => $accountDefs,
            default => null,
        });

        $acl = $this->createMock(Acl::class);
        $acl->method('getScopeForbiddenAttributeList')->willReturnCallback(static fn (string $t): array => match ($t) {
            'Contact' => ['secretTaxId', 'description'],
            'Account' => ['secretRevenue'],
            default => [],
        });
        $acl->method('getScopeForbiddenFieldList')->willReturnCallback(static fn (string $t): array => match ($t) {
            'Contact' => ['secretTaxId', 'description'],
            'Account' => ['secretRevenue'],
            default => [],
        });
        $acl->method('getScopeForbiddenLinkList')->willReturn([]);
        $acl->method('checkScope')->willReturn(true);
        $acl->method('checkField')->willReturnCallback(
            static fn (string $t, string $f): bool => !in_array($f, ['secretTaxId', 'description', 'secretRevenue'], true)
        );

        $sbf = $this->createMock(SelectBuilderFactory::class);
        $sbf->expects($this->never())->method('create');

        $em = $this->createMock(EntityManager::class);
        $em->method('getDefs')->willReturn($defs);

        $user = $this->createMock(User::class);
        $user->method('isPortal')->willReturn(false);

        $finder = new DuplicateFinder($em, $sbf, $this->createMock(WhereBuilderFactory::class));
        $finder->setAcl($acl);

        $entity = $this->createMock(Entity::class);
        $entity->method('getEntityType')->willReturn('Contact');
        $entity->method('hasId')->willReturn(false);

        $bypasses = [
            // 198-HIGH-1: integer-keyed raw complex expressions
            'int-keyed OR EQUAL expr' => WhereClause::fromRaw(['OR' => ["EQUAL:(secretTaxId, '123')"]]),
            'int-keyed AND LIKE expr' => WhereClause::fromRaw(['AND' => [0 => "LIKE:(secretTaxId, '12%')"]]),
            // 198-HIGH-2: snake_case & capitalized dotted columns & column RHS
            'snake_case self dotted' => WhereClause::fromRaw(['contact.secret_tax_id=' => '123']),
            'capitalized self dotted' => WhereClause::fromRaw(['contact.Description=' => 'secret']),
            'snake_case foreign dotted' => WhereClause::fromRaw(['account.secret_revenue=' => '999']),
            'snake_case RHS col-to-col' => WhereClause::fromRaw(['name=:' => 'contact.secret_tax_id']),
        ];

        foreach ($bypasses as $label => $where) {
            $this->assertFalse(
                $finder->checkByWhere($entity, $where),
                "QA 198-HIGH-1/2: Duplicate\\Finder::checkByWhere() must fail closed on '{$label}'."
            );
            $this->assertNull(
                $finder->findByWhere($entity, $where),
                "QA 198-HIGH-1/2: Duplicate\\Finder::findByWhere() must fail closed on '{$label}'."
            );
        }

        // 198-HIGH-2: null EntityDefs must fail closed
        $nullEntity = $this->createMock(Entity::class);
        $nullEntity->method('getEntityType')->willReturn('UnknownScope');
        $nullEntity->method('hasId')->willReturn(false);
        $this->assertFalse(
            $finder->checkByWhere($nullEntity, WhereClause::fromRaw(['name=' => 'foo'])),
            'QA 198-HIGH-2: Duplicate\\Finder must fail closed when EntityDefs is null.'
        );

        // 198-HIGH-4: Portal user with zero active portals fails closed via UserAclManagerProvider (never falls back to CRM AclManager!)
        $portalUser = $this->createMock(User::class);
        $portalUser->method('isPortal')->willReturn(true);

        $provider = $this->createMock(UserAclManagerProvider::class);
        $provider->method('get')->with($portalUser)->willThrowException(new NotAvailable('No active portal.'));

        $injFactory = $this->createMock(InjectableFactory::class);
        $injFactory->method('create')->with(UserAclManagerProvider::class)->willReturn($provider);

        $crmAclManager = $this->createMock(AclManager::class);
        $crmAclManager->expects($this->never())->method('createUserAcl');

        $portalFinder = new DuplicateFinder($em, $sbf, $this->createMock(WhereBuilderFactory::class));
        $portalFinder->setInjectableFactory($injFactory);
        $portalFinder->setAclManager($crmAclManager);
        $portalFinder->setAcl($acl);
        $portalFinder->setUser($portalUser);

        $this->assertFalse(
            $portalFinder->checkByWhere($entity, WhereClause::fromRaw(['name=' => 'Safe'])),
            'QA 198-HIGH-4: Portal user without an active portal must fail closed instead of falling back to CRM AclManager or skipping ACL.'
        );
    }

    public function testNotificationRecordServiceForwardsViewerActiveUserEnforcesLevelAllResolverAndAdminMandatoryAndAccessCheckerScopeFirst(): void
    {
        // 198-HIGH-3: Notification\RecordService::canReadRecord() must forward $viewer and never leak host super-admin bypass to regular admin
        $superAdmin = $this->createMock(User::class);
        $superAdmin->method('getId')->willReturn('u-super');
        $superAdmin->method('isSuperAdmin')->willReturn(true);
        $superAdmin->method('isEffectiveAdmin')->willReturn(true);
        $superAdmin->method('isPortal')->willReturn(false);

        $regularAdmin = $this->createMock(User::class);
        $regularAdmin->method('getId')->willReturn('u-reg-admin');
        $regularAdmin->method('isSuperAdmin')->willReturn(false);
        $regularAdmin->method('isEffectiveAdmin')->willReturn(true);
        $regularAdmin->method('isPortal')->willReturn(false);

        $regAdminAcl = $this->createMock(Acl::class);
        $regAdminAcl->method('checkScope')->willReturn(true);
        $regAdminAcl->method('tryCheck')->willReturn(true);
        $regAdminAcl->method('getLevel')->willReturn(Table::LEVEL_ALL);
        $regAdminAcl->method('checkAdmin')->willReturn(true);

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('createUserAcl')->with($regularAdmin)->willReturn($regAdminAcl);

        $provider = $this->createMock(UserAclManagerProvider::class);
        $provider->method('get')->with($regularAdmin)->willReturn($aclManager);

        $injFactory = $this->createMock(InjectableFactory::class);
        $injFactory->method('create')->willReturnCallback(static fn (string $c): object => match ($c) {
            UserAclManagerProvider::class => $provider,
            default => throw new \RuntimeException($c),
        });

        $repo = $this->createMock(RDBRepository::class);
        $em = $this->createMock(EntityManager::class);
        $em->method('hasRepository')->with('SecretScope')->willReturn(true);
        $em->method('getRepository')->with('SecretScope')->willReturn($repo);
        $em->method('getEntityById')->with('SecretScope', 'missing-1')->willReturn(null);

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')->willReturnCallback(static function (string|array $path): mixed {
            if ($path === 'scopes') {
                return [
                    'ResolverScope' => ['entity' => true],
                    'MandatoryScope' => ['entity' => true],
                ];
            }
            if ($path === ['aclDefs', 'SecretScope', 'accessCheckerClassName']) {
                return 'Custom\\SecretChecker';
            }
            if ($path === ['selectDefs', 'ResolverScope', 'accessControlFilterResolverClassName']) {
                return 'Custom\\Resolver';
            }
            if ($path === ['selectDefs', 'MandatoryScope', 'accessControlFilterClassNameMap', 'mandatory']) {
                return 'Custom\\MandatoryFilter';
            }

            return null;
        });

        $recSvc = new NotificationRecordService(
            $em,
            $this->createMock(Acl::class),
            $metadata,
            $this->createMock(NoteAccessControl::class),
            $this->createMock(SelectBuilderFactory::class),
            $this->createMock(Config::class),
            $this->createMock(PreferencesProvider::class),
        );
        $recSvc->setUser($superAdmin);
        $recSvc->setAclManager($aclManager);
        $recSvc->setInjectableFactory($injFactory);

        $withUserAcl = new ReflectionMethod(NotificationRecordService::class, 'withUserAcl');
        $canReadRecord = new ReflectionMethod(NotificationRecordService::class, 'canReadRecord');

        $allowedForRegAdmin = $withUserAcl->invoke(
            $recSvc,
            $regularAdmin,
            static fn (): bool => (bool) $canReadRecord->invoke($recSvc, 'SecretScope', 'missing-1', $regularAdmin, false)
        );
        $this->assertFalse(
            $allowedForRegAdmin,
            'QA 198-HIGH-3: Regular admin must NOT inherit host container super-admin bypass in Notification\\RecordService::canReadMissingRecord().'
        );

        // 5518d0a3 #2 MED & QA 200-HIGH-5: getRestrictedRelatedScopes() includes LEVEL_ALL custom resolver & admin mandatory scopes
        $nonAdmin = $this->createMock(User::class);
        $nonAdmin->method('isSuperAdmin')->willReturn(false);
        $nonAdmin->method('isEffectiveAdmin')->willReturn(false);
        $nonAdmin->method('isPortal')->willReturn(false);

        $nonAdminAcl = $this->createMock(Acl::class);
        $nonAdminAcl->method('checkScope')->willReturn(true);
        $nonAdminAcl->method('tryCheck')->willReturn(true);
        $nonAdminAcl->method('getLevel')->willReturn(Table::LEVEL_ALL);
        $nonAdminAcl->method('checkAdmin')->willReturn(false);

        $emScopes = $this->createMock(EntityManager::class);
        $emScopes->method('hasRepository')->willReturn(true);
        $emScopes->method('getRepository')->willReturn($repo);

        $recSvcScopes = new NotificationRecordService(
            $emScopes,
            $nonAdminAcl,
            $metadata,
            $this->createMock(NoteAccessControl::class),
            $this->createMock(SelectBuilderFactory::class),
            $this->createMock(Config::class),
            $this->createMock(PreferencesProvider::class),
        );
        $recSvcScopes->setUser($nonAdmin);
        $getRestricted = new ReflectionMethod(NotificationRecordService::class, 'getRestrictedRelatedScopes');

        /** @var string[] $nonAdminRestricted */
        $nonAdminRestricted = $getRestricted->invoke($recSvcScopes, $nonAdmin);
        $this->assertContains(
            'ResolverScope',
            $nonAdminRestricted,
            'Auditor 5518d0a3 #2 MED: LEVEL_ALL scope with custom accessControlFilterResolverClassName must be treated as restricted.'
        );

        $recSvcAdmin = new NotificationRecordService(
            $emScopes,
            $regAdminAcl,
            $metadata,
            $this->createMock(NoteAccessControl::class),
            $this->createMock(SelectBuilderFactory::class),
            $this->createMock(Config::class),
            $this->createMock(PreferencesProvider::class),
        );
        $recSvcAdmin->setUser($regularAdmin);
        /** @var string[] $adminRestricted */
        $adminRestricted = $getRestricted->invoke($recSvcAdmin, $regularAdmin);
        $this->assertContains(
            'MandatoryScope',
            $adminRestricted,
            'QA 200-HIGH-5: Regular admin (non-super-admin) must NOT bypass mandatory access control filter scopes.'
        );
        $this->assertContains(
            'ResolverScope',
            $adminRestricted,
            'R1 Blocker #2: Regular admin (non-super-admin) must NOT bypass LEVEL_ALL custom resolver/checker scopes.'
        );

        // 198-MED-4: Notification\AccessChecker::canReadMissingRemovedTargetInternal() checks checkReadAll BEFORE super-admin fast-path
        $scopedSuperAclMgr = $this->createMock(AclManager::class);
        $scopedSuperAclMgr->method('checkReadAll')->with($superAdmin, 'Account')->willReturn(false);

        $notifChecker = new NotificationAccessChecker(
            $this->createMock(EntityManager::class),
            $this->createMock(Metadata::class),
            $this->createMock(UserAclManagerProvider::class),
        );
        $checkMissing = new ReflectionMethod(NotificationAccessChecker::class, 'canReadMissingRemovedTargetInternal');
        $this->assertFalse(
            $checkMissing->invoke($notifChecker, $superAdmin, 'Account', $scopedSuperAclMgr),
            'QA 198-MED-4: canReadMissingRemovedTargetInternal() must check checkReadAll() before super-admin fast-path.'
        );

        // 198-MED-1: Acl\Note\AccessChecker::checkEntityRead() must NOT let regular admin short-circuit past checkGenericNoteRelatedRead()
        $superTarget = new User(User::ENTITY_TYPE, [
            'attributes' => [
                Attribute::ID => ['type' => Entity::ID],
                'type' => ['type' => Entity::VARCHAR],
            ],
        ], $this->createMock(EntityManager::class), $this->createMock(OrmHelper::class));
        $superTarget->set([Attribute::ID => 'u-super', 'type' => User::TYPE_SUPER_ADMIN]);

        $noteOnSuper = new Note(Note::ENTITY_TYPE, [
            'attributes' => [
                Attribute::ID => ['type' => Entity::ID],
                'type' => ['type' => Entity::VARCHAR],
                'relatedType' => ['type' => Entity::VARCHAR],
                'relatedId' => ['type' => Entity::ID],
                'parentType' => ['type' => Entity::VARCHAR],
                'parentId' => ['type' => Entity::ID],
                'data' => ['type' => Entity::JSON_OBJECT],
            ],
        ], $this->createMock(EntityManager::class));
        $noteOnSuper->set([
            Attribute::ID => 'n-1',
            'type' => Note::TYPE_UPDATE,
            'relatedType' => User::ENTITY_TYPE,
            'relatedId' => 'u-super',
        ]);

        $noteEm = $this->createMock(CoreEntityManager::class);
        $noteEm->method('hasRepository')->with(User::ENTITY_TYPE)->willReturn(true);
        $noteEm->method('getEntityById')->with(User::ENTITY_TYPE, 'u-super')->willReturn($superTarget);

        $noteAclMgr = $this->createMock(AclManager::class);
        $noteAclMgr->method('tryCheck')->with($regularAdmin, $superTarget, Table::ACTION_READ)->willReturn(false);

        $noteChecker = new NoteAccessChecker(
            $this->createMock(DefaultAccessChecker::class),
            $noteAclMgr,
            $noteEm,
            $this->createMock(Config::class),
        );

        $this->assertFalse(
            $noteChecker->checkEntityRead($regularAdmin, $noteOnSuper, Acl\ScopeData::fromRaw(true)),
            'QA 198-MED-1: Regular admin must NOT short-circuit past checkGenericNoteRelatedRead() to read Notes related to super-admin User.'
        );

        // R1 Blocker #1: Regular admin must NOT short-circuit past parent read check on Note with parentType=User, parentId=<superAdminId>
        $noteParentSuper = new Note(Note::ENTITY_TYPE, [
            'attributes' => [
                Attribute::ID => ['type' => Entity::ID],
                'type' => ['type' => Entity::VARCHAR],
                'relatedType' => ['type' => Entity::VARCHAR],
                'relatedId' => ['type' => Entity::ID],
                'parentType' => ['type' => Entity::VARCHAR],
                'parentId' => ['type' => Entity::ID],
                'data' => ['type' => Entity::JSON_OBJECT],
            ],
        ], $this->createMock(EntityManager::class));
        $noteParentSuper->set([
            Attribute::ID => 'n-parent-super',
            'type' => Note::TYPE_POST,
            'parentType' => User::ENTITY_TYPE,
            'parentId' => 'u-super',
        ]);

        $this->assertFalse(
            $noteChecker->checkEntityRead($regularAdmin, $noteParentSuper, Acl\ScopeData::fromRaw(true)),
            'R1 Blocker #1: Regular admin must NOT bypass parent READ check on Note with parentType=User, parentId=<superAdminId>.'
        );
    }

    public function testEmailNotificationClonesNoteOnStatusAndGuardsAssignerUserAndParentNameInAssignmentProcessor(): void
    {
        // 200-HIGH-4 (a): Processor::processNotificationNoteStatus() must clone $note before NoteAccessControl::apply()
        $note = new Note(Note::ENTITY_TYPE, [
            'attributes' => [
                Attribute::ID => ['type' => Entity::ID],
                'type' => ['type' => Entity::VARCHAR],
                'parentType' => ['type' => Entity::VARCHAR],
                'parentId' => ['type' => Entity::ID],
                'post' => ['type' => Entity::TEXT],
                'isInternal' => ['type' => Entity::BOOL],
                'data' => ['type' => Entity::JSON_OBJECT],
            ],
        ], $this->createMock(EntityManager::class));
        $note->set([
            Attribute::ID => 'n-status',
            'type' => Note::TYPE_STATUS,
            'parentType' => 'Case',
            'parentId' => 'case-1',
            'isInternal' => false,
        ]);

        $appliedNote = null;
        $noteAclCtrl = $this->createMock(NoteAccessControl::class);
        $noteAclCtrl->method('apply')->willReturnCallback(static function (Note $n) use (&$appliedNote): void {
            $appliedNote = $n;
        });

        $recipient = $this->createMock(User::class);
        $recipient->method('isActive')->willReturn(true);
        $recipient->method('isPortal')->willReturn(false);
        $recipient->method('getEmailAddress')->willReturn(null); // early return right after apply()

        $aclMgr = $this->createMock(AclManager::class);
        $provider = $this->createMock(UserAclManagerProvider::class);
        $provider->method('get')->willReturn($aclMgr);

        $refProc = new ReflectionClass(EmailNotificationProcessor::class);
        /** @var EmailNotificationProcessor $proc */
        $proc = $refProc->newInstanceWithoutConstructor();
        (new \ReflectionProperty(EmailNotificationProcessor::class, 'noteAccessControl'))->setValue($proc, $noteAclCtrl);
        (new \ReflectionProperty(EmailNotificationProcessor::class, 'userAclManagerProvider'))->setValue($proc, $provider);

        $statusMethod = new ReflectionMethod(EmailNotificationProcessor::class, 'processNotificationNoteStatus');
        $statusMethod->invoke($proc, $note, $recipient);

        $this->assertNotNull($appliedNote);
        $this->assertNotSame(
            $note,
            $appliedNote,
            'QA 200-HIGH-4: Processor::processNotificationNoteStatus() must clone $note before NoteAccessControl::apply() to avoid mutating shared Note across recipients.'
        );

        // 200-HIGH-4 (b): AssignmentProcessor masks unreadable assignerUserName and checks Email.subject / personName part fields in loadParentNameFields()
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('u-recip');
        $user->method('isActive')->willReturn(true);
        $user->method('isPortal')->willReturn(false);
        $user->method('get')->willReturnCallback(static fn (string $k): mixed => match ($k) {
            'emailAddress' => 'recip@example.test',
            Field::NAME => 'Recipient',
            default => null,
        });

        $superAssigner = $this->createMock(User::class);
        $superAssigner->method('get')->with(Field::NAME)->willReturn('Secret SuperAdmin');

        $prefs = $this->createMock(Preferences::class);
        $prefs->method('get')->willReturnCallback(static fn (string $k): mixed => match ($k) {
            'receiveAssignmentEmailNotifications' => true,
            'assignmentEmailNotificationsIgnoreEntityTypeList' => [],
            default => null,
        });

        $targetEmailParent = $this->createMock(Email::class);
        $task = new CoreEntity('Task', [
            'attributes' => [
                Attribute::ID => ['type' => Entity::ID],
                'assignedUserId' => ['type' => Entity::ID],
                'parentType' => ['type' => Entity::VARCHAR],
                'parentId' => ['type' => Entity::ID],
                'parentName' => ['type' => Entity::VARCHAR, 'notStorable' => true],
            ],
            'relations' => [],
        ], $this->createMock(EntityManager::class));
        $task->set([
            Attribute::ID => 't-1',
            'assignedUserId' => 'u-recip',
            'parentType' => Email::ENTITY_TYPE,
            'parentId' => 'em-secret',
            'parentName' => 'TOP SECRET SUBJECT',
        ]);

        $userRepo = $this->createMock(RDBRepository::class);
        $userRepo->method('getById')->with('u-recip')->willReturn($user);

        $emailStub = $this->createMock(Email::class);
        $emAssign = $this->createMock(EntityManager::class);
        $emAssign->method('getRDBRepositoryByClass')->with(User::class)->willReturn($userRepo);
        $emAssign->method('hasRepository')->willReturn(true);
        $emAssign->method('getEntityById')->willReturnCallback(static fn (string $t, string $id): ?Entity => match ([$t, $id]) {
            [Preferences::ENTITY_TYPE, 'u-recip'] => $prefs,
            [User::ENTITY_TYPE, 'u-assigner'] => $superAssigner,
            ['Task', 't-1'] => $task,
            [Email::ENTITY_TYPE, 'em-secret'] => $targetEmailParent,
            default => null,
        });
        $emAssign->method('getNewEntity')->with(Email::ENTITY_TYPE)->willReturn($emailStub);

        $capturedTemplateData = null;
        $htmlizer = $this->createMock(Htmlizer::class);
        $htmlizer->method('render')->willReturnCallback(
            static function (Entity $e, string $tpl, array $additionalData) use (&$capturedTemplateData): string {
                $capturedTemplateData = $additionalData;

                return 'rendered';
            }
        );
        $htmlizerFactory = $this->createMock(HtmlizerFactory::class);
        $htmlizerFactory->method('createForUser')->willReturn($htmlizer);

        $tplMgr = $this->createMock(TemplateFileManager::class);
        $tplMgr->method('getTemplate')->willReturn('tpl');

        $config = $this->createMock(Config::class);
        $config->method('get')->with('siteUrl')->willReturn('https://crm.test');

        $metaAssign = $this->createMock(Metadata::class);
        $metaAssign->method('get')->willReturnCallback(static fn (array $path, mixed $def = null): mixed => match ($path) {
            ['entityDefs', 'Task', 'fields'] => ['parent' => ['type' => 'linkParent']],
            ['entityDefs', Email::ENTITY_TYPE, 'fields', Field::NAME, 'type'] => 'varchar',
            ['entityDefs', User::ENTITY_TYPE, 'fields', Field::NAME, 'type'] => 'personName',
            default => $def,
        });

        $aclAssign = $this->createMock(AclManager::class);
        $aclAssign->method('checkEntityRead')->willReturn(true);
        $aclAssign->method('tryCheck')->willReturnCallback(
            static fn (User $u, Entity $e): bool => $e !== $superAssigner
        );
        // Email.name allowed, but Email.subject FORBIDDEN!
        $aclAssign->method('checkField')->willReturnCallback(
            static fn (User $u, string $scope, string $field): bool => !($scope === Email::ENTITY_TYPE && $field === 'subject')
        );

        $assignProc = new AssignmentProcessor(
            $emAssign,
            $htmlizerFactory,
            $this->createMock(EmailSender::class),
            $config,
            $tplMgr,
            $metaAssign,
            $this->createMock(Language::class),
            $this->createMock(Log::class),
            $aclAssign,
            $this->createMock(LanguageFactory::class),
        );

        $assignProc->process(
            AssignmentProcessorData::create()
                ->withUserId('u-recip')
                ->withAssignerUserId('u-assigner')
                ->withEntityType('Task')
                ->withEntityId('t-1')
        );

        $this->assertIsArray($capturedTemplateData);
        $this->assertSame(
            '',
            $capturedTemplateData['assignerUserName'] ?? null,
            'QA 200-HIGH-4: AssignmentProcessor must clear assignerUserName when recipient cannot read assignerUser.'
        );
        $this->assertFalse(
            $task->has('parentName'),
            'QA 200-HIGH-4: AssignmentProcessor::loadParentNameFields() must check Email.subject (via canReadEntityName) and clear parentName when forbidden.'
        );
    }

    public function testUpcomingServiceUsesFilteredEntityTypesChecksOwnershipCheckerAndShortCircuitsDeepCustomOffset(): void
    {
        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')->willReturnCallback(static fn (array $path): mixed => match ($path) {
            ['aclDefs', 'Note', 'accessCheckerClassName'] => 'Espo\\Classes\\Acl\\Note\\AccessChecker',
            ['aclDefs', 'CustomOwnedEvent', 'ownershipCheckerClassName'] => 'Custom\\OwnershipChecker',
            default => null,
        });

        $ref = new ReflectionClass(UpcomingService::class);
        /** @var UpcomingService $svc */
        $svc = $ref->newInstanceWithoutConstructor();
        (new \ReflectionProperty(UpcomingService::class, 'metadata'))->setValue($svc, $metadata);

        $hasCustom = new ReflectionMethod(UpcomingService::class, 'hasCustomRestrictingAccessChecker');

        // 197-MED-1: ownershipCheckerClassName must also trigger custom restricting checker mode!
        $this->assertTrue(
            $hasCustom->invoke($svc, ['CustomOwnedEvent']),
            'QA 197-MED-1: hasCustomRestrictingAccessChecker() must detect aclDefs.<Type>.ownershipCheckerClassName.'
        );

        // 197-MED-2: offset >= 400 under custom access checker must short-circuit with 0 hydration queries returning TOTAL_HAS_NO_MORE (-2)
        $metaDeep = $this->createMock(Metadata::class);
        $metaDeep->method('get')->willReturnCallback(static fn (array $path): mixed => match ($path) {
            ['scopes', 'CustomOwnedEvent', 'activity'] => true,
            ['entityDefs', 'CustomOwnedEvent', 'fields', 'dateStart'] => ['type' => 'datetime'],
            ['entityDefs', 'CustomOwnedEvent', 'fields', 'dateEnd'] => ['type' => 'datetime'],
            ['entityDefs', 'CustomOwnedEvent', 'fields', 'status', 'notActualOptions'] => ['Held'],
            ['aclDefs', 'CustomOwnedEvent', 'ownershipCheckerClassName'] => 'Custom\\OwnershipChecker',
            default => null,
        });

        $aclDeep = $this->createMock(Acl::class);
        $aclDeep->method('checkUserPermission')->willReturn(true);
        $aclDeep->method('checkScope')->willReturn(true);
        $aclDeep->method('checkLink')->willReturn(true);
        $aclDeep->method('tryCheck')->willReturn(true);
        $aclDeep->method('checkField')->willReturn(true);

        $countSth = $this->createMock(PDOStatement::class);
        $countSth->method('fetch')->willReturn(['count' => 500]);

        $queryExecCount = 0;
        $executor = $this->createMock(QueryExecutor::class);
        $executor->method('execute')->willReturnCallback(static function () use (&$queryExecCount, $countSth): PDOStatement {
            $queryExecCount++;

            return $countSth;
        });

        $sb = $this->createMock(SelectBuilder::class);
        $sb->method('from')->willReturnSelf();
        $sb->method('forUser')->willReturnSelf();
        $sb->method('withStrictAccessControl')->willReturnSelf();
        $sb->method('withAccessControlFilter')->willReturnSelf();
        $sb->method('withTextFilter')->willReturnSelf();
        $sb->method('buildQueryBuilder')->willReturnCallback(
            static fn (): \Espo\ORM\Query\SelectBuilder => (new QueryBuilder())->select()->from('CustomOwnedEvent')
        );

        $sbf = $this->createMock(SelectBuilderFactory::class);
        $sbf->method('create')->willReturn($sb);

        $userDeep = $this->createMock(User::class);
        $userDeep->method('getId')->willReturn('u-deep');

        $emDeep = $this->createMock(EntityManager::class);
        $emDeep->method('getQueryBuilder')->willReturn(new QueryBuilder());
        $emDeep->method('getQueryExecutor')->willReturn($executor);
        $emDeep->method('getEntityById')->willReturnCallback(
            static fn (string $t, string $id): ?Entity => ($t === User::ENTITY_TYPE && $id === 'u-deep') ? $userDeep : null
        );

        $configDeep = $this->createMock(Config::class);
        $configDeep->method('get')->willReturnCallback(static fn (string $k): mixed => match ($k) {
            'activitiesEntityList' => ['CustomOwnedEvent'],
            default => null,
        });

        $upcoming = new UpcomingService(
            $this->createMock(WhereConverterFactory::class),
            $sbf,
            $configDeep,
            $metaDeep,
            $aclDeep,
            $emDeep,
            $this->createMock(ServiceContainer::class),
            $this->createMock(ApplicationConfig::class),
        );

        $res = $upcoming->get(
            'u-deep',
            new UpcomingParams(
                offset: 400,
                maxSize: 20,
                futureDays: 7,
                entityTypeList: ['CustomOwnedEvent'],
            )
        );

        $this->assertSame(
            RecordCollection::TOTAL_HAS_NO_MORE,
            $res->getTotal(),
            'QA 197-MED-2: offset >= 400 on custom checker path must return TOTAL_HAS_NO_MORE.'
        );
        $this->assertSame(
            1,
            $queryExecCount,
            'QA 197-MED-2: offset >= 400 must short-circuit with 0 scan queries (only 1 count query).'
        );
    }

    public function testBackchannelLogoutDelegatesToRevokeAuthenticationTokensAndRevokeLocksByPkWithDeleted(): void
    {
        // 197-MED-3: BackchannelLogout implements InjectableFactoryAware and delegates to RevokeAuthenticationTokensService::revokeAll()
        $ref = new ReflectionClass(BackchannelLogout::class);
        $this->assertTrue(
            $ref->implementsInterface(InjectableFactoryAware::class),
            'QA 197-MED-3: BackchannelLogout must implement Di\\InjectableFactoryAware to delegate to RevokeAuthenticationTokensService.'
        );

        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('u-oidc-1');

        $oidcUserRepo = $this->createMock(OidcUserRepository::class);
        $oidcUserRepo->method('findByUsername')->with('alice')->willReturn($user);

        $cfg = $this->createMock(OidcConfigDataProvider::class);
        $cfg->method('getUsernameClaim')->willReturn('preferred_username');

        $authTokenMgr = $this->createMock(AuthTokenManager::class);
        $authTokenMgr->expects($this->never())->method('inactivateAllForUser');

        $revokeAllCalledWith = null;
        $revokeTokensSvc = $this->createMock(RevokeAuthenticationTokensService::class);
        $revokeTokensSvc->expects($this->once())
            ->method('revokeAll')
            ->with('u-oidc-1')
            ->willReturnCallback(static function (string $id) use (&$revokeAllCalledWith): void {
                $revokeAllCalledWith = $id;
            });

        $injFactory = $this->createMock(InjectableFactory::class);
        $injFactory->method('createWithBinding')
            ->with(RevokeAuthenticationTokensService::class, $this->anything())
            ->willReturn($revokeTokensSvc);

        $logout = new BackchannelLogout(
            $this->createMock(Log::class),
            $this->createMock(JwtValidator::class),
            $this->createMock(OidcTokenValidator::class),
            $cfg,
            $oidcUserRepo,
            $authTokenMgr,
        );
        $logout->setInjectableFactory($injFactory);

        $header = rtrim(strtr(base64_encode('{"alg":"RS256","typ":"JWT"}'), '+/', '-_'), '=');
        $payload = rtrim(strtr(base64_encode(json_encode([
            'preferred_username' => 'alice',
            'events' => ['http://schemas.openid.net/event/backchannel-logout' => (object) []],
        ])), '+/', '-_'), '=');
        $rawJwt = "$header.$payload.sig";

        $logout->logout($rawJwt);
        $this->assertSame('u-oidc-1', $revokeAllCalledWith);

        // 197-LOW: RevokeService::lockTargetUsersForUpdate() locks by primary key (id) with ->withDeleted()
        $capturedLockSelect = null;
        $userRepo = $this->createMock(RDBRepository::class);
        $userRepo->method('clone')->willReturnCallback(function (Select $s) use (&$capturedLockSelect): RDBSelectBuilder {
            $capturedLockSelect = $s;
            $sb = $this->createMock(RDBSelectBuilder::class);
            $sb->method('find')->willReturn(new EntityCollection([]));

            return $sb;
        });

        $emRevoke = $this->createMock(EntityManager::class);
        $emRevoke->method('getRDBRepositoryByClass')->with(User::class)->willReturn($userRepo);

        $revokeSvc = new RevokeService($emRevoke);
        $lockMethod = new ReflectionMethod(RevokeService::class, 'lockTargetUsersForUpdate');
        $lockMethod->invoke($revokeSvc, new RevokeParams(userName: 'alice'), ['userId' => 'u-resolved-pk']);

        $this->assertInstanceOf(
            Select::class,
            $capturedLockSelect,
            'QA 197-LOW: lockTargetUsersForUpdate() must build Select with withDeleted() and lock by resolved PK userId.'
        );
        $this->assertTrue($capturedLockSelect->isForUpdate());
        $this->assertTrue($capturedLockSelect->getRaw()['withDeleted'] ?? false);
        $whereRaw = $capturedLockSelect->getWhere()?->getRaw() ?? [];
        $this->assertSame('u-resolved-pk', $whereRaw[Attribute::ID] ?? null);
        $this->assertArrayNotHasKey(User::FIELD_USER_NAME, $whereRaw);
    }
}
