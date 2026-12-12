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

namespace tests\unit\Espo\Modules\Crm\Tools\KnowledgeBase;

use Espo\Core\Acl;
use Espo\Core\Acl\GlobalRestriction;
use Espo\Core\Acl\Table;
use Espo\Core\Exceptions\Error;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\ORM\Repository\Option\SaveOption;
use Espo\Core\Record\ServiceContainer;
use Espo\Core\Select\SearchParams;
use Espo\Core\Select\SelectBuilder;
use Espo\Core\Select\SelectBuilderFactory;
use Espo\Modules\Crm\Entities\KnowledgeBaseArticle;
use Espo\Modules\Crm\Tools\KnowledgeBase\Service;
use Espo\ORM\EntityManager;
use Espo\ORM\Query\SelectBuilder as QueryBuilder;
use Espo\ORM\Repository\RDBRepository;
use Espo\ORM\Repository\RDBSelectBuilder;
use Espo\Tools\Attachment\AccessChecker as AttachmentAccessChecker;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class KnowledgeBaseServiceSecurityTest extends TestCase
{
    public function testMoveUpRejectsWhenAdjacentArticleNotEditable(): void
    {
        $ownArticle = $this->createArticle('own-1', 2);
        $otherArticle = $this->createArticle('other-1', 1);

        $acl = $this->createMock(Acl::class);
        $acl->method('checkEntityEdit')->willReturnCallback(
            static fn (KnowledgeBaseArticle $article): bool => $article->getId() === 'own-1'
        );
        $acl->method('getScopeForbiddenFieldList')->willReturn([]);
        $acl->method('getScopeForbiddenAttributeList')->willReturn([]);

        $entityManager = $this->createEntityManager($ownArticle, $otherArticle);
        $entityManager->expects($this->never())->method('saveEntity');

        $service = $this->createService($entityManager, $acl);

        try {
            $service->moveUp('own-1', SearchParams::create());

            $this->fail('Expected Forbidden exception when adjacent article is not editable.');
        } catch (Forbidden) {
            $this->assertSame(2, $ownArticle->getOrder());
            $this->assertSame(1, $otherArticle->getOrder());
        }
    }

    public function testMoveDownRejectsWhenAdjacentArticleNotEditable(): void
    {
        $ownArticle = $this->createArticle('own-1', 1);
        $otherArticle = $this->createArticle('other-1', 2);

        $acl = $this->createMock(Acl::class);
        $acl->method('checkEntityEdit')->willReturnCallback(
            static fn (KnowledgeBaseArticle $article): bool => $article->getId() === 'own-1'
        );
        $acl->method('getScopeForbiddenFieldList')->willReturn([]);
        $acl->method('getScopeForbiddenAttributeList')->willReturn([]);

        $entityManager = $this->createEntityManager($ownArticle, $otherArticle);
        $entityManager->expects($this->never())->method('saveEntity');

        $service = $this->createService($entityManager, $acl);

        try {
            $service->moveDown('own-1', SearchParams::create());

            $this->fail('Expected Forbidden exception when adjacent article is not editable.');
        } catch (Forbidden) {
            $this->assertSame(1, $ownArticle->getOrder());
            $this->assertSame(2, $otherArticle->getOrder());
        }
    }

    /**
     * @return array<string, array{0: 'moveUp'|'moveDown'|'moveToTop'|'moveToBottom'}>
     */
    public static function moveActionProvider(): array
    {
        return [
            'moveUp' => ['moveUp'],
            'moveDown' => ['moveDown'],
            'moveToTop' => ['moveToTop'],
            'moveToBottom' => ['moveToBottom'],
        ];
    }

    /**
     * @param 'moveUp'|'moveDown'|'moveToTop'|'moveToBottom' $method
     */
    #[DataProvider('moveActionProvider')]
    public function testMoveActionsRejectWhenOrderFieldIsForbiddenForEdit(string $method): void
    {
        $ownArticle = $this->createArticle('own-1', 2);
        $otherArticle = $this->createArticle('other-1', 1);

        $acl = $this->createMock(Acl::class);
        $acl->method('checkEntityEdit')->willReturn(true);
        $acl->method('getScopeForbiddenFieldList')->willReturnCallback(
            static fn (string $scope, string $action = Table::ACTION_READ): array =>
                $scope === KnowledgeBaseArticle::ENTITY_TYPE && $action === Table::ACTION_EDIT
                    ? ['order']
                    : []
        );
        $acl->method('getScopeForbiddenAttributeList')->willReturn([]);

        $entityManager = $this->createEntityManager($ownArticle, $otherArticle);
        $entityManager->expects($this->never())->method('saveEntity');

        $service = $this->createService($entityManager, $acl);

        $this->expectException(Forbidden::class);

        $service->$method('own-1', SearchParams::create());
    }

    /**
     * @param 'moveUp'|'moveDown'|'moveToTop'|'moveToBottom' $method
     */
    #[DataProvider('moveActionProvider')]
    public function testMoveActionsRejectWhenOrderAttributeIsForbiddenForEdit(string $method): void
    {
        $ownArticle = $this->createArticle('own-1', 2);
        $otherArticle = $this->createArticle('other-1', 1);

        $acl = $this->createMock(Acl::class);
        $acl->method('checkEntityEdit')->willReturn(true);
        $acl->method('getScopeForbiddenFieldList')->willReturn([]);
        $acl->method('getScopeForbiddenAttributeList')->willReturnCallback(
            static fn (string $scope, string $action = Table::ACTION_READ): array =>
                $scope === KnowledgeBaseArticle::ENTITY_TYPE && $action === Table::ACTION_EDIT
                    ? ['order']
                    : []
        );

        $entityManager = $this->createEntityManager($ownArticle, $otherArticle);
        $entityManager->expects($this->never())->method('saveEntity');

        $service = $this->createService($entityManager, $acl);

        $this->expectException(Forbidden::class);

        $service->$method('own-1', SearchParams::create());
    }

    /**
     * @param 'moveUp'|'moveDown'|'moveToTop'|'moveToBottom' $method
     */
    #[DataProvider('moveActionProvider')]
    public function testMoveActionsRejectWhenRoleForbidsOrderEditWithEntityAclReadOnly(string $method): void
    {
        $ownArticle = $this->createArticle('own-1', 2);
        $otherArticle = $this->createArticle('other-1', 1);

        $acl = $this->createMock(Acl::class);
        $acl->method('checkEntityEdit')->willReturn(true);
        $acl->method('getScopeForbiddenFieldList')->willReturnCallback(
            static fn (string $scope, string $action = Table::ACTION_READ): array =>
                $scope === KnowledgeBaseArticle::ENTITY_TYPE && $action === Table::ACTION_EDIT
                    ? ['order']
                    : []
        );
        $acl->method('getScopeForbiddenAttributeList')->willReturnCallback(
            static fn (string $scope, string $action = Table::ACTION_READ): array =>
                $scope === KnowledgeBaseArticle::ENTITY_TYPE && $action === Table::ACTION_EDIT
                    ? ['order']
                    : []
        );
        $acl->method('getScopeRestrictedFieldList')->willReturnCallback(
            static fn (string $scope, string|array $type): array =>
                $scope === KnowledgeBaseArticle::ENTITY_TYPE && $type === GlobalRestriction::TYPE_READ_ONLY
                    ? ['order']
                    : []
        );
        $acl->method('getScopeRestrictedAttributeList')->willReturnCallback(
            static fn (string $scope, string|array $type): array =>
                $scope === KnowledgeBaseArticle::ENTITY_TYPE && $type === GlobalRestriction::TYPE_READ_ONLY
                    ? ['order']
                    : []
        );
        $acl->method('getMapData')->willReturn((object) [
            'fieldTable' => (object) [
                KnowledgeBaseArticle::ENTITY_TYPE => (object) [
                    'order' => (object) [
                        Table::ACTION_READ => Table::LEVEL_YES,
                        Table::ACTION_EDIT => Table::LEVEL_NO,
                    ],
                ],
            ],
        ]);

        $entityManager = $this->createEntityManager($ownArticle, $otherArticle);
        $entityManager->expects($this->never())->method('saveEntity');

        $service = $this->createService($entityManager, $acl);

        $this->expectException(Forbidden::class);

        $service->$method('own-1', SearchParams::create());
    }

    public function testMoveUpSwapsOrderWhenBothArticlesEditableAndOrderAllowed(): void
    {
        $ownArticle = $this->createArticle('own-1', 2);
        $otherArticle = $this->createArticle('other-1', 1);

        $acl = $this->createMock(Acl::class);
        $acl->method('checkEntityEdit')->willReturn(true);
        $acl->method('getScopeForbiddenFieldList')->willReturn([]);
        $acl->method('getScopeForbiddenAttributeList')->willReturn([]);

        $saved = [];
        $entityManager = $this->createEntityManager($ownArticle, $otherArticle);
        $entityManager->expects($this->exactly(2))
            ->method('saveEntity')
            ->willReturnCallback(
                static function (KnowledgeBaseArticle $entity, array $options) use (&$saved): void {
                    $saved[] = [$entity->getId(), $entity->getOrder(), $options];
                }
            );

        $service = $this->createService($entityManager, $acl);
        $service->moveUp('own-1', SearchParams::create());

        $this->assertSame(1, $ownArticle->getOrder());
        $this->assertSame(2, $otherArticle->getOrder());
        $this->assertSame([
            ['own-1', 1, [SaveOption::SILENT => true]],
            ['other-1', 2, [SaveOption::SILENT => true]],
        ], $saved);
    }

    public function testMoveDownSwapsOrderWhenBothArticlesEditableAndOrderAllowed(): void
    {
        $ownArticle = $this->createArticle('own-1', 1);
        $otherArticle = $this->createArticle('other-1', 2);

        $acl = $this->createMock(Acl::class);
        $acl->method('checkEntityEdit')->willReturn(true);
        $acl->method('getScopeForbiddenFieldList')->willReturn([]);
        $acl->method('getScopeForbiddenAttributeList')->willReturn([]);

        $saved = [];
        $entityManager = $this->createEntityManager($ownArticle, $otherArticle);
        $entityManager->expects($this->exactly(2))
            ->method('saveEntity')
            ->willReturnCallback(
                static function (KnowledgeBaseArticle $entity, array $options) use (&$saved): void {
                    $saved[] = [$entity->getId(), $entity->getOrder(), $options];
                }
            );

        $service = $this->createService($entityManager, $acl);
        $service->moveDown('own-1', SearchParams::create());

        $this->assertSame(2, $ownArticle->getOrder());
        $this->assertSame(1, $otherArticle->getOrder());
        $this->assertSame([
            ['own-1', 2, [SaveOption::SILENT => true]],
            ['other-1', 1, [SaveOption::SILENT => true]],
        ], $saved);
    }

    public function testMoveUpAllowsNormalEditUserWhenOrderIsOnlyGloballyReadOnly(): void
    {
        $ownArticle = $this->createArticle('own-1', 2);
        $otherArticle = $this->createArticle('other-1', 1);

        $acl = $this->createMock(Acl::class);
        $acl->method('checkEntityEdit')->willReturn(true);
        $acl->method('getScopeForbiddenFieldList')->willReturnCallback(
            static fn (string $scope, string $action = Table::ACTION_READ): array =>
                $scope === KnowledgeBaseArticle::ENTITY_TYPE && $action === Table::ACTION_EDIT
                    ? ['order']
                    : []
        );
        $acl->method('getScopeForbiddenAttributeList')->willReturnCallback(
            static fn (string $scope, string $action = Table::ACTION_READ): array =>
                $scope === KnowledgeBaseArticle::ENTITY_TYPE && $action === Table::ACTION_EDIT
                    ? ['order']
                    : []
        );
        $acl->method('getScopeRestrictedFieldList')->willReturnCallback(
            static fn (string $scope, string|array $type): array =>
                $scope === KnowledgeBaseArticle::ENTITY_TYPE && $type === GlobalRestriction::TYPE_READ_ONLY
                    ? ['order']
                    : []
        );
        $acl->method('getScopeRestrictedAttributeList')->willReturnCallback(
            static fn (string $scope, string|array $type): array =>
                $scope === KnowledgeBaseArticle::ENTITY_TYPE && $type === GlobalRestriction::TYPE_READ_ONLY
                    ? ['order']
                    : []
        );
        $acl->method('getMapData')->willReturn((object) [
            'fieldTable' => (object) [],
            'fieldTableQuickAccess' => (object) [],
        ]);

        $entityManager = $this->createEntityManager($ownArticle, $otherArticle);
        $entityManager->expects($this->exactly(2))->method('saveEntity');

        $service = $this->createService($entityManager, $acl);
        $service->moveUp('own-1', SearchParams::create());

        $this->assertSame(1, $ownArticle->getOrder());
        $this->assertSame(2, $otherArticle->getOrder());
    }

    /**
     * @param 'moveUp'|'moveDown'|'moveToTop'|'moveToBottom' $method
     */
    #[DataProvider('moveActionProvider')]
    public function testMoveActionsRejectWhenOrderFieldIsForbiddenForRead(string $method): void
    {
        $ownArticle = $this->createArticle('own-1', 2);
        $otherArticle = $this->createArticle('other-1', 1);

        $acl = $this->createMock(Acl::class);
        $acl->method('checkEntityEdit')->willReturn(true);
        $acl->method('getScopeForbiddenFieldList')->willReturnCallback(
            static fn (string $scope, string $action = Table::ACTION_READ): array =>
                $scope === KnowledgeBaseArticle::ENTITY_TYPE && $action === Table::ACTION_READ
                    ? ['order']
                    : []
        );
        $acl->method('getScopeForbiddenAttributeList')->willReturn([]);

        $entityManager = $this->createEntityManager($ownArticle, $otherArticle);
        $entityManager->expects($this->never())->method('saveEntity');

        $service = $this->createService($entityManager, $acl);

        $this->expectException(Forbidden::class);

        $service->$method('own-1', SearchParams::create());
    }

    /**
     * @param 'moveUp'|'moveDown'|'moveToTop'|'moveToBottom' $method
     */
    #[DataProvider('moveActionProvider')]
    public function testMoveActionsRejectWhenOrderAttributeIsForbiddenForRead(string $method): void
    {
        $ownArticle = $this->createArticle('own-1', 2);
        $otherArticle = $this->createArticle('other-1', 1);

        $acl = $this->createMock(Acl::class);
        $acl->method('checkEntityEdit')->willReturn(true);
        $acl->method('getScopeForbiddenFieldList')->willReturn([]);
        $acl->method('getScopeForbiddenAttributeList')->willReturnCallback(
            static fn (string $scope, string $action = Table::ACTION_READ): array =>
                $scope === KnowledgeBaseArticle::ENTITY_TYPE && $action === Table::ACTION_READ
                    ? ['order']
                    : []
        );

        $entityManager = $this->createEntityManager($ownArticle, $otherArticle);
        $entityManager->expects($this->never())->method('saveEntity');

        $service = $this->createService($entityManager, $acl);

        $this->expectException(Forbidden::class);

        $service->$method('own-1', SearchParams::create());
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function adminOnlyRestrictionTypeProvider(): array
    {
        return [
            'nonAdminReadOnly' => [GlobalRestriction::TYPE_NON_ADMIN_READ_ONLY],
            'onlyAdmin' => [GlobalRestriction::TYPE_ONLY_ADMIN],
        ];
    }

    #[DataProvider('adminOnlyRestrictionTypeProvider')]
    public function testMoveUpRejectsNonAdminWhenOrderHasAdminOnlyRestriction(string $restrictionType): void
    {
        $ownArticle = $this->createArticle('own-1', 2);
        $otherArticle = $this->createArticle('other-1', 1);

        $acl = $this->createReadOnlyOrderAcl(
            isAdmin: false,
            extraRestrictionType: $restrictionType,
        );

        $entityManager = $this->createEntityManager($ownArticle, $otherArticle);
        $entityManager->expects($this->never())->method('saveEntity');

        $service = $this->createService($entityManager, $acl);

        $this->expectException(Forbidden::class);

        $service->moveUp('own-1', SearchParams::create());
    }

    #[DataProvider('adminOnlyRestrictionTypeProvider')]
    public function testMoveUpAllowsAdminWhenOrderHasAdminOnlyRestriction(string $restrictionType): void
    {
        $ownArticle = $this->createArticle('own-1', 2);
        $otherArticle = $this->createArticle('other-1', 1);

        $acl = $this->createReadOnlyOrderAcl(
            isAdmin: true,
            extraRestrictionType: $restrictionType,
        );

        $entityManager = $this->createEntityManager($ownArticle, $otherArticle);
        $entityManager->expects($this->exactly(2))->method('saveEntity');

        $service = $this->createService($entityManager, $acl);
        $service->moveUp('own-1', SearchParams::create());

        $this->assertSame(1, $ownArticle->getOrder());
        $this->assertSame(2, $otherArticle->getOrder());
    }

    /**
     * @param 'moveUp'|'moveDown'|'moveToTop'|'moveToBottom' $method
     */
    #[DataProvider('moveActionProvider')]
    public function testMoveActionsRejectWhenFieldTableQuickAccessForbidsOrderFieldEdit(string $method): void
    {
        $ownArticle = $this->createArticle('own-1', 2);
        $otherArticle = $this->createArticle('other-1', 1);

        $acl = $this->createReadOnlyOrderAcl(
            mapData: (object) [
                'fieldTable' => (object) [],
                'fieldTableQuickAccess' => (object) [
                    KnowledgeBaseArticle::ENTITY_TYPE => (object) [
                        'fields' => (object) [
                            'edit' => (object) [
                                'no' => ['order'],
                            ],
                        ],
                    ],
                ],
            ],
        );

        $entityManager = $this->createEntityManager($ownArticle, $otherArticle);
        $entityManager->expects($this->never())->method('saveEntity');

        $service = $this->createService($entityManager, $acl);

        $this->expectException(Forbidden::class);

        $service->$method('own-1', SearchParams::create());
    }

    /**
     * @param 'moveUp'|'moveDown'|'moveToTop'|'moveToBottom' $method
     */
    #[DataProvider('moveActionProvider')]
    public function testMoveActionsRejectWhenFieldTableQuickAccessForbidsOrderAttributeEdit(string $method): void
    {
        $ownArticle = $this->createArticle('own-1', 2);
        $otherArticle = $this->createArticle('other-1', 1);

        $acl = $this->createReadOnlyOrderAcl(
            mapData: (object) [
                'fieldTable' => (object) [],
                'fieldTableQuickAccess' => (object) [
                    KnowledgeBaseArticle::ENTITY_TYPE => (object) [
                        'attributes' => (object) [
                            'edit' => (object) [
                                'no' => ['order'],
                            ],
                        ],
                    ],
                ],
            ],
        );

        $entityManager = $this->createEntityManager($ownArticle, $otherArticle);
        $entityManager->expects($this->never())->method('saveEntity');

        $service = $this->createService($entityManager, $acl);

        $this->expectException(Forbidden::class);

        $service->$method('own-1', SearchParams::create());
    }

    public function testMoveToTopAllowsNormalEditUserWhenOrderIsOnlyGloballyReadOnlyWithoutModifyingOtherArticle(): void
    {
        $ownArticle = $this->createArticle('own-1', 5);
        $otherArticle = $this->createArticle('other-1', 2);

        $acl = $this->createReadOnlyOrderAcl(
            editableEntityId: 'own-1',
        );

        $saved = [];
        $entityManager = $this->createEntityManager($ownArticle, $otherArticle);
        $entityManager->expects($this->once())
            ->method('saveEntity')
            ->willReturnCallback(
                static function (KnowledgeBaseArticle $entity, array $options) use (&$saved): void {
                    $saved[] = [$entity->getId(), $entity->getOrder(), $options];
                }
            );

        $service = $this->createService($entityManager, $acl);
        $service->moveToTop('own-1', SearchParams::create());

        $this->assertSame(1, $ownArticle->getOrder());
        $this->assertSame(2, $otherArticle->getOrder());
        $this->assertSame([
            ['own-1', 1, [SaveOption::SILENT => true]],
        ], $saved);
    }

    public function testMoveToBottomAllowsNormalEditUserWhenOrderIsOnlyGloballyReadOnlyWithoutModifyingOtherArticle(): void
    {
        $ownArticle = $this->createArticle('own-1', 2);
        $otherArticle = $this->createArticle('other-1', 5);

        $acl = $this->createReadOnlyOrderAcl(
            editableEntityId: 'own-1',
        );

        $saved = [];
        $entityManager = $this->createEntityManager($ownArticle, $otherArticle);
        $entityManager->expects($this->once())
            ->method('saveEntity')
            ->willReturnCallback(
                static function (KnowledgeBaseArticle $entity, array $options) use (&$saved): void {
                    $saved[] = [$entity->getId(), $entity->getOrder(), $options];
                }
            );

        $service = $this->createService($entityManager, $acl);
        $service->moveToBottom('own-1', SearchParams::create());

        $this->assertSame(6, $ownArticle->getOrder());
        $this->assertSame(5, $otherArticle->getOrder());
        $this->assertSame([
            ['own-1', 6, [SaveOption::SILENT => true]],
        ], $saved);
    }

    public function testMoveToTopThrowsErrorWhenPreviousArticleOrderIsNotInt(): void
    {
        $ownArticle = $this->createArticle('own-1', 5);
        $otherArticle = $this->createArticle('other-1', null);

        $acl = $this->createReadOnlyOrderAcl();

        $entityManager = $this->createEntityManager($ownArticle, $otherArticle);
        $entityManager->expects($this->never())->method('saveEntity');

        $service = $this->createService($entityManager, $acl);

        $this->expectException(Error::class);

        $service->moveToTop('own-1', SearchParams::create());
    }

    public function testMoveToBottomThrowsErrorWhenNextArticleOrderIsNotInt(): void
    {
        $ownArticle = $this->createArticle('own-1', 2);
        $otherArticle = $this->createArticle('other-1', null);

        $acl = $this->createReadOnlyOrderAcl();

        $entityManager = $this->createEntityManager($ownArticle, $otherArticle);
        $entityManager->expects($this->never())->method('saveEntity');

        $service = $this->createService($entityManager, $acl);

        $this->expectException(Error::class);

        $service->moveToBottom('own-1', SearchParams::create());
    }

    private function createReadOnlyOrderAcl(
        bool $isAdmin = false,
        ?string $extraRestrictionType = null,
        ?object $mapData = null,
        ?string $editableEntityId = null,
    ): Acl {
        $acl = $this->createMock(Acl::class);
        $acl->method('checkAdmin')->willReturn($isAdmin);
        $acl->method('checkEntityEdit')->willReturnCallback(
            static fn (KnowledgeBaseArticle $article): bool =>
                $editableEntityId === null || $article->getId() === $editableEntityId
        );
        $acl->method('getScopeForbiddenFieldList')->willReturnCallback(
            static fn (string $scope, string $action = Table::ACTION_READ): array =>
                $scope === KnowledgeBaseArticle::ENTITY_TYPE && $action === Table::ACTION_EDIT
                    ? ['order']
                    : []
        );
        $acl->method('getScopeForbiddenAttributeList')->willReturnCallback(
            static fn (string $scope, string $action = Table::ACTION_READ): array =>
                $scope === KnowledgeBaseArticle::ENTITY_TYPE && $action === Table::ACTION_EDIT
                    ? ['order']
                    : []
        );

        $restrictedCallback = static function (string $scope, string|array $type) use ($extraRestrictionType): array {
            if ($scope !== KnowledgeBaseArticle::ENTITY_TYPE) {
                return [];
            }

            if ($type === GlobalRestriction::TYPE_READ_ONLY) {
                return ['order'];
            }

            if (
                $extraRestrictionType !== null &&
                is_array($type) &&
                in_array($extraRestrictionType, $type, true)
            ) {
                return ['order'];
            }

            return [];
        };

        $acl->method('getScopeRestrictedFieldList')->willReturnCallback($restrictedCallback);
        $acl->method('getScopeRestrictedAttributeList')->willReturnCallback($restrictedCallback);
        $acl->method('getMapData')->willReturn($mapData ?? (object) [
            'fieldTable' => (object) [],
            'fieldTableQuickAccess' => (object) [],
        ]);

        return $acl;
    }

    private function createArticle(string $id, ?int $order): KnowledgeBaseArticle
    {
        $entity = new KnowledgeBaseArticle(
            KnowledgeBaseArticle::ENTITY_TYPE,
            [
                'attributes' => [
                    'id' => ['type' => 'id'],
                    'order' => ['type' => 'int'],
                ],
            ]
        );

        $entity->set('id', $id);
        $entity->set('order', $order);
        $entity->setAsNotNew();

        return $entity;
    }

    /**
     * @return EntityManager&\PHPUnit\Framework\MockObject\MockObject
     */
    private function createEntityManager(
        KnowledgeBaseArticle $current,
        ?KnowledgeBaseArticle $adjacent,
    ): EntityManager {
        $rdbSelectBuilder = $this->createMock(RDBSelectBuilder::class);
        $rdbSelectBuilder->method('findOne')->willReturn($adjacent);

        $repository = $this->createMock(RDBRepository::class);
        $repository->method('clone')->willReturn($rdbSelectBuilder);

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getEntityById')
            ->with(KnowledgeBaseArticle::ENTITY_TYPE, $current->getId())
            ->willReturn($current);
        $entityManager->method('getRDBRepositoryByClass')
            ->with(KnowledgeBaseArticle::class)
            ->willReturn($repository);

        return $entityManager;
    }

    private function createService(EntityManager $entityManager, Acl $acl): Service
    {
        $selectBuilder = $this->createMock(SelectBuilder::class);
        $selectBuilder->method('from')->willReturnSelf();
        $selectBuilder->method('withStrictAccessControl')->willReturnSelf();
        $selectBuilder->method('withSearchParams')->willReturnSelf();
        $selectBuilder->method('buildQueryBuilder')->willReturnCallback(
            static fn (): QueryBuilder => QueryBuilder::create()->from(KnowledgeBaseArticle::ENTITY_TYPE)
        );

        $selectBuilderFactory = $this->createMock(SelectBuilderFactory::class);
        $selectBuilderFactory->method('create')->willReturn($selectBuilder);

        return new Service(
            $entityManager,
            $this->createMock(AttachmentAccessChecker::class),
            $this->createMock(ServiceContainer::class),
            $selectBuilderFactory,
            $acl,
        );
    }
}
