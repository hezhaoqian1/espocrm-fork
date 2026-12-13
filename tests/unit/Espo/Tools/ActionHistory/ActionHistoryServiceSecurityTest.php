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

namespace tests\unit\Espo\Tools\ActionHistory;

use Espo\Core\Acl;
use Espo\Core\Acl\Table;
use Espo\Core\FieldProcessing\LinkMultiple\ListLoader as LinkMultipleListLoader;
use Espo\Core\FieldProcessing\LinkParent\Loader as LinkParentLoader;
use Espo\Core\FieldProcessing\LinkParent\TargetLoader;
use Espo\Core\FieldProcessing\ListLoadProcessor;
use Espo\Core\Name\Field;
use Espo\Core\ORM\EntityManager;
use Espo\Core\Record\Collection as RecordCollection;
use Espo\Core\Utils\Config;
use Espo\Core\Utils\Metadata;
use Espo\Entities\ActionHistoryRecord;
use Espo\Entities\Email;
use Espo\Entities\User;
use Espo\ORM\CollectionFactory;
use Espo\ORM\Defs;
use Espo\ORM\Defs\EntityDefs;
use Espo\ORM\Defs\FieldDefs;
use Espo\ORM\Entity;
use Espo\ORM\EntityCollection;
use Espo\ORM\Name\Attribute;
use Espo\ORM\Repository\RDBRepository;
use Espo\ORM\Repository\RDBSelectBuilder;
use Espo\Tools\ActionHistory\Service;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class ActionHistoryServiceSecurityTest extends TestCase
{
    /**
     * @return ActionHistoryRecord&MockObject
     */
    private function createHistoryRow(string $targetType, string $targetId): ActionHistoryRecord
    {
        $store = [
            'targetType' => $targetType,
            'targetId' => $targetId,
        ];

        $row = $this->createMock(ActionHistoryRecord::class);
        $row->method('get')->willReturnCallback(
            static function (string $attr) use (&$store): mixed {
                return $store[$attr] ?? null;
            }
        );
        $row->method('has')->willReturnCallback(
            static function (string $attr) use (&$store): bool {
                return array_key_exists($attr, $store);
            }
        );
        $row->method('set')->willReturnCallback(
            static function (string|array $p1, mixed $p2 = null) use (&$store, $row): ActionHistoryRecord {
                if (is_array($p1)) {
                    foreach ($p1 as $k => $v) {
                        $store[(string) $k] = $v;
                    }
                } else {
                    $store[$p1] = $p2;
                }

                return $row;
            }
        );
        $row->method('clear')->willReturnCallback(
            static function (string $attr) use (&$store): void {
                unset($store[$attr]);
            }
        );

        return $row;
    }

    /**
     * @return Entity&MockObject
     */
    private function createTargetEntity(string $entityType, string $id, ?string $name): Entity
    {
        $entity = $this->createMock(Entity::class);
        $entity->method('getEntityType')->willReturn($entityType);
        $entity->method('getId')->willReturn($id);
        $entity->method('get')->willReturnCallback(
            static fn (string $attr): mixed => $attr === Field::NAME ? $name : null
        );

        return $entity;
    }

    /**
     * @param array<string, array<string, mixed>> $scopes
     * @param list<ActionHistoryRecord> $historyRows
     * @param array<string, list<Entity>> $targetsByType
     * @return array{em: EntityManager&MockObject, state: \stdClass}
     */
    private function createEntityManagerHarness(
        array $scopes,
        array $historyRows,
        array $targetsByType,
        ?Defs $defs = null,
    ): array {
        $state = new \stdClass();
        $state->capturedHistoryWheres = [];
        $state->capturedHistoryOrders = [];
        $state->capturedHistoryLimits = [];
        $state->targetFindCalls = [];
        $state->targetChunkSizes = [];

        /** @var RDBRepository<ActionHistoryRecord>&MockObject $historyRepo */
        $historyRepo = $this->createMock(RDBRepository::class);
        $historyRepo->method('where')->willReturnCallback(
            function (array $where) use ($historyRows, $state): RDBSelectBuilder {
                $state->capturedHistoryWheres[] = $where;
                $orders = [];
                $limitOffset = 0;
                $limitSize = count($historyRows);

                /** @var RDBSelectBuilder<ActionHistoryRecord>&MockObject $builder */
                $builder = $this->createMock(RDBSelectBuilder::class);
                $builder->method('order')->willReturnCallback(
                    static function (mixed $expr, mixed $dir = null) use (&$orders, $builder): RDBSelectBuilder {
                        $orders[] = [$expr, $dir];

                        return $builder;
                    }
                );
                $builder->method('select')->willReturnSelf();
                $builder->method('group')->willReturnSelf();
                $builder->method('limit')->willReturnCallback(
                    static function (?int $offset, ?int $maxSize) use (&$limitOffset, &$limitSize, $builder): RDBSelectBuilder {
                        $limitOffset = $offset ?? 0;
                        $limitSize = $maxSize ?? 0;

                        return $builder;
                    }
                );
                $builder->method('find')->willReturnCallback(
                    static function () use ($historyRows, &$orders, &$limitOffset, &$limitSize, $state): EntityCollection {
                        $state->capturedHistoryOrders[] = $orders;
                        $state->capturedHistoryLimits[] = [$limitOffset, $limitSize];
                        $slice = array_slice($historyRows, $limitOffset, $limitSize);

                        return new EntityCollection($slice, ActionHistoryRecord::ENTITY_TYPE);
                    }
                );

                return $builder;
            }
        );

        $targetRepos = [];

        foreach (array_keys($scopes) as $scope) {
            /** @var RDBRepository<Entity>&MockObject $repo */
            $repo = $this->createMock(RDBRepository::class);
            $repo->method('where')->willReturnCallback(
                function (array $where) use ($scope, $targetsByType, $state): RDBSelectBuilder {
                    $ids = $where[Attribute::ID] ?? [];
                    $idList = is_array($ids) ? array_map('strval', $ids) : [];

                    /** @var RDBSelectBuilder<Entity>&MockObject $builder */
                    $builder = $this->createMock(RDBSelectBuilder::class);
                    $builder->method('find')->willReturnCallback(
                        static function () use ($scope, $targetsByType, $idList, $state): EntityCollection {
                            $state->targetFindCalls[$scope] = ($state->targetFindCalls[$scope] ?? 0) + 1;
                            $state->targetChunkSizes[$scope][] = count($idList);
                            $idLookup = array_fill_keys(
                                array_map(static fn (string $id): string => 'k:' . $id, $idList),
                                true
                            );
                            $matched = [];

                            foreach ($targetsByType[$scope] ?? [] as $entity) {
                                if (isset($idLookup['k:' . $entity->getId()])) {
                                    $matched[] = $entity;
                                }
                            }

                            return new EntityCollection($matched, $scope);
                        }
                    );

                    return $builder;
                }
            );
            $targetRepos[$scope] = $repo;
        }

        $collectionFactory = $this->createMock(CollectionFactory::class);
        $collectionFactory->method('create')->willReturnCallback(
            static fn (string $entityType): EntityCollection => new EntityCollection([], $entityType)
        );

        if ($defs === null) {
            $defs = $this->createMock(Defs::class);
            $defs->method('hasEntity')->willReturn(false);
        }

        $em = $this->createMock(EntityManager::class);
        $em->method('getRDBRepositoryByClass')
            ->with(ActionHistoryRecord::class)
            ->willReturn($historyRepo);
        $em->method('hasRepository')->willReturnCallback(
            static fn (string $scope): bool => isset($targetRepos[$scope])
        );
        $em->method('getRepository')->willReturnCallback(
            static fn (string $scope): RDBRepository => $targetRepos[$scope]
        );
        $em->method('getRDBRepository')->willReturnCallback(
            static fn (string $scope): RDBRepository => $targetRepos[$scope]
        );
        $em->method('getCollectionFactory')->willReturn($collectionFactory);
        $em->method('getDefs')->willReturn($defs);

        return ['em' => $em, 'state' => $state];
    }

    /**
     * @param array<string, array<string, mixed>> $scopes
     * @param array<string, array<string, mixed>> $entityDefs
     * @param array<string, array<string, mixed>> $recordDefs
     * @param list<string> $appListLoaders
     * @return Metadata&MockObject
     */
    private function createMetadataMock(
        array $scopes,
        array $entityDefs = [],
        array $recordDefs = [
            ActionHistoryRecord::ENTITY_TYPE => [
                'listLoaderClassNameList' => [TargetLoader::class],
            ],
        ],
        array $appListLoaders = [
            LinkParentLoader::class,
            LinkMultipleListLoader::class,
        ],
    ): Metadata {
        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')->willReturnCallback(
            static function (mixed $key, mixed $default = null) use ($scopes, $entityDefs, $recordDefs, $appListLoaders): mixed {
                if ($key === 'scopes') {
                    return $scopes;
                }

                if ($key === ['app', 'fieldProcessing', 'listLoaderClassNameList']) {
                    return $appListLoaders;
                }

                if (is_array($key) && in_array($key[0] ?? null, ['entityDefs', 'recordDefs'], true)) {
                    $cur = $key[0] === 'entityDefs' ? $entityDefs : $recordDefs;

                    for ($i = 1; $i < count($key); $i++) {
                        $seg = $key[$i];

                        if (!is_array($cur) || !array_key_exists($seg, $cur)) {
                            return $default;
                        }

                        $cur = $cur[$seg];
                    }

                    return $cur;
                }

                return $default;
            }
        );

        return $metadata;
    }

    public function testExcludesRevokedScopeAndRevokedOrDeletedRecordsAndHandlesNumericIdsAndBounds(): void
    {
        $scopes = [
            'Account' => ['object' => true],
            'Opportunity' => ['object' => true],
        ];

        $revokedAccount = $this->createTargetEntity('Account', 'acc-revoked', 'Renamed Confidential Merger');
        // Include both pure numeric string '123' (which PHP coerces to int array key if unprefixed) and '0123'.
        $allowedNumeric1 = $this->createTargetEntity('Account', '123', 'Allowed Pure Numeric Account');
        $allowedNumeric2 = $this->createTargetEntity('Account', '0123', 'Allowed Leading-Zero Numeric Account');

        $historyRows = [
            $this->createHistoryRow('Account', 'acc-revoked'),
            $this->createHistoryRow('Account', 'acc-deleted'),
            $this->createHistoryRow('Account', '123'),
            $this->createHistoryRow('Account', '0123'),
        ];

        ['em' => $em, 'state' => $state] = $this->createEntityManagerHarness(
            $scopes,
            $historyRows,
            [
                'Account' => [$revokedAccount, $allowedNumeric1, $allowedNumeric2],
                'Opportunity' => [],
            ]
        );

        $metadata = $this->createMetadataMock($scopes);

        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('u-1');

        $acl = $this->createMock(Acl::class);
        $acl->method('tryCheck')->willReturnCallback(
            static function (mixed $subject, ?string $action = null) use ($revokedAccount): bool {
                if ($subject === 'Account') {
                    return $action === Table::ACTION_READ;
                }

                if ($subject === 'Opportunity') {
                    return false;
                }

                if ($subject instanceof Entity) {
                    return $action === Table::ACTION_READ && $subject !== $revokedAccount;
                }

                return false;
            }
        );
        $acl->method('checkField')->willReturn(true);
        $acl->method('getScopeForbiddenFieldList')->willReturn([]);
        $acl->method('getScopeForbiddenAttributeList')->willReturn([]);
        $acl->method('getScopeForbiddenLinkList')->willReturn([]);

        $listLoadProcessor = $this->createMock(ListLoadProcessor::class);
        $listLoadProcessor->expects($this->never())->method('process');

        $service = new Service($metadata, $em, $user, $listLoadProcessor, $acl);
        $result = $service->getLastViewed(1, 0);

        // Opportunity scope without READ access must be excluded from SQL query.
        $this->assertNotEmpty($state->capturedHistoryWheres);
        $this->assertSame(['Account'], array_values((array) $state->capturedHistoryWheres[0]['targetType']));

        // Must apply deterministic secondary ordering by MAX:number DESC alongside MAX:createdAt DESC.
        $this->assertSame(
            [
                ['MAX:' . Field::CREATED_AT, 'DESC'],
                ['MAX:number', 'DESC'],
            ],
            $state->capturedHistoryOrders[0] ?? []
        );

        // Only 1 batched query on Account repository (no N+1 per row).
        $this->assertSame(1, $state->targetFindCalls['Account'] ?? 0);

        // Pagination backfills past revoked + deleted rows, returning '123' with HAS_MORE (for '0123').
        $this->assertSame(RecordCollection::TOTAL_HAS_MORE, $result->getTotal());
        $items = [...$result->getCollection()];
        $this->assertCount(1, $items);
        $this->assertSame('123', $items[0]->get('targetId'));
        $this->assertSame('Allowed Pure Numeric Account', $items[0]->get('targetName'));
        $this->assertNotSame('', (string) $items[0]->get('id'));

        // Page 2 (offset=1, maxSize=1) returns '0123' with HAS_NO_MORE (proving '123' and '0123' do not collide).
        $page2 = $service->getLastViewed(1, 1);
        $this->assertSame(RecordCollection::TOTAL_HAS_NO_MORE, $page2->getTotal());
        $page2Items = [...$page2->getCollection()];
        $this->assertCount(1, $page2Items);
        $this->assertSame('0123', $page2Items[0]->get('targetId'));
        $this->assertSame('Allowed Leading-Zero Numeric Account', $page2Items[0]->get('targetName'));

        // Edge cases: null/negative/zero bounds clamp safely to 0 without invoking listLoadProcessor.
        foreach ([[0, 0], [null, null], [-5, -10]] as [$max, $off]) {
            $boundPage = $service->getLastViewed($max, $off);
            $this->assertSame(RecordCollection::TOTAL_HAS_MORE, $boundPage->getTotal());
            $this->assertCount(0, [...$boundPage->getCollection()]);
        }
    }

    public function testMultiBatchPaginationBackfillAndTargetChunkingBeyond500(): void
    {
        $scopes = [
            'Account' => ['object' => true],
        ];

        // Part 1: 55 revoked rows followed by 2 allowed rows -> forces 2 DB batches (limit 0,50 then 50,50).
        $historyRows = [];
        $targets = [];

        for ($i = 1; $i <= 55; $i++) {
            $id = 'rev-' . $i;
            $historyRows[] = $this->createHistoryRow('Account', $id);
            $targets[] = $this->createTargetEntity('Account', $id, 'Revoked ' . $i);
        }

        $allowed1 = $this->createTargetEntity('Account', 'ok-1', 'Allowed 1');
        $allowed2 = $this->createTargetEntity('Account', 'ok-2', 'Allowed 2');
        $historyRows[] = $this->createHistoryRow('Account', 'ok-1');
        $historyRows[] = $this->createHistoryRow('Account', 'ok-2');
        $targets[] = $allowed1;
        $targets[] = $allowed2;

        ['em' => $em, 'state' => $state] = $this->createEntityManagerHarness(
            $scopes,
            $historyRows,
            ['Account' => $targets]
        );

        $metadata = $this->createMetadataMock($scopes);
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('u-1');

        $acl = $this->createMock(Acl::class);
        $acl->method('tryCheck')->willReturnCallback(
            static function (mixed $subject, ?string $action = null): bool {
                if ($subject === 'Account') {
                    return $action === Table::ACTION_READ;
                }

                if ($subject instanceof Entity) {
                    return $action === Table::ACTION_READ && str_starts_with($subject->getId(), 'ok-');
                }

                return false;
            }
        );
        $acl->method('checkField')->willReturn(true);
        $acl->method('getScopeForbiddenFieldList')->willReturn([]);
        $acl->method('getScopeForbiddenAttributeList')->willReturn([]);
        $acl->method('getScopeForbiddenLinkList')->willReturn([]);

        $listLoadProcessor = $this->createMock(ListLoadProcessor::class);
        $listLoadProcessor->method('process')->willReturnCallback(
            static function (Entity $entity): void {
                $entity->set('targetName', 'Name ' . (string) $entity->get('targetId'));
            }
        );

        $service = new Service($metadata, $em, $user, $listLoadProcessor, $acl);
        $result = $service->getLastViewed(2, 0);

        $this->assertSame([[0, 50], [50, 50]], $state->capturedHistoryLimits);
        $this->assertSame(RecordCollection::TOTAL_HAS_NO_MORE, $result->getTotal());
        $items = [...$result->getCollection()];
        $this->assertCount(2, $items);
        $this->assertSame('ok-1', $items[0]->get('targetId'));
        $this->assertSame('ok-2', $items[1]->get('targetId'));

        // Part 2: 505 targets in a single batch -> forces 2 target repository find() chunks (500 + 5).
        $largeRows = [];
        $largeTargets = [];

        for ($i = 1; $i <= 505; $i++) {
            $id = (string) $i;
            $largeRows[] = $this->createHistoryRow('Account', $id);
            $largeTargets[] = $this->createTargetEntity('Account', $id, 'Account ' . $id);
        }

        ['em' => $emLarge, 'state' => $stateLarge] = $this->createEntityManagerHarness(
            $scopes,
            $largeRows,
            ['Account' => $largeTargets]
        );

        $allowAllAcl = $this->createMock(Acl::class);
        $allowAllAcl->method('tryCheck')->willReturn(true);
        $allowAllAcl->method('checkField')->willReturn(true);
        $allowAllAcl->method('getScopeForbiddenFieldList')->willReturn([]);
        $allowAllAcl->method('getScopeForbiddenAttributeList')->willReturn([]);
        $allowAllAcl->method('getScopeForbiddenLinkList')->willReturn([]);

        $largeService = new Service($metadata, $emLarge, $user, $listLoadProcessor, $allowAllAcl);
        $largeResult = $largeService->getLastViewed(504, 0);

        $this->assertSame(2, $stateLarge->targetFindCalls['Account'] ?? 0);
        $this->assertSame([500, 5], $stateLarge->targetChunkSizes['Account'] ?? []);
        $this->assertSame(RecordCollection::TOTAL_HAS_MORE, $largeResult->getTotal());
        $this->assertCount(504, [...$largeResult->getCollection()]);
    }

    public function testZeroMaxSizeReturnsHasNoMoreWhenAllRowsAreRevoked(): void
    {
        $scopes = ['Account' => ['object' => true]];
        $revoked = $this->createTargetEntity('Account', 'acc-rev', 'Secret');

        ['em' => $em] = $this->createEntityManagerHarness(
            $scopes,
            [$this->createHistoryRow('Account', 'acc-rev')],
            ['Account' => [$revoked]]
        );

        $metadata = $this->createMetadataMock($scopes);
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('u-1');

        $acl = $this->createMock(Acl::class);
        $acl->method('tryCheck')->willReturnCallback(
            static fn (mixed $subject): bool => $subject === 'Account'
        );

        $listLoadProcessor = $this->createMock(ListLoadProcessor::class);
        $listLoadProcessor->expects($this->never())->method('process');

        $service = new Service($metadata, $em, $user, $listLoadProcessor, $acl);
        $result = $service->getLastViewed(0, 0);

        $this->assertSame(RecordCollection::TOTAL_HAS_NO_MORE, $result->getTotal());
        $this->assertCount(0, [...$result->getCollection()]);
    }

    public function testScrubsTargetNameForFieldAttributeLinkPersonNameAndDependeeAclDenials(): void
    {
        $scopes = [
            'Account' => ['object' => true],
            Email::ENTITY_TYPE => ['object' => true],
            'Contact' => ['object' => true],
            'Lead' => ['object' => true],
            User::ENTITY_TYPE => ['object' => true],
            'CustomInvoice' => ['object' => true],
            'AllowedEntity' => ['object' => true],
        ];

        $entityDefs = [
            'Contact' => ['fields' => ['name' => ['type' => 'personName']]],
            'Lead' => ['fields' => ['name' => ['type' => 'personName']]],
            User::ENTITY_TYPE => ['fields' => ['name' => ['type' => 'personName']]],
            'CustomInvoice' => ['fields' => ['name' => ['type' => 'varchar', 'dependeeAttributeList' => ['secretCode']]]],
            'AllowedEntity' => ['fields' => ['name' => ['type' => 'personName']]],
        ];

        $historyRows = [
            $this->createHistoryRow('Account', 'acc-1'),
            $this->createHistoryRow(Email::ENTITY_TYPE, 'em-1'),
            $this->createHistoryRow('Contact', 'ct-1'),
            $this->createHistoryRow('Lead', 'ld-1'),
            $this->createHistoryRow(User::ENTITY_TYPE, 'us-1'),
            $this->createHistoryRow('CustomInvoice', 'inv-1'),
            $this->createHistoryRow('AllowedEntity', 'ok-1'),
        ];

        ['em' => $em] = $this->createEntityManagerHarness(
            $scopes,
            $historyRows,
            [
                'Account' => [$this->createTargetEntity('Account', 'acc-1', 'Secret Account')],
                Email::ENTITY_TYPE => [$this->createTargetEntity(Email::ENTITY_TYPE, 'em-1', 'Secret Subject')],
                'Contact' => [$this->createTargetEntity('Contact', 'ct-1', 'Jane Doe')],
                'Lead' => [$this->createTargetEntity('Lead', 'ld-1', 'ceo@secret.example')],
                User::ENTITY_TYPE => [$this->createTargetEntity(User::ENTITY_TYPE, 'us-1', 'hidden.login')],
                'CustomInvoice' => [$this->createTargetEntity('CustomInvoice', 'inv-1', 'INV-SECRET')],
                'AllowedEntity' => [$this->createTargetEntity('AllowedEntity', 'ok-1', 'Public Contact')],
            ]
        );

        $metadata = $this->createMetadataMock($scopes, $entityDefs);
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('u-1');

        $acl = $this->createMock(Acl::class);
        $acl->method('tryCheck')->willReturn(true);
        $acl->method('checkField')->willReturnCallback(
            static function (string $scope, string $field): bool {
                // Contact: name allowed, firstName denied.
                if ($scope === 'Contact' && $field === 'firstName') {
                    return false;
                }

                // User: name + personName parts allowed, userName denied.
                if ($scope === User::ENTITY_TYPE && $field === 'userName') {
                    return false;
                }

                // CustomInvoice: dependeeAttributeList secretCode denied.
                if ($scope === 'CustomInvoice' && $field === 'secretCode') {
                    return false;
                }

                // AllowedEntity: middleName denied, but personNameFormat='firstLast' allows it.
                if ($scope === 'AllowedEntity' && $field === 'middleName') {
                    return false;
                }

                return true;
            }
        );
        // Account denied via forbiddenAttributeList even though checkField() returns true.
        $acl->method('getScopeForbiddenAttributeList')->willReturnCallback(
            static fn (string $scope): array => match ($scope) {
                'Account' => [Field::NAME],
                Email::ENTITY_TYPE => ['subject'],
                default => [],
            }
        );
        $acl->method('getScopeForbiddenFieldList')->willReturn([]);
        // Lead denied via forbiddenLinkList ('emailAddresses') even though checkField() returns true.
        $acl->method('getScopeForbiddenLinkList')->willReturnCallback(
            static fn (string $scope): array => $scope === 'Lead' ? ['emailAddresses'] : []
        );

        $config = $this->createMock(Config::class);
        $config->method('get')->willReturnCallback(
            static fn (string $key): mixed => $key === 'personNameFormat' ? 'firstLast' : null
        );

        $listLoadProcessor = $this->createMock(ListLoadProcessor::class);
        $listLoadProcessor->method('process')->willReturnCallback(
            static function (Entity $entity): void {
                $entity->set('targetName', 'Leaked ' . (string) $entity->get('targetType'));
            }
        );

        $service = new Service($metadata, $em, $user, $listLoadProcessor, $acl, $config);
        $result = $service->getLastViewed(20, 0);

        $itemsByType = [];

        foreach ($result->getCollection() as $item) {
            $itemsByType[(string) $item->get('targetType')] = $item;
        }

        $this->assertCount(7, $itemsByType);

        foreach (['Account', Email::ENTITY_TYPE, 'Contact', 'Lead', User::ENTITY_TYPE, 'CustomInvoice'] as $scrubbedType) {
            $this->assertFalse(
                $itemsByType[$scrubbedType]->has('targetName'),
                sprintf('targetName must be scrubbed for %s when name/dependee ACL is denied.', $scrubbedType)
            );
            $this->assertNull($itemsByType[$scrubbedType]->get('targetName'));
        }

        // AllowedEntity has middleName denied, which is unused under personNameFormat=firstLast -> targetName preserved.
        $this->assertTrue($itemsByType['AllowedEntity']->has('targetName'));
        $this->assertSame('Public Contact', $itemsByType['AllowedEntity']->get('targetName'));

        // Without Config (fail-closed), AllowedEntity's denied middleName MUST scrub targetName.
        $failClosedService = new Service($metadata, $em, $user, $listLoadProcessor, $acl, null);
        $failClosedItems = [...$failClosedService->getLastViewed(20, 0)->getCollection()];
        $allowedFailClosed = null;

        foreach ($failClosedItems as $item) {
            if ($item->get('targetType') === 'AllowedEntity') {
                $allowedFailClosed = $item;
            }
        }

        $this->assertNotNull($allowedFailClosed);
        $this->assertFalse($allowedFailClosed->has('targetName'));
    }

    public function testReturnsEmptyWithoutQueryingHistoryWhenNoReadableScopesExist(): void
    {
        $scopes = [
            'Account' => ['object' => true],
        ];

        $metadata = $this->createMetadataMock($scopes);

        $collectionFactory = $this->createMock(CollectionFactory::class);
        $collectionFactory->method('create')->willReturnCallback(
            static fn (string $entityType): EntityCollection => new EntityCollection([], $entityType)
        );

        $em = $this->createMock(EntityManager::class);
        $em->expects($this->never())->method('getRDBRepositoryByClass');
        $em->method('getCollectionFactory')->willReturn($collectionFactory);

        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('u-1');

        $acl = $this->createMock(Acl::class);
        $acl->method('tryCheck')->willReturn(false);

        $listLoadProcessor = $this->createMock(ListLoadProcessor::class);
        $listLoadProcessor->expects($this->never())->method('process');

        $service = new Service($metadata, $em, $user, $listLoadProcessor, $acl);
        $result = $service->getLastViewed(10, 0);

        $this->assertSame(RecordCollection::TOTAL_HAS_NO_MORE, $result->getTotal());
        $this->assertCount(0, [...$result->getCollection()]);
    }

    public function testDeepOffsetRunsSingleAdaptiveBatchAndBudgetExhaustionSignalsHasMore(): void
    {
        $scopes = ['Account' => ['object' => true]];

        // Part 1: offset=500, maxSize=20 with 530 visible records must complete in 1 GROUP BY query (limit 0, 521),
        // not 11 repeated 50-row scans, and without invoking listLoadProcessor (no N+1 LinkParent queries).
        $rows = [];
        $targets = [];

        for ($i = 1; $i <= 530; $i++) {
            $id = 'a-' . $i;
            $rows[] = $this->createHistoryRow('Account', $id);
            $targets[] = $this->createTargetEntity('Account', $id, 'Account Name ' . $i);
        }

        ['em' => $em, 'state' => $state] = $this->createEntityManagerHarness(
            $scopes,
            $rows,
            ['Account' => $targets]
        );

        $metadata = $this->createMetadataMock($scopes);
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('u-1');

        $acl = $this->createMock(Acl::class);
        $acl->method('tryCheck')->willReturn(true);
        $acl->method('checkField')->willReturn(true);
        $acl->method('getScopeForbiddenFieldList')->willReturn([]);
        $acl->method('getScopeForbiddenAttributeList')->willReturn([]);
        $acl->method('getScopeForbiddenLinkList')->willReturn([]);

        $listLoadProcessor = $this->createMock(ListLoadProcessor::class);
        $listLoadProcessor->expects($this->never())->method('process');

        $service = new Service($metadata, $em, $user, $listLoadProcessor, $acl);
        $result = $service->getLastViewed(20, 500);

        $this->assertSame([[0, 521]], $state->capturedHistoryLimits);
        $this->assertSame(RecordCollection::TOTAL_HAS_MORE, $result->getTotal());
        $items = [...$result->getCollection()];
        $this->assertCount(20, $items);
        $this->assertSame('a-501', $items[0]->get('targetId'));
        $this->assertSame('Account Name 501', $items[0]->get('targetName'));

        // Part 2: Scan budget (ITERATION_LIMIT) edge cases:
        // 2a. 20 full batches with 0 visible rows MUST NOT return TOTAL_HAS_MORE (prevents infinite offset=0 loop).
        // 2b. 20 full batches with >=1 visible row and more rows in DB MUST return TOTAL_HAS_MORE.
        // 2c. Exact multiple of 20 full batches (no 21st batch row in DB) MUST return TOTAL_HAS_NO_MORE.
        $makeBudgetService = function (int $totalDbRows, array $visibleRowIndices) use ($metadata, $user, $listLoadProcessor): Service {
            $repo = $this->createMock(RDBRepository::class);
            $repo->method('where')->willReturnCallback(
                function () use ($totalDbRows): RDBSelectBuilder {
                    $limitOffset = 0;
                    $limitSize = 50;
                    /** @var RDBSelectBuilder<ActionHistoryRecord>&MockObject $builder */
                    $builder = $this->createMock(RDBSelectBuilder::class);
                    $builder->method('order')->willReturnSelf();
                    $builder->method('select')->willReturnSelf();
                    $builder->method('group')->willReturnSelf();
                    $builder->method('limit')->willReturnCallback(
                        static function (?int $offset, ?int $maxSize) use (&$limitOffset, &$limitSize, $builder): RDBSelectBuilder {
                            $limitOffset = $offset ?? 0;
                            $limitSize = $maxSize ?? 50;

                            return $builder;
                        }
                    );
                    $builder->method('find')->willReturnCallback(
                        function () use ($totalDbRows, &$limitOffset, &$limitSize): EntityCollection {
                            $batch = [];
                            $end = min($totalDbRows, $limitOffset + $limitSize);

                            for ($i = $limitOffset; $i < $end; $i++) {
                                $batch[] = $this->createHistoryRow('Account', 'row-' . $i);
                            }

                            return new EntityCollection($batch, ActionHistoryRecord::ENTITY_TYPE);
                        }
                    );

                    return $builder;
                }
            );

            $visibleLookup = array_fill_keys(
                array_map(static fn (int $idx): string => 'row-' . $idx, $visibleRowIndices),
                true
            );

            /** @var RDBRepository<Entity>&MockObject $accRepo */
            $accRepo = $this->createMock(RDBRepository::class);
            $accRepo->method('where')->willReturnCallback(
                function (array $where) use ($visibleLookup): RDBSelectBuilder {
                    $ids = is_array($where[Attribute::ID] ?? null) ? $where[Attribute::ID] : [];
                    $matched = [];

                    foreach ($ids as $id) {
                        $idStr = (string) $id;

                        if (isset($visibleLookup[$idStr])) {
                            $matched[] = $this->createTargetEntity('Account', $idStr, 'Visible ' . $idStr);
                        }
                    }

                    /** @var RDBSelectBuilder<Entity>&MockObject $builder */
                    $builder = $this->createMock(RDBSelectBuilder::class);
                    $builder->method('find')->willReturn(new EntityCollection($matched, 'Account'));

                    return $builder;
                }
            );

            $defs = $this->createMock(Defs::class);
            $defs->method('hasEntity')->willReturn(false);

            $budgetEm = $this->createMock(EntityManager::class);
            $budgetEm->method('getRDBRepositoryByClass')->with(ActionHistoryRecord::class)->willReturn($repo);
            $budgetEm->method('hasRepository')->willReturn(true);
            $budgetEm->method('getRepository')->willReturn($accRepo);
            $budgetEm->method('getRDBRepository')->willReturn($accRepo);
            $budgetEm->method('getDefs')->willReturn($defs);

            $budgetAcl = $this->createMock(Acl::class);
            $budgetAcl->method('tryCheck')->willReturn(true);
            $budgetAcl->method('checkField')->willReturn(true);
            $budgetAcl->method('getScopeForbiddenFieldList')->willReturn([]);
            $budgetAcl->method('getScopeForbiddenAttributeList')->willReturn([]);
            $budgetAcl->method('getScopeForbiddenLinkList')->willReturn([]);

            return new Service($metadata, $budgetEm, $user, $listLoadProcessor, $budgetAcl);
        };

        // 2a. 0 visible rows across 20 full batches (with 1500 DB rows) -> TOTAL_HAS_NO_MORE (prevents offset=0 infinite loop).
        $zeroVisibleResult = $makeBudgetService(1500, [])->getLastViewed(20, 0);
        $this->assertSame(
            RecordCollection::TOTAL_HAS_NO_MORE,
            $zeroVisibleResult->getTotal(),
            'Exhausted budget with 0 visible rows must NOT return TOTAL_HAS_MORE (avoids infinite offset=0 loop).'
        );
        $this->assertCount(0, [...$zeroVisibleResult->getCollection()]);

        // 2b. 1 visible row found + 1500 total DB rows (more remain beyond batch 20) -> TOTAL_HAS_MORE.
        $partialVisibleResult = $makeBudgetService(1500, [0])->getLastViewed(20, 0);
        $this->assertSame(
            RecordCollection::TOTAL_HAS_MORE,
            $partialVisibleResult->getTotal(),
            'Exhausted budget with >=1 visible row and more DB rows remaining must signal TOTAL_HAS_MORE.'
        );
        $this->assertCount(1, [...$partialVisibleResult->getCollection()]);

        // 2c. Exact 1000 DB rows (20 * 50) with 1 visible row -> DB is exhausted, must return TOTAL_HAS_NO_MORE.
        $exactBoundaryResult = $makeBudgetService(1000, [0])->getLastViewed(20, 0);
        $this->assertSame(
            RecordCollection::TOTAL_HAS_NO_MORE,
            $exactBoundaryResult->getTotal(),
            'Exact 20-batch DB boundary with no remaining rows must NOT falsely signal TOTAL_HAS_MORE.'
        );
        $this->assertCount(1, [...$exactBoundaryResult->getCollection()]);
    }

    public function testInvokesCustomRecordListLoaderWhileStillEnforcingTargetNameAclScrubbing(): void
    {
        $scopes = ['Account' => ['object' => true]];
        $account = $this->createTargetEntity('Account', 'acc-1', 'Secret Account');

        ['em' => $em] = $this->createEntityManagerHarness(
            $scopes,
            [$this->createHistoryRow('Account', 'acc-1')],
            ['Account' => [$account]]
        );

        $metadata = $this->createMetadataMock(
            $scopes,
            recordDefs: [
                ActionHistoryRecord::ENTITY_TYPE => [
                    'listLoaderClassNameList' => [
                        TargetLoader::class,
                        'Espo\\Custom\\FieldProcessing\\ActionHistoryCustomLoader',
                    ],
                ],
            ]
        );

        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('u-1');

        $acl = $this->createMock(Acl::class);
        $acl->method('tryCheck')->willReturn(true);
        $acl->method('checkField')->willReturn(false);
        $acl->method('getScopeForbiddenFieldList')->willReturn([]);
        $acl->method('getScopeForbiddenAttributeList')->willReturn([]);
        $acl->method('getScopeForbiddenLinkList')->willReturn([]);

        $listLoadProcessor = $this->createMock(ListLoadProcessor::class);
        $listLoadProcessor->expects($this->once())->method('process')->willReturnCallback(
            static function (Entity $entity): void {
                $entity->set('targetName', 'Leaked By Custom Loader');
                $entity->set('customFlag', true);
            }
        );

        $service = new Service($metadata, $em, $user, $listLoadProcessor, $acl);
        $result = $service->getLastViewed(10, 0);
        $items = [...$result->getCollection()];

        $this->assertCount(1, $items);
        $this->assertTrue($items[0]->get('customFlag'));
        $this->assertFalse($items[0]->has('targetName'));
    }

    public function testDetectsGlobalAndFieldLevelCustomListLoadersAndOmitsEmptyTargetName(): void
    {
        $scopes = ['Account' => ['object' => true]];
        $namelessAccount = $this->createTargetEntity('Account', 'acc-empty', null);
        $blankNameAccount = $this->createTargetEntity('Account', 'acc-blank', '');

        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('u-1');

        $acl = $this->createMock(Acl::class);
        $acl->method('tryCheck')->willReturn(true);
        $acl->method('checkField')->willReturn(true);
        $acl->method('getScopeForbiddenFieldList')->willReturn([]);
        $acl->method('getScopeForbiddenAttributeList')->willReturn([]);
        $acl->method('getScopeForbiddenLinkList')->willReturn([]);

        // 1. Default built-in loaders only (app: LinkParentLoader + LinkMultipleListLoader, recordDefs: TargetLoader)
        //    must skip listLoadProcessor AND omit targetName when target->get('name') is null or empty string.
        ['em' => $emDefault] = $this->createEntityManagerHarness(
            $scopes,
            [
                $this->createHistoryRow('Account', 'acc-empty'),
                $this->createHistoryRow('Account', 'acc-blank'),
            ],
            ['Account' => [$namelessAccount, $blankNameAccount]]
        );
        $defaultMetadata = $this->createMetadataMock($scopes);
        $neverProcessor = $this->createMock(ListLoadProcessor::class);
        $neverProcessor->expects($this->never())->method('process');

        $defaultService = new Service($defaultMetadata, $emDefault, $user, $neverProcessor, $acl);
        $defaultItems = [...$defaultService->getLastViewed(10, 0)->getCollection()];
        $this->assertCount(2, $defaultItems);
        $this->assertFalse($defaultItems[0]->has('targetName'), 'Null target name must not set targetName attribute.');
        $this->assertFalse($defaultItems[1]->has('targetName'), 'Empty target name must not set targetName attribute.');

        // 2. Custom global loader in app.fieldProcessing.listLoaderClassNameList MUST invoke listLoadProcessor.
        ['em' => $emGlobal] = $this->createEntityManagerHarness(
            $scopes,
            [$this->createHistoryRow('Account', 'acc-empty')],
            ['Account' => [$namelessAccount]]
        );
        $globalMetadata = $this->createMetadataMock(
            $scopes,
            appListLoaders: [
                LinkParentLoader::class,
                LinkMultipleListLoader::class,
                'Espo\\Custom\\FieldProcessing\\GlobalListLoader',
            ]
        );
        $globalProcessor = $this->createMock(ListLoadProcessor::class);
        $globalProcessor->expects($this->once())->method('process')->willReturnCallback(
            static function (Entity $entity): void {
                $entity->set('globalLoaded', true);
            }
        );

        $globalService = new Service($globalMetadata, $emGlobal, $user, $globalProcessor, $acl);
        $globalItems = [...$globalService->getLastViewed(10, 0)->getCollection()];
        $this->assertCount(1, $globalItems);
        $this->assertTrue($globalItems[0]->get('globalLoaded'));

        // 3. Custom field-level loaderClassName on ActionHistoryRecord defs MUST invoke listLoadProcessor.
        $customFieldDefs = $this->createMock(FieldDefs::class);
        $customFieldDefs->method('getParam')->willReturnCallback(
            static fn (string $param): mixed => $param === 'loaderClassName'
                ? 'Espo\\Custom\\FieldProcessing\\FieldLevelLoader'
                : null
        );
        $ahEntityDefs = $this->createMock(EntityDefs::class);
        $ahEntityDefs->method('getFieldList')->willReturn([$customFieldDefs]);

        $defsWithFieldLoader = $this->createMock(Defs::class);
        $defsWithFieldLoader->method('hasEntity')->willReturnCallback(
            static fn (string $entityType): bool => $entityType === ActionHistoryRecord::ENTITY_TYPE
        );
        $defsWithFieldLoader->method('getEntity')
            ->with(ActionHistoryRecord::ENTITY_TYPE)
            ->willReturn($ahEntityDefs);

        ['em' => $emFieldWithDefs] = $this->createEntityManagerHarness(
            $scopes,
            [$this->createHistoryRow('Account', 'acc-empty')],
            ['Account' => [$namelessAccount]],
            $defsWithFieldLoader,
        );

        $fieldProcessor = $this->createMock(ListLoadProcessor::class);
        $fieldProcessor->expects($this->once())->method('process')->willReturnCallback(
            static function (Entity $entity): void {
                $entity->set('fieldLoaded', true);
            }
        );

        $fieldService = new Service($defaultMetadata, $emFieldWithDefs, $user, $fieldProcessor, $acl);
        $fieldItems = [...$fieldService->getLastViewed(10, 0)->getCollection()];
        $this->assertCount(1, $fieldItems);
        $this->assertTrue($fieldItems[0]->get('fieldLoaded'));
    }
}
