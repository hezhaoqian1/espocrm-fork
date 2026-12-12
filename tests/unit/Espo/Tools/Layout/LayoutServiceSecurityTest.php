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

namespace tests\unit\Espo\Tools\Layout;

use Espo\Core\Acl;
use Espo\Core\Acl\Table;
use Espo\Core\DataManager;
use Espo\Core\Exceptions\NotFound;
use Espo\Core\Field\Link;
use Espo\Core\ORM\EntityManager;
use Espo\Core\Utils\Metadata;
use Espo\Entities\LayoutRecord;
use Espo\Entities\LayoutSet;
use Espo\Entities\Portal;
use Espo\Entities\User;
use Espo\ORM\Defs\Params\RelationParam;
use Espo\ORM\Repository\RDBRepository;
use Espo\ORM\Repository\RDBSelectBuilder;
use Espo\Tools\Layout\LayoutProvider;
use Espo\Tools\Layout\Service;
use Espo\Tools\LayoutManager\LayoutManager;
use PHPUnit\Framework\TestCase;
use stdClass;

class LayoutServiceSecurityTest extends TestCase
{
    /**
     * @param array<string, string> $linkEntityMap map of linkName => foreignEntityType for Account
     * @param array<string, bool> $aclScopeAccess map of entityType => allowed
     * @param array<string, ?string> $providerLayouts map of layoutName => raw json string or null
     * @param array<string, ?string> $setRecords map of fullName (e.g. 'Account.relationships') => raw data string or null
     * @param list<string> $forbiddenLinks links denied by Acl::checkLink($scope, $link, Table::ACTION_READ)
     */
    private function createService(
        bool $isPortal = false,
        bool $isAdmin = false,
        ?string $layoutSetId = null,
        array $linkEntityMap = [],
        array $aclScopeAccess = [],
        array $providerLayouts = [],
        array $setRecords = [],
        array $forbiddenLinks = [],
    ): Service {
        $user = $this->createMock(User::class);
        $user->method('isPortal')->willReturn($isPortal);
        $user->method('isEffectiveAdmin')->willReturn($isAdmin);

        if ($isPortal) {
            $user->method('getPortalId')->willReturn($layoutSetId !== null ? 'portal-1' : null);
        } else {
            $user->method('getLayoutSet')->willReturn(
                $layoutSetId !== null ? Link::create($layoutSetId) : null
            );
            $user->method('getDefaultTeam')->willReturn(null);
        }

        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')->willReturn(true);
        $acl->method('tryCheck')->willReturnCallback(
            static fn (mixed $subject, ?string $action = null): bool =>
                is_string($subject) &&
                ($aclScopeAccess[$subject] ?? false) &&
                ($action === null || $action === Table::ACTION_READ)
        );
        $acl->method('checkLink')->willReturnCallback(
            static fn (string $scope, string $link, string $action = Table::ACTION_READ): bool =>
                $action === Table::ACTION_READ && !in_array($link, $forbiddenLinks, true)
        );

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')->willReturnCallback(
            static function (array|string $key) use ($linkEntityMap): mixed {
                if (
                    is_array($key) &&
                    count($key) === 5 &&
                    $key[0] === 'entityDefs' &&
                    $key[1] === 'Account' &&
                    $key[2] === 'links' &&
                    $key[4] === RelationParam::ENTITY
                ) {
                    $linkName = $key[3];

                    return is_string($linkName) ? ($linkEntityMap[$linkName] ?? null) : null;
                }

                return null;
            }
        );

        $layoutProvider = $this->createMock(LayoutProvider::class);
        $layoutProvider->method('get')->willReturnCallback(
            static fn (string $scope, string $name): ?string => $providerLayouts[$name] ?? null
        );

        $layoutSet = $this->createMock(LayoutSet::class);
        $layoutSet->method('getLayoutList')->willReturn(array_keys($setRecords));

        $layoutSetRepo = $this->createMock(RDBRepository::class);
        $layoutSetRepo->method('getById')->willReturnCallback(
            static fn (string $id): ?LayoutSet => $layoutSetId !== null && $id === $layoutSetId ? $layoutSet : null
        );

        $layoutRecordRepo = $this->createMock(RDBRepository::class);
        $layoutRecordRepo->method('where')->willReturnCallback(
            function (array $clause) use ($setRecords): RDBSelectBuilder {
                $fullName = $clause['name'] ?? null;
                $rawData = is_string($fullName) ? ($setRecords[$fullName] ?? null) : null;

                $record = null;

                if ($rawData !== null) {
                    $record = $this->createMock(LayoutRecord::class);
                    $record->method('getData')->willReturn($rawData);
                }

                $builder = $this->createMock(RDBSelectBuilder::class);
                $builder->method('findOne')->willReturn($record);

                return $builder;
            }
        );

        $portalRepo = $this->createMock(RDBRepository::class);
        $portalRepo->method('select')->willReturnCallback(
            function () use ($layoutSetId): RDBSelectBuilder {
                $portal = $this->createMock(Portal::class);
                $portal->method('getLayoutSet')->willReturn(
                    $layoutSetId !== null ? Link::create($layoutSetId) : null
                );

                $builder = $this->createMock(RDBSelectBuilder::class);
                $builder->method('where')->willReturnSelf();
                $builder->method('findOne')->willReturn($portal);

                return $builder;
            }
        );

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getRDBRepositoryByClass')->willReturnCallback(
            static fn (string $className): RDBRepository => match ($className) {
                LayoutSet::class => $layoutSetRepo,
                LayoutRecord::class => $layoutRecordRepo,
                Portal::class => $portalRepo,
                default => throw new \RuntimeException("Unexpected repository class: {$className}"),
            }
        );

        return new Service(
            $acl,
            $layoutProvider,
            $this->createMock(LayoutManager::class),
            $entityManager,
            $metadata,
            $this->createMock(DataManager::class),
            $user,
        );
    }

    public function testGetForFrontendDecodesLayoutSetRelationshipsAndFiltersUnauthorizedLinks(): void
    {
        $service = $this->createService(
            isPortal: false,
            isAdmin: false,
            layoutSetId: 'set-1',
            linkEntityMap: [
                'secretCases' => 'SecretCase',
                'cases' => 'Case',
                'opportunities' => 'Opportunity',
                'contacts' => 'Contact',
            ],
            aclScopeAccess: [
                'SecretCase' => false,
                'Case' => true,
                'Opportunity' => false,
                'Contact' => true,
            ],
            setRecords: [
                'Account.relationships' => '["secretCases", "cases", {"name": "opportunities", "label": "Opps"}, {"name": "contacts", "style": "primary"}]',
            ],
        );

        $result = $service->getForFrontend('Account', 'relationships');

        $this->assertIsArray($result);
        $this->assertSame([0, 1], array_keys($result));
        $this->assertSame('cases', $result[0]);
        $this->assertInstanceOf(stdClass::class, $result[1]);
        $this->assertSame('contacts', $result[1]->name);
        $this->assertSame('primary', $result[1]->style);
    }

    public function testGetForFrontendFiltersRelationshipsPortalForPortalUserWithoutLayoutSet(): void
    {
        $service = $this->createService(
            isPortal: true,
            isAdmin: false,
            layoutSetId: null,
            linkEntityMap: [
                'cases' => 'Case',
                'opportunities' => 'Opportunity',
                'documents' => 'Document',
            ],
            aclScopeAccess: [
                'Case' => true,
                'Opportunity' => false,
                'Document' => false,
            ],
            providerLayouts: [
                'relationshipsPortal' => '["opportunities", "cases", {"name": "documents"}]',
            ],
        );

        $result = $service->getForFrontend('Account', 'relationshipsPortal');

        $this->assertSame(['cases'], $result);
    }

    public function testGetForFrontendFiltersRelationshipsPortalForPortalUserWithLayoutSet(): void
    {
        $service = $this->createService(
            isPortal: true,
            isAdmin: false,
            layoutSetId: 'portal-set-1',
            linkEntityMap: [
                'cases' => 'Case',
                'opportunities' => 'Opportunity',
                'documents' => 'Document',
            ],
            aclScopeAccess: [
                'Case' => true,
                'Opportunity' => false,
                'Document' => true,
            ],
            setRecords: [
                'Account.relationships' => '["opportunities", "cases", {"name": "documents", "label": "Docs"}]',
            ],
        );

        $result = $service->getForFrontend('Account', 'relationshipsPortal');

        $this->assertIsArray($result);
        $this->assertCount(2, $result);
        $this->assertSame('cases', $result[0]);
        $this->assertInstanceOf(stdClass::class, $result[1]);
        $this->assertSame('documents', $result[1]->name);
    }

    public function testGetForFrontendBottomPanelsDetailFalseDefaultFallsBackWithAclFiltering(): void
    {
        $service = $this->createService(
            isPortal: false,
            isAdmin: false,
            layoutSetId: null,
            linkEntityMap: [
                'cases' => 'Case',
                'opportunities' => 'Opportunity',
                'contacts' => 'Contact',
            ],
            aclScopeAccess: [
                'Case' => true,
                'Opportunity' => false,
                'Contact' => true,
            ],
            providerLayouts: [
                'bottomPanelsDetail' => 'false',
                'relationships' => '["cases", {"name": "opportunities", "style": "danger"}, "contacts"]',
            ],
        );

        $result = $service->getForFrontend('Account', 'bottomPanelsDetail');

        $this->assertInstanceOf(stdClass::class, $result);
        $this->assertObjectHasProperty('cases', $result);
        $this->assertObjectHasProperty('contacts', $result);
        $this->assertObjectNotHasProperty('opportunities', $result);
    }

    public function testGetForFrontendBottomPanelsDetailFalseInLayoutSetFallsBackWithLayoutSetAndAcl(): void
    {
        $service = $this->createService(
            isPortal: false,
            isAdmin: false,
            layoutSetId: 'set-1',
            linkEntityMap: [
                'cases' => 'Case',
                'secretNotes' => 'SecretNote',
                'globalOnly' => 'GlobalOnly',
            ],
            aclScopeAccess: [
                'Case' => true,
                'SecretNote' => false,
                'GlobalOnly' => true,
            ],
            providerLayouts: [
                'bottomPanelsDetail' => '{"globalPanel": {"index": 1}}',
                'relationships' => '["globalOnly"]',
            ],
            setRecords: [
                'Account.bottomPanelsDetail' => 'false',
                'Account.relationships' => '["cases", {"name": "secretNotes"}]',
            ],
        );

        $result = $service->getForFrontend('Account', 'bottomPanelsDetail');

        $this->assertInstanceOf(stdClass::class, $result);
        $this->assertObjectHasProperty('cases', $result);
        $this->assertObjectNotHasProperty('secretNotes', $result);
        $this->assertObjectNotHasProperty('globalPanel', $result);
        $this->assertObjectNotHasProperty('globalOnly', $result);
    }

    public function testGetForFrontendBottomPanelsDetailFalseInPortalLayoutSetFallsBackWithAcl(): void
    {
        $service = $this->createService(
            isPortal: true,
            isAdmin: false,
            layoutSetId: 'portal-set-1',
            linkEntityMap: [
                'cases' => 'Case',
                'opportunities' => 'Opportunity',
            ],
            aclScopeAccess: [
                'Case' => true,
                'Opportunity' => false,
            ],
            providerLayouts: [
                'relationships' => '["cases", "opportunities"]',
            ],
            setRecords: [
                'Account.bottomPanelsDetail' => 'false',
            ],
        );

        $result = $service->getForFrontend('Account', 'bottomPanelsDetail');

        $this->assertInstanceOf(stdClass::class, $result);
        $this->assertObjectHasProperty('cases', $result);
        $this->assertObjectNotHasProperty('opportunities', $result);
    }

    public function testGetForFrontendMalformedJsonInLayoutRecordFallsBackSafelyWithoutUncaughtJsonException(): void
    {
        $serviceWithFallback = $this->createService(
            isPortal: false,
            isAdmin: false,
            layoutSetId: 'set-1',
            linkEntityMap: [
                'cases' => 'Case',
                'opportunities' => 'Opportunity',
            ],
            aclScopeAccess: [
                'Case' => true,
                'Opportunity' => false,
            ],
            providerLayouts: [
                'relationships' => '["cases", "opportunities"]',
            ],
            setRecords: [
                'Account.relationships' => '{invalid-json',
            ],
        );

        $this->assertSame(['cases'], $serviceWithFallback->getForFrontend('Account', 'relationships'));

        $serviceWithoutFallback = $this->createService(
            isPortal: false,
            isAdmin: false,
            layoutSetId: 'set-1',
            providerLayouts: [],
            setRecords: [
                'Account.detail' => '{invalid-json',
            ],
        );

        $this->expectException(NotFound::class);
        $serviceWithoutFallback->getForFrontend('Account', 'detail');
    }

    public function testGetForFrontendAdminIsNotFilteredForRelationshipsOrBottomPanelsDetailFallback(): void
    {
        $service = $this->createService(
            isPortal: false,
            isAdmin: true,
            layoutSetId: 'set-1',
            linkEntityMap: [
                'cases' => 'Case',
                'opportunities' => 'Opportunity',
            ],
            aclScopeAccess: [
                'Case' => false,
                'Opportunity' => false,
            ],
            setRecords: [
                'Account.relationships' => '["cases", "opportunities"]',
                'Account.bottomPanelsDetail' => 'false',
            ],
        );

        $relationships = $service->getForFrontend('Account', 'relationships');
        $this->assertSame(['cases', 'opportunities'], $relationships);

        $bottomPanels = $service->getForFrontend('Account', 'bottomPanelsDetail');
        $this->assertInstanceOf(stdClass::class, $bottomPanels);
        $this->assertObjectHasProperty('cases', $bottomPanels);
        $this->assertObjectHasProperty('opportunities', $bottomPanels);
    }

    public function testGetForFrontendFiltersObjectShapedBottomPanelsDetailAndSmallAndPortalVariants(): void
    {
        $objectLayout = (string) json_encode([
            '_tabBreak_0' => ['index' => 0, 'tabBreak' => true, 'tabLabel' => '$Stream'],
            'stream' => ['sticked' => false, 'index' => 1],
            'contacts' => ['index' => 2],
            'opportunities' => ['index' => 3],
            'documents' => ['index' => 4],
            'cases' => ['index' => 5],
            'customOppPanel' => ['index' => 6, 'link' => 'opportunities'],
        ]);

        $service = $this->createService(
            isPortal: false,
            isAdmin: false,
            layoutSetId: null,
            linkEntityMap: [
                'contacts' => 'Contact',
                'opportunities' => 'Opportunity',
                'documents' => 'Document',
                'cases' => 'Case',
            ],
            aclScopeAccess: [
                'Contact' => true,
                'Opportunity' => false,
                'Document' => true,
                'Case' => true,
            ],
            forbiddenLinks: ['documents'],
            providerLayouts: [
                'bottomPanelsDetail' => $objectLayout,
                'bottomPanelsDetailSmall' => $objectLayout,
                'bottomPanelsDetailPortal' => 'false',
                'relationshipsPortal' => '["contacts", "opportunities", "documents", "cases"]',
                'relationships' => '["contacts", "opportunities", "documents", "cases"]',
            ],
        );

        foreach (['bottomPanelsDetail', 'bottomPanelsDetailSmall'] as $layoutName) {
            $result = $service->getForFrontend('Account', $layoutName);

            $this->assertInstanceOf(stdClass::class, $result);
            $this->assertObjectHasProperty('_tabBreak_0', $result);
            $this->assertObjectHasProperty('stream', $result);
            $this->assertObjectHasProperty('contacts', $result);
            $this->assertObjectHasProperty('cases', $result);
            $this->assertObjectNotHasProperty('opportunities', $result);
            $this->assertObjectNotHasProperty('documents', $result);
            $this->assertObjectNotHasProperty('customOppPanel', $result);
        }

        // Link-level denial must also filter standard relationships layout.
        $relationships = $service->getForFrontend('Account', 'relationships');
        $this->assertSame(['contacts', 'cases'], $relationships);

        // Non-portal user requesting bottomPanelsDetailPortal='false' must also fall back with ACL filtering.
        $portalFallback = $service->getForFrontend('Account', 'bottomPanelsDetailPortal');
        $this->assertInstanceOf(stdClass::class, $portalFallback);
        $this->assertObjectHasProperty('contacts', $portalFallback);
        $this->assertObjectHasProperty('cases', $portalFallback);
        $this->assertObjectNotHasProperty('opportunities', $portalFallback);
        $this->assertObjectNotHasProperty('documents', $portalFallback);

        // Portal user reading object-shaped bottomPanelsDetailPortal is also filtered.
        $portalService = $this->createService(
            isPortal: true,
            isAdmin: false,
            layoutSetId: null,
            linkEntityMap: [
                'contacts' => 'Contact',
                'opportunities' => 'Opportunity',
                'cases' => 'Case',
            ],
            aclScopeAccess: [
                'Contact' => false,
                'Opportunity' => false,
                'Case' => true,
            ],
            providerLayouts: [
                'bottomPanelsDetailPortal' => $objectLayout,
            ],
        );

        $portalResult = $portalService->getForFrontend('Account', 'bottomPanelsDetailPortal');
        $this->assertInstanceOf(stdClass::class, $portalResult);
        $this->assertObjectHasProperty('stream', $portalResult);
        $this->assertObjectHasProperty('cases', $portalResult);
        $this->assertObjectNotHasProperty('contacts', $portalResult);
        $this->assertObjectNotHasProperty('opportunities', $portalResult);
    }

    public function testBelongsToParentForbiddenLinkIsFilteredWithoutForeignEntityType(): void
    {
        $service = $this->createService(
            isPortal: false,
            isAdmin: false,
            layoutSetId: null,
            linkEntityMap: [
                'cases' => 'Case',
                // 'parent' intentionally omitted to simulate belongsToParent (no foreign entity in metadata).
            ],
            aclScopeAccess: [
                'Case' => true,
            ],
            forbiddenLinks: ['parent'],
            providerLayouts: [
                'relationships' => '["parent", "cases"]',
                'bottomPanelsDetail' => '{"parent": {"index": 1}, "cases": {"index": 2}}',
            ],
        );

        $relationships = $service->getForFrontend('Account', 'relationships');
        $this->assertSame(['cases'], $relationships);

        $bottomPanels = $service->getForFrontend('Account', 'bottomPanelsDetail');
        $this->assertInstanceOf(stdClass::class, $bottomPanels);
        $this->assertObjectHasProperty('cases', $bottomPanels);
        $this->assertObjectNotHasProperty('parent', $bottomPanels);
    }

    public function testFilterRelationshipsPrefersObjectLinkOverName(): void
    {
        $service = $this->createService(
            isPortal: false,
            isAdmin: false,
            layoutSetId: null,
            linkEntityMap: [
                'contacts' => 'Contact',
                'opportunities' => 'Opportunity',
                'documents' => 'Document',
                'cases' => 'Case',
            ],
            aclScopeAccess: [
                'Contact' => true,
                'Opportunity' => false,
                'Document' => true,
                'Case' => true,
            ],
            forbiddenLinks: ['documents'],
            providerLayouts: [
                'relationships' => (string) json_encode([
                    ['name' => 'contacts', 'link' => 'opportunities'],
                    ['name' => 'customDocPanel', 'link' => 'documents'],
                    ['name' => 'opportunities', 'link' => ''],
                    ['name' => 'customCasesPanel', 'link' => 'cases'],
                ]),
            ],
        );

        $result = $service->getForFrontend('Account', 'relationships');

        $this->assertIsArray($result);
        $this->assertCount(1, $result);
        $this->assertInstanceOf(stdClass::class, $result[0]);
        $this->assertSame('customCasesPanel', $result[0]->name);
        $this->assertSame('cases', $result[0]->link);
    }

    public function testBottomPanelsDetailVariantsFilterArrayShapedLayouts(): void
    {
        $arrayLayout = (string) json_encode([
            'contacts',
            'opportunities',
            ['name' => 'customOppPanel', 'link' => 'opportunities'],
            ['name' => 'documents'],
            ['name' => 'cases'],
        ]);

        $service = $this->createService(
            isPortal: false,
            isAdmin: false,
            layoutSetId: null,
            linkEntityMap: [
                'contacts' => 'Contact',
                'opportunities' => 'Opportunity',
                'documents' => 'Document',
                'cases' => 'Case',
            ],
            aclScopeAccess: [
                'Contact' => true,
                'Opportunity' => false,
                'Document' => true,
                'Case' => true,
            ],
            forbiddenLinks: ['documents'],
            providerLayouts: [
                'bottomPanelsDetail' => $arrayLayout,
                'bottomPanelsDetailSmall' => $arrayLayout,
                'bottomPanelsDetailPortal' => $arrayLayout,
                'bottomPanelsDetailSmallPortal' => $arrayLayout,
            ],
        );

        foreach (
            [
                'bottomPanelsDetail',
                'bottomPanelsDetailSmall',
                'bottomPanelsDetailPortal',
                'bottomPanelsDetailSmallPortal',
            ] as $layoutName
        ) {
            $result = $service->getForFrontend('Account', $layoutName);

            $this->assertIsArray($result);
            $this->assertCount(2, $result);
            $this->assertSame('contacts', $result[0]);
            $this->assertInstanceOf(stdClass::class, $result[1]);
            $this->assertSame('cases', $result[1]->name);
        }
    }

    public function testBottomPanelsDetailPortalFalseFallsBackToRelationshipsWhenRelationshipsPortalIsFalse(): void
    {
        $service = $this->createService(
            isPortal: true,
            isAdmin: false,
            layoutSetId: null,
            linkEntityMap: [
                'contacts' => 'Contact',
                'opportunities' => 'Opportunity',
                'cases' => 'Case',
            ],
            aclScopeAccess: [
                'Contact' => true,
                'Opportunity' => false,
                'Case' => true,
            ],
            providerLayouts: [
                'bottomPanelsDetailPortal' => 'false',
                'relationshipsPortal' => 'false',
                'relationships' => '["contacts", "opportunities", "cases"]',
            ],
        );

        $result = $service->getForFrontend('Account', 'bottomPanelsDetailPortal');

        $this->assertInstanceOf(stdClass::class, $result);
        $this->assertObjectHasProperty('contacts', $result);
        $this->assertObjectHasProperty('cases', $result);
        $this->assertObjectNotHasProperty('opportunities', $result);
    }
}
