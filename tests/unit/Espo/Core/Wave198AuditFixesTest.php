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

use Espo\Classes\Acl\Note\AccessChecker as NoteAccessChecker;
use Espo\Classes\AclPortal\Note\AccessChecker as PortalNoteAccessChecker;
use Espo\Classes\DuplicateWhereBuilders\General as GeneralDuplicateWhereBuilder;
use Espo\Classes\FieldValidators\CurrencyType;
use Espo\Classes\FieldValidators\DecimalType;
use Espo\Core\Acl;
use Espo\Core\Acl\AssignmentChecker\AssignmentCheckerManager;
use Espo\Core\Acl\AssignmentChecker\Helper as AssignmentCheckerHelper;
use Espo\Core\Acl\DefaultAccessChecker;
use Espo\Core\Acl\ScopeData;
use Espo\Core\Acl\SystemRestriction;
use Espo\Core\Acl\Table;
use Espo\Core\AclManager;
use Espo\Core\Currency\ConfigDataProvider as CurrencyConfig;
use Espo\Core\Di\AclManagerAware;
use Espo\Core\Duplicate\Finder as DuplicateFinder;
use Espo\Core\Duplicate\WhereBuilderFactory;
use Espo\Core\FieldValidation\Exceptions\ValidationError;
use Espo\Core\FieldValidation\FieldValidationManager;
use Espo\Core\FileStorage\Manager as FileStorageManager;
use Espo\Core\InjectableFactory;
use Espo\Core\Job\JobSchedulerFactory;
use Espo\Core\ORM\Entity as CoreEntity;
use Espo\Core\ORM\EntityManager;
use Espo\Core\ORM\Type\FieldType;
use Espo\Core\PhoneNumber\Sanitizer as PhoneNumberSanitizer;
use Espo\Core\Portal\Acl as PortalAcl;
use Espo\Core\Portal\Acl\DefaultAccessChecker as PortalDefaultAccessChecker;
use Espo\Core\Portal\AclManager as PortalAclManager;
use Espo\Core\Record\Access\LinkCheck;
use Espo\Core\Record\ServiceContainer;
use Espo\Core\Select\SearchParams;
use Espo\Core\Select\SelectBuilder;
use Espo\Core\Select\SelectBuilderFactory;
use Espo\Core\Utils\Acl\UserAclManagerProvider;
use Espo\Core\Utils\Config;
use Espo\Core\Utils\Log;
use Espo\Core\Utils\Metadata;
use Espo\Entities\Note;
use Espo\Entities\User;
use Espo\ORM\Defs;
use Espo\ORM\Defs\EntityDefs;
use Espo\ORM\Defs\FieldDefs;
use Espo\ORM\Defs\RelationDefs;
use Espo\ORM\Entity;
use Espo\ORM\EntityCollection;
use Espo\ORM\Name\Attribute;
use Espo\ORM\Query\Part\Condition as Cond;
use Espo\ORM\Query\Part\Expression as Expr;
use Espo\ORM\Query\Part\WhereClause;
use Espo\ORM\Query\Select;
use Espo\ORM\Query\SelectBuilder as OrmSelectBuilder;
use Espo\ORM\Repository\RDBRepository;
use Espo\ORM\Repository\RDBSelectBuilder;
use Espo\Tools\Import\Import;
use Espo\Tools\Import\Params as ImportParams;
use Espo\Tools\Notification\RecordService as NotificationRecordService;
use Espo\Tools\Stream\NoteAccessControl;
use Espo\Tools\User\PreferencesProvider;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use stdClass;

/**
 * Wave #198: Closure of QA [6057255906] HIGH-2, MEDIUM-2, LOW-7 and QA [18:22] HIGH-3, HIGH-4, MEDIUM.
 */
class Wave198AuditFixesTest extends TestCase
{
    public function testDuplicateFinderRejectsAllFiveOrmSyntaxBypassesInRawWhere(): void
    {
        $user = $this->createMock(User::class);
        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')->willReturnCallback(static fn (string $scope): bool => $scope !== 'SecretScope');
        $acl->method('getScopeForbiddenAttributeList')->willReturnCallback(static fn (string $scope): array => match ($scope) {
            'Contact' => ['secretTaxId', 'secretLinkId'],
            'Account' => ['secretRevenue'],
            default => [],
        });
        $acl->method('getScopeForbiddenFieldList')->willReturnCallback(static fn (string $scope): array => match ($scope) {
            'Contact' => ['secretTaxId'],
            'Account' => ['secretRevenue'],
            default => [],
        });
        $acl->method('getScopeForbiddenLinkList')->willReturnCallback(static fn (string $scope): array => match ($scope) {
            'Contact' => ['secretLink'],
            default => [],
        });
        $acl->method('checkField')->willReturnCallback(
            static fn (string $scope, string $field): bool => !(
                ($scope === 'Contact' && $field === 'secretTaxId') ||
                ($scope === 'Account' && $field === 'secretRevenue')
            )
        );
        $acl->method('checkLink')->willReturnCallback(
            static fn (string $scope, string $link): bool => !($scope === 'Contact' && $link === 'secretLink')
        );

        $accountRel = $this->createMock(RelationDefs::class);
        $accountRel->method('hasForeignEntityType')->willReturn(true);
        $accountRel->method('getForeignEntityType')->willReturn('Account');

        $secretRel = $this->createMock(RelationDefs::class);
        $secretRel->method('hasForeignEntityType')->willReturn(true);
        $secretRel->method('getForeignEntityType')->willReturn('Account');

        $contactDefs = $this->createMock(EntityDefs::class);
        $contactDefs->method('hasField')->willReturnCallback(static fn (string $f): bool => in_array($f, ['name', 'secretTaxId'], true));
        $contactDefs->method('hasRelation')->willReturnCallback(static fn (string $r): bool => in_array($r, ['account', 'secretLink'], true));
        $contactDefs->method('getRelation')->willReturnCallback(static fn (string $r): RelationDefs => $r === 'account' ? $accountRel : $secretRel);

        $accountDefs = $this->createMock(EntityDefs::class);
        $accountDefs->method('hasField')->willReturnCallback(static fn (string $f): bool => in_array($f, ['name', 'secretRevenue'], true));

        $defs = $this->createMock(Defs::class);
        $defs->method('tryGetEntity')->willReturnCallback(static fn (string $t): ?EntityDefs => match ($t) {
            'Contact' => $contactDefs,
            'Account' => $accountDefs,
            default => null,
        });

        $repo = $this->createMock(RDBRepository::class);
        $repo->expects($this->never())->method('clone');

        $em = $this->createMock(EntityManager::class);
        $em->method('getDefs')->willReturn($defs);
        $em->method('getRDBRepository')->with('Contact')->willReturn($repo);

        $sbf = $this->createMock(SelectBuilderFactory::class);
        $sbf->expects($this->never())->method('create');

        $finder = new DuplicateFinder($em, $sbf, $this->createMock(WhereBuilderFactory::class));
        $finder->setUser($user);
        $finder->setAcl($acl);

        $entity = $this->createMock(Entity::class);
        $entity->method('getEntityType')->willReturn('Contact');
        $entity->method('hasId')->willReturn(false);

        $bypasses = [
            'col-to-col LHS =:' => WhereClause::fromRaw(['secretTaxId=:' => 'name']),
            'col-to-col RHS =:' => WhereClause::fromRaw(['name=:' => 'secretTaxId']),
            'col-to-col !=:' => WhereClause::fromRaw(['name!=:' => 'secretTaxId']),
            'subquery =s' => WhereClause::fromRaw(['name=s' => Select::fromRaw(['from' => 'Contact'])]),
            'subquery !=any' => WhereClause::fromRaw(['secretTaxId!=any' => ['x']]),
            'Cond::exists' => Cond::exists(Select::fromRaw(['from' => 'Contact'])),
            'self-table alias prefix' => WhereClause::fromRaw(['contact.secretTaxId=' => '123']),
            'Expression object' => Expr::equal(Expr::column('secretTaxId'), '123'),
            'function key LOWER:(secretTaxId)=' => WhereClause::fromRaw(['LOWER:(secretTaxId)=' => 'abc']),
            'forbidden link secretLink.name' => WhereClause::fromRaw(['secretLink.name=' => 'x']),
            'foreign target forbidden field account.secretRevenue' => WhereClause::fromRaw(['account.secretRevenue=' => '999']),
        ];

        foreach ($bypasses as $label => $where) {
            $this->assertFalse(
                $finder->checkByWhere($entity, $where),
                "QA HIGH-2: Duplicate\\Finder::checkByWhere() must reject bypass '{$label}' before SQL execution."
            );
            $this->assertNull(
                $finder->findByWhere($entity, $where),
                "QA HIGH-2: Duplicate\\Finder::findByWhere() must reject bypass '{$label}' before SQL execution."
            );
        }
    }

    public function testDuplicateFinderImplementsAclManagerAwareRefreshesAclOnSetUserAndPaginatesSecondKeysetBatch(): void
    {
        // Part A: setUser() refreshes $this->acl via AclManager (never retains stale previous user's ACL).
        $userA = $this->createMock(User::class);
        $userB = $this->createMock(User::class);

        $adminAcl = $this->createMock(Acl::class);
        $adminAcl->method('getScopeForbiddenAttributeList')->willReturn([]);
        $adminAcl->method('getScopeForbiddenFieldList')->willReturn([]);
        $adminAcl->method('getScopeForbiddenLinkList')->willReturn([]);
        $adminAcl->method('checkField')->willReturn(true);

        $restrictedAcl = $this->createMock(Acl::class);
        $restrictedAcl->method('getScopeForbiddenAttributeList')->with('Contact')->willReturn(['secretTaxId']);
        $restrictedAcl->method('getScopeForbiddenFieldList')->with('Contact')->willReturn(['secretTaxId']);
        $restrictedAcl->method('getScopeForbiddenLinkList')->with('Contact')->willReturn([]);
        $restrictedAcl->method('checkField')->willReturn(false);

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->expects($this->once())
            ->method('createUserAcl')
            ->with($userB)
            ->willReturn($restrictedAcl);

        $contactDefsBatch = EntityDefs::fromRaw([
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'name' => ['type' => Entity::VARCHAR],
                'secretTaxId' => ['type' => Entity::VARCHAR],
            ],
            'fields' => [
                'name' => ['type' => 'varchar'],
                'secretTaxId' => ['type' => 'varchar'],
            ],
            'relations' => [],
        ], 'Contact');
        $defs = $this->createMock(Defs::class);
        $defs->method('tryGetEntity')->with('Contact')->willReturn($contactDefsBatch);

        $em = $this->createMock(EntityManager::class);
        $em->method('getDefs')->willReturn($defs);

        $sbf = $this->createMock(SelectBuilderFactory::class);
        $sbf->expects($this->never())->method('create');

        $finder = new DuplicateFinder($em, $sbf, $this->createMock(WhereBuilderFactory::class));
        $this->assertInstanceOf(
            AclManagerAware::class,
            $finder,
            'QA [18:22] HIGH-3: Duplicate\\Finder must implement Di\\AclManagerAware so setUser() refreshes $this->acl.'
        );

        $finder->setAclManager($aclManager);
        $finder->setAcl($adminAcl);
        $finder->setUser($userB);

        $entity = $this->createMock(Entity::class);
        $entity->method('getEntityType')->willReturn('Contact');
        $entity->method('hasId')->willReturn(false);

        $this->assertFalse(
            $finder->checkByWhere($entity, WhereClause::fromRaw(['secretTaxId=' => '123'])),
            'QA [18:22] HIGH-3: After setUser($userB), Duplicate\\Finder must enforce userB ACL instead of stale adminAcl.'
        );

        // Part B (QA LOW-7): Real multi-batch keyset pagination (> 20 rows) where mock enforces id > $lastId.
        $allIds = [];
        $allEntities = [];
        for ($i = 1; $i <= 25; $i++) {
            $id = sprintf('c-%03d', $i);
            $allIds[] = $id;
            $c = $this->createMock(Entity::class);
            $c->method('getId')->willReturn($id);
            $allEntities[$id] = $c;
        }

        $aclBatch = $this->createMock(Acl::class);
        $aclBatch->method('getScopeForbiddenAttributeList')->willReturn([]);
        $aclBatch->method('getScopeForbiddenFieldList')->willReturn([]);
        $aclBatch->method('getScopeForbiddenLinkList')->willReturn([]);
        $aclBatch->method('checkField')->willReturn(true);
        $aclBatch->method('tryCheck')->willReturnCallback(
            static fn (Entity $e): bool => $e->getId() === 'c-023'
        );

        $observedAfterIds = [];
        $repoBatch = $this->createMock(RDBRepository::class);
        $repoBatch->method('clone')->willReturnCallback(function (Select $query) use ($allIds, $allEntities, &$observedAfterIds): RDBSelectBuilder {
            $raw = $query->getRaw();
            $isScanQuery = !empty($raw['orderBy']);
            $sb = $this->createMock(RDBSelectBuilder::class);

            if ($isScanQuery) {
                $afterId = null;
                $where = $raw['whereClause'] ?? [];
                $findAfterId = static function (mixed $node) use (&$findAfterId, &$afterId): void {
                    if ($node instanceof \Espo\ORM\Query\Part\WhereItem) {
                        $node = $node->getRaw();
                    }
                    if (!is_array($node)) {
                        return;
                    }
                    foreach ($node as $k => $v) {
                        if ($k === 'id>' && is_string($v)) {
                            $afterId = $v;
                        } else {
                            $findAfterId($v);
                        }
                    }
                };
                $findAfterId($where);
                $observedAfterIds[] = $afterId;

                $filtered = array_values(array_filter(
                    $allIds,
                    static fn (string $id): bool => $afterId === null || strcmp($id, $afterId) > 0
                ));
                $limit = (int) ($raw['limit'] ?? 20);
                $slice = array_slice($filtered, 0, $limit);
                $items = array_map(static fn (string $id): Entity => $allEntities[$id], $slice);

                $sb->method('find')->willReturn(new EntityCollection($items, 'Contact'));

                return $sb;
            }

            // Hydration query
            $idsToHydrate = [];
            $sb->method('select')->willReturnSelf();
            $sb->method('where')->willReturnCallback(static function (array $w) use (&$idsToHydrate, $sb): RDBSelectBuilder {
                $idsToHydrate = $w[Attribute::ID] ?? [];

                return $sb;
            });
            $sb->method('find')->willReturnCallback(static function () use (&$idsToHydrate, $allEntities): EntityCollection {
                $list = [];
                foreach ($idsToHydrate as $id) {
                    if (isset($allEntities[$id])) {
                        $list[] = $allEntities[$id];
                    }
                }

                return new EntityCollection($list, 'Contact');
            });

            return $sb;
        });

        $emBatch = $this->createMock(EntityManager::class);
        $emBatch->method('getDefs')->willReturn($defs);
        $emBatch->method('getRDBRepository')->with('Contact')->willReturn($repoBatch);

        $sbBatch = $this->createMock(SelectBuilder::class);
        $sbBatch->method('from')->willReturnSelf();
        $sbBatch->method('forUser')->willReturnSelf();
        $sbBatch->method('withStrictAccessControl')->willReturnSelf();
        $sbBatch->method('buildQueryBuilder')->willReturnCallback(static fn (): OrmSelectBuilder => (new OrmSelectBuilder())->from('Contact'));

        $sbfBatch = $this->createMock(SelectBuilderFactory::class);
        $sbfBatch->method('create')->willReturn($sbBatch);

        $finderBatch = new DuplicateFinder($emBatch, $sbfBatch, $this->createMock(WhereBuilderFactory::class));
        $finderBatch->setUser($userA);
        $finderBatch->setAcl($aclBatch);

        $found = $finderBatch->findByWhere($entity, WhereClause::fromRaw(['name=' => 'Shared']));
        $this->assertNotNull($found);
        $this->assertCount(1, $found);
        $this->assertSame('c-023', $found[0]->getId());
        $this->assertSame([null, 'c-020'], $observedAfterIds, 'QA LOW-7: Batch 2 keyset pagination must pass id > c-020.');
    }

    public function testDuplicateWhereBuilderGeneralChecksForbiddenLinksForEmailAddressesAndPhoneNumbers(): void
    {
        $acl = $this->createMock(Acl::class);
        $acl->method('tryCheck')->with('Contact', Table::ACTION_READ)->willReturn(true);
        $acl->method('checkScope')->with('Contact', Table::ACTION_READ)->willReturn(true);
        $acl->method('checkField')->willReturn(true);
        $acl->method('getScopeForbiddenFieldList')->with('Contact')->willReturn([]);
        $acl->method('getScopeForbiddenAttributeList')->with('Contact')->willReturn([]);
        $acl->method('getScopeForbiddenLinkList')->with('Contact')->willReturn(['emailAddresses', 'phoneNumbers']);

        $emailFieldDefs = $this->createMock(FieldDefs::class);
        $emailFieldDefs->method('getType')->willReturn(FieldType::EMAIL);

        $phoneFieldDefs = $this->createMock(FieldDefs::class);
        $phoneFieldDefs->method('getType')->willReturn(FieldType::PHONE);

        $entityDefs = $this->createMock(EntityDefs::class);
        $entityDefs->method('tryGetField')->willReturnCallback(static fn (string $f): ?FieldDefs => match ($f) {
            'emailAddress' => $emailFieldDefs,
            'phoneNumber' => $phoneFieldDefs,
            default => null,
        });

        $defs = $this->createMock(Defs::class);
        $defs->method('getEntity')->with('Contact')->willReturn($entityDefs);

        $em = $this->createMock(EntityManager::class);
        $em->method('getDefs')->willReturn($defs);

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')->willReturnCallback(static fn (mixed $path): mixed => match ($path) {
            ['scopes', 'Contact', 'duplicateCheckFieldList'] => ['emailAddress', 'phoneNumber'],
            default => null,
        });

        $builder = new GeneralDuplicateWhereBuilder($metadata, $defs, $this->createMock(Config::class));
        $builder->setAcl($acl);

        $entity = new CoreEntity('Contact', [
            'attributes' => [
                'emailAddress' => ['type' => Entity::VARCHAR],
                'phoneNumber' => ['type' => Entity::VARCHAR],
            ],
        ], $em);
        $entity->set('emailAddress', 'secret@example.com');
        $entity->set('phoneNumber', '+15551234567');

        $this->assertNull(
            $builder->build($entity),
            'QA [18:22] MEDIUM: General duplicate builder must skip emailAddress/phoneNumber when emailAddresses/phoneNumbers are in getScopeForbiddenLinkList().'
        );
    }

    public function testNotificationRecordServiceAndNoteAccessCheckersEnforceSuperAdminAndCustomAccessCheckersOnMissingTargets(): void
    {
        // Part A: Notification\RecordService::canReadMissingRecord() denies non-super-admin admin for User & custom checker.
        $nonSuperAdmin = $this->createMock(User::class);
        $nonSuperAdmin->method('isAdmin')->willReturn(true);
        $nonSuperAdmin->method('isEffectiveAdmin')->willReturn(true);
        $nonSuperAdmin->method('isSuperAdmin')->willReturn(false);
        $nonSuperAdmin->method('isPortal')->willReturn(false);

        $adminAcl = $this->createMock(Acl::class);
        $adminAcl->method('checkAdmin')->willReturn(true);
        $adminAcl->method('checkScope')->willReturn(true);
        $adminAcl->method('getLevel')->willReturn(Table::LEVEL_ALL);

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')->willReturnCallback(static fn (mixed $path): mixed => match ($path) {
            ['aclDefs', 'Meeting', 'accessCheckerClassName'] => 'Espo\\Modules\\Crm\\Classes\\Acl\\Meeting\\AccessChecker',
            ['aclDefs', 'PortalCustom', 'portalAccessCheckerClassName'] => 'Espo\\Custom\\PortalChecker',
            ['scopes', 'User', 'acl'] => true,
            ['scopes', 'Meeting', 'acl'] => true,
            ['scopes', 'PortalCustom', 'acl'] => true,
            default => null,
        });

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('createUserAcl')->with($nonSuperAdmin)->willReturn($adminAcl);

        $userAclProvider = $this->createMock(UserAclManagerProvider::class);
        $userAclProvider->method('get')->with($nonSuperAdmin)->willReturn($aclManager);

        $notifSvc = new NotificationRecordService(
            $this->createMock(EntityManager::class),
            $adminAcl,
            $metadata,
            $this->createMock(NoteAccessControl::class),
            $this->createMock(SelectBuilderFactory::class),
            $this->createMock(Config::class),
            $this->createMock(PreferencesProvider::class),
        );
        $notifSvc->setUser($nonSuperAdmin);
        $notifSvc->setAclManager($aclManager);

        $this->assertFalse(
            $notifSvc->canReadMissingRecord(User::ENTITY_TYPE, $nonSuperAdmin),
            'QA [18:22] HIGH-4: Non-super-admin admin must NOT bypass User check in Notification\\RecordService::canReadMissingRecord().'
        );
        $this->assertFalse(
            $notifSvc->canReadMissingRecord('Meeting', $nonSuperAdmin),
            'QA [18:22] HIGH-4: Non-super-admin admin must NOT bypass custom accessCheckerClassName in canReadMissingRecord().'
        );
        $this->assertTrue(
            $notifSvc->canReadMissingRecord('PortalCustom', $nonSuperAdmin),
            'QA [18:22] HIGH-4: CRM user should check accessCheckerClassName (not portal-only portalAccessCheckerClassName).'
        );

        // Part B: Classes\Acl\Note\AccessChecker::checkGenericNoteRelatedRead() denies missing target with custom accessCheckerClassName.
        $emptySb = $this->createMock(RDBSelectBuilder::class);
        $emptySb->method('findOne')->willReturn(null);
        $meetingRepo = $this->createMock(RDBRepository::class);
        $meetingRepo->method('clone')->willReturn($emptySb);

        $em = $this->createMock(EntityManager::class);
        $em->method('getEntityById')->with('Meeting', 'm-missing')->willReturn(null);
        $em->method('getRepository')->with('Meeting')->willReturn($meetingRepo);

        $crmAclMgr = $this->createMock(AclManager::class);
        $crmAclMgr->method('tryCheck')->willReturn(true);
        $crmAclMgr->method('getLevel')->willReturn(Table::LEVEL_ALL);

        $regularUser = $this->createMock(User::class);
        $regularUser->method('isAdmin')->willReturn(false);
        $regularUser->method('isEffectiveAdmin')->willReturn(false);
        $regularUser->method('isSuperAdmin')->willReturn(false);
        $regularUser->method('isPortal')->willReturn(false);

        $noteChecker = new NoteAccessChecker(
            $this->createMock(DefaultAccessChecker::class),
            $crmAclMgr,
            $em,
            $this->createMock(Config::class),
        );
        $noteChecker->setMetadata($metadata);

        $meetingNote = $this->createMock(Note::class);
        $meetingNote->method('getRelatedType')->willReturn('Meeting');
        $meetingNote->method('getRelatedId')->willReturn('m-missing');

        $noteMethod = new ReflectionMethod(NoteAccessChecker::class, 'checkGenericNoteRelatedRead');
        $this->assertFalse(
            $noteMethod->invoke($noteChecker, $regularUser, $meetingNote),
            'QA [18:22] HIGH-4: Acl\\Note\\AccessChecker::checkGenericNoteRelatedRead() must fail closed when target has custom accessCheckerClassName.'
        );

        // Part C: Classes\AclPortal\Note\AccessChecker::checkGenericNoteRelatedRead() denies missing target with custom portalAccessCheckerClassName.
        $portalUser = $this->createMock(User::class);
        $portalUser->method('isPortal')->willReturn(true);

        $portalAclMgr = $this->createMock(PortalAclManager::class);
        $portalAclMgr->method('tryCheck')->willReturn(true);
        $portalAclMgr->method('getLevel')->willReturn(Table::LEVEL_ALL);

        $emPortal = $this->createMock(EntityManager::class);
        $emPortal->method('getEntityById')->with('PortalCustom', 'pc-missing')->willReturn(null);
        $emPortal->method('getRepository')->with('PortalCustom')->willReturn($meetingRepo);

        $portalNoteChecker = new PortalNoteAccessChecker(
            $this->createMock(PortalDefaultAccessChecker::class),
            $portalAclMgr,
            $emPortal,
            $this->createMock(Config::class),
        );
        $portalNoteChecker->setMetadata($metadata);

        $portalNote = $this->createMock(Note::class);
        $portalNote->method('getRelatedType')->willReturn('PortalCustom');
        $portalNote->method('getRelatedId')->willReturn('pc-missing');

        $portalNoteMethod = new ReflectionMethod(PortalNoteAccessChecker::class, 'checkGenericNoteRelatedRead');
        $this->assertFalse(
            $portalNoteMethod->invoke($portalNoteChecker, $portalUser, $portalNote),
            'QA [18:22] HIGH-4: AclPortal\\Note\\AccessChecker::checkGenericNoteRelatedRead() must fail closed when target has custom portalAccessCheckerClassName.'
        );
    }

    public function testImportExpandsScientificNotationForDecimalCurrencyAndDecimalFieldsAndHardensDecimalTypeEndAnchor(): void
    {
        $currencyField = $this->createMock(FieldDefs::class);
        $currencyField->method('getType')->willReturn(FieldType::CURRENCY);
        $currencyField->method('getParam')->willReturnCallback(static fn (string $p): mixed => $p === 'decimal' ? true : null);

        $decimalField = $this->createMock(FieldDefs::class);
        $decimalField->method('getType')->willReturn(FieldType::DECIMAL);

        $entityDefs = $this->createMock(EntityDefs::class);
        $entityDefs->method('tryGetField')->willReturnCallback(static fn (string $a): ?FieldDefs => match ($a) {
            'amount' => $currencyField,
            'rate' => $decimalField,
            default => null,
        });

        $defs = $this->createMock(Defs::class);
        $defs->method('getEntity')->with('Invoice')->willReturn($entityDefs);

        $em = $this->createMock(EntityManager::class);
        $em->method('getDefs')->willReturn($defs);

        $import = $this->createImport($em);
        $parseValue = new ReflectionMethod(Import::class, 'parseValue');

        $entity = new CoreEntity('Invoice', [
            'attributes' => [
                'amount' => ['type' => Entity::VARCHAR],
                'rate' => ['type' => Entity::VARCHAR],
            ],
        ], $em);

        $paramsDot = ImportParams::create()->withDecimalMark('.');
        $paramsComma = ImportParams::create()->withDecimalMark(',');

        $import->setParams($paramsDot);
        $expandedCurrency = $parseValue->invoke($import, $entity, 'amount', '1.5e2');
        $this->assertSame(
            '150',
            $expandedCurrency,
            'QA MEDIUM-2: Decimal Currency import must expand scientific notation so CurrencyType::checkValid() accepts it.'
        );

        $import->setParams($paramsComma);
        $expandedCurrencyEu = $parseValue->invoke($import, $entity, 'amount', '1,5e2');
        $this->assertSame('150', $expandedCurrencyEu);

        $expandedDecimal = $parseValue->invoke($import, $entity, 'rate', '1 234,56');
        $this->assertSame(
            '1234.56',
            $expandedDecimal,
            'QA [18:22] MEDIUM: FieldType::DECIMAL import must normalize localized decimal mark and thousand separators.'
        );

        $import->setParams($paramsDot);
        $expandedDecimalSci = $parseValue->invoke($import, $entity, 'rate', '-2.5E-3');
        $this->assertSame('-0.0025', $expandedDecimalSci);

        // Verify CurrencyType::checkValid() and DecimalType::rawCheckValid() accept the expanded strings,
        // and DecimalType::rawCheckValid() rejects trailing newline!
        $currencyValidator = new CurrencyType($this->createMock(Config::class));
        $mockCurrencyEntity = $this->createMock(Entity::class);
        $mockCurrencyEntity->method('has')->with('amount')->willReturn(true);
        $mockCurrencyEntity->method('get')->with('amount')->willReturn($expandedCurrency);
        $mockCurrencyEntity->method('getAttributeType')->with('amount')->willReturn(Entity::VARCHAR);
        $this->assertTrue($currencyValidator->checkValid($mockCurrencyEntity, 'amount'));

        $decimalValidator = new DecimalType();
        $this->assertTrue($decimalValidator->rawCheckValid((object) ['rate' => $expandedDecimal], 'rate'));
        $this->assertTrue($decimalValidator->rawCheckValid((object) ['rate' => $expandedDecimalSci], 'rate'));
        $this->assertFalse(
            $decimalValidator->rawCheckValid((object) ['rate' => "123.45\n"], 'rate'),
            'DecimalType::rawCheckValid() must use \\z (not $) so trailing newline is rejected.'
        );

        // Excessive exponent on decimal Currency must be rejected cleanly with ValidationError.
        $caughtExp = false;
        try {
            $import->setParams($paramsDot);
            $parseValue->invoke($import, $entity, 'amount', '1e200');
        } catch (ValidationError) {
            $caughtExp = true;
        }
        $this->assertTrue($caughtExp, 'Excessive scientific exponent (1e200) on decimal Currency must fail validation.');
    }

    public function testImportIntParsingRejectsScientificTruncationMalformedThousandsNewlinesAndOverflow(): void
    {
        $entityDefs = $this->createMock(EntityDefs::class);
        $entityDefs->method('tryGetField')->willReturn(null);

        $defs = $this->createMock(Defs::class);
        $defs->method('getEntity')->with('Account')->willReturn($entityDefs);

        $em = $this->createMock(EntityManager::class);
        $em->method('getDefs')->willReturn($defs);

        $import = $this->createImport($em);
        $parseValue = new ReflectionMethod(Import::class, 'parseValue');

        $entity = new CoreEntity('Account', [
            'attributes' => [
                'employees' => ['type' => Entity::INT],
            ],
        ], $em);

        $paramsDot = ImportParams::create()->withDecimalMark('.');
        $paramsComma = ImportParams::create()->withDecimalMark(',');

        // Invalid integers that previously silently corrupted data
        $invalidCases = [
            ['scientific notation 1e5 (was intval -> 1)', '1e5', $paramsDot],
            ['malformed thousand mark 1.2 under comma mark (was 12)', '1.2', $paramsComma],
            ['trailing newline', "123\n", $paramsDot],
            ['embedded newline', "1\n234", $paramsDot],
            ['64-bit integer overflow', '99999999999999999999999', $paramsDot],
            ['decimal fractional part', '12.5', $paramsDot],
        ];

        foreach ($invalidCases as [$label, $raw, $params]) {
            $caught = false;
            try {
                $import->setParams($params);
                $parseValue->invoke($import, $entity, 'employees', $raw);
            } catch (ValidationError) {
                $caught = true;
            }
            $this->assertTrue(
                $caught,
                "QA [18:22] MEDIUM: Entity::INT import must reject '{$label}' instead of silently corrupting value."
            );
        }

        // Valid integers
        $import->setParams($paramsDot);
        $this->assertSame(1234, $parseValue->invoke($import, $entity, 'employees', '1,234'));
        $import->setParams($paramsComma);
        $this->assertSame(1234, $parseValue->invoke($import, $entity, 'employees', '1.234'));
        $this->assertSame(1234, $parseValue->invoke($import, $entity, 'employees', "1\u{202F}234"));
        $import->setParams($paramsDot);
        $this->assertSame(-42, $parseValue->invoke($import, $entity, 'employees', '-42'));
        $this->assertSame(0, $parseValue->invoke($import, $entity, 'employees', '0'));
    }

    private function createImport(EntityManager $em): Import
    {
        return new Import(
            $this->createMock(AclManager::class),
            $em,
            $this->createMock(Metadata::class),
            $this->createMock(User::class),
            $this->createMock(FileStorageManager::class),
            $this->createMock(ServiceContainer::class),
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
    }
}
