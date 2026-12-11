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

namespace tests\unit\Espo\Tools\Pdf;

use Dompdf\Dompdf;
use Espo\Controllers\Pdf as PdfController;
use Espo\Core\Acl;
use Espo\Core\Acl\GlobalRestriction;
use Espo\Core\Acl\Table;
use Espo\Core\AclManager;
use Espo\Core\Api\Request;
use Espo\Core\Api\Response;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\Error;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Exceptions\NotFound;
use Espo\Core\FileStorage\Manager as FileStorageManager;
use Espo\Core\Htmlizer\TemplateRenderer;
use Espo\Core\Htmlizer\TemplateRendererFactory;
use Espo\Core\Job\JobScheduler;
use Espo\Core\Job\JobSchedulerFactory;
use Espo\Core\Name\Field;
use Espo\Core\ORM\EntityManager as CoreEntityManager;
use Espo\Core\Record\Service as RecordService;
use Espo\Core\Record\ServiceContainer;
use Espo\Core\Select\SelectBuilder;
use Espo\Core\Select\SelectBuilderFactory;
use Espo\Core\Utils\Config;
use Espo\Core\Utils\DateTime;
use Espo\Core\Utils\File\Exceptions\FileError;
use Espo\Core\Utils\Language;
use Espo\Core\Utils\Log;
use Espo\Core\Utils\Metadata;
use Espo\Entities\Attachment;
use Espo\Entities\Template as TemplateEntity;
use Espo\Entities\User;
use Espo\EntryPoints\Pdf as PdfEntryPoint;
use Espo\ORM\Defs\Defs;
use Espo\ORM\Defs\EntityDefs;
use Espo\ORM\Entity;
use Espo\ORM\EntityCollection;
use Espo\ORM\EntityManager;
use Espo\ORM\Name\Attribute;
use Espo\ORM\Query\Select;
use Espo\ORM\Repository\RDBRepository;
use Espo\ORM\Repository\RDBSelectBuilder;
use Espo\ORM\Repository\Repository;
use Espo\Tools\Attachment\Checker as AttachmentChecker;
use Espo\Tools\Pdf\Builder;
use Espo\Tools\Pdf\Contents;
use Espo\Tools\Pdf\Data;
use Espo\Tools\Pdf\Data\DataLoaderManager;
use Espo\Tools\Pdf\Dompdf\DompdfInitializer;
use Espo\Tools\Pdf\Dompdf\EntityPrinter;
use Espo\Tools\Pdf\Dompdf\HtmlComposer;
use Espo\Tools\Pdf\Dompdf\ImageSourceProvider;
use Espo\Tools\Pdf\MassService;
use Espo\Tools\Pdf\Params;
use Espo\Tools\Pdf\PrinterController;
use Espo\Tools\Pdf\Result;
use Espo\Tools\Pdf\Service;
use Espo\Tools\Pdf\Template;
use GuzzleHttp\Psr7\Utils;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\StreamInterface;
use RuntimeException;

class PdfSecurityTest extends TestCase
{
    // -------------------------------------------------------------------------
    // Tools\Pdf\Service
    // -------------------------------------------------------------------------

    public function testServiceThrowsForbiddenForUnknownScopeWhenApplyAclIsTrue(): void
    {
        $em = $this->createMock(EntityManager::class);
        $em->expects($this->never())->method('hasRepository');
        $em->expects($this->never())->method('getEntityById');
        $em->expects($this->never())->method('getRDBRepositoryByClass');

        $acl = $this->createMock(Acl::class);
        $acl->method('tryCheck')->willReturnMap([
            [TemplateEntity::ENTITY_TYPE, Table::ACTION_READ, true],
            ['NonExistentScope', Table::ACTION_READ, false],
        ]);

        $service = $this->createPdfService($em, $acl);

        $this->expectException(Forbidden::class);

        $service->generate('NonExistentScope', 'id-1', 'tpl-1');
    }

    public function testServiceThrowsNotFoundForUnknownScopeWhenApplyAclIsFalse(): void
    {
        $em = $this->createMock(EntityManager::class);
        $em->method('hasRepository')->with('NonExistentScope')->willReturn(false);
        $em->expects($this->never())->method('getEntityById');
        $em->expects($this->never())->method('getRDBRepositoryByClass');

        $acl = $this->createMock(Acl::class);
        $acl->expects($this->never())->method('tryCheck');

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')->willReturn(null);

        $service = $this->createPdfService($em, $acl, $metadata);

        $this->expectException(NotFound::class);

        $service->generate('NonExistentScope', 'id-1', 'tpl-1', Params::create()->withAcl(false));
    }

    public function testServiceRejectsNonEntitySkipRebuildAndNonRdbScopes(): void
    {
        // Case 1: scope exists in ORM but scopes.<type>.entity is falsy.
        $em1 = $this->createMock(EntityManager::class);
        $this->configureValidRdbEntity($em1, 'FakeScope');
        $em1->expects($this->never())->method('getEntityById');
        $em1->expects($this->never())->method('getRDBRepositoryByClass');

        $acl1 = $this->createMock(Acl::class);
        $acl1->method('tryCheck')->willReturn(true);

        $meta1 = $this->createMock(Metadata::class);
        $meta1->method('get')->willReturn(false);

        $service1 = $this->createPdfService($em1, $acl1, $meta1);

        try {
            $service1->generate('FakeScope', 'id-1', 'tpl-1');
            $this->fail('Expected NotFound for non-entity scope.');
        } catch (NotFound $e) {
            $this->assertSame('Entity type not found.', $e->getMessage());
        }

        // Case 2: skipRebuild entity (e.g. join table / virtual ORM entity).
        $defs2 = $this->createMock(Defs::class);
        $defs2->method('tryGetEntity')
            ->with('EntityTeam')
            ->willReturn(EntityDefs::fromRaw(['skipRebuild' => true], 'EntityTeam'));

        $em2 = $this->createMock(EntityManager::class);
        $em2->method('hasRepository')->with('EntityTeam')->willReturn(true);
        $em2->method('getDefs')->willReturn($defs2);
        $em2->method('getRepository')->with('EntityTeam')->willReturn($this->createMock(RDBRepository::class));
        $em2->expects($this->never())->method('getEntityById');
        $em2->expects($this->never())->method('getRDBRepositoryByClass');

        $service2 = $this->createPdfService($em2, $acl1, $this->createMetadataForValidEntity('EntityTeam'));

        try {
            $service2->generate('EntityTeam', 'id-1', 'tpl-1');
            $this->fail('Expected NotFound for skipRebuild scope.');
        } catch (NotFound $e) {
            $this->assertSame('Entity type not found.', $e->getMessage());
        }

        // Case 3: non-RDB repository.
        $defs3 = $this->createMock(Defs::class);
        $defs3->method('tryGetEntity')
            ->with('Settings')
            ->willReturn(EntityDefs::fromRaw([], 'Settings'));

        $em3 = $this->createMock(EntityManager::class);
        $em3->method('hasRepository')->with('Settings')->willReturn(true);
        $em3->method('getDefs')->willReturn($defs3);
        $em3->method('getRepository')->with('Settings')->willReturn($this->createMock(Repository::class));
        $em3->expects($this->never())->method('getEntityById');
        $em3->expects($this->never())->method('getRDBRepositoryByClass');

        $service3 = $this->createPdfService($em3, $acl1, $this->createMetadataForValidEntity('Settings'));

        try {
            $service3->generate('Settings', 'id-1', 'tpl-1');
            $this->fail('Expected NotFound for non-RDB scope.');
        } catch (NotFound $e) {
            $this->assertSame('Entity type not found.', $e->getMessage());
        }
    }

    public function testServiceChecksScopeAclBeforeEntityLookupToPreventExistenceOracle(): void
    {
        $em = $this->createMock(EntityManager::class);
        $em->expects($this->never())->method('hasRepository');
        $em->expects($this->never())->method('getEntityById');
        $em->expects($this->never())->method('getRDBRepositoryByClass');

        $acl = $this->createMock(Acl::class);
        $acl->method('tryCheck')->willReturnMap([
            ['Account', Table::ACTION_READ, false],
            [TemplateEntity::ENTITY_TYPE, Table::ACTION_READ, true],
        ]);

        $service = $this->createPdfService($em, $acl);

        $this->expectException(Forbidden::class);

        $service->generate('Account', 'non-existent-id', 'tpl-1');
    }

    public function testServiceChecksTemplateScopeAclBeforeLoadingRecords(): void
    {
        $em = $this->createMock(EntityManager::class);
        $em->expects($this->never())->method('hasRepository');
        $em->expects($this->never())->method('getEntityById');
        $em->expects($this->never())->method('getRDBRepositoryByClass');

        $acl = $this->createMock(Acl::class);
        $acl->method('tryCheck')->willReturnMap([
            ['Account', Table::ACTION_READ, true],
            [TemplateEntity::ENTITY_TYPE, Table::ACTION_READ, false],
        ]);

        $service = $this->createPdfService($em, $acl);

        $this->expectException(Forbidden::class);

        $service->generate('Account', 'acc-1', 'tpl-1');
    }

    public function testServiceChecksTemplateReadAclBeforeCheckingIsActiveAndBeforeEntityLookup(): void
    {
        $template = $this->createMock(TemplateEntity::class);
        $template->method('isActive')->willReturn(false);

        $tplRepo = $this->createMock(RDBRepository::class);
        $tplRepo->method('getById')->with('tpl-secret')->willReturn($template);

        $em = $this->createMock(EntityManager::class);
        $this->configureValidRdbEntity($em, 'Account');
        $em->expects($this->never())->method('getEntityById');
        $em->method('getRDBRepositoryByClass')->with(TemplateEntity::class)->willReturn($tplRepo);

        $acl = $this->createMock(Acl::class);
        $acl->method('tryCheck')->willReturnCallback(
            static fn (string|Entity $subject): bool => $subject !== $template
        );

        $service = $this->createPdfService($em, $acl, $this->createMetadataForValidEntity('Account'));

        try {
            $service->generate('Account', 'acc-1', 'tpl-secret');
            $this->fail('Expected Forbidden for unreadable inactive template.');
        } catch (Forbidden $e) {
            $this->assertSame('No access to template.', $e->getMessage());
        }
    }

    public function testServiceValidatesTemplateExistenceActiveAndTargetTypeBeforeEntityLookup(): void
    {
        $acl = $this->createMock(Acl::class);
        $acl->method('tryCheck')->willReturn(true);

        // Case 1: Missing template throws NotFound without looking up target entity.
        $tplRepoMissing = $this->createMock(RDBRepository::class);
        $tplRepoMissing->method('getById')->with('tpl-missing')->willReturn(null);

        $emMissing = $this->createMock(EntityManager::class);
        $this->configureValidRdbEntity($emMissing, 'Account');
        $emMissing->method('getRDBRepositoryByClass')->with(TemplateEntity::class)->willReturn($tplRepoMissing);
        $emMissing->expects($this->never())->method('getEntityById');

        $scMissing = $this->createMock(ServiceContainer::class);
        $scMissing->expects($this->never())->method('get');

        $serviceMissing = $this->createPdfService(
            $emMissing,
            $acl,
            $this->createMetadataForValidEntity('Account'),
            $scMissing
        );

        try {
            $serviceMissing->generate('Account', 'acc-probe', 'tpl-missing');
            $this->fail('Expected NotFound for missing template.');
        } catch (NotFound) {
            $this->addToAssertionCount(1);
        }

        // Case 2: Inactive template throws Forbidden without looking up target entity.
        $inactiveTemplate = $this->createMock(TemplateEntity::class);
        $inactiveTemplate->method('isActive')->willReturn(false);
        $inactiveTemplate->method('getTargetEntityType')->willReturn('Account');

        $tplRepoInactive = $this->createMock(RDBRepository::class);
        $tplRepoInactive->method('getById')->with('tpl-inactive')->willReturn($inactiveTemplate);

        $emInactive = $this->createMock(EntityManager::class);
        $this->configureValidRdbEntity($emInactive, 'Account');
        $emInactive->method('getRDBRepositoryByClass')->with(TemplateEntity::class)->willReturn($tplRepoInactive);
        $emInactive->expects($this->never())->method('getEntityById');

        $scInactive = $this->createMock(ServiceContainer::class);
        $scInactive->expects($this->never())->method('get');

        $serviceInactive = $this->createPdfService(
            $emInactive,
            $acl,
            $this->createMetadataForValidEntity('Account'),
            $scInactive
        );

        try {
            $serviceInactive->generate('Account', 'acc-probe', 'tpl-inactive');
            $this->fail('Expected Forbidden for inactive template.');
        } catch (Forbidden $e) {
            $this->assertSame('Template is not active.', $e->getMessage());
        }

        // Case 3: Mismatched targetEntityType throws Error without looking up target entity or loading service.
        $mismatchedTemplate = $this->createMock(TemplateEntity::class);
        $mismatchedTemplate->method('isActive')->willReturn(true);
        $mismatchedTemplate->method('getTargetEntityType')->willReturn('Invoice');

        $tplRepoMismatch = $this->createMock(RDBRepository::class);
        $tplRepoMismatch->method('getById')->with('tpl-invoice')->willReturn($mismatchedTemplate);

        $emMismatch = $this->createMock(EntityManager::class);
        $this->configureValidRdbEntity($emMismatch, 'Account');
        $emMismatch->method('getRDBRepositoryByClass')->with(TemplateEntity::class)->willReturn($tplRepoMismatch);
        $emMismatch->expects($this->never())->method('getEntityById');

        $scMismatch = $this->createMock(ServiceContainer::class);
        $scMismatch->expects($this->never())->method('get');

        $serviceMismatch = $this->createPdfService(
            $emMismatch,
            $acl,
            $this->createMetadataForValidEntity('Account'),
            $scMismatch
        );

        try {
            $serviceMismatch->generate('Account', 'acc-probe', 'tpl-invoice');
            $this->fail('Expected Error for mismatched template targetEntityType.');
        } catch (Error $e) {
            $this->assertSame('Not matching entity types.', $e->getMessage());
        }
    }

    public function testServicePrepareFilenameDoesNotDoubleSubstitutePlaceholderValues(): void
    {
        $entity = $this->createMock(Entity::class);
        $entity->method('getEntityType')->willReturn('Account');
        $entity->method('getAttributeList')->willReturn(['name', 'secretCode']);
        $entity->method('get')->willReturnMap([
            ['name', 'Invoice-{{secretCode}}'],
            ['secretCode', 'TOPSECRET-999'],
        ]);

        $template = $this->createMock(TemplateEntity::class);
        $template->method('isActive')->willReturn(true);
        $template->method('getTargetEntityType')->willReturn('Account');
        $template->method('getFilename')->willReturn('{{name}}');

        $tplRepo = $this->createMock(RDBRepository::class);
        $tplRepo->method('getById')->with('tpl-1')->willReturn($template);

        $em = $this->createMock(EntityManager::class);
        $this->configureValidRdbEntity($em, 'Account');
        $em->method('getEntityById')->with('Account', 'acc-1')->willReturn($entity);
        $em->method('getRDBRepositoryByClass')->with(TemplateEntity::class)->willReturn($tplRepo);

        $acl = $this->createMock(Acl::class);
        $acl->method('tryCheck')->willReturn(true);
        $acl->method('getScopeForbiddenAttributeList')->with('Account')->willReturn([]);

        $service = $this->createGeneratingPdfService($em, $acl, $this->createMetadataForValidEntity('Account'));

        $result = $service->generate('Account', 'acc-1', 'tpl-1');

        $this->assertSame('Invoice-__secretCode__.pdf', $result->getFilename());
    }

    public function testServicePrepareFilenameStripsForbiddenAndInternalAttributesWhenApplyAclIsFalse(): void
    {
        $entity = $this->createMock(Entity::class);
        $entity->method('getEntityType')->willReturn('Account');
        $entity->method('getAttributeList')->willReturn(['name', 'password', 'secretToken']);
        $entity->method('get')->willReturnMap([
            ['name', 'Acme'],
            ['password', 'S3cr3tPass!'],
            ['secretToken', 'tok-999'],
        ]);

        $template = $this->createMock(TemplateEntity::class);
        $template->method('isActive')->willReturn(true);
        $template->method('getTargetEntityType')->willReturn('Account');
        $template->method('getFilename')->willReturn('{{name}}-{{password}}-{{secretToken}}');

        $tplRepo = $this->createMock(RDBRepository::class);
        $tplRepo->method('getById')->with('tpl-1')->willReturn($template);

        $em = $this->createMock(EntityManager::class);
        $this->configureValidRdbEntity($em, 'Account');
        $em->method('getEntityById')->with('Account', 'acc-1')->willReturn($entity);
        $em->method('getRDBRepositoryByClass')->with(TemplateEntity::class)->willReturn($tplRepo);

        $acl = $this->createMock(Acl::class);
        $acl->expects($this->never())->method('getScopeForbiddenAttributeList');
        $acl->expects($this->once())
            ->method('getScopeRestrictedAttributeList')
            ->with(
                'Account',
                [
                    GlobalRestriction::TYPE_FORBIDDEN,
                    GlobalRestriction::TYPE_INTERNAL,
                    GlobalRestriction::TYPE_ONLY_ADMIN,
                ]
            )
            ->willReturn(['password', 'secretToken']);

        $service = $this->createGeneratingPdfService($em, $acl, $this->createMetadataForValidEntity('Account'));

        $result = $service->generate('Account', 'acc-1', 'tpl-1', Params::create()->withAcl(false));

        $this->assertSame('Acme-__password__-__secretToken__.pdf', $result->getFilename());
    }

    public function testServicePrepareFilenameStripsOnlyAdminAndPasswordAttributesWhenApplyAclIsFalseAndTrue(): void
    {
        // Case 1: applyAcl === false must strip GlobalRestriction::TYPE_ONLY_ADMIN (e.g. User.apiKey, User.secretKey)
        // AND any attribute whose ORM type is Entity::PASSWORD even if not listed in restrictedAttributeList.
        $userEntity = $this->createMock(Entity::class);
        $userEntity->method('getEntityType')->willReturn(User::ENTITY_TYPE);
        $userEntity->method('getAttributeList')->willReturn(['name', 'apiKey', 'secretKey', 'customSecret']);
        $userEntity->method('getAttributeType')->willReturnMap([
            ['name', Entity::VARCHAR],
            ['apiKey', Entity::VARCHAR],
            ['secretKey', Entity::VARCHAR],
            ['customSecret', Entity::PASSWORD],
        ]);
        $userEntity->method('get')->willReturnMap([
            ['name', 'Alice'],
            ['apiKey', 'API-KEY-SECRET'],
            ['secretKey', 'HMAC-SECRET-VALUE'],
            ['customSecret', 'PLAIN-PASSWORD-VALUE'],
        ]);

        $template = $this->createMock(TemplateEntity::class);
        $template->method('isActive')->willReturn(true);
        $template->method('getTargetEntityType')->willReturn(User::ENTITY_TYPE);
        $template->method('getFilename')->willReturn('{{name}}-{{apiKey}}-{{secretKey}}-{{customSecret}}');

        $tplRepo = $this->createMock(RDBRepository::class);
        $tplRepo->method('getById')->with('tpl-user')->willReturn($template);

        $em = $this->createMock(EntityManager::class);
        $this->configureValidRdbEntity($em, User::ENTITY_TYPE);
        $em->method('getEntityById')->with(User::ENTITY_TYPE, 'u-1')->willReturn($userEntity);
        $em->method('getRDBRepositoryByClass')->with(TemplateEntity::class)->willReturn($tplRepo);

        $aclNoAcl = $this->createMock(Acl::class);
        $aclNoAcl->expects($this->never())->method('getScopeForbiddenAttributeList');
        $aclNoAcl->expects($this->once())
            ->method('getScopeRestrictedAttributeList')
            ->with(
                User::ENTITY_TYPE,
                [
                    GlobalRestriction::TYPE_FORBIDDEN,
                    GlobalRestriction::TYPE_INTERNAL,
                    GlobalRestriction::TYPE_ONLY_ADMIN,
                ]
            )
            ->willReturn(['apiKey', 'secretKey']);

        $serviceNoAcl = $this->createGeneratingPdfServiceForEntityType(
            $em,
            $aclNoAcl,
            $this->createMetadataForValidEntity(User::ENTITY_TYPE),
            User::ENTITY_TYPE,
        );

        $resultNoAcl = $serviceNoAcl->generate(User::ENTITY_TYPE, 'u-1', 'tpl-user', Params::create()->withAcl(false));
        $this->assertSame('Alice-__apiKey__-__secretKey__-__customSecret__.pdf', $resultNoAcl->getFilename());

        // Case 2: applyAcl === true (even for Admin where getScopeForbiddenAttributeList returns [])
        // MUST STILL strip GlobalRestriction::TYPE_FORBIDDEN/INTERNAL/ONLY_ADMIN (e.g. User.apiKey, User.secretKey)
        // to match Htmlizer::getForbiddenAttributes(), AND skip Entity::PASSWORD attributes.
        $aclWithAcl = $this->createMock(Acl::class);
        $aclWithAcl->method('tryCheck')->willReturn(true);
        $aclWithAcl->expects($this->once())
            ->method('getScopeRestrictedAttributeList')
            ->with(
                User::ENTITY_TYPE,
                [
                    GlobalRestriction::TYPE_FORBIDDEN,
                    GlobalRestriction::TYPE_INTERNAL,
                    GlobalRestriction::TYPE_ONLY_ADMIN,
                ]
            )
            ->willReturn(['apiKey', 'secretKey']);
        $aclWithAcl->expects($this->once())
            ->method('getScopeForbiddenAttributeList')
            ->with(User::ENTITY_TYPE)
            ->willReturn([]);

        $serviceWithAcl = $this->createGeneratingPdfServiceForEntityType(
            $em,
            $aclWithAcl,
            $this->createMetadataForValidEntity(User::ENTITY_TYPE),
            User::ENTITY_TYPE,
        );

        $resultWithAcl = $serviceWithAcl->generate(User::ENTITY_TYPE, 'u-1', 'tpl-user', Params::create()->withAcl(true));
        $this->assertSame('Alice-__apiKey__-__secretKey__-__customSecret__.pdf', $resultWithAcl->getFilename());
    }

    public function testServicePrepareFilenameStripsForbiddenAttributesWhenApplyAclIsTrue(): void
    {
        $entity = $this->createMock(Entity::class);
        $entity->method('getEntityType')->willReturn('Account');
        $entity->method('getAttributeList')->willReturn(['name', 'secretField']);
        $entity->method('get')->willReturnMap([
            ['name', 'Acme'],
            ['secretField', 'CONFIDENTIAL'],
        ]);

        $template = $this->createMock(TemplateEntity::class);
        $template->method('isActive')->willReturn(true);
        $template->method('getTargetEntityType')->willReturn('Account');
        $template->method('getFilename')->willReturn('{{name}}-{{secretField}}');

        $tplRepo = $this->createMock(RDBRepository::class);
        $tplRepo->method('getById')->with('tpl-1')->willReturn($template);

        $em = $this->createMock(EntityManager::class);
        $this->configureValidRdbEntity($em, 'Account');
        $em->method('getEntityById')->with('Account', 'acc-1')->willReturn($entity);
        $em->method('getRDBRepositoryByClass')->with(TemplateEntity::class)->willReturn($tplRepo);

        $acl = $this->createMock(Acl::class);
        $acl->method('tryCheck')->willReturn(true);
        $acl->expects($this->once())
            ->method('getScopeRestrictedAttributeList')
            ->with(
                'Account',
                [
                    GlobalRestriction::TYPE_FORBIDDEN,
                    GlobalRestriction::TYPE_INTERNAL,
                    GlobalRestriction::TYPE_ONLY_ADMIN,
                ]
            )
            ->willReturn([]);
        $acl->expects($this->once())
            ->method('getScopeForbiddenAttributeList')
            ->with('Account')
            ->willReturn(['secretField']);

        $service = $this->createGeneratingPdfService($em, $acl, $this->createMetadataForValidEntity('Account'));

        $result = $service->generate('Account', 'acc-1', 'tpl-1', Params::create()->withAcl(true));

        $this->assertSame('Acme-__secretField__.pdf', $result->getFilename());
    }

    // -------------------------------------------------------------------------
    // Tools\Pdf\MassService
    // -------------------------------------------------------------------------

    public function testMassServiceRejectsInactiveTemplate(): void
    {
        $template = $this->createMock(TemplateEntity::class);
        $template->method('isActive')->willReturn(false);
        $template->method('getTargetEntityType')->willReturn('Account');

        $em = $this->createMock(EntityManager::class);
        $this->configureValidRdbEntity($em, 'Account');
        $em->method('getEntityById')->with(TemplateEntity::ENTITY_TYPE, 'tpl-inactive')->willReturn($template);

        $acl = $this->createMock(Acl::class);
        $acl->method('tryCheck')->willReturn(true);

        $massService = $this->createMassService($em, $acl, $this->createMetadataForValidEntity('Account'));

        $this->expectException(Forbidden::class);

        $massService->generate('Account', ['acc-1'], 'tpl-inactive');
    }

    public function testMassServiceRejectsMismatchedTemplateEntityType(): void
    {
        $template = $this->createMock(TemplateEntity::class);
        $template->method('isActive')->willReturn(true);
        $template->method('getTargetEntityType')->willReturn('Invoice');

        $em = $this->createMock(EntityManager::class);
        $this->configureValidRdbEntity($em, 'Account');
        $em->method('getEntityById')->with(TemplateEntity::ENTITY_TYPE, 'tpl-invoice')->willReturn($template);

        $acl = $this->createMock(Acl::class);
        $acl->method('tryCheck')->willReturn(true);

        $massService = $this->createMassService($em, $acl, $this->createMetadataForValidEntity('Account'));

        $this->expectException(Error::class);

        $massService->generate('Account', ['acc-1'], 'tpl-invoice');
    }

    public function testMassServiceChecksScopeAclBeforeEntityValidationAndMaxCount(): void
    {
        $em = $this->createMock(EntityManager::class);
        $em->expects($this->never())->method('hasRepository');
        $em->expects($this->never())->method('getEntityById');

        $config = $this->createMock(Config::class);
        $config->expects($this->never())->method('get');

        $acl = $this->createMock(Acl::class);
        $acl->method('tryCheck')->willReturnMap([
            [TemplateEntity::ENTITY_TYPE, Table::ACTION_READ, true],
            ['UnknownScope', Table::ACTION_READ, false],
        ]);

        $massService = $this->createMassService($em, $acl, null, $config);

        $this->expectException(Forbidden::class);

        $massService->generate('UnknownScope', ['1', '2', '3'], 'tpl-1', true);
    }

    public function testMassServiceRejectsEmptyOrMalformedIdListAndInvalidEntityType(): void
    {
        $em = $this->createMock(EntityManager::class);
        $em->method('hasRepository')->willReturnMap([
            ['Account', true],
            ['BadScope', false],
        ]);

        $acl = $this->createMock(Acl::class);
        $acl->method('tryCheck')->willReturnMap([
            [TemplateEntity::ENTITY_TYPE, Table::ACTION_READ, true],
            ['Account', Table::ACTION_READ, true],
            ['BadScope', Table::ACTION_READ, false],
        ]);

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')->willReturn(null);

        $massService = $this->createMassService($em, $acl, $metadata);

        // With ACL enabled, unknown/forbidden scope uniformly throws Forbidden.
        try {
            $massService->generate('BadScope', ['acc-1'], 'tpl-1', true);
            $this->fail('Expected Forbidden for BadScope with withAcl=true.');
        } catch (Forbidden) {
            $this->addToAssertionCount(1);
        }

        // With ACL disabled, unknown scope throws NotFound.
        try {
            $massService->generate('BadScope', ['acc-1'], 'tpl-1', false);
            $this->fail('Expected NotFound for BadScope with withAcl=false.');
        } catch (NotFound $e) {
            $this->assertSame('Entity type not found.', $e->getMessage());
        }

        $badRequestCases = [
            [' Account ', ['acc-1'], 'tpl-1'],
            ['Account', [], 'tpl-1'],
            ['Account', [''], 'tpl-1'],
            ['Account', [' acc-1 '], 'tpl-1'],
            ['Account', ['k' => 'acc-1'], 'tpl-1'],
            ['Account', [123], 'tpl-1'],
            ['Account', ['acc-1'], ' '],
        ];

        foreach ($badRequestCases as [$entityType, $idList, $templateId]) {
            try {
                /** @phpstan-ignore-next-line argument.type */
                $massService->generate($entityType, $idList, $templateId);
                $this->fail("Expected BadRequest for entityType='{$entityType}'.");
            } catch (BadRequest) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testMassServiceRejectsNonEntitySkipRebuildAndNonRdbScopes(): void
    {
        $acl = $this->createMock(Acl::class);
        $acl->method('tryCheck')->willReturn(true);

        // Case 1: non-entity scope.
        $em1 = $this->createMock(EntityManager::class);
        $this->configureValidRdbEntity($em1, 'FakeScope');
        $em1->expects($this->never())->method('getEntityById');
        $em1->expects($this->never())->method('getRDBRepository');

        $meta1 = $this->createMock(Metadata::class);
        $meta1->method('get')->willReturn(false);

        $mass1 = $this->createMassService($em1, $acl, $meta1);

        try {
            $mass1->generate('FakeScope', ['id-1'], 'tpl-1');
            $this->fail('Expected NotFound for non-entity scope.');
        } catch (NotFound $e) {
            $this->assertSame('Entity type not found.', $e->getMessage());
        }

        // Case 2: skipRebuild scope.
        $defs2 = $this->createMock(Defs::class);
        $defs2->method('tryGetEntity')
            ->with('EntityTeam')
            ->willReturn(EntityDefs::fromRaw(['skipRebuild' => true], 'EntityTeam'));

        $em2 = $this->createMock(EntityManager::class);
        $em2->method('hasRepository')->with('EntityTeam')->willReturn(true);
        $em2->method('getDefs')->willReturn($defs2);
        $em2->method('getRepository')->with('EntityTeam')->willReturn($this->createMock(RDBRepository::class));
        $em2->expects($this->never())->method('getEntityById');
        $em2->expects($this->never())->method('getRDBRepository');

        $mass2 = $this->createMassService($em2, $acl, $this->createMetadataForValidEntity('EntityTeam'));

        try {
            $mass2->generate('EntityTeam', ['id-1'], 'tpl-1');
            $this->fail('Expected NotFound for skipRebuild scope.');
        } catch (NotFound $e) {
            $this->assertSame('Entity type not found.', $e->getMessage());
        }

        // Case 3: non-RDB repository.
        $defs3 = $this->createMock(Defs::class);
        $defs3->method('tryGetEntity')
            ->with('Settings')
            ->willReturn(EntityDefs::fromRaw([], 'Settings'));

        $em3 = $this->createMock(EntityManager::class);
        $em3->method('hasRepository')->with('Settings')->willReturn(true);
        $em3->method('getDefs')->willReturn($defs3);
        $em3->method('getRepository')->with('Settings')->willReturn($this->createMock(Repository::class));
        $em3->expects($this->never())->method('getEntityById');
        $em3->expects($this->never())->method('getRDBRepository');

        $mass3 = $this->createMassService($em3, $acl, $this->createMetadataForValidEntity('Settings'));

        try {
            $mass3->generate('Settings', ['id-1'], 'tpl-1');
            $this->fail('Expected NotFound for non-RDB scope.');
        } catch (NotFound $e) {
            $this->assertSame('Entity type not found.', $e->getMessage());
        }
    }

    public function testMassServiceThrowsNotFoundWhenAllEntitiesAreFilteredOutBeforePrinting(): void
    {
        $template = $this->createMock(TemplateEntity::class);
        $template->method('isActive')->willReturn(true);
        $template->method('getTargetEntityType')->willReturn('Account');

        $deniedEntity = $this->createMock(Entity::class);
        $deniedEntity->method('getId')->willReturn('acc-denied');

        $rdbSelectBuilder = $this->createMock(RDBSelectBuilder::class);
        $rdbSelectBuilder->method('where')->willReturnSelf();
        $rdbSelectBuilder->method('find')->willReturn(
            new EntityCollection([$deniedEntity], 'Account')
        );

        $repo = $this->createMock(RDBRepository::class);
        $repo->method('clone')->willReturn($rdbSelectBuilder);

        $em = $this->createMock(EntityManager::class);
        $this->configureValidRdbEntity($em, 'Account', $repo);
        $em->method('getEntityById')->with(TemplateEntity::ENTITY_TYPE, 'tpl-1')->willReturn($template);
        $em->method('getRDBRepository')->with('Account')->willReturn($repo);
        $em->expects($this->never())->method('saveEntity');

        $acl = $this->createMock(Acl::class);
        $acl->method('tryCheck')->willReturnCallback(
            static fn (string|Entity $subject): bool => $subject !== $deniedEntity
        );

        $recordService = $this->createMock(RecordService::class);
        $recordService->expects($this->never())->method('loadAdditionalFields');

        $serviceContainer = $this->createMock(ServiceContainer::class);
        $serviceContainer->method('get')->with('Account')->willReturn($recordService);

        $selectBuilder = $this->createMock(SelectBuilder::class);
        $selectBuilder->method('from')->willReturnSelf();
        $selectBuilder->method('withAccessControlFilter')->willReturnSelf();
        $selectBuilder->method('build')->willReturn($this->createMock(Select::class));

        $selectBuilderFactory = $this->createMock(SelectBuilderFactory::class);
        $selectBuilderFactory->method('create')->willReturn($selectBuilder);

        $builder = $this->createMock(Builder::class);
        $builder->expects($this->never())->method('build');

        $massService = new MassService(
            $serviceContainer,
            $this->createMock(Config::class),
            $em,
            $acl,
            $this->createMock(DataLoaderManager::class),
            $selectBuilderFactory,
            $builder,
            $this->createMock(Language::class),
            $this->createMock(JobSchedulerFactory::class),
            $this->createMock(FileStorageManager::class),
            $this->createMetadataForValidEntity('Account'),
        );

        $this->expectException(NotFound::class);
        $this->expectExceptionMessage('No accessible records found.');

        $massService->generate('Account', ['acc-denied'], 'tpl-1');
    }

    public function testMassServiceFiltersOutEntitiesFailingEntityReadAclAndCleansOrphanAttachmentOnPutStreamFailure(): void
    {
        $template = $this->createMock(TemplateEntity::class);
        $template->method('isActive')->willReturn(true);
        $template->method('getTargetEntityType')->willReturn('Account');

        $allowedEntity = $this->createMock(Entity::class);
        $allowedEntity->method('getId')->willReturn('acc-allowed');

        $deniedEntity = $this->createMock(Entity::class);
        $deniedEntity->method('getId')->willReturn('acc-denied');

        $attachment = $this->createMock(Attachment::class);
        $attachment->method('getId')->willReturn('att-orphan-1');
        $attachment->method('setName')->willReturnSelf();
        $attachment->method('setType')->willReturnSelf();
        $attachment->method('setRole')->willReturnSelf();
        $attachment->method('setSize')->willReturnSelf();

        $rdbSelectBuilder = $this->createMock(RDBSelectBuilder::class);
        $rdbSelectBuilder->expects($this->once())
            ->method('where')
            ->with([Attribute::ID => ['acc-allowed', 'acc-denied']])
            ->willReturnSelf();
        $rdbSelectBuilder->method('find')->willReturn(
            new EntityCollection([$allowedEntity, $deniedEntity], 'Account')
        );

        $repo = $this->createMock(RDBRepository::class);
        $repo->method('clone')->willReturn($rdbSelectBuilder);

        $em = $this->createMock(EntityManager::class);
        $this->configureValidRdbEntity($em, 'Account', $repo);
        $em->method('getEntityById')->with(TemplateEntity::ENTITY_TYPE, 'tpl-1')->willReturn($template);
        $em->method('getRDBRepository')->with('Account')->willReturn($repo);
        $em->method('getNewEntity')->with(Attachment::ENTITY_TYPE)->willReturn($attachment);
        $em->expects($this->once())->method('saveEntity')->with($attachment);
        $em->expects($this->once())->method('removeEntity')->with($attachment);

        $acl = $this->createMock(Acl::class);
        $acl->method('tryCheck')->willReturnCallback(
            static fn (string|Entity $subject): bool => $subject !== $deniedEntity
        );

        $recordService = $this->createMock(RecordService::class);
        $recordService->expects($this->once())->method('loadAdditionalFields')->with($allowedEntity);

        $serviceContainer = $this->createMock(ServiceContainer::class);
        $serviceContainer->method('get')->with('Account')->willReturn($recordService);

        $selectBuilder = $this->createMock(SelectBuilder::class);
        $selectBuilder->method('from')->willReturnSelf();
        $selectBuilder->method('withAccessControlFilter')->willReturnSelf();
        $selectBuilder->method('build')->willReturn($this->createMock(Select::class));

        $selectBuilderFactory = $this->createMock(SelectBuilderFactory::class);
        $selectBuilderFactory->method('create')->willReturn($selectBuilder);

        $dataLoaderManager = $this->createMock(DataLoaderManager::class);
        $dataLoaderManager->expects($this->once())
            ->method('load')
            ->with($allowedEntity, $this->anything())
            ->willReturn(Data::create());

        $stream = $this->createMock(StreamInterface::class);
        $stream->method('getSize')->willReturn(128);
        $stream->expects($this->once())->method('close');

        $contents = $this->createMock(Contents::class);
        $contents->expects($this->once())->method('getStream')->willReturn($stream);

        /** @var ?EntityCollection<Entity> $capturedCollection */
        $capturedCollection = null;
        $printer = $this->createMock(PrinterController::class);
        $printer->expects($this->once())
            ->method('printCollection')
            ->willReturnCallback(function (EntityCollection $col) use (&$capturedCollection, $contents): Contents {
                $capturedCollection = $col;

                return $contents;
            });

        $builder = $this->createMock(Builder::class);
        $builder->method('setTemplate')->willReturnSelf();
        $builder->method('setEngine')->willReturnSelf();
        $builder->method('build')->willReturn($printer);

        $language = $this->createMock(Language::class);
        $language->method('translateLabel')->willReturn('Accounts');

        $fileStorageManager = $this->createMock(FileStorageManager::class);
        $fileStorageManager->expects($this->once())
            ->method('putStream')
            ->with($attachment, $stream)
            ->willThrowException(new RuntimeException('Storage disk full'));

        $jobSchedulerFactory = $this->createMock(JobSchedulerFactory::class);
        $jobSchedulerFactory->expects($this->never())->method('create');

        $massService = new MassService(
            $serviceContainer,
            $this->createMock(Config::class),
            $em,
            $acl,
            $dataLoaderManager,
            $selectBuilderFactory,
            $builder,
            $language,
            $jobSchedulerFactory,
            $fileStorageManager,
            $this->createMetadataForValidEntity('Account'),
        );

        try {
            $massService->generate('Account', ['acc-allowed', 'acc-allowed', 'acc-denied'], 'tpl-1');
            $this->fail('Expected RuntimeException from putStream.');
        } catch (RuntimeException $e) {
            $this->assertSame('Storage disk full', $e->getMessage());
            $this->assertNotNull($capturedCollection);
            $this->assertCount(1, $capturedCollection);
            $this->assertSame($allowedEntity, $capturedCollection[0]);
        }
    }

    public function testMassServiceCleansOrphanAttachmentAndClosesStreamOnJobScheduleFailure(): void
    {
        $template = $this->createMock(TemplateEntity::class);
        $template->method('isActive')->willReturn(true);
        $template->method('getTargetEntityType')->willReturn('Account');

        $entity = $this->createMock(Entity::class);
        $entity->method('getId')->willReturn('acc-1');

        $attachment = $this->createMock(Attachment::class);
        $attachment->method('getId')->willReturn('att-orphan-sched');
        $attachment->method('setName')->willReturnSelf();
        $attachment->method('setType')->willReturnSelf();
        $attachment->method('setRole')->willReturnSelf();
        $attachment->method('setSize')->willReturnSelf();

        $rdbSelectBuilder = $this->createMock(RDBSelectBuilder::class);
        $rdbSelectBuilder->method('where')->willReturnSelf();
        $rdbSelectBuilder->method('find')->willReturn(new EntityCollection([$entity], 'Account'));

        $repo = $this->createMock(RDBRepository::class);
        $repo->method('clone')->willReturn($rdbSelectBuilder);

        $em = $this->createMock(EntityManager::class);
        $this->configureValidRdbEntity($em, 'Account', $repo);
        $em->method('getEntityById')->with(TemplateEntity::ENTITY_TYPE, 'tpl-1')->willReturn($template);
        $em->method('getRDBRepository')->with('Account')->willReturn($repo);
        $em->method('getNewEntity')->with(Attachment::ENTITY_TYPE)->willReturn($attachment);
        $em->expects($this->once())->method('saveEntity')->with($attachment);
        $em->expects($this->once())->method('removeEntity')->with($attachment);

        $acl = $this->createMock(Acl::class);
        $acl->method('tryCheck')->willReturn(true);

        $serviceContainer = $this->createMock(ServiceContainer::class);
        $serviceContainer->method('get')->with('Account')->willReturn($this->createMock(RecordService::class));

        $selectBuilder = $this->createMock(SelectBuilder::class);
        $selectBuilder->method('from')->willReturnSelf();
        $selectBuilder->method('withAccessControlFilter')->willReturnSelf();
        $selectBuilder->method('build')->willReturn($this->createMock(Select::class));

        $selectBuilderFactory = $this->createMock(SelectBuilderFactory::class);
        $selectBuilderFactory->method('create')->willReturn($selectBuilder);

        $dataLoaderManager = $this->createMock(DataLoaderManager::class);
        $dataLoaderManager->method('load')->willReturn(Data::create());

        $stream = $this->createMock(StreamInterface::class);
        $stream->method('getSize')->willReturn(256);
        $stream->expects($this->once())->method('close');

        $contents = $this->createMock(Contents::class);
        $contents->expects($this->once())->method('getStream')->willReturn($stream);

        $printer = $this->createMock(PrinterController::class);
        $printer->method('printCollection')->willReturn($contents);

        $builder = $this->createMock(Builder::class);
        $builder->method('setTemplate')->willReturnSelf();
        $builder->method('setEngine')->willReturnSelf();
        $builder->method('build')->willReturn($printer);

        $language = $this->createMock(Language::class);
        $language->method('translateLabel')->willReturn('Accounts');

        $fileStorageManager = $this->createMock(FileStorageManager::class);
        $fileStorageManager->expects($this->once())->method('putStream')->with($attachment, $stream);

        $jobScheduler = $this->createMock(JobScheduler::class);
        $jobScheduler->method('setClassName')->willReturnSelf();
        $jobScheduler->method('setData')->willReturnSelf();
        $jobScheduler->method('setTime')->willReturnSelf();
        $jobScheduler->method('setQueue')->willReturnSelf();
        $jobScheduler->expects($this->once())
            ->method('schedule')
            ->willThrowException(new RuntimeException('Job queue failure'));

        $jobSchedulerFactory = $this->createMock(JobSchedulerFactory::class);
        $jobSchedulerFactory->expects($this->once())->method('create')->willReturn($jobScheduler);

        $massService = new MassService(
            $serviceContainer,
            $this->createMock(Config::class),
            $em,
            $acl,
            $dataLoaderManager,
            $selectBuilderFactory,
            $builder,
            $language,
            $jobSchedulerFactory,
            $fileStorageManager,
            $this->createMetadataForValidEntity('Account'),
        );

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Job queue failure');

        $massService->generate('Account', ['acc-1'], 'tpl-1');
    }

    public function testMassServiceHappyPathCallsGetStreamOnceAndClosesStream(): void
    {
        $template = $this->createMock(TemplateEntity::class);
        $template->method('isActive')->willReturn(true);
        $template->method('getTargetEntityType')->willReturn('Account');

        $entity = $this->createMock(Entity::class);
        $entity->method('getId')->willReturn('acc-1');

        $attachment = $this->createMock(Attachment::class);
        $attachment->method('getId')->willReturn('att-ok-1');
        $attachment->method('setName')->willReturnSelf();
        $attachment->method('setType')->willReturnSelf();
        $attachment->method('setRole')->willReturnSelf();
        $attachment->method('setSize')->willReturnSelf();

        $rdbSelectBuilder = $this->createMock(RDBSelectBuilder::class);
        $rdbSelectBuilder->method('where')->willReturnSelf();
        $rdbSelectBuilder->method('find')->willReturn(new EntityCollection([$entity], 'Account'));

        $repo = $this->createMock(RDBRepository::class);
        $repo->method('clone')->willReturn($rdbSelectBuilder);

        $em = $this->createMock(EntityManager::class);
        $this->configureValidRdbEntity($em, 'Account', $repo);
        $em->method('getEntityById')->with(TemplateEntity::ENTITY_TYPE, 'tpl-1')->willReturn($template);
        $em->method('getRDBRepository')->with('Account')->willReturn($repo);
        $em->method('getNewEntity')->with(Attachment::ENTITY_TYPE)->willReturn($attachment);
        $em->expects($this->once())->method('saveEntity')->with($attachment);
        $em->expects($this->never())->method('removeEntity');

        $acl = $this->createMock(Acl::class);
        $acl->method('tryCheck')->willReturn(true);

        $serviceContainer = $this->createMock(ServiceContainer::class);
        $serviceContainer->method('get')->with('Account')->willReturn($this->createMock(RecordService::class));

        $selectBuilder = $this->createMock(SelectBuilder::class);
        $selectBuilder->method('from')->willReturnSelf();
        $selectBuilder->method('withAccessControlFilter')->willReturnSelf();
        $selectBuilder->method('build')->willReturn($this->createMock(Select::class));

        $selectBuilderFactory = $this->createMock(SelectBuilderFactory::class);
        $selectBuilderFactory->method('create')->willReturn($selectBuilder);

        $dataLoaderManager = $this->createMock(DataLoaderManager::class);
        $dataLoaderManager->method('load')->willReturn(Data::create());

        $stream = $this->createMock(StreamInterface::class);
        $stream->method('getSize')->willReturn(512);
        $stream->expects($this->once())->method('close');

        $contents = $this->createMock(Contents::class);
        $contents->expects($this->once())->method('getStream')->willReturn($stream);

        $printer = $this->createMock(PrinterController::class);
        $printer->method('printCollection')->willReturn($contents);

        $builder = $this->createMock(Builder::class);
        $builder->method('setTemplate')->willReturnSelf();
        $builder->method('setEngine')->willReturnSelf();
        $builder->method('build')->willReturn($printer);

        $language = $this->createMock(Language::class);
        $language->method('translateLabel')->willReturn('Accounts');

        $fileStorageManager = $this->createMock(FileStorageManager::class);
        $fileStorageManager->expects($this->once())->method('putStream')->with($attachment, $stream);

        $jobScheduler = $this->createMock(JobScheduler::class);
        $jobScheduler->method('setClassName')->willReturnSelf();
        $jobScheduler->method('setData')->willReturnSelf();
        $jobScheduler->method('setTime')->willReturnSelf();
        $jobScheduler->method('setQueue')->willReturnSelf();
        $jobScheduler->expects($this->once())->method('schedule');

        $jobSchedulerFactory = $this->createMock(JobSchedulerFactory::class);
        $jobSchedulerFactory->expects($this->once())->method('create')->willReturn($jobScheduler);

        $massService = new MassService(
            $serviceContainer,
            $this->createMock(Config::class),
            $em,
            $acl,
            $dataLoaderManager,
            $selectBuilderFactory,
            $builder,
            $language,
            $jobSchedulerFactory,
            $fileStorageManager,
            $this->createMetadataForValidEntity('Account'),
        );

        $this->assertSame('att-ok-1', $massService->generate('Account', ['acc-1'], 'tpl-1'));
    }

    // -------------------------------------------------------------------------
    // Controllers\Pdf & EntryPoints\Pdf
    // -------------------------------------------------------------------------

    public function testControllerMassPrintChecksAclBeforeIteratingIdListElements(): void
    {
        $massService = $this->createMock(MassService::class);
        $massService->expects($this->never())->method('generate');

        $acl = $this->createMock(Acl::class);
        $acl->method('tryCheck')->willReturn(false);

        $request = $this->createMock(Request::class);
        $request->method('getParsedBody')->willReturn((object) [
            'entityType' => 'Account',
            'templateId' => 'tpl-1',
            'idList' => [123],
        ]);

        $controller = new PdfController($massService, $acl);

        $this->expectException(Forbidden::class);

        $controller->postActionMassPrint($request);
    }

    public function testControllerMassPrintRejectsNonStringEntityTypeTemplateIdAndMalformedIdList(): void
    {
        $massService = $this->createMock(MassService::class);
        $massService->expects($this->never())->method('generate');

        $acl = $this->createMock(Acl::class);
        $acl->method('tryCheck')->willReturn(true);

        $controller = new PdfController($massService, $acl);

        $payloads = [
            (object) ['entityType' => ['Account'], 'templateId' => 'tpl-1', 'idList' => ['1']],
            (object) ['entityType' => ' Account ', 'templateId' => 'tpl-1', 'idList' => ['1']],
            (object) ['entityType' => 'Account', 'templateId' => 123, 'idList' => ['1']],
            (object) ['entityType' => 'Account', 'templateId' => ' tpl-1 ', 'idList' => ['1']],
            (object) ['entityType' => 'Account', 'templateId' => 'tpl-1', 'idList' => [123]],
            (object) ['entityType' => 'Account', 'templateId' => 'tpl-1', 'idList' => ['']],
            (object) ['entityType' => 'Account', 'templateId' => 'tpl-1', 'idList' => ['a' => '1']],
        ];

        foreach ($payloads as $idx => $body) {
            $request = $this->createMock(Request::class);
            $request->method('getParsedBody')->willReturn($body);

            $caught = false;

            try {
                $controller->postActionMassPrint($request);
            } catch (BadRequest) {
                $caught = true;
            }

            $this->assertTrue($caught, "Expected BadRequest for controller payload #{$idx}.");
        }
    }

    public function testEntryPointPdfCallsServiceBeforeEntityManagerToAvoidPreAclOracle(): void
    {
        $em = $this->createMock(CoreEntityManager::class);
        $em->expects($this->never())->method('getEntityById');

        $service = $this->createMock(Service::class);
        $service->expects($this->once())
            ->method('generate')
            ->with('Account', 'secret-id', 'secret-tpl')
            ->willThrowException(new Forbidden('No access.'));

        $request = $this->createMock(Request::class);
        $request->method('getQueryParam')->willReturnMap([
            ['entityId', 'secret-id'],
            ['entityType', 'Account'],
            ['templateId', 'secret-tpl'],
        ]);

        $response = $this->createMock(Response::class);

        $entryPoint = new PdfEntryPoint($em, $service, $this->createMock(Acl::class));

        $this->expectException(Forbidden::class);

        $entryPoint->run($request, $response);
    }

    public function testEntryPointPdfRejectsWhitespaceOnlyOrUntrimmedQueryParams(): void
    {
        $em = $this->createMock(CoreEntityManager::class);
        $em->expects($this->never())->method('getEntityById');

        $service = $this->createMock(Service::class);
        $service->expects($this->never())->method('generate');

        $request = $this->createMock(Request::class);
        $request->method('getQueryParam')->willReturnMap([
            ['entityId', ' id-1 '],
            ['entityType', 'Account'],
            ['templateId', 'tpl-1'],
        ]);

        $entryPoint = new PdfEntryPoint($em, $service, $this->createMock(Acl::class));

        $this->expectException(BadRequest::class);

        $entryPoint->run($request, $this->createMock(Response::class));
    }

    public function testEntryPointPdfComposeFileNameEnforcesFieldAclOnName(): void
    {
        // Case 1: checkField returns false -> fall back to ID without reading name.
        $disposition1 = $this->runEntryPointFilenameCase(
            checkFieldAllowed: false,
            forbiddenAttributes: [],
            entityName: 'Secret Acquisition',
            entityId: 'acc-42',
            expectEntityNameRead: false,
        );
        $this->assertSame('inline; filename="acc-42.pdf"', $disposition1);

        // Case 2: name in getScopeForbiddenAttributeList -> fall back to ID without reading name.
        $disposition2 = $this->runEntryPointFilenameCase(
            checkFieldAllowed: true,
            forbiddenAttributes: [Field::NAME],
            entityName: 'Secret Acquisition',
            entityId: 'acc-42',
            expectEntityNameRead: false,
        );
        $this->assertSame('inline; filename="acc-42.pdf"', $disposition2);

        // Case 3: readable but whitespace-only name -> fall back to ID.
        $disposition3 = $this->runEntryPointFilenameCase(
            checkFieldAllowed: true,
            forbiddenAttributes: [],
            entityName: '   ',
            entityId: 'acc-42',
            expectEntityNameRead: true,
        );
        $this->assertSame('inline; filename="acc-42.pdf"', $disposition3);

        // Case 4: readable non-empty string name -> sanitized name.pdf.
        $disposition4 = $this->runEntryPointFilenameCase(
            checkFieldAllowed: true,
            forbiddenAttributes: [],
            entityName: 'Acme Corp',
            entityId: 'acc-42',
            expectEntityNameRead: true,
        );
        $this->assertSame('inline; filename="Acme_Corp.pdf"', $disposition4);
    }

    // -------------------------------------------------------------------------
    // Dompdf\HtmlComposer & ImageSourceProvider
    // -------------------------------------------------------------------------

    public function testHtmlComposerHandlesMalformedBarcodeJsonAndSanitizesDimensionsAndColor(): void
    {
        $badBarcode = '<barcodeimage data="not-valid-json"/>';
        $injectedQrPayload = urlencode(json_encode([
            'type' => 'QRcode',
            'value' => 'https://example.com',
            'width' => '40mm" onerror="alert(1)',
            'height' => '40mm;background:url(http://evil.example)',
        ], JSON_THROW_ON_ERROR));
        $injectedCode128Payload = urlencode(json_encode([
            'type' => 'CODE128',
            'value' => '123456',
            'width' => '60mm" data-x="1',
            'height' => '30',
            'color' => '#000"/><script>alert(1)</script>',
        ], JSON_THROW_ON_ERROR));

        $rendered = $badBarcode
            . '<barcodeimage data="' . $injectedQrPayload . '"/>'
            . '<barcodeimage data="' . $injectedCode128Payload . '"/>';

        $html = $this->composeMainHtml($rendered);

        $this->assertStringNotContainsString('onerror=', $html);
        $this->assertStringNotContainsString('http://evil.example', $html);
        $this->assertStringNotContainsString('data-x=', $html);
        $this->assertStringContainsString('width: 40mm; height: 40mm;', $html);
        $this->assertStringContainsString('width: 60mm; height: 30mm;', $html);

        // Verify SVG inside CODE128 base64 payload does not contain injected script tag.
        $foundSvg = preg_match('/data:image\/svg\+xml;base64,([A-Za-z0-9+\/=]+)/', $html, $m);
        $this->assertSame(1, $foundSvg);
        $decodedSvg = base64_decode($m[1], true);
        $this->assertIsString($decodedSvg);
        $this->assertStringNotContainsString('<script>', $decodedSvg);
    }

    public function testHtmlComposerAllowsNamedBarcodeColorsAndSubHalfHeight(): void
    {
        $namedColorPayload = urlencode(json_encode([
            'type' => 'CODE128',
            'value' => 'ABC123',
            'width' => 60,
            'height' => 0.4,
            'color' => ' RED ',
        ], JSON_THROW_ON_ERROR));

        $disallowedColorPayload = urlencode(json_encode([
            'type' => 'CODE128',
            'value' => 'XYZ789',
            'color' => 'purple',
        ], JSON_THROW_ON_ERROR));

        $html = $this->composeMainHtml(
            '<barcodeimage data="' . $namedColorPayload . '"/>'
            . '<barcodeimage data="' . $disallowedColorPayload . '"/>'
        );

        $this->assertStringContainsString('width: 60mm; height: 0.4mm;', $html);

        $foundCount = preg_match_all('/data:image\/svg\+xml;base64,([A-Za-z0-9+\/=]+)/', $html, $m);
        $this->assertSame(2, $foundCount);

        $decodedRedSvg = base64_decode($m[1][0], true);
        $this->assertIsString($decodedRedSvg);
        $this->assertStringContainsString('fill="rgb(255,0,0)"', $decodedRedSvg);
        $this->assertStringContainsString('height="0.4"', $decodedRedSvg);
        $this->assertStringNotContainsString('height="0"', $decodedRedSvg);

        $decodedFallbackSvg = base64_decode($m[1][1], true);
        $this->assertIsString($decodedFallbackSvg);
        $this->assertStringContainsString('fill="rgb(0,0,0)"', $decodedFallbackSvg);
    }

    public function testHtmlComposerHandlesEmptyBarcodeValueAndBarcodeExceptionsGracefully(): void
    {
        $emptyCode128 = urlencode(json_encode([
            'type' => 'CODE128',
            'value' => '',
        ], JSON_THROW_ON_ERROR));

        $emptyQr = urlencode(json_encode([
            'type' => 'QRcode',
            'value' => '',
        ], JSON_THROW_ON_ERROR));

        $invalidEan13 = urlencode(json_encode([
            'type' => 'EAN13',
            'value' => '1234567890120',
        ], JSON_THROW_ON_ERROR));

        $oversizedQr = urlencode(json_encode([
            'type' => 'QRcode',
            'value' => str_repeat('A', 5000),
        ], JSON_THROW_ON_ERROR));

        $rendered = '<barcodeimage data="' . $emptyCode128 . '"/>'
            . '<barcodeimage data="' . $emptyQr . '"/>'
            . '<barcodeimage data="' . $invalidEan13 . '"/>'
            . '<barcodeimage data="' . $oversizedQr . '"/>';

        $log = $this->createMock(Log::class);
        $log->expects($this->exactly(2))->method('warning');

        $html = $this->composeMainHtml($rendered, $log);

        $this->assertSame('<main></main>', $html);
    }

    public function testHtmlComposerRejectsInvalidPharmacodeAndNonDigitNumericBarcodesWithoutCrashOrWarning(): void
    {
        $invalidPayloads = [
            ['type' => 'pharmacode', 'value' => '0'],
            ['type' => 'pharmacode', 'value' => '-5'],
            ['type' => 'pharmacode', 'value' => 'abc'],
            ['type' => 'pharmacode', 'value' => '2'],
            ['type' => 'pharmacode', 'value' => '131071'],
            ['type' => 'EAN13', 'value' => 'A12345678901'],
            ['type' => 'EAN8', 'value' => 'A123456'],
            ['type' => 'UPC', 'value' => 'A1234567890'],
            ['type' => 'EAN5', 'value' => '12A45'],
            ['type' => 'EAN2', 'value' => '1A'],
            ['type' => 'UPCE', 'value' => '012345A'],
            ['type' => 'ITF14', 'value' => '1234A6'],
        ];

        $renderedInvalid = '';

        foreach ($invalidPayloads as $payload) {
            $renderedInvalid .= '<barcodeimage data="' . urlencode(json_encode($payload, JSON_THROW_ON_ERROR)) . '"/>';
        }

        $log = $this->createMock(Log::class);
        $log->expects($this->exactly(count($invalidPayloads)))->method('warning');

        $phpWarnings = [];
        set_error_handler(static function (int $errno, string $errstr) use (&$phpWarnings): bool {
            $phpWarnings[] = "{$errno}: {$errstr}";

            return true;
        });

        try {
            $invalidHtml = $this->composeMainHtml($renderedInvalid, $log);
        } finally {
            restore_error_handler();
        }

        $this->assertSame([], $phpWarnings, 'Invalid numeric barcodes must not trigger PHP warnings.');
        $this->assertSame('<main></main>', $invalidHtml);

        // Valid pharmacode ("123") must still render a valid SVG barcode.
        $validPharma = urlencode(json_encode([
            'type' => 'pharmacode',
            'value' => '123',
        ], JSON_THROW_ON_ERROR));

        $validLog = $this->createMock(Log::class);
        $validLog->expects($this->never())->method('warning');

        $validHtml = $this->composeMainHtml('<barcodeimage data="' . $validPharma . '"/>', $validLog);
        $this->assertMatchesRegularExpression('/data:image\/svg\+xml;base64,[A-Za-z0-9+\/=]+/', $validHtml);
    }

    public function testHtmlComposerRejectsTrailingNewlineInNumericAndPharmacodeBarcodes(): void
    {
        $trailingNewlinePayloads = [
            ['type' => 'EAN2', 'value' => "1\n"],
            ['type' => 'EAN5', 'value' => "1234\n"],
            ['type' => 'pharmacode', 'value' => "123\n"],
        ];

        $rendered = '';

        foreach ($trailingNewlinePayloads as $payload) {
            $rendered .= '<barcodeimage data="' . urlencode(json_encode($payload, JSON_THROW_ON_ERROR)) . '"/>';
        }

        $log = $this->createMock(Log::class);
        $log->expects($this->exactly(count($trailingNewlinePayloads)))->method('warning');

        $phpWarnings = [];
        set_error_handler(static function (int $errno, string $errstr) use (&$phpWarnings): bool {
            $phpWarnings[] = "{$errno}: {$errstr}";

            return true;
        });

        try {
            $html = $this->composeMainHtml($rendered, $log);
        } finally {
            restore_error_handler();
        }

        $this->assertSame([], $phpWarnings, 'Trailing newline barcode values must not trigger PHP warnings.');
        $this->assertSame('<main></main>', $html);
    }

    public function testHtmlComposerComposeHeadEnforcesGlobalRestrictedAttributesEvenWhenApplyAclIsTrueForAdmin(): void
    {
        $template = $this->createMock(Template::class);
        $template->method('getTopMargin')->willReturn(10.0);
        $template->method('getRightMargin')->willReturn(10.0);
        $template->method('getBottomMargin')->willReturn(10.0);
        $template->method('getLeftMargin')->willReturn(10.0);
        $template->method('getHeaderPosition')->willReturn(10.0);
        $template->method('getFooterPosition')->willReturn(10.0);
        $template->method('hasTitle')->willReturn(true);
        $template->method('getTitle')->willReturn('{$name}');
        $template->method('getStyle')->willReturn('');

        // Even for Admin (checkField === true and getScopeForbiddenAttributeList === []),
        // GlobalRestriction (FORBIDDEN / INTERNAL / ONLY_ADMIN) must block reading the attribute.
        $entity = $this->createMock(Entity::class);
        $entity->method('getEntityType')->willReturn(User::ENTITY_TYPE);
        $entity->expects($this->never())->method('get');

        $acl = $this->createMock(Acl::class);
        $acl->method('checkField')->with(User::ENTITY_TYPE, Field::NAME, Table::ACTION_READ)->willReturn(true);
        $acl->method('getScopeForbiddenAttributeList')->with(User::ENTITY_TYPE)->willReturn([]);
        $acl->expects($this->once())
            ->method('getScopeRestrictedAttributeList')
            ->with(
                User::ENTITY_TYPE,
                [
                    GlobalRestriction::TYPE_FORBIDDEN,
                    GlobalRestriction::TYPE_INTERNAL,
                    GlobalRestriction::TYPE_ONLY_ADMIN,
                ]
            )
            ->willReturn([Field::NAME]);

        $composer = new HtmlComposer(
            $this->createMock(Config::class),
            $this->createMock(TemplateRendererFactory::class),
            $this->createMock(ImageSourceProvider::class),
            $this->createMock(Log::class),
            $acl,
        );

        $head = $composer->composeHead($template, $entity, Params::create()->withAcl(true));
        $this->assertStringNotContainsString('<title>', $head);
    }

    public function testHtmlComposerComposeHeadEnforcesFieldAclAndRestrictionsOnTitleNamePlaceholder(): void
    {
        $makeTemplate = function (string $title): Template {
            $template = $this->createMock(Template::class);
            $template->method('getTopMargin')->willReturn(10.0);
            $template->method('getRightMargin')->willReturn(10.0);
            $template->method('getBottomMargin')->willReturn(10.0);
            $template->method('getLeftMargin')->willReturn(10.0);
            $template->method('getHeaderPosition')->willReturn(10.0);
            $template->method('getFooterPosition')->willReturn(10.0);
            $template->method('hasTitle')->willReturn(true);
            $template->method('getTitle')->willReturn($title);
            $template->method('getStyle')->willReturn('');

            return $template;
        };

        // Case 1: applyAcl=true (explicit) and checkField(name, read) === false -> omit <title>, never read name.
        $entity1 = $this->createMock(Entity::class);
        $entity1->method('getEntityType')->willReturn('Account');
        $entity1->expects($this->never())->method('get');

        $acl1 = $this->createMock(Acl::class);
        $acl1->expects($this->once())
            ->method('checkField')
            ->with('Account', Field::NAME, Table::ACTION_READ)
            ->willReturn(false);

        $composer1 = new HtmlComposer(
            $this->createMock(Config::class),
            $this->createMock(TemplateRendererFactory::class),
            $this->createMock(ImageSourceProvider::class),
            $this->createMock(Log::class),
            $acl1,
        );

        $head1 = $composer1->composeHead($makeTemplate('{$name}'), $entity1, Params::create()->withAcl(true));
        $this->assertStringNotContainsString('<title>', $head1);

        // Case 2: params omitted (defaults to applyAcl=true) and name in getScopeForbiddenAttributeList -> replace with ''.
        $entity2 = $this->createMock(Entity::class);
        $entity2->method('getEntityType')->willReturn('Account');
        $entity2->expects($this->never())->method('get');

        $acl2 = $this->createMock(Acl::class);
        $acl2->method('checkField')->with('Account', Field::NAME, Table::ACTION_READ)->willReturn(true);
        $acl2->method('getScopeForbiddenAttributeList')->with('Account')->willReturn([Field::NAME]);

        $composer2 = new HtmlComposer(
            $this->createMock(Config::class),
            $this->createMock(TemplateRendererFactory::class),
            $this->createMock(ImageSourceProvider::class),
            $this->createMock(Log::class),
            $acl2,
        );

        $head2 = $composer2->composeHead($makeTemplate('Invoice - {$name}'), $entity2);
        $this->assertStringContainsString('<title>Invoice - </title>', $head2);

        $head2Empty = $composer2->composeHead($makeTemplate('  {$name}  '), $entity2);
        $this->assertStringNotContainsString('<title>', $head2Empty);

        // Case 3: applyAcl=false still excludes FORBIDDEN / INTERNAL / ONLY_ADMIN.
        $entity3 = $this->createMock(Entity::class);
        $entity3->method('getEntityType')->willReturn('Account');
        $entity3->expects($this->never())->method('get');

        $acl3 = $this->createMock(Acl::class);
        $acl3->expects($this->never())->method('checkField');
        $acl3->expects($this->never())->method('getScopeForbiddenAttributeList');
        $acl3->expects($this->once())
            ->method('getScopeRestrictedAttributeList')
            ->with(
                'Account',
                [
                    GlobalRestriction::TYPE_FORBIDDEN,
                    GlobalRestriction::TYPE_INTERNAL,
                    GlobalRestriction::TYPE_ONLY_ADMIN,
                ]
            )
            ->willReturn([Field::NAME]);

        $composer3 = new HtmlComposer(
            $this->createMock(Config::class),
            $this->createMock(TemplateRendererFactory::class),
            $this->createMock(ImageSourceProvider::class),
            $this->createMock(Log::class),
            $acl3,
        );

        $head3 = $composer3->composeHead($makeTemplate('{$name}'), $entity3, Params::create()->withAcl(false));
        $this->assertStringNotContainsString('<title>', $head3);

        // Case 4: Permitted -> substitutes escaped entity name into <title>.
        $entity4 = $this->createMock(Entity::class);
        $entity4->method('getEntityType')->willReturn('Account');
        $entity4->expects($this->once())->method('get')->with(Field::NAME)->willReturn('Acme & Sons');

        $acl4 = $this->createMock(Acl::class);
        $acl4->method('checkField')->with('Account', Field::NAME, Table::ACTION_READ)->willReturn(true);
        $acl4->method('getScopeForbiddenAttributeList')->with('Account')->willReturn([]);

        $composer4 = new HtmlComposer(
            $this->createMock(Config::class),
            $this->createMock(TemplateRendererFactory::class),
            $this->createMock(ImageSourceProvider::class),
            $this->createMock(Log::class),
            $acl4,
        );

        $head4 = $composer4->composeHead($makeTemplate('Quote: {$name}'), $entity4, Params::create()->withAcl(true));
        $this->assertStringContainsString('<title>Quote: Acme &amp; Sons</title>', $head4);
    }

    public function testEntityPrinterPassesParamsToHtmlComposerComposeHead(): void
    {
        $template = $this->createMock(Template::class);
        $entity = $this->createMock(Entity::class);
        $params = Params::create()->withAcl(true);
        $data = Data::create();

        $dompdf = $this->createMock(Dompdf::class);
        $dompdf->expects($this->once())->method('loadHtml');
        $dompdf->expects($this->once())->method('render');

        $initializer = $this->createMock(DompdfInitializer::class);
        $initializer->expects($this->once())
            ->method('initialize')
            ->with($template, $params)
            ->willReturn($dompdf);

        $htmlComposer = $this->createMock(HtmlComposer::class);
        $htmlComposer->expects($this->once())
            ->method('composeHead')
            ->with($template, $entity, $params)
            ->willReturn('<head></head>');
        $htmlComposer->expects($this->once())
            ->method('composeHeaderFooter')
            ->with($template, $entity, $params, $data)
            ->willReturn('');
        $htmlComposer->expects($this->once())
            ->method('composeMain')
            ->with($template, $entity, $params, $data)
            ->willReturn('<main></main>');

        $printer = new EntityPrinter(
            $initializer,
            $htmlComposer,
            $this->createMock(FileStorageManager::class),
        );

        $printer->print($template, $entity, $params, $data);
    }

    public function testHtmlComposerNeutralizesStyleBreakoutInComposeHead(): void
    {
        $composer = new HtmlComposer(
            $this->createMock(Config::class),
            $this->createMock(TemplateRendererFactory::class),
            $this->createMock(ImageSourceProvider::class),
            $this->createMock(Log::class),
            $this->createMock(Acl::class),
        );

        $template = $this->createMock(Template::class);
        $template->method('getTopMargin')->willReturn(10.0);
        $template->method('getRightMargin')->willReturn(10.0);
        $template->method('getBottomMargin')->willReturn(10.0);
        $template->method('getLeftMargin')->willReturn(10.0);
        $template->method('getHeaderPosition')->willReturn(10.0);
        $template->method('getFooterPosition')->willReturn(10.0);
        $template->method('hasTitle')->willReturn(false);
        $template->method('getStyle')->willReturn('body { color: red; }</STYLE><img src="http://ssrf.local">');

        $head = $composer->composeHead($template, $this->createMock(Entity::class));

        $this->assertStringNotContainsString('</STYLE><img', $head);
        $this->assertSame(1, preg_match_all('/<\/style>/i', $head));
    }

    public function testImageSourceProviderSkipsAttachmentBeingUploaded(): void
    {
        $attachment = $this->createMock(Attachment::class);
        $attachment->method('isBeingUploaded')->willReturn(true);
        $attachment->method('getType')->willReturn('image/png');

        $repo = $this->createMock(RDBRepository::class);
        $repo->method('getById')->with('att-uploading')->willReturn($attachment);

        $em = $this->createMock(EntityManager::class);
        $em->method('getRDBRepositoryByClass')->with(Attachment::class)->willReturn($repo);

        $fileStorageManager = $this->createMock(FileStorageManager::class);
        $fileStorageManager->expects($this->never())->method('getContents');

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('tryCheck')->willReturn(true);

        $provider = new ImageSourceProvider(
            $em,
            $this->createMock(AttachmentChecker::class),
            $fileStorageManager,
            $this->createMock(User::class),
            $aclManager,
            $this->createMock(Log::class),
        );

        $this->assertNull($provider->get('att-uploading', true));
    }

    public function testImageSourceProviderUsesTryCheckInsteadOfCheckEntityRead(): void
    {
        $attachment = $this->createMock(Attachment::class);
        $attachment->method('getId')->willReturn('att-1');
        $attachment->method('isBeingUploaded')->willReturn(false);
        $attachment->method('getType')->willReturn('image/png');

        $repo = $this->createMock(RDBRepository::class);
        $repo->method('getById')->with('att-1')->willReturn($attachment);

        $em = $this->createMock(EntityManager::class);
        $em->method('getRDBRepositoryByClass')->with(Attachment::class)->willReturn($repo);

        $fileStorageManager = $this->createMock(FileStorageManager::class);
        $fileStorageManager->expects($this->never())->method('getContents');

        $user = $this->createMock(User::class);

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->expects($this->never())->method('checkEntityRead');
        $aclManager->expects($this->once())
            ->method('tryCheck')
            ->with($user, $attachment, Table::ACTION_READ)
            ->willReturn(false);

        $log = $this->createMock(Log::class);
        $log->expects($this->once())->method('notice');

        $provider = new ImageSourceProvider(
            $em,
            $this->createMock(AttachmentChecker::class),
            $fileStorageManager,
            $user,
            $aclManager,
            $log,
        );

        $this->assertNull($provider->get('att-1', true));
    }

    public function testImageSourceProviderReturnsNullAndLogsWarningOnFileStorageError(): void
    {
        $attachment = $this->createMock(Attachment::class);
        $attachment->method('getId')->willReturn('att-missing');
        $attachment->method('isBeingUploaded')->willReturn(false);
        $attachment->method('getType')->willReturn('image/png');

        $repo = $this->createMock(RDBRepository::class);
        $repo->method('getById')->with('att-missing')->willReturn($attachment);

        $em = $this->createMock(EntityManager::class);
        $em->method('getRDBRepositoryByClass')->with(Attachment::class)->willReturn($repo);

        $fileStorageManager = $this->createMock(FileStorageManager::class);
        $fileStorageManager->expects($this->once())
            ->method('getContents')
            ->with($attachment)
            ->willThrowException(new FileError('Could not open file.'));

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('tryCheck')->willReturn(true);

        $log = $this->createMock(Log::class);
        $log->expects($this->once())->method('warning');

        $provider = new ImageSourceProvider(
            $em,
            $this->createMock(AttachmentChecker::class),
            $fileStorageManager,
            $this->createMock(User::class),
            $aclManager,
            $log,
        );

        $this->assertNull($provider->get('att-missing', true));
    }

    // -------------------------------------------------------------------------
    // Helpers
    // -------------------------------------------------------------------------

    private function createMetadataForValidEntity(string $entityType): Metadata
    {
        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')->willReturnCallback(
            static fn (mixed $key): mixed => $key === ['scopes', $entityType, 'entity'] ? true : null
        );

        return $metadata;
    }

    /**
     * @param EntityManager&MockObject $em
     * @param ?RDBRepository<Entity> $repo
     */
    private function configureValidRdbEntity(
        EntityManager&MockObject $em,
        string $entityType,
        ?RDBRepository $repo = null,
    ): void {
        $defs = $this->createMock(Defs::class);
        $defs->method('tryGetEntity')
            ->with($entityType)
            ->willReturn(EntityDefs::fromRaw([], $entityType));

        $em->method('hasRepository')->with($entityType)->willReturn(true);
        $em->method('getDefs')->willReturn($defs);
        $em->method('getRepository')
            ->with($entityType)
            ->willReturn($repo ?? $this->createMock(RDBRepository::class));
    }

    private function createPdfService(
        EntityManager $em,
        Acl $acl,
        ?Metadata $metadata = null,
        ?ServiceContainer $serviceContainer = null,
    ): Service {
        return new Service(
            $em,
            $acl,
            $serviceContainer ?? $this->createMock(ServiceContainer::class),
            $this->createMock(DataLoaderManager::class),
            $this->createMock(Config::class),
            $this->createMock(Builder::class),
            $metadata ?? $this->createMock(Metadata::class),
            $this->createMock(DateTime::class),
        );
    }

    private function createGeneratingPdfService(EntityManager $em, Acl $acl, Metadata $metadata): Service
    {
        return $this->createGeneratingPdfServiceForEntityType($em, $acl, $metadata, 'Account');
    }

    private function createGeneratingPdfServiceForEntityType(
        EntityManager $em,
        Acl $acl,
        Metadata $metadata,
        string $entityType,
    ): Service {
        $recordService = $this->createMock(RecordService::class);
        $serviceContainer = $this->createMock(ServiceContainer::class);
        $serviceContainer->method('get')->with($entityType)->willReturn($recordService);

        $dataLoaderManager = $this->createMock(DataLoaderManager::class);
        $dataLoaderManager->method('load')->willReturn(Data::create());

        $contents = $this->createMock(Contents::class);
        $printer = $this->createMock(PrinterController::class);
        $printer->method('printEntity')->willReturn($contents);

        $builder = $this->createMock(Builder::class);
        $builder->method('setTemplate')->willReturnSelf();
        $builder->method('setEngine')->willReturnSelf();
        $builder->method('build')->willReturn($printer);

        $dateTime = $this->createMock(DateTime::class);
        $dateTime->method('getTodayString')->willReturn('2026-12-11');

        return new Service(
            $em,
            $acl,
            $serviceContainer,
            $dataLoaderManager,
            $this->createMock(Config::class),
            $builder,
            $metadata,
            $dateTime,
        );
    }

    private function createMassService(
        EntityManager $em,
        Acl $acl,
        ?Metadata $metadata = null,
        ?Config $config = null,
    ): MassService {
        return new MassService(
            $this->createMock(ServiceContainer::class),
            $config ?? $this->createMock(Config::class),
            $em,
            $acl,
            $this->createMock(DataLoaderManager::class),
            $this->createMock(SelectBuilderFactory::class),
            $this->createMock(Builder::class),
            $this->createMock(Language::class),
            $this->createMock(JobSchedulerFactory::class),
            $this->createMock(FileStorageManager::class),
            $metadata ?? $this->createMock(Metadata::class),
        );
    }

    /**
     * @param string[] $forbiddenAttributes
     */
    private function runEntryPointFilenameCase(
        bool $checkFieldAllowed,
        array $forbiddenAttributes,
        mixed $entityName,
        string $entityId,
        bool $expectEntityNameRead,
    ): ?string {
        $entity = $this->createMock(Entity::class);
        $entity->method('getEntityType')->willReturn('Account');
        $entity->method('getId')->willReturn($entityId);

        if ($expectEntityNameRead) {
            $entity->expects($this->once())->method('get')->with(Field::NAME)->willReturn($entityName);
        } else {
            $entity->expects($this->never())->method('get');
        }

        $em = $this->createMock(CoreEntityManager::class);
        $em->method('getEntityById')->with('Account', $entityId)->willReturn($entity);

        $contents = $this->createMock(Contents::class);
        $contents->method('getStream')->willReturn(Utils::streamFor('%PDF-1.4'));

        $result = new Result($contents, null);

        $service = $this->createMock(Service::class);
        $service->method('generate')->with('Account', $entityId, 'tpl-1')->willReturn($result);

        $acl = $this->createMock(Acl::class);
        $acl->method('checkField')->with('Account', Field::NAME, Table::ACTION_READ)->willReturn($checkFieldAllowed);
        $acl->method('getScopeForbiddenAttributeList')->with('Account')->willReturn($forbiddenAttributes);

        $request = $this->createMock(Request::class);
        $request->method('getQueryParam')->willReturnMap([
            ['entityId', $entityId],
            ['entityType', 'Account'],
            ['templateId', 'tpl-1'],
        ]);
        $request->method('getServerParam')->willReturn(null);

        $capturedDisposition = null;
        $response = $this->createMock(Response::class);
        $response->method('setHeader')->willReturnCallback(
            static function (string $header, string $value) use (&$capturedDisposition, $response): Response {
                if ($header === 'Content-Disposition') {
                    $capturedDisposition = $value;
                }

                return $response;
            }
        );
        $response->method('writeBody')->willReturnSelf();

        $entryPoint = new PdfEntryPoint($em, $service, $acl);
        $entryPoint->run($request, $response);

        return $capturedDisposition;
    }

    private function composeMainHtml(string $rendered, ?Log $log = null): string
    {
        $renderer = $this->createMock(TemplateRenderer::class);
        $renderer->method('setApplyAcl')->willReturnSelf();
        $renderer->method('setEntity')->willReturnSelf();
        $renderer->method('setSkipInlineAttachmentHandling')->willReturnSelf();
        $renderer->method('setData')->willReturnSelf();
        $renderer->method('renderTemplate')->willReturn($rendered);

        $rendererFactory = $this->createMock(TemplateRendererFactory::class);
        $rendererFactory->method('create')->willReturn($renderer);

        $composer = new HtmlComposer(
            $this->createMock(Config::class),
            $rendererFactory,
            $this->createMock(ImageSourceProvider::class),
            $log ?? $this->createMock(Log::class),
            $this->createMock(Acl::class),
        );

        $template = $this->createMock(Template::class);
        $template->method('getBody')->willReturn('body');

        return $composer->composeMain($template, $this->createMock(Entity::class), Params::create(), Data::create());
    }
}
