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

namespace tests\integration\Espo\QaRegression;

use Espo\Core\Acl;
use Espo\Core\Acl\Table;
use Espo\Core\Api\ControllerActionProcessor;
use Espo\Core\Api\Method;
use Espo\Core\Binding\BindingContainerBuilder;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\Error as EspoError;
use Espo\Core\Exceptions\ErrorSilent;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Exceptions\ForbiddenSilent;
use Espo\Core\Exceptions\NotFound;
use Espo\Core\FileStorage\Manager as FileStorageManager;
use Espo\Core\Formula\Exceptions\Error as FormulaError;
use Espo\Core\Formula\Exceptions\FunctionRuntimeError;
use Espo\Core\Formula\Manager as FormulaManager;
use Espo\Core\Htmlizer\HtmlizerFactory;
use Espo\Core\Htmlizer\TemplateRendererFactory;
use Espo\Core\HttpClient\Client as HttpClientInstance;
use Espo\Core\HttpClient\ClientFactory as HttpClientFactory;
use Espo\Core\HttpClient\ConnectErrorReason;
use Espo\Core\HttpClient\Exceptions\ConnectException as HttpClientConnectException;
use Espo\Core\HttpClient\Exceptions\NotAllowedInternalHost;
use Espo\Core\HttpClient\Exceptions\SendException as HttpClientSendException;
use Espo\Core\HttpClient\Exceptions\TooManyRedirectsException;
use Espo\Core\HttpClient\Options as HttpClientOptions;
use Espo\Core\HttpClient\Options\InternalHostRestriction;
use Espo\Core\HttpClient\Options\Redirect as HttpClientRedirect;
use Espo\Core\HttpClient\Protocol as HttpClientProtocol;
use Espo\Core\InjectableFactory;
use Espo\Core\ORM\Repository\Option\SaveOption;
use Espo\Core\ORM\Type\FieldType;
use Espo\Core\Record\CreateParams;
use Espo\Core\Record\DeleteParams;
use Espo\Core\Record\ServiceContainer;
use Espo\Core\Record\UpdateParams;
use Espo\Core\Utils\Config;
use Espo\Core\Utils\Currency\DatabasePopulator;
use Espo\Core\Utils\Json;
use Espo\Core\Utils\Security\HostCheck;
use Espo\Core\Utils\Security\UrlCheck;
use Espo\Entities\Attachment;
use Espo\Entities\Currency;
use Espo\Entities\CurrencyRecord;
use Espo\Entities\Email;
use Espo\Entities\Portal;
use Espo\Entities\Role;
use Espo\Entities\Settings;
use Espo\Entities\Template;
use Espo\Entities\User;
use Espo\Modules\Crm\Entities\Account;
use Espo\Modules\Crm\Entities\CaseObj;
use Espo\Modules\Crm\Entities\Contact;
use Espo\Modules\Crm\Entities\Task;
use Espo\Tools\App\SettingsService;
use Espo\Tools\Attachment\AccessChecker as AttachmentAccessChecker;
use Espo\Tools\Attachment\Checker as AttachmentChecker;
use Espo\Tools\Attachment\DetailsObtainer;
use Espo\Tools\Attachment\FieldData;
use Espo\Tools\Attachment\Service as AttachmentToolService;
use Espo\Tools\Attachment\UploadUrlService;
use Espo\Tools\Currency\SyncManager as CurrencySyncManager;
use Espo\Tools\Pdf\Data as PdfData;
use Espo\Tools\Pdf\Dompdf\HtmlComposer;
use Espo\Tools\Pdf\Dompdf\ImageSourceProvider;
use Espo\Tools\Pdf\MassService as PdfMassService;
use Espo\Tools\Pdf\Params as PdfParams;
use Espo\Tools\Pdf\Service as PdfService;
use Espo\Tools\Pdf\TemplateWrapper;
use GuzzleHttp\Psr7\Request as GuzzlePsr7Request;
use GuzzleHttp\Psr7\Response as GuzzlePsr7Response;
use integration\Core\NoTransaction;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamInterface;
use RuntimeException;
use Symfony\Component\Process\Process;
use tests\integration\Core\BaseTestCase;

class AttachmentAndSettingsSecurityRegressionTest extends BaseTestCase
{
    private const string VALID_1X1_PNG_BASE64 =
        'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=';

    /**
     * Regression test for commit c3a099e1c8: AttachmentMultiple duplicator checks the actual
     * field's ACL instead of hardcoded Field::ATTACHMENTS ('attachments').
     *
     * Configures a custom attachmentMultiple field (`cDocuments`) on Task alongside the built-in
     * `attachments` field and verifies both directions through real Record\Service::getDuplicateAttributes():
     * 1. When `cDocuments` is denied (`read = no`) while `attachments` is permitted, duplicating
     *    MUST NOT copy or leak `cDocuments` attachments (on c3a099e1c8~1 it checked `'attachments'`
     *    and copied/leaked `cDocuments`).
     * 2. When `cDocuments` is permitted (`read = yes`) while `attachments` is denied (`read = no`),
     *    duplicating MUST copy `cDocuments` into a new Attachment record while omitting `attachments`
     *    (on c3a099e1c8~1 it wrongly blocked copying `cDocuments`).
     * 3. Boundary check (`cDocuments: read = yes, edit = no`): the user can read `cDocuments` and
     *    `getDuplicateAttributes()` prepares `cDocumentsIds` (read-gated), whereas uploading a new
     *    Attachment targeting `Task.cDocuments` throws Forbidden (edit-gated), and submitting
     *    `cDocumentsIds` to `Task` `create()`/`update()` strips the edit-forbidden field via input
     *    filtering without attaching to the new Task or clearing the original Task's `cDocuments`.
     *
     * @noinspection PhpUnhandledExceptionInspection
     */
    /** @phpstan-ignore attribute.notFound */
    #[NoTransaction]
    public function testAttachmentMultipleDuplicatorChecksActualFieldAclNotHardcodedAttachments(): void
    {
        try {
            $metadata = $this->getMetadata();

            $metadata->set('entityDefs', Task::ENTITY_TYPE, [
                'fields' => [
                    'cDocuments' => [
                        'type' => FieldType::ATTACHMENT_MULTIPLE,
                    ],
                ],
            ]);
            $metadata->save();

            $this->getDataManager()->clearCache();
            $this->getDataManager()->rebuildMetadata();
            $this->reCreateApplication();

        $em = $this->getEntityManager();

        $taskDefs = $em->getDefs()->getEntity(Task::ENTITY_TYPE);
        $this->assertTrue($taskDefs->hasField('cDocuments'));
        $this->assertTrue($taskDefs->hasRelation('cDocuments'));

        $owner = $this->createUser('dup-task-owner');

        $this->createUser([
            'userName' => 'dup-deny-custom',
            'lastName' => 'DenyCustom',
        ], [
            'data' => [
                Task::ENTITY_TYPE => [
                    Table::ACTION_CREATE => Table::LEVEL_YES,
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_EDIT => Table::LEVEL_ALL,
                    Table::ACTION_DELETE => Table::LEVEL_NO,
                ],
            ],
            'fieldData' => [
                Task::ENTITY_TYPE => [
                    'cDocuments' => [
                        Table::ACTION_READ => Table::LEVEL_NO,
                        Table::ACTION_EDIT => Table::LEVEL_NO,
                    ],
                ],
            ],
        ]);

        $this->createUser([
            'userName' => 'dup-deny-standard',
            'lastName' => 'DenyStandard',
        ], [
            'data' => [
                Task::ENTITY_TYPE => [
                    Table::ACTION_CREATE => Table::LEVEL_YES,
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_EDIT => Table::LEVEL_ALL,
                    Table::ACTION_DELETE => Table::LEVEL_NO,
                ],
            ],
            'fieldData' => [
                Task::ENTITY_TYPE => [
                    'attachments' => [
                        Table::ACTION_READ => Table::LEVEL_NO,
                        Table::ACTION_EDIT => Table::LEVEL_NO,
                    ],
                ],
            ],
        ]);

        $readOnlyCustomUser = $this->createUser([
            'userName' => 'dup-readonly-custom',
            'lastName' => 'ReadOnlyCustom',
        ], [
            'data' => [
                Task::ENTITY_TYPE => [
                    Table::ACTION_CREATE => Table::LEVEL_YES,
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_EDIT => Table::LEVEL_ALL,
                    Table::ACTION_DELETE => Table::LEVEL_NO,
                ],
            ],
            'fieldData' => [
                Task::ENTITY_TYPE => [
                    'cDocuments' => [
                        Table::ACTION_READ => Table::LEVEL_YES,
                        Table::ACTION_EDIT => Table::LEVEL_NO,
                    ],
                ],
            ],
        ]);
        $readOnlyCustomUserId = $readOnlyCustomUser->getId();

        $task = $em->createEntity(Task::ENTITY_TYPE, [
            'name' => 'Task With Custom AttachmentMultiple Field',
            'assignedUserId' => $owner->getId(),
        ], [SaveOption::CREATED_BY_ID => $owner->getId()]);

        $standardAttachment = $em->getRDBRepositoryByClass(Attachment::class)->getNew()
            ->setName('standard-spec.txt')
            ->setType('text/plain')
            ->setRole(Attachment::ROLE_ATTACHMENT)
            ->setTargetField('attachments')
            ->setParent($task)
            ->setContents('standard attachment payload');
        $em->saveEntity($standardAttachment, [SaveOption::CREATED_BY_ID => $owner->getId()]);

        $customAttachment = $em->getRDBRepositoryByClass(Attachment::class)->getNew()
            ->setName('restricted-contract.txt')
            ->setType('text/plain')
            ->setRole(Attachment::ROLE_ATTACHMENT)
            ->setTargetField('cDocuments')
            ->setParent($task)
            ->setContents('restricted custom document payload');
        $em->saveEntity($customAttachment, [SaveOption::CREATED_BY_ID => $owner->getId()]);

        $taskId = $task->getId();
        $standardAttachmentId = $standardAttachment->getId();
        $customAttachmentId = $customAttachment->getId();

        // Direction 1: `cDocuments` is forbidden (`read = no`), `attachments` is permitted.
        $this->authenticate('dup-deny-custom');

        $aclDenyCustom = $this->getContainer()->getByClass(Acl::class);
        $this->assertFalse($aclDenyCustom->checkField(Task::ENTITY_TYPE, 'cDocuments'));
        $this->assertTrue($aclDenyCustom->checkField(Task::ENTITY_TYPE, 'attachments'));

        $taskServiceDenyCustom = $this->getContainer()
            ->getByClass(ServiceContainer::class)
            ->getByClass(Task::class);

        $attrsDenyCustom = $taskServiceDenyCustom->getDuplicateAttributes($taskId);

        $this->assertObjectNotHasProperty(
            'cDocumentsIds',
            $attrsDenyCustom,
            'Forbidden custom attachmentMultiple field cDocuments must not be copied on duplicate.'
        );
        $this->assertObjectNotHasProperty('cDocumentsNames', $attrsDenyCustom);
        $this->assertObjectNotHasProperty('cDocumentsTypes', $attrsDenyCustom);
        $this->assertSame(
            0,
            $this->countCopiedAttachments($customAttachmentId),
            'No Attachment copy row should be persisted in MariaDB for forbidden cDocuments.'
        );

        $this->assertObjectHasProperty('attachmentsIds', $attrsDenyCustom);
        $this->assertIsArray($attrsDenyCustom->attachmentsIds);
        $this->assertCount(1, $attrsDenyCustom->attachmentsIds);

        $copiedStandardId = $attrsDenyCustom->attachmentsIds[0];
        $this->assertIsString($copiedStandardId);
        $this->assertNotSame($standardAttachmentId, $copiedStandardId);
        $this->assertSame(1, $this->countCopiedAttachments($standardAttachmentId));

        $copiedStandard = $this->getEntityManager()
            ->getRDBRepositoryByClass(Attachment::class)
            ->getById($copiedStandardId);
        $this->assertNotNull($copiedStandard);
        $this->assertSame($standardAttachmentId, $copiedStandard->getSourceId());
        $this->assertSame('attachments', $copiedStandard->getTargetField());
        $this->assertSame('standard-spec.txt', $copiedStandard->getName());

        // Direction 2: `cDocuments` is permitted (`read = yes`), `attachments` is forbidden (`read = no`).
        $this->authenticate('dup-deny-standard');

        $aclDenyStandard = $this->getContainer()->getByClass(Acl::class);
        $this->assertTrue($aclDenyStandard->checkField(Task::ENTITY_TYPE, 'cDocuments'));
        $this->assertFalse($aclDenyStandard->checkField(Task::ENTITY_TYPE, 'attachments'));

        $taskServiceDenyStandard = $this->getContainer()
            ->getByClass(ServiceContainer::class)
            ->getByClass(Task::class);

        $attrsDenyStandard = $taskServiceDenyStandard->getDuplicateAttributes($taskId);

        $this->assertObjectNotHasProperty(
            'attachmentsIds',
            $attrsDenyStandard,
            'Forbidden built-in attachments field must not be copied on duplicate.'
        );
        $this->assertSame(
            1,
            $this->countCopiedAttachments($standardAttachmentId),
            'Forbidden attachments field must not gain a new copy row when duplicated by dup-deny-standard.'
        );

        $this->assertObjectHasProperty('cDocumentsIds', $attrsDenyStandard);
        $this->assertIsArray($attrsDenyStandard->cDocumentsIds);
        $this->assertCount(1, $attrsDenyStandard->cDocumentsIds);

        $copiedCustomId = $attrsDenyStandard->cDocumentsIds[0];
        $this->assertIsString($copiedCustomId);
        $this->assertNotSame(
            $customAttachmentId,
            $copiedCustomId,
            'Permitted custom field cDocuments must be duplicated into a fresh Attachment record.'
        );
        $this->assertSame(
            1,
            $this->countCopiedAttachments($customAttachmentId),
            'Expected exactly one copied Attachment row for permitted cDocuments.'
        );

        $copiedCustom = $this->getEntityManager()
            ->getRDBRepositoryByClass(Attachment::class)
            ->getById($copiedCustomId);
        $this->assertNotNull($copiedCustom);
        $this->assertSame($customAttachmentId, $copiedCustom->getSourceId());
        $this->assertSame('cDocuments', $copiedCustom->getTargetField());
        $this->assertSame('restricted-contract.txt', $copiedCustom->getName());

        // Direction 3: Field-ACL boundary `cDocuments` read=yes, edit=no.
        $this->authenticate('dup-readonly-custom');

        $aclReadOnlyCustom = $this->getContainer()->getByClass(Acl::class);
        $this->assertTrue($aclReadOnlyCustom->checkField(Task::ENTITY_TYPE, 'cDocuments', Table::ACTION_READ));
        $this->assertFalse($aclReadOnlyCustom->checkField(Task::ENTITY_TYPE, 'cDocuments', Table::ACTION_EDIT));
        $this->assertTrue($aclReadOnlyCustom->checkField(Task::ENTITY_TYPE, 'attachments', Table::ACTION_EDIT));

        $readOnlySc = $this->getContainer()->getByClass(ServiceContainer::class);
        $taskServiceReadOnly = $readOnlySc->getByClass(Task::class);
        $attachmentServiceReadOnly = $readOnlySc->getByClass(Attachment::class);

        // Read is allowed: getEntity() returns cDocumentsIds and getDuplicateAttributes() copies it (read-gated).
        $readOnlyTaskView = $taskServiceReadOnly->getEntity($taskId);
        $this->assertNotNull($readOnlyTaskView);
        $this->assertSame([$customAttachmentId], $readOnlyTaskView->get('cDocumentsIds'));

        $attrsReadOnly = $taskServiceReadOnly->getDuplicateAttributes($taskId);
        $this->assertObjectHasProperty('cDocumentsIds', $attrsReadOnly);
        $this->assertIsArray($attrsReadOnly->cDocumentsIds);
        $this->assertCount(1, $attrsReadOnly->cDocumentsIds);
        $this->assertSame(2, $this->countCopiedAttachments($customAttachmentId));

        // Edit is denied: uploading an Attachment targeting Task.cDocuments must throw Forbidden (403).
        $this->assertForbiddenThrown(
            static function () use ($attachmentServiceReadOnly): void {
                $attachmentServiceReadOnly->create((object) [
                    'name' => 'blocked-readonly-cdoc.txt',
                    'type' => 'text/plain',
                    'role' => Attachment::ROLE_ATTACHMENT,
                    'parentType' => Task::ENTITY_TYPE,
                    'field' => 'cDocuments',
                    'file' => 'data:text/plain;base64,' . base64_encode('edit denied payload'),
                ], CreateParams::create());
            },
            "No access to field 'cDocuments'."
        );
        $this->assertSame(
            0,
            $this->getEntityManager()
                ->getRDBRepositoryByClass(Attachment::class)
                ->where(['name' => 'blocked-readonly-cdoc.txt'])
                ->count(),
            'Denied Attachment upload for read=yes/edit=no field cDocuments must persist 0 rows.'
        );

        // Edit is denied: submitting cDocumentsIds on Task create() or update() must strip the field via filterInput().
        $createdByReadOnly = $taskServiceReadOnly->create((object) [
            'name' => 'Task Created With ReadOnly cDocuments',
            'assignedUserId' => $readOnlyCustomUserId,
            'cDocumentsIds' => $attrsReadOnly->cDocumentsIds,
        ], CreateParams::create())->getEntity();

        $this->assertSame(
            0,
            $this->getEntityManager()
                ->getRDBRepositoryByClass(Task::class)
                ->getRelation($createdByReadOnly, 'cDocuments')
                ->count(),
            'Task create() must strip edit-forbidden cDocumentsIds and link 0 cDocuments attachments.'
        );

        $taskServiceReadOnly->update($taskId, (object) [
            'cDocumentsIds' => [],
        ], UpdateParams::create());

        $reloadedOrigTask = $this->getEntityManager()
            ->getRDBRepositoryByClass(Task::class)
            ->getById($taskId);
        $this->assertNotNull($reloadedOrigTask);
        $origCustomAttachments = $this->getEntityManager()
            ->getRDBRepositoryByClass(Task::class)
            ->getRelation($reloadedOrigTask, 'cDocuments')
            ->find();
        $this->assertCount(
            1,
            $origCustomAttachments,
            'Task update() by a read=yes/edit=no user must not clear existing cDocuments attachments.'
        );
        } finally {
            $this->authenticate();
            $cleanupMeta = $this->getMetadata();
            $cleanupMeta->clearChanges();
            $cleanupMeta->delete('entityDefs', Task::ENTITY_TYPE, ['fields.cDocuments']);
            $cleanupMeta->save();
            $this->getDataManager()->clearCache();
        }
    }

    /**
     * Regression test for commit 772d0dcbed: Attachment read ACL for Settings allows ONLY the
     * `companyLogo` field (`relatedType = 'Settings' && field = 'companyLogo'`) and denies other
     * arbitrary Settings attachments for both regular non-admin users and portal users, while
     * denying edit/delete on `companyLogo` for non-admin/portal users and allowing Admin to read
     * non-logo Settings attachments as a positive control.
     *
     * On 772d0dcbed~1, both Acl\Attachment\AccessChecker and AclPortal\Attachment\AccessChecker
     * returned true for ANY attachment with `parentType === 'Settings'`, allowing non-admin and
     * portal users to read unrelated Settings attachments.
     *
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testSettingsAttachmentReadAclAllowsCompanyLogoOnlyAndDeniesOtherSettingsAttachments(): void
    {
        $em = $this->getEntityManager();

        $admin = $this->createUser([
            'userName' => 'settings-logo-admin',
            'lastName' => 'LogoAdmin',
            'type' => User::TYPE_ADMIN,
        ]);

        $this->createUser([
            'userName' => 'settings-logo-regular',
            'lastName' => 'LogoRegular',
        ]);

        $contact = $em->createEntity(Contact::ENTITY_TYPE, [
            'firstName' => 'Portal',
            'lastName' => 'Viewer',
        ]);

        $portal = $em->createEntity(Portal::ENTITY_TYPE, [
            'name' => 'Settings ACL Portal',
        ]);

        $this->createUser([
            'userName' => 'settings-logo-portal',
            'lastName' => 'LogoPortal',
            'portalsIds' => [$portal->getId()],
            'contactId' => $contact->getId(),
        ], [], true);

        $pngBytes = $this->getValidPngBytes();

        // (a) Company logo with both relatedType and parentType = Settings, field = 'companyLogo'.
        $companyLogo = $em->getRDBRepositoryByClass(Attachment::class)->getNew()
            ->setName('company-logo.png')
            ->setType('image/png')
            ->setRole(Attachment::ROLE_ATTACHMENT)
            ->setTargetField('companyLogo')
            ->setMultiple([
                'relatedType' => Settings::ENTITY_TYPE,
                'parentType' => Settings::ENTITY_TYPE,
            ])
            ->setContents($pngBytes);
        $em->saveEntity($companyLogo, [SaveOption::CREATED_BY_ID => $admin->getId()]);

        // (b) Company logo stored via relatedType = Settings only (real image field layout).
        $companyLogoRelatedOnly = $em->getRDBRepositoryByClass(Attachment::class)->getNew()
            ->setName('company-logo-related.png')
            ->setType('image/png')
            ->setRole(Attachment::ROLE_ATTACHMENT)
            ->setTargetField('companyLogo')
            ->setMultiple([
                'relatedType' => Settings::ENTITY_TYPE,
                'parentType' => null,
            ])
            ->setContents($pngBytes);
        $em->saveEntity($companyLogoRelatedOnly, [SaveOption::CREATED_BY_ID => $admin->getId()]);

        // (c) Arbitrary non-companyLogo Settings attachment owned by admin.
        $otherSettingsAttachment = $em->getRDBRepositoryByClass(Attachment::class)->getNew()
            ->setName('other-secret-settings.txt')
            ->setType('text/plain')
            ->setRole(Attachment::ROLE_ATTACHMENT)
            ->setTargetField('otherSecretField')
            ->setMultiple([
                'parentType' => Settings::ENTITY_TYPE,
                'relatedType' => Settings::ENTITY_TYPE,
            ])
            ->setContents('classified non-logo settings attachment');
        $em->saveEntity($otherSettingsAttachment, [SaveOption::CREATED_BY_ID => $admin->getId()]);

        $companyLogoId = $companyLogo->getId();
        $companyLogoRelatedOnlyId = $companyLogoRelatedOnly->getId();
        $otherSettingsAttachmentId = $otherSettingsAttachment->getId();
        $portalId = $portal->getId();

        // Regular non-admin user: companyLogo read allowed (edit/delete denied), other Settings attachment denied.
        $this->authenticate('settings-logo-regular');
        $this->assertSettingsAttachmentAccessForCurrentUser(
            $companyLogoId,
            $companyLogoRelatedOnlyId,
            $otherSettingsAttachmentId,
            'regular non-admin user'
        );

        // Admin positive control: admin user IS allowed to read the non-logo Settings attachment.
        $this->authenticate('settings-logo-admin');
        $adminAttachmentRepo = $this->getEntityManager()->getRDBRepositoryByClass(Attachment::class);
        $adminOtherEntity = $adminAttachmentRepo->getById($otherSettingsAttachmentId);
        $this->assertNotNull($adminOtherEntity);

        $adminAcl = $this->getContainer()->getByClass(Acl::class);
        $this->assertTrue(
            $adminAcl->checkEntityRead($adminOtherEntity),
            'Admin positive control: admin must be allowed to read non-logo Settings attachment.'
        );

        $adminAttachmentService = $this->getContainer()
            ->getByClass(ServiceContainer::class)
            ->getByClass(Attachment::class);
        $fetchedOtherByAdmin = $adminAttachmentService->getEntity($otherSettingsAttachmentId);
        $this->assertNotNull($fetchedOtherByAdmin);
        $this->assertSame($otherSettingsAttachmentId, $fetchedOtherByAdmin->getId());
        $this->assertSame('other-secret-settings.txt', $fetchedOtherByAdmin->getName());
        $this->assertSame('otherSecretField', $fetchedOtherByAdmin->getTargetField());

        // Portal user: companyLogo read allowed (edit/delete denied), other Settings attachment denied.
        $this->auth(
            userName: 'settings-logo-portal',
            portalId: $portalId,
        );

        $portalApp = $this->createApplication(
            portalId: $portalId,
            reuse: true,
        );

        $this->setApplication($portalApp);

        $this->assertSettingsAttachmentAccessForCurrentUser(
            $companyLogoId,
            $companyLogoRelatedOnlyId,
            $otherSettingsAttachmentId,
            'portal user'
        );
    }

    /**
     * Verifies Attachment\Checker blocks spoofed payloads masquerading as images via finfo while
     * accepting real PNG bytes (both directly and end-to-end via Attachment Record\Service::create()),
     * and Attachment\AccessChecker strictly rejects disallowed roles, role/field-type mismatches,
     * and unauthorized scopes with HTTP 403 Forbidden (zero rows persisted and zero files written),
     * while accepting admin uploads targeting Settings.companyLogo as a positive control.
     *
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testAttachmentCheckerBlocksSpoofedMimeExtensionAndAccessCheckerRejectsInvalidRoles(): void
    {
        $disabledClassesRaw = ini_get('disable_classes');
        $disabledClasses = is_string($disabledClassesRaw)
            ? array_map(static fn (string $c): string => strtolower(ltrim(trim($c), '\\')), explode(',', $disabledClassesRaw))
            : [];
        $this->assertTrue(
            extension_loaded('fileinfo')
            && class_exists('\finfo')
            && !in_array('finfo', $disabledClasses, true)
            && defined('FILEINFO_MIME_TYPE'),
            'ext-fileinfo must be enabled and \\finfo must not be listed in disable_classes to verify detected MIME type enforcement.'
        );

        $this->createUser([
            'userName' => 'attach-security-regular',
            'lastName' => 'AttachRegular',
        ], [
            'data' => [
                Task::ENTITY_TYPE => [
                    Table::ACTION_CREATE => Table::LEVEL_YES,
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_EDIT => Table::LEVEL_ALL,
                    Table::ACTION_DELETE => Table::LEVEL_NO,
                ],
                Email::ENTITY_TYPE => [
                    Table::ACTION_CREATE => Table::LEVEL_YES,
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_EDIT => Table::LEVEL_ALL,
                    Table::ACTION_DELETE => Table::LEVEL_NO,
                ],
            ],
        ]);

        $this->createUser([
            'userName' => 'attach-security-admin',
            'lastName' => 'AttachAdmin',
            'type' => User::TYPE_ADMIN,
        ]);

        $this->authenticate('attach-security-regular');

        $em = $this->getEntityManager();
        $validPng = $this->getValidPngBytes();
        $spoofedPhpPayload = '<?php echo "spoofed"; ?>';
        $spoofedTextPayload = 'plain text pretending to be a png image';

        $checker = $this->getInjectableFactory()->create(AttachmentChecker::class);

        // 1. Checker blocks PHP payload disguised as evil.png (image/png) via finfo.
        $spoofedPhpAttachment = $em->getRDBRepositoryByClass(Attachment::class)->getNew()
            ->setName('evil.png')
            ->setType('image/png')
            ->setRole(Attachment::ROLE_INLINE_ATTACHMENT)
            ->setTargetField('body')
            ->setMultiple(['parentType' => Email::ENTITY_TYPE])
            ->setContents($spoofedPhpPayload);

        $this->assertForbiddenThrown(
            static function () use ($checker, $spoofedPhpAttachment): void {
                $checker->checkType($spoofedPhpAttachment);
            },
            'Detected mime type does not correspond to extension.',
            ForbiddenSilent::class
        );

        // 2. Checker blocks plain-text payload disguised as avatar.png on an image field.
        $spoofedTextAttachment = $em->getRDBRepositoryByClass(Attachment::class)->getNew()
            ->setName('fake-avatar.png')
            ->setType('image/png')
            ->setRole(Attachment::ROLE_ATTACHMENT)
            ->setTargetField('avatar')
            ->setMultiple(['relatedType' => User::ENTITY_TYPE])
            ->setContents($spoofedTextPayload);

        $this->assertForbiddenThrown(
            static function () use ($checker, $spoofedTextAttachment): void {
                $checker->checkType($spoofedTextAttachment);
            },
            'Detected mime type does not correspond to extension.',
            ForbiddenSilent::class
        );

        // 3. Checker blocks passed MIME type mismatch against extension.
        $wrongPassedType = $em->getRDBRepositoryByClass(Attachment::class)->getNew()
            ->setName('mismatch.png')
            ->setType('image/jpeg')
            ->setRole(Attachment::ROLE_INLINE_ATTACHMENT)
            ->setTargetField('body')
            ->setMultiple(['parentType' => Email::ENTITY_TYPE])
            ->setContents($validPng);

        $this->assertForbiddenThrown(
            static function () use ($checker, $wrongPassedType): void {
                $checker->checkType($wrongPassedType);
            },
            'Passed type does not correspond to extension.',
            ForbiddenSilent::class
        );

        // 4. Checker blocks non-image extension for inline attachment.
        $phpExtension = $em->getRDBRepositoryByClass(Attachment::class)->getNew()
            ->setName('shell.php')
            ->setType('text/x-php')
            ->setRole(Attachment::ROLE_INLINE_ATTACHMENT)
            ->setTargetField('body')
            ->setMultiple(['parentType' => Email::ENTITY_TYPE])
            ->setContents($spoofedPhpPayload);

        $this->assertForbiddenThrown(
            static function () use ($checker, $phpExtension): void {
                $checker->checkType($phpExtension);
            },
            'Not allowed file type.',
            ForbiddenSilent::class
        );

        // 5. Checker accepts a real valid PNG image on both inline wysiwyg and image fields.
        $validInlinePng = $em->getRDBRepositoryByClass(Attachment::class)->getNew()
            ->setName('valid-inline.png')
            ->setType('image/png')
            ->setRole(Attachment::ROLE_INLINE_ATTACHMENT)
            ->setTargetField('body')
            ->setMultiple(['parentType' => Email::ENTITY_TYPE])
            ->setContents($validPng);
        $checker->checkType($validInlinePng);

        $validAvatarPng = $em->getRDBRepositoryByClass(Attachment::class)->getNew()
            ->setName('valid-avatar.png')
            ->setType('image/png')
            ->setRole(Attachment::ROLE_ATTACHMENT)
            ->setTargetField('avatar')
            ->setMultiple(['relatedType' => User::ENTITY_TYPE])
            ->setContents($validPng);
        $checker->checkType($validAvatarPng);

        // 6. End-to-end Attachment Record\Service::create(): spoofed PNG rejected & not persisted,
        //    real PNG accepted & persisted in MariaDB.
        $attachmentService = $this->getContainer()
            ->getByClass(ServiceContainer::class)
            ->getByClass(Attachment::class);

        $this->assertForbiddenThrown(
            static function () use ($attachmentService, $spoofedPhpPayload): void {
                $attachmentService->create((object) [
                    'name' => 'evil-upload.png',
                    'type' => 'image/png',
                    'role' => Attachment::ROLE_INLINE_ATTACHMENT,
                    'parentType' => Email::ENTITY_TYPE,
                    'field' => 'body',
                    'file' => 'data:image/png;base64,' . base64_encode($spoofedPhpPayload),
                ], CreateParams::create());
            },
            'Detected mime type does not correspond to extension.',
            ForbiddenSilent::class
        );

        $this->assertSame(
            0,
            $em->getRDBRepositoryByClass(Attachment::class)
                ->where(['name' => 'evil-upload.png'])
                ->count(),
            'Spoofed PNG upload must not leave an Attachment row in MariaDB.'
        );

        $createdPng = $attachmentService->create((object) [
            'name' => 'legit-upload.png',
            'type' => 'image/png',
            'role' => Attachment::ROLE_INLINE_ATTACHMENT,
            'parentType' => Email::ENTITY_TYPE,
            'field' => 'body',
            'file' => 'data:image/png;base64,' . self::VALID_1X1_PNG_BASE64,
        ], CreateParams::create())->getEntity();

        $reloadedPng = $em->getRDBRepositoryByClass(Attachment::class)->getById($createdPng->getId());
        $this->assertNotNull($reloadedPng);
        $this->assertSame('legit-upload.png', $reloadedPng->getName());
        $this->assertSame('image/png', $reloadedPng->getType());
        $this->assertSame(strlen($validPng), $reloadedPng->getSize());

        // 7. End-to-end Attachment Record\Service::create() enforces CreateInputFilter +
        //    Attachment\AccessChecker (disallowed roles, role/field-type mismatches, and
        //    unauthorized scopes), strictly throwing HTTP 403 Forbidden and persisting ZERO
        //    rows in MariaDB and ZERO uploaded files on rejection.
        $validPngDataUri = 'data:image/png;base64,' . self::VALID_1X1_PNG_BASE64;
        $attachmentCountBeforeEndToEnd = $em->getRDBRepositoryByClass(Attachment::class)->count();
        $uploadFilesBeforeEndToEnd = $this->getFileManager()->getFileList('data/upload', false, '', true);

        $this->assertForbiddenThrown(
            static function () use ($attachmentService, $validPngDataUri): void {
                $attachmentService->create((object) [
                    'name' => 'blocked-export-role.png',
                    'type' => 'image/png',
                    'role' => Attachment::ROLE_EXPORT_FILE,
                    'parentType' => Task::ENTITY_TYPE,
                    'field' => 'attachments',
                    'file' => $validPngDataUri,
                ], CreateParams::create());
            },
            'Role not allowed.'
        );

        $this->assertForbiddenThrown(
            static function () use ($attachmentService, $validPngDataUri): void {
                $attachmentService->create((object) [
                    'name' => 'blocked-inline-mismatch.png',
                    'type' => 'image/png',
                    'role' => Attachment::ROLE_INLINE_ATTACHMENT,
                    'parentType' => Task::ENTITY_TYPE,
                    'field' => 'attachments',
                    'file' => $validPngDataUri,
                ], CreateParams::create());
            },
            'is not allowed for Inline Attachment'
        );

        $this->assertForbiddenThrown(
            static function () use ($attachmentService, $validPngDataUri): void {
                $attachmentService->create((object) [
                    'name' => 'blocked-case-scope.png',
                    'type' => 'image/png',
                    'role' => Attachment::ROLE_ATTACHMENT,
                    'parentType' => CaseObj::ENTITY_TYPE,
                    'field' => 'attachments',
                    'file' => $validPngDataUri,
                ], CreateParams::create());
            },
            'No access to Case.'
        );

        // Strict HTTP 403 Forbidden-only end-to-end checks for role/field-type mismatches
        // verifying 0 rows in MariaDB attachment table and 0 new files under data/upload.
        $blockedTaskDescriptionFilename = 'blocked-task-description-inline.png';
        $uploadFilesBeforeTaskDescAttempt = $this->getFileManager()->getFileList('data/upload', false, '', true);

        $this->assertForbiddenThrown(
            static function () use ($attachmentService, $blockedTaskDescriptionFilename, $validPngDataUri): void {
                $attachmentService->create((object) [
                    'name' => $blockedTaskDescriptionFilename,
                    'type' => 'image/png',
                    'role' => Attachment::ROLE_INLINE_ATTACHMENT,
                    'parentType' => Task::ENTITY_TYPE,
                    'field' => 'description',
                    'file' => $validPngDataUri,
                ], CreateParams::create());
            },
            'is not allowed for Inline Attachment'
        );

        $rawTaskDescAttachmentCount = $em->getSqlExecutor()
            ->execute("SELECT COUNT(*) FROM attachment WHERE name = '$blockedTaskDescriptionFilename'")
            ->fetchColumn();
        $this->assertNotFalse($rawTaskDescAttachmentCount);
        $this->assertSame(
            0,
            (int) $rawTaskDescAttachmentCount,
            'Rejected Task.description inline attachment upload must persist 0 rows in MariaDB attachment table.'
        );

        $uploadFilesAfterTaskDescAttempt = $this->getFileManager()->getFileList('data/upload', false, '', true);
        $this->assertEqualsCanonicalizing(
            $uploadFilesBeforeTaskDescAttempt,
            $uploadFilesAfterTaskDescAttempt,
            'Rejected Task.description inline attachment upload must not write any uploaded file to data/upload.'
        );

        $blockedEmailBodyFilename = 'blocked-email-body-attachment.png';
        $uploadFilesBeforeEmailBodyAttempt = $this->getFileManager()->getFileList('data/upload', false, '', true);

        $this->assertForbiddenThrown(
            static function () use ($attachmentService, $blockedEmailBodyFilename, $validPngDataUri): void {
                $attachmentService->create((object) [
                    'name' => $blockedEmailBodyFilename,
                    'type' => 'image/png',
                    'role' => Attachment::ROLE_ATTACHMENT,
                    'parentType' => Email::ENTITY_TYPE,
                    'field' => 'body',
                    'file' => $validPngDataUri,
                ], CreateParams::create());
            },
            'is not allowed for Attachment'
        );

        $rawEmailBodyAttachmentCount = $em->getSqlExecutor()
            ->execute("SELECT COUNT(*) FROM attachment WHERE name = '$blockedEmailBodyFilename'")
            ->fetchColumn();
        $this->assertNotFalse($rawEmailBodyAttachmentCount);
        $this->assertSame(
            0,
            (int) $rawEmailBodyAttachmentCount,
            'Rejected Email.body attachment upload must persist 0 rows in MariaDB attachment table.'
        );

        $uploadFilesAfterEmailBodyAttempt = $this->getFileManager()->getFileList('data/upload', false, '', true);
        $this->assertEqualsCanonicalizing(
            $uploadFilesBeforeEmailBodyAttempt,
            $uploadFilesAfterEmailBodyAttempt,
            'Rejected Email.body attachment upload must not write any uploaded file to data/upload.'
        );

        // Note: Non-admin Attachment upload targeting Settings.companyLogo currently raises an
        // unhandled HTTP 500 Acl\Exceptions\NotImplemented on EspoCRM 10.1.4 (Tools\Attachment\AccessChecker
        // delegates to AccessCheckerFactory for non-scope Settings); it is intentionally excluded from
        // QaRegression rather than normalized as a green PASS.

        $this->assertSame(
            $attachmentCountBeforeEndToEnd,
            $em->getRDBRepositoryByClass(Attachment::class)->count(),
            'All rejected end-to-end Attachment Record\\Service::create() attempts must persist 0 rows.'
        );
        $this->assertEqualsCanonicalizing(
            $uploadFilesBeforeEndToEnd,
            $this->getFileManager()->getFileList('data/upload', false, '', true),
            'All rejected end-to-end Attachment Record\\Service::create() attempts must write 0 files to data/upload.'
        );

        // Direct Attachment\AccessChecker matrix checks for field-type and scope-level rejections.
        $accessChecker = $this->getInjectableFactory()->create(AttachmentAccessChecker::class);

        $this->assertForbiddenThrown(
            static function () use ($accessChecker): void {
                $accessChecker->check(
                    new FieldData('description', Task::ENTITY_TYPE, null),
                    Attachment::ROLE_INLINE_ATTACHMENT
                );
            },
            'is not allowed for Inline Attachment'
        );

        $this->assertForbiddenThrown(
            static function () use ($accessChecker): void {
                $accessChecker->check(
                    new FieldData('body', Email::ENTITY_TYPE, null),
                    Attachment::ROLE_ATTACHMENT
                );
            },
            'is not allowed for Attachment'
        );

        // Positive controls for regular user on permitted fields and roles.
        $accessChecker->check(
            new FieldData('attachments', Task::ENTITY_TYPE, null),
            Attachment::ROLE_ATTACHMENT
        );
        $accessChecker->check(
            new FieldData('body', Email::ENTITY_TYPE, null),
            Attachment::ROLE_INLINE_ATTACHMENT
        );

        // Positive control: admin user IS allowed to target Settings.companyLogo end-to-end.
        $this->authenticate('attach-security-admin');

        $adminAttachmentService = $this->getContainer()
            ->getByClass(ServiceContainer::class)
            ->getByClass(Attachment::class);
        $adminLogo = $adminAttachmentService->create((object) [
            'name' => 'admin-settings-logo.png',
            'type' => 'image/png',
            'role' => Attachment::ROLE_ATTACHMENT,
            'relatedType' => Settings::ENTITY_TYPE,
            'field' => 'companyLogo',
            'file' => $validPngDataUri,
        ], CreateParams::create())->getEntity();

        $this->assertNotNull($em->getRDBRepositoryByClass(Attachment::class)->getById($adminLogo->getId()));

        // End-to-end FieldType::IMAGE upload on User.avatar: spoofed PNG content MUST be rejected
        // with 403 and 0 persisted rows, while a valid 1x1 PNG MUST succeed.
        $attCountBeforeAvatar = $em->getRDBRepositoryByClass(Attachment::class)->count();
        $spoofedAvatarDataUri = 'data:image/png;base64,' . base64_encode('<html><script>alert(1)</script></html>');
        $this->assertForbiddenThrown(
            static function () use ($adminAttachmentService, $spoofedAvatarDataUri): void {
                $adminAttachmentService->create((object) [
                    'name' => 'spoofed-avatar.png',
                    'type' => 'image/png',
                    'role' => Attachment::ROLE_ATTACHMENT,
                    'relatedType' => User::ENTITY_TYPE,
                    'field' => 'avatar',
                    'file' => $spoofedAvatarDataUri,
                ], CreateParams::create());
            },
            'Detected mime type does not correspond to extension.',
            ForbiddenSilent::class
        );
        $this->assertSame(
            $attCountBeforeAvatar,
            $em->getRDBRepositoryByClass(Attachment::class)->count(),
            'Spoofed PNG targeting User.avatar (FieldType::IMAGE) must not persist an Attachment row.'
        );

        $validAvatar = $adminAttachmentService->create((object) [
            'name' => 'valid-avatar.png',
            'type' => 'image/png',
            'role' => Attachment::ROLE_ATTACHMENT,
            'relatedType' => User::ENTITY_TYPE,
            'field' => 'avatar',
            'file' => $validPngDataUri,
        ], CreateParams::create())->getEntity();
        $this->assertNotNull($em->getRDBRepositoryByClass(Attachment::class)->getById($validAvatar->getId()));

        // Cross-user IDOR on Attachment\Service::copy(): regular user with Task create/edit=all
        // MUST be denied copying an unreadable private Case attachment onto Task.attachments (403, 0 rows).
        $this->authenticate();
        $privateCase = $this->getEntityManager()->createEntity(CaseObj::ENTITY_TYPE, [
            'name' => 'QA Private Case For Copy IDOR',
        ]);
        $privateCaseAtt = $this->getEntityManager()->getRDBRepositoryByClass(Attachment::class)->getNew()
            ->setName('private-case-secret.txt')
            ->setType('text/plain')
            ->setRole(Attachment::ROLE_ATTACHMENT)
            ->setParent($privateCase)
            ->setTargetField('attachments')
            ->setContents('private-case-copy-idor-payload');
        $this->getEntityManager()->saveEntity($privateCaseAtt);
        $privateCaseAttId = $privateCaseAtt->getId();

        $this->authenticate('attach-security-regular');
        $attCountBeforeCopy = $this->getEntityManager()->getRDBRepositoryByClass(Attachment::class)->count();
        $copyToolSvc = $this->getInjectableFactory()->create(AttachmentToolService::class);
        $this->assertForbiddenThrown(
            static function () use ($copyToolSvc, $privateCaseAttId): void {
                $copyToolSvc->copy(
                    $privateCaseAttId,
                    new FieldData('attachments', Task::ENTITY_TYPE, null),
                );
            }
        );
        $this->assertSame(
            $attCountBeforeCopy,
            $this->getEntityManager()->getRDBRepositoryByClass(Attachment::class)->count(),
            'Denied Attachment\Service::copy() cross-user IDOR must create 0 Attachment rows.'
        );

        // Positive control for Attachment\Service::copy(): copying a readable attachment owned by
        // `attach-security-regular` onto `Task.attachments` MUST succeed and persist matching contents.
        $activeRegularUserId = $this->getContainer()->getByClass(User::class)->getId();
        $readableTask = $this->getEntityManager()->createEntity(Task::ENTITY_TYPE, [
            'name' => 'QA Readable Task For Copy Control',
            'assignedUserId' => $activeRegularUserId,
        ]);
        $readablePayload = 'readable-task-attachment-copy-positive-control';
        $readableAtt = $this->getEntityManager()->getRDBRepositoryByClass(Attachment::class)->getNew()
            ->setName('readable-copy-source.txt')
            ->setType('text/plain')
            ->setRole(Attachment::ROLE_ATTACHMENT)
            ->setParent($readableTask)
            ->setTargetField('attachments')
            ->setContents($readablePayload);
        $this->getEntityManager()->saveEntity($readableAtt);
        $readableAttId = $readableAtt->getId();

        $copiedAtt = $copyToolSvc->copy(
            $readableAttId,
            new FieldData('attachments', Task::ENTITY_TYPE, null),
        );
        $this->assertNotSame($readableAttId, $copiedAtt->getId());
        $this->assertSame(Task::ENTITY_TYPE, $copiedAtt->getParentType());
        $this->assertSame('attachments', $copiedAtt->getTargetField());
        $this->assertSame(Attachment::ROLE_ATTACHMENT, $copiedAtt->getRole());
        $persistedCopy = $this->getEntityManager()->getRDBRepositoryByClass(Attachment::class)->getById($copiedAtt->getId());
        $this->assertInstanceOf(Attachment::class, $persistedCopy);
        /** @var \Espo\Core\FileStorage\Manager $fileStorageManager */
        $fileStorageManager = $this->getContainer()->get('fileStorageManager');
        $this->assertSame(
            $readablePayload,
            $fileStorageManager->getContents($persistedCopy),
            'Positive control: Attachment\Service::copy() on readable attachment must persist identical file contents.'
        );
    }

    /**
     * Verifies UploadUrlService::uploadImage() positive flow, SSRF/field-ACL/MIME negative guards,
     * Attachment\Service::copy() compatibility, and Dompdf\ImageSourceProvider::get($id, applyAcl: true)
     * cross-user ACL + spoofed-image rejection on real MariaDB (zero network via UrlCheck + ClientFactory
     * transport boundary binding only).
     *
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testUploadUrlServicePositiveFlowCopyAndDompdfImageSourceProviderAcl(): void
    {
        $validPngBytes = $this->getValidPngBytes();
        $expectedDataUri = 'data:image/png;base64,' . base64_encode($validPngBytes);

        $this->createUser([
            'userName' => 'url-upload-regular',
            'lastName' => 'UrlUploadRegular',
        ], [
            'data' => [
                Task::ENTITY_TYPE => [
                    Table::ACTION_CREATE => Table::LEVEL_YES,
                    Table::ACTION_READ => Table::LEVEL_OWN,
                    Table::ACTION_EDIT => Table::LEVEL_OWN,
                    Table::ACTION_DELETE => Table::LEVEL_NO,
                ],
                CaseObj::ENTITY_TYPE => [
                    Table::ACTION_CREATE => Table::LEVEL_NO,
                    Table::ACTION_READ => Table::LEVEL_NO,
                    Table::ACTION_EDIT => Table::LEVEL_NO,
                    Table::ACTION_DELETE => Table::LEVEL_NO,
                ],
            ],
        ]);

        $this->createUser([
            'userName' => 'url-upload-field-denied',
            'lastName' => 'UrlUploadFieldDenied',
        ], [
            'data' => [
                Task::ENTITY_TYPE => [
                    Table::ACTION_CREATE => Table::LEVEL_YES,
                    Table::ACTION_READ => Table::LEVEL_OWN,
                    Table::ACTION_EDIT => Table::LEVEL_OWN,
                    Table::ACTION_DELETE => Table::LEVEL_NO,
                ],
            ],
            Role::FIELD_FIELD_DATA => [
                Task::ENTITY_TYPE => [
                    'attachments' => [
                        Table::ACTION_READ => Table::LEVEL_YES,
                        Table::ACTION_EDIT => Table::LEVEL_NO,
                    ],
                ],
            ],
        ]);

        $this->authenticate();
        $originalUploadMaxSize = $this->getContainer()->getByClass(Config::class)->get('attachmentUploadMaxSize');

        try {
        $this->setConfigParams(['attachmentUploadMaxSize' => 1]);
        $this->authenticate();
        $em = $this->getEntityManager();
        $countAllAttachments = fn (): int => (int) $this->getEntityManager()
            ->getSqlExecutor()
            ->execute('SELECT COUNT(*) FROM attachment')
            ->fetchColumn();
        $injectableFactory = $this->getInjectableFactory();
        $realHostCheck = $injectableFactory->create(HostCheck::class);
        /** @var FileStorageManager $fileStorageManager */
        $fileStorageManager = $this->getContainer()->get('fileStorageManager');

        $cleanUrl = 'https://cdn.example.test/qa-reg-avatar.png';
        $paramMimeUrl = 'https://cdn.example.test/qa-reg-avatar-param.png';
        $noHeaderQueryUrl = 'https://cdn.example.test/no-header-avatar.png?token=qa123&v=2';
        $badMimeUrl = 'https://cdn.example.test/not-an-image.txt';
        $emptyBodyUrl = 'https://cdn.example.test/empty-avatar.png';
        $noHeaderUnknownExtUrl = 'https://cdn.example.test/missing-ext-avatar.unknownext?x=1';
        $sendErrorUrl = 'https://cdn.example.test/transport-failure.png';
        $oversizedUrl = 'https://cdn.example.test/oversized-avatar.png';
        $httpRequests = 0;
        /** @var list<HttpClientOptions> $capturedHttpOptions */
        $capturedHttpOptions = [];
        $recordHttpRequest = static function () use (&$httpRequests): void {
            $httpRequests++;
        };
        $getHttpRequests = static function () use (&$httpRequests): int {
            return $httpRequests;
        };
        $recordHttpOptions = static function (HttpClientOptions $options) use (&$capturedHttpOptions): void {
            $capturedHttpOptions[] = $options;
        };

        $detailsObtainer = $injectableFactory->create(DetailsObtainer::class);
        $probeAvatarAtt = $em->getRDBRepositoryByClass(Attachment::class)->getNew()
            ->setTargetField('avatar')
            ->set('relatedType', User::ENTITY_TYPE);
        $avatarMaxSize = $detailsObtainer->getUploadMaxSize($probeAvatarAtt);
        $this->assertSame(1024 * 1024, $avatarMaxSize, 'Temporarily lowered attachmentUploadMaxSize=1 must yield 1 MiB upload limit.');

        $oversizedStreamClosed = false;
        $oversizedBytesRead = 0;
        $makeOversizedStream = static function () use ($avatarMaxSize, &$oversizedStreamClosed, &$oversizedBytesRead): StreamInterface {
            $totalLimit = $avatarMaxSize + 65536;

            return new class ($totalLimit, $oversizedStreamClosed, $oversizedBytesRead) implements StreamInterface {
                private int $pos = 0;

                public function __construct(
                    private int $totalLength,
                    private bool &$closed,
                    private int &$bytesRead,
                ) {}

                public function __toString(): string { return ''; }
                public function close(): void { $this->closed = true; }
                public function detach() { $this->closed = true; return null; }
                public function getSize(): ?int { return null; }
                public function tell(): int { return $this->pos; }
                public function eof(): bool { return $this->closed || $this->pos >= $this->totalLength; }
                public function isSeekable(): bool { return false; }
                public function seek(int $offset, int $whence = SEEK_SET): void { throw new RuntimeException('Not seekable'); }
                public function rewind(): void { $this->pos = 0; }
                public function isWritable(): bool { return false; }
                public function write(string $string): int { throw new RuntimeException('Not writable'); }
                public function isReadable(): bool { return !$this->closed; }
                public function read(int $length): string
                {
                    if ($this->eof()) {
                        return '';
                    }
                    $chunkLen = min($length, $this->totalLength - $this->pos);
                    $this->pos += $chunkLen;
                    $this->bytesRead += $chunkLen;

                    return str_repeat('A', $chunkLen);
                }
                public function getContents(): string { return ''; }
                public function getMetadata(?string $key = null): mixed { return $key === null ? [] : null; }
            };
        };

        $routeTable = [
            $cleanUrl => ['status' => 200, 'contentType' => 'image/png', 'body' => $validPngBytes],
            $paramMimeUrl => ['status' => 200, 'contentType' => 'image/png; charset=binary', 'body' => $validPngBytes],
            $noHeaderQueryUrl => ['status' => 200, 'contentType' => null, 'body' => $validPngBytes],
            $badMimeUrl => ['status' => 200, 'contentType' => 'text/plain', 'body' => 'plain-text-not-image'],
            $emptyBodyUrl => ['status' => 200, 'contentType' => 'image/png', 'body' => ''],
            $noHeaderUnknownExtUrl => ['status' => 200, 'contentType' => null, 'body' => $validPngBytes],
        ];

        $urlCheck = new class ($realHostCheck) extends UrlCheck {
            public function isUrlAndNotInternal(string $url): bool
            {
                if (str_starts_with($url, 'https://cdn.example.test/')) {
                    return true;
                }

                return parent::isUrlAndNotInternal($url);
            }
        };

        $makeHttpClientFactory = static function (InjectableFactory $factory) use (
            $urlCheck,
            $routeTable,
            $sendErrorUrl,
            $oversizedUrl,
            $makeOversizedStream,
            $recordHttpRequest,
            $recordHttpOptions,
        ): HttpClientFactory {
            return new class ($factory, $urlCheck, $routeTable, $sendErrorUrl, $oversizedUrl, $makeOversizedStream, $recordHttpRequest, $recordHttpOptions) extends HttpClientFactory {
                /**
                 * @param array<string, array{status: int, contentType: ?string, body: string}> $routeTable
                 * @param callable(): StreamInterface $makeOversizedStream
                 * @param \Closure(): void $onRequest
                 * @param \Closure(HttpClientOptions): void $onCreate
                 */
                public function __construct(
                    InjectableFactory $injectableFactory,
                    private UrlCheck $boundUrlCheck,
                    private array $routeTable,
                    private string $sendErrorUrl,
                    private string $oversizedUrl,
                    private $makeOversizedStream,
                    private \Closure $onRequest,
                    private \Closure $onCreate,
                ) {
                    parent::__construct($injectableFactory);
                }

                public function create(HttpClientOptions $options): HttpClientInstance
                {
                    ($this->onCreate)($options);

                    return new class ($options, $this->boundUrlCheck, $this->routeTable, $this->sendErrorUrl, $this->oversizedUrl, $this->makeOversizedStream, $this->onRequest) extends HttpClientInstance {
                        /**
                         * @param array<string, array{status: int, contentType: ?string, body: string}> $routeTable
                         * @param callable(): StreamInterface $makeOversizedStream
                         * @param \Closure(): void $onRequest
                         */
                        public function __construct(
                            HttpClientOptions $options,
                            UrlCheck $urlCheck,
                            private array $routeTable,
                            private string $sendErrorUrl,
                            private string $oversizedUrl,
                            private $makeOversizedStream,
                            private \Closure $onRequest,
                        ) {
                            parent::__construct($options, $urlCheck);
                        }

                        public function send(RequestInterface $request): ResponseInterface
                        {
                            ($this->onRequest)();
                            $uri = (string) $request->getUri();

                            if ($uri === $this->sendErrorUrl) {
                                throw new HttpClientConnectException('Simulated upstream connect failure.');
                            }

                            if ($uri === $this->oversizedUrl) {
                                return new GuzzlePsr7Response(
                                    200,
                                    ['Content-Type' => 'image/png'],
                                    ($this->makeOversizedStream)(),
                                );
                            }

                            if (!isset($this->routeTable[$uri])) {
                                return new GuzzlePsr7Response(404, ['Content-Type' => 'text/plain'], 'not found');
                            }

                            $entry = $this->routeTable[$uri];
                            $headers = $entry['contentType'] !== null
                                ? ['Content-Type' => $entry['contentType']]
                                : [];

                            return new GuzzlePsr7Response(
                                $entry['status'],
                                $headers,
                                $entry['body'],
                            );
                        }
                    };
                }
            };
        };

        $countUploadFiles = static function (): int {
            $dir = 'data/upload';
            if (!is_dir($dir)) {
                return 0;
            }
            $entries = scandir($dir);
            if (!is_array($entries)) {
                return 0;
            }
            $n = 0;
            foreach ($entries as $entry) {
                if ($entry !== '.' && $entry !== '..' && is_file($dir . '/' . $entry)) {
                    $n++;
                }
            }

            return $n;
        };

        $binding = BindingContainerBuilder::create()
            ->bindInstance(UrlCheck::class, $urlCheck)
            ->bindInstance(HttpClientFactory::class, $makeHttpClientFactory($injectableFactory))
            ->build();

        $uploadUrlService = $injectableFactory->createWithBinding(UploadUrlService::class, $binding);
        $copyService = $injectableFactory->create(AttachmentToolService::class);
        $adminImageProvider = $injectableFactory->create(ImageSourceProvider::class);

        $avatarFieldData = new FieldData('avatar', null, User::ENTITY_TYPE);

        // 1. Positive flow: clean URL -> MariaDB Attachment -> Service::copy() -> Dompdf ImageSourceProvider.
        $uploaded = $uploadUrlService->uploadImage($cleanUrl, $avatarFieldData);
        $persisted = $em->getRDBRepositoryByClass(Attachment::class)->getById($uploaded->getId());
        $this->assertInstanceOf(Attachment::class, $persisted);
        $this->assertSame('image/png', $persisted->getType());
        $this->assertSame(Attachment::ROLE_ATTACHMENT, $persisted->getRole());
        $this->assertSame('avatar', $persisted->getTargetField());
        $this->assertSame($validPngBytes, $fileStorageManager->getContents($persisted));
        $this->assertSame(1, $httpRequests);

        $copied = $copyService->copy($uploaded->getId(), $avatarFieldData);
        $this->assertNotSame($uploaded->getId(), $copied->getId());
        $this->assertSame('image/png', $copied->getType());
        $this->assertSame($validPngBytes, $fileStorageManager->getContents($copied));

        $this->assertSame(
            $expectedDataUri,
            $adminImageProvider->get($uploaded->getId(), true),
            'Admin must render clean URL-uploaded image via Dompdf ImageSourceProvider::get() with applyAcl=true.'
        );

        // 1b. Parameterized Content-Type (`image/png; charset=binary`) normalization and missing Content-Type
        //     URL `?query`-stripped `.png` extension fallback (UploadUrlService.php:141-150).
        $reqBeforeParamMime = $getHttpRequests();
        $paramMimeUploaded = $uploadUrlService->uploadImage($paramMimeUrl, $avatarFieldData);
        $this->assertSame($reqBeforeParamMime + 1, $getHttpRequests());
        $persistedParamMime = $em->getRDBRepositoryByClass(Attachment::class)->getById($paramMimeUploaded->getId());
        $this->assertInstanceOf(Attachment::class, $persistedParamMime);
        $this->assertSame('image/png', $persistedParamMime->getType(), 'Content-Type parameters (`; charset=binary`) must be stripped to `image/png`.');
        $this->assertSame($validPngBytes, $fileStorageManager->getContents($persistedParamMime));

        $reqBeforeNoHeader = $getHttpRequests();
        $noHeaderUploaded = $uploadUrlService->uploadImage($noHeaderQueryUrl, $avatarFieldData);
        $this->assertSame($reqBeforeNoHeader + 1, $getHttpRequests());
        $persistedNoHeader = $em->getRDBRepositoryByClass(Attachment::class)->getById($noHeaderUploaded->getId());
        $this->assertInstanceOf(Attachment::class, $persistedNoHeader);
        $this->assertSame('image/png', $persistedNoHeader->getType(), 'Missing Content-Type must infer `image/png` from query-stripped `.png` extension.');
        $this->assertSame($validPngBytes, $fileStorageManager->getContents($persistedNoHeader));

        // 2. Negative SSRF guards: loopback, cloud metadata (169.254.169.254), and file:// scheme
        //    must throw ForbiddenSilent with 0 HTTP requests, 0 raw DB rows (incl. soft-deleted), & 0 disk files.
        $attCountBeforeNeg = $countAllAttachments();
        $diskBeforeSsrf = $countUploadFiles();
        foreach (
            [
                'http://127.0.0.1/ssrf-secret.png',
                'http://169.254.169.254/latest/meta-data/',
                'file:///etc/passwd',
            ] as $ssrfUrl
        ) {
            $reqCountBeforeSsrf = $getHttpRequests();
            $this->assertForbiddenThrown(
                static function () use ($uploadUrlService, $avatarFieldData, $ssrfUrl): void {
                    $uploadUrlService->uploadImage($ssrfUrl, $avatarFieldData);
                },
                'Not allowed URL.',
                ForbiddenSilent::class,
            );
            $this->assertSame($reqCountBeforeSsrf, $getHttpRequests(), "SSRF URL ($ssrfUrl) must be blocked before any HTTP request.");
            $this->assertSame($attCountBeforeNeg, $countAllAttachments(), "SSRF URL ($ssrfUrl) must insert 0 rows in attachment table.");
            $this->assertSame($diskBeforeSsrf, $countUploadFiles(), "SSRF URL ($ssrfUrl) must write 0 files to data/upload.");
        }

        // 3. Negative field-type guard: non-image field (Task.description) must throw Forbidden before HTTP.
        $reqCountBeforeField = $getHttpRequests();
        $this->assertForbiddenThrown(
            static function () use ($uploadUrlService, $cleanUrl): void {
                $uploadUrlService->uploadImage(
                    $cleanUrl,
                    new FieldData('description', Task::ENTITY_TYPE, null),
                );
            },
            'is not allowed for Attachment',
        );
        $this->assertSame($reqCountBeforeField, $getHttpRequests(), 'Disallowed field type must fail before HTTP.');
        $this->assertSame($attCountBeforeNeg, $countAllAttachments());

        // 4. Negative MIME / empty body / unknown extension without Content-Type / transport SendException /
        //    streaming maxSize guards: 0 raw DB rows & 0 new disk files, and every transport probe must increment $httpRequests.
        //    (Note: Espo\Core\HttpClient\Client sets `'http_errors' => false` and UploadUrlService does not
        //    inspect HTTP status codes directly — responses are filtered by Content-Type/extension/body/size.)
        $reqBeforeBadMime = $getHttpRequests();
        $diskBeforeNeg = $countUploadFiles();
        $caughtMimeErr = null;
        try {
            $uploadUrlService->uploadImage($badMimeUrl, $avatarFieldData);
        } catch (ErrorSilent $e) {
            $caughtMimeErr = $e;
        }
        $this->assertInstanceOf(ErrorSilent::class, $caughtMimeErr);
        $this->assertSame(500, $caughtMimeErr->getCode());
        $this->assertStringContainsString('Bad image data.', $caughtMimeErr->getMessage());
        $this->assertSame($reqBeforeBadMime + 1, $getHttpRequests(), 'Bad MIME probe must actually invoke HTTP transport.');
        $this->assertSame($attCountBeforeNeg, $countAllAttachments());
        $this->assertSame($diskBeforeNeg, $countUploadFiles(), 'Bad MIME rejection must leave 0 new files in data/upload.');

        foreach ([$emptyBodyUrl, $noHeaderUnknownExtUrl] as $badDataUrl) {
            $reqBeforeBadData = $getHttpRequests();
            $caughtBadData = null;
            try {
                $uploadUrlService->uploadImage($badDataUrl, $avatarFieldData);
            } catch (ErrorSilent $e) {
                $caughtBadData = $e;
            }
            $this->assertInstanceOf(ErrorSilent::class, $caughtBadData);
            $this->assertSame(500, $caughtBadData->getCode());
            $this->assertStringContainsString('Bad image data.', $caughtBadData->getMessage());
            $this->assertSame($reqBeforeBadData + 1, $getHttpRequests(), "Probe ($badDataUrl) must actually invoke HTTP transport.");
            $this->assertSame($attCountBeforeNeg, $countAllAttachments());
            $this->assertSame($diskBeforeNeg, $countUploadFiles());
        }

        $reqBeforeSendErr = $getHttpRequests();
        $caughtSendErr = null;
        try {
            $uploadUrlService->uploadImage($sendErrorUrl, $avatarFieldData);
        } catch (EspoError $e) {
            $caughtSendErr = $e;
        }
        $this->assertInstanceOf(EspoError::class, $caughtSendErr);
        $this->assertSame(500, $caughtSendErr->getCode());
        $this->assertInstanceOf(
            HttpClientSendException::class,
            $caughtSendErr->getPrevious(),
            'UploadUrlService must wrap HttpClient SendException into Espo Error(500) preserving previous.'
        );
        $this->assertSame($reqBeforeSendErr + 1, $getHttpRequests());
        $this->assertSame($attCountBeforeNeg, $countAllAttachments());
        $this->assertSame($diskBeforeNeg, $countUploadFiles());

        $reqBeforeOversized = $getHttpRequests();
        $caughtOversized = null;
        try {
            $uploadUrlService->uploadImage($oversizedUrl, $avatarFieldData);
        } catch (EspoError $e) {
            $caughtOversized = $e;
        }
        $this->assertInstanceOf(EspoError::class, $caughtOversized);
        $this->assertSame(500, $caughtOversized->getCode());
        $this->assertStringContainsString('Image size should not exceed', $caughtOversized->getMessage());
        $this->assertSame($reqBeforeOversized + 1, $getHttpRequests());
        $this->assertTrue($oversizedStreamClosed, 'Oversized streaming download must close the response body stream.');
        $this->assertGreaterThan($avatarMaxSize, $oversizedBytesRead);
        $this->assertLessThan(
            $avatarMaxSize + 65536,
            $oversizedBytesRead,
            'Streaming size check must abort early as soon as maxSize is exceeded without draining the remaining tail.'
        );
        $this->assertSame($attCountBeforeNeg, $countAllAttachments());
        $this->assertSame($diskBeforeNeg, $countUploadFiles());

        // 5. Dompdf\ImageSourceProvider::get($id, applyAcl: true) cross-user & Portal ACL + non-image extension check.
        //    (Note: persisted spoofed-HTML-as-.png finfo bypass on 10.1.4 is covered as a live defect in BUG-51 V6.)
        $privateCase = $em->createEntity(CaseObj::ENTITY_TYPE, [
            'name' => 'QA Private Case Image For Dompdf ACL',
        ]);
        $privateCaseImg = $em->getRDBRepositoryByClass(Attachment::class)->getNew()
            ->setName('private-case-image.png')
            ->setType('image/png')
            ->setRole(Attachment::ROLE_ATTACHMENT)
            ->setParent($privateCase)
            ->setTargetField('attachments')
            ->setContents($validPngBytes);
        $em->saveEntity($privateCaseImg);

        $nonImageTxtAtt = $em->getRDBRepositoryByClass(Attachment::class)->getNew()
            ->setName('not-an-image.txt')
            ->setType('text/plain')
            ->setRole(Attachment::ROLE_ATTACHMENT)
            ->setParent($privateCase)
            ->setTargetField('attachments')
            ->setContents('plain-text-secret');
        $em->saveEntity($nonImageTxtAtt);

        $portal = $em->createEntity(Portal::ENTITY_TYPE, ['name' => 'QA Dompdf ACL Portal']);
        $this->createUser([
            'userName' => 'url-upload-portal',
            'lastName' => 'UrlUploadPortal',
            'portalsIds' => [$portal->getId()],
        ], ['data' => []], true);

        // Admin positive control on private Case image + non-image extension rejection even with applyAcl=false.
        $this->assertSame($expectedDataUri, $adminImageProvider->get($privateCaseImg->getId(), true));
        $this->assertNull(
            $adminImageProvider->get($nonImageTxtAtt->getId(), false),
            'Dompdf ImageSourceProvider::get() must return null for non-image (.txt) attachment.'
        );

        // 6. Regular user (Case create/read/edit=no, Task create=yes, read/edit=own):
        //    - UploadUrlService must deny unauthorized Case.attachments BEFORE HTTP (0 rows/0 disk files)
        //    - UploadUrlService positive control on allowed Task.attachments must succeed
        //    - Dompdf ImageSourceProvider::get($id, applyAcl: true) must deny private Case image & render own Task image
        $this->authenticate('url-upload-regular');
        $regFactory = $this->getInjectableFactory();
        $regBinding = BindingContainerBuilder::create()
            ->bindInstance(UrlCheck::class, $urlCheck)
            ->bindInstance(HttpClientFactory::class, $makeHttpClientFactory($regFactory))
            ->build();
        $regularUploadUrlService = $regFactory->createWithBinding(UploadUrlService::class, $regBinding);

        $attCountBeforeRegNeg = $countAllAttachments();
        $diskBeforeRegNeg = $countUploadFiles();
        $reqBeforeRegNeg = $getHttpRequests();
        $this->assertForbiddenThrown(
            static function () use ($regularUploadUrlService, $cleanUrl): void {
                $regularUploadUrlService->uploadImage(
                    $cleanUrl,
                    new FieldData('attachments', CaseObj::ENTITY_TYPE, null),
                );
            },
            'No access to Case.',
            Forbidden::class,
            exactClass: true,
        );
        $this->assertSame($reqBeforeRegNeg, $getHttpRequests(), 'Unauthorized scope UploadUrlService call must fail before HTTP.');
        $this->assertSame($attCountBeforeRegNeg, $countAllAttachments());
        $this->assertSame($diskBeforeRegNeg, $countUploadFiles());

        // 6b. Field-level ACL guard (AccessChecker.php:121-123): Task create/edit=own WITH Task.attachments edit=no
        //     MUST be denied BEFORE any HTTP call, leaving 0 raw DB rows & 0 disk files.
        $this->authenticate('url-upload-field-denied');
        $fieldDeniedFactory = $this->getInjectableFactory();
        $fieldDeniedBinding = BindingContainerBuilder::create()
            ->bindInstance(UrlCheck::class, $urlCheck)
            ->bindInstance(HttpClientFactory::class, $makeHttpClientFactory($fieldDeniedFactory))
            ->build();
        $fieldDeniedUploadUrlService = $fieldDeniedFactory->createWithBinding(UploadUrlService::class, $fieldDeniedBinding);
        $attCountBeforeFieldDeny = $countAllAttachments();
        $diskBeforeFieldDeny = $countUploadFiles();
        $reqBeforeFieldDeny = $getHttpRequests();
        $this->assertForbiddenThrown(
            static function () use ($fieldDeniedUploadUrlService, $cleanUrl): void {
                $fieldDeniedUploadUrlService->uploadImage(
                    $cleanUrl,
                    new FieldData('attachments', Task::ENTITY_TYPE, null),
                );
            },
            "No access to field 'attachments'.",
            Forbidden::class,
            exactClass: true,
        );
        $this->assertSame($reqBeforeFieldDeny, $getHttpRequests(), 'Field-level edit=no UploadUrlService call must fail before HTTP.');
        $this->assertSame($attCountBeforeFieldDeny, $countAllAttachments());
        $this->assertSame($diskBeforeFieldDeny, $countUploadFiles());

        // Switch back to url-upload-regular for positive Task.attachments upload & Dompdf controls.
        $this->authenticate('url-upload-regular');
        $regFactory = $this->getInjectableFactory();
        $regBinding = BindingContainerBuilder::create()
            ->bindInstance(UrlCheck::class, $urlCheck)
            ->bindInstance(HttpClientFactory::class, $makeHttpClientFactory($regFactory))
            ->build();
        $regularUploadUrlService = $regFactory->createWithBinding(UploadUrlService::class, $regBinding);

        $regUploaded = $regularUploadUrlService->uploadImage(
            $cleanUrl,
            new FieldData('attachments', Task::ENTITY_TYPE, null),
        );
        $this->assertSame('image/png', $regUploaded->getType());
        /** @var FileStorageManager $regFileStorage */
        $regFileStorage = $this->getContainer()->get('fileStorageManager');
        $this->assertSame($validPngBytes, $regFileStorage->getContents($regUploaded));

        $regularUserId = $this->getContainer()->getByClass(User::class)->getId();
        $ownTask = $this->getEntityManager()->createEntity(Task::ENTITY_TYPE, [
            'name' => 'QA Own Task Image For Dompdf Control',
            'assignedUserId' => $regularUserId,
        ]);
        $ownTaskImg = $this->getEntityManager()->getRDBRepositoryByClass(Attachment::class)->getNew()
            ->setName('own-task-image.png')
            ->setType('image/png')
            ->setRole(Attachment::ROLE_ATTACHMENT)
            ->setParent($ownTask)
            ->setTargetField('attachments')
            ->setContents($validPngBytes);
        $this->getEntityManager()->saveEntity($ownTaskImg);

        $regularImageProvider = $this->getInjectableFactory()->create(ImageSourceProvider::class);
        $this->assertNull(
            $regularImageProvider->get($privateCaseImg->getId(), true),
            'Dompdf ImageSourceProvider::get($id, applyAcl: true) must deny unreadable private Case image.'
        );
        $this->assertSame(
            $expectedDataUri,
            $regularImageProvider->get($ownTaskImg->getId(), true),
            'Positive control: regular user must render their own readable Task image via Dompdf.'
        );

        // 7. Portal user with zero roles MUST be denied both UploadUrlService::uploadImage() BEFORE HTTP
        //    and private Case image via Dompdf ImageSourceProvider.
        $this->auth('url-upload-portal', portalId: $portal->getId());
        $portalApp = $this->createApplication(portalId: $portal->getId(), reuse: true);
        $this->setApplication($portalApp);
        $portalFactory = $this->getInjectableFactory();
        $portalBinding = BindingContainerBuilder::create()
            ->bindInstance(UrlCheck::class, $urlCheck)
            ->bindInstance(HttpClientFactory::class, $makeHttpClientFactory($portalFactory))
            ->build();
        $portalUploadUrlService = $portalFactory->createWithBinding(UploadUrlService::class, $portalBinding);
        $attCountBeforePortal = $countAllAttachments();
        $diskBeforePortal = $countUploadFiles();
        $reqBeforePortal = $getHttpRequests();
        $this->assertForbiddenThrown(
            static function () use ($portalUploadUrlService, $cleanUrl): void {
                $portalUploadUrlService->uploadImage(
                    $cleanUrl,
                    new FieldData('attachments', CaseObj::ENTITY_TYPE, null),
                );
            },
            'No access to Case.',
            Forbidden::class,
            exactClass: true,
        );
        $this->assertSame($reqBeforePortal, $getHttpRequests(), 'Portal unauthorized UploadUrlService call must fail before HTTP.');
        $this->assertSame($attCountBeforePortal, $countAllAttachments());
        $this->assertSame($diskBeforePortal, $countUploadFiles());

        $portalImageProvider = $portalFactory->create(ImageSourceProvider::class);
        $this->assertNull(
            $portalImageProvider->get($privateCaseImg->getId(), true),
            'Portal user must not render unreadable internal Case image via Dompdf ImageSourceProvider.'
        );

        // 8. Verify EVERY HttpClientOptions passed by UploadUrlService enforced SSRF & streaming invariants.
        $this->assertNotEmpty($capturedHttpOptions);
        foreach ($capturedHttpOptions as $opt) {
            $this->assertFalse($opt->redirect->allow, 'UploadUrlService must disable HTTP redirects (anti-SSRF).');
            $this->assertTrue($opt->internalHostRestriction->restrict, 'UploadUrlService must enforce internalHostRestriction.');
            $this->assertTrue($opt->stream, 'UploadUrlService must enable streaming response reads.');
            $this->assertSame([HttpClientProtocol::https, HttpClientProtocol::http], $opt->protocols);
        }
        } finally {
            $this->auth(null);
            $restoreApp = $this->createApplication(reuse: true);
            $this->setApplication($restoreApp);
            $this->setConfigParams(['attachmentUploadMaxSize' => $originalUploadMaxSize]);
        }
    }

    /**
     * Exercises REAL Espo\Core\HttpClient\Client::send() and UrlCheck::validateCurlResolveNotInternal()
     * end-to-end with ZERO Client subclassing, ZERO ReflectionMethod, and ZERO MockHandler:
     * 1. Real Client::send() rejects loopback/link-local/IPv6/localhost URLs with NotAllowedInternalHost.
     * 2. Real Client::send() catches 2-step DNS rebinding (middleware #1 sees public IP, middleware #2
     *    getCurlResolve() sees 127.0.0.1 or empty []) via validateCurlResolveNotInternal().
     * 3. Real UrlCheck::validateCurlResolveNotInternal() enforces private/loopback/IPv6/mixed/malformed/allowlist rules.
     * 4. Real Client::send() over real CurlHandler against an ephemeral local loopback php -S server
     *    (allowlisted via InternalHostRestriction(restrict: true, allowed: ["127.0.0.1:$port"])):
     *    - Positive 200 OK payload return through Client::send().
     *    - Redirect(allow: false) returns 302 + Location without following.
     *    - Redirect(allow: true) follows 302 -> 200 OK on allowlisted target.
     *    - Redirect(allow: true, maxNumber: 1) on /redirect-loop translates Guzzle exception to Espo TooManyRedirectsException.
     *    - Redirect(allow: true) on 302 -> unallowlisted 127.0.0.1:<otherPort> throws NotAllowedInternalHost.
     *    - Timeout on /slow translates Guzzle ConnectException via Util::handleConnectException() to ConnectException(Timeout).
     *
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testHttpClientRealSendEnforcesInternalHostRestrictionCurlResolveAndNoRedirects(): void
    {
        /** @var HostCheck $realHostCheck */
        $realHostCheck = $this->getInjectableFactory()->create(HostCheck::class);
        $realUrlCheck = new UrlCheck($realHostCheck);

        $uploadUrlOptions = new HttpClientOptions(
            protocols: [HttpClientProtocol::https, HttpClientProtocol::http],
            redirect: new HttpClientRedirect(allow: false),
            internalHostRestriction: new InternalHostRestriction(restrict: true),
            stream: true,
        );
        $realClient = new HttpClientInstance($uploadUrlOptions, $realUrlCheck);

        // 1. Direct SSRF targets MUST be blocked by real Client::send() -> checkUrl() middleware BEFORE cURL.
        foreach ([
            'http://127.0.0.1/secret.png',
            'http://[::1]/secret.png',
            'http://169.254.169.254/latest/meta-data/',
            'http://localhost/secret.png',
        ] as $ssrfUrl) {
            $caught = null;
            try {
                $realClient->send(new GuzzlePsr7Request('GET', $ssrfUrl));
            } catch (NotAllowedInternalHost $e) {
                $caught = $e;
            }
            $this->assertInstanceOf(
                NotAllowedInternalHost::class,
                $caught,
                "Real HttpClient\\Client::send() must reject internal target '$ssrfUrl' with NotAllowedInternalHost."
            );
            $this->assertSame("Not allowed internal host in '{$ssrfUrl}'.", $caught->getMessage());
        }

        // 2. Real 2-step DNS-rebinding proof through real Client::send():
        //    Call #1 (middleware #1 checkUrl -> isUrlAndNotInternal) returns a public IP (93.184.216.34);
        //    Call #2 (middleware #2 getCurlResolve -> validateCurlResolveNotInternal) rebinds to 127.0.0.1!
        $rebindHostCheck = new class () extends HostCheck {
            public int $lookupCount = 0;

            /**
             * @return string[]
             */
            public function getHostIpAddresses(string $host): array
            {
                $this->lookupCount++;
                if ($this->lookupCount === 1) {
                    return ['93.184.216.34'];
                }

                return ['127.0.0.1'];
            }
        };
        $rebindClient = new HttpClientInstance($uploadUrlOptions, new UrlCheck($rebindHostCheck));
        $rebindCaught = null;
        try {
            $rebindClient->send(new GuzzlePsr7Request('GET', 'https://rebind.example.test/image.png'));
        } catch (NotAllowedInternalHost $e) {
            $rebindCaught = $e;
        }
        $this->assertInstanceOf(
            NotAllowedInternalHost::class,
            $rebindCaught,
            'Real Client::send() must block DNS-rebinding to 127.0.0.1 in getCurlResolve() middleware.'
        );
        $this->assertSame(
            "Not allowed internal host in 'https://rebind.example.test/image.png'.",
            $rebindCaught->getMessage()
        );
        $this->assertSame(
            2,
            $rebindHostCheck->lookupCount,
            'Both checkUrl() (lookup #1) and getCurlResolve() (lookup #2) must execute on real Client::send().'
        );

        // 2b. Empty DNS resolution on step #2 (NXDOMAIN) must also fail closed with NotAllowedInternalHost.
        $nxHostCheck = new class () extends HostCheck {
            public int $lookupCount = 0;

            /**
             * @return string[]
             */
            public function getHostIpAddresses(string $host): array
            {
                $this->lookupCount++;
                if ($this->lookupCount === 1) {
                    return ['93.184.216.34'];
                }

                return [];
            }
        };
        $nxClient = new HttpClientInstance($uploadUrlOptions, new UrlCheck($nxHostCheck));
        $nxCaught = null;
        try {
            $nxClient->send(new GuzzlePsr7Request('GET', 'https://nxrebind.example.test/image.png'));
        } catch (NotAllowedInternalHost $e) {
            $nxCaught = $e;
        }
        $this->assertInstanceOf(NotAllowedInternalHost::class, $nxCaught);
        $this->assertStringContainsString('Could not resolve host', $nxCaught->getMessage());
        $this->assertSame(2, $nxHostCheck->lookupCount);

        // 3. Direct UrlCheck::validateCurlResolveNotInternal() matrix (empty, malformed, loopback, RFC1918, link-local, IPv6, mixed, public, allowlist).
        $this->assertFalse($realUrlCheck->validateCurlResolveNotInternal([]));
        $this->assertFalse($realUrlCheck->validateCurlResolveNotInternal(['malformed-without-colons']));
        $this->assertFalse($realUrlCheck->validateCurlResolveNotInternal(['evil.test:443:127.0.0.1']));
        $this->assertFalse($realUrlCheck->validateCurlResolveNotInternal(['evil.test:80:10.0.0.1']));
        $this->assertFalse($realUrlCheck->validateCurlResolveNotInternal(['evil.test:80:169.254.169.254']));
        $this->assertFalse($realUrlCheck->validateCurlResolveNotInternal(['evil.test:443:[::1]']));
        $this->assertFalse($realUrlCheck->validateCurlResolveNotInternal([
            'mixed.test:443:93.184.216.34',
            'mixed.test:443:127.0.0.1',
        ]));
        $this->assertTrue($realUrlCheck->validateCurlResolveNotInternal(['public.test:443:93.184.216.34']));
        $this->assertTrue($realUrlCheck->validateCurlResolveNotInternal(['local.test:8081:127.0.0.1'], ['127.0.0.1:8081']));

        // 4. End-to-end REAL Client::send() over real CurlHandler against an ephemeral loopback php -S server
        //    (zero ReflectionMethod, zero MockHandler, zero external network).
        $proxyCanonical = ['http_proxy', 'https_proxy', 'all_proxy', 'no_proxy'];
        $proxyClearList = ['HTTP_PROXY', 'http_proxy', 'HTTPS_PROXY', 'https_proxy', 'ALL_PROXY', 'all_proxy', 'NO_PROXY', 'no_proxy'];
        $savedProxyEnv = [];
        $savedProxyServer = [];
        $savedProxyEnvArr = [];
        $proxySnapTaken = false;
        $routerFile = null;
        $redirSsrfHitFile = null;
        $loopbackServer = null;

        try {
            $rawEnv = getenv();
            if (is_array($rawEnv)) {
                foreach ($rawEnv as $envKey => $envVal) {
                    $envKeyStr = (string) $envKey;
                    if (in_array(strtolower($envKeyStr), $proxyCanonical, true)) {
                        $savedProxyEnv[$envKeyStr] = $envVal;
                        if (function_exists('putenv')) {
                            putenv($envKeyStr);
                        }
                    }
                }
            }
            foreach (array_keys($_SERVER) as $srvKey) {
                $srvKeyStr = (string) $srvKey;
                if (in_array(strtolower($srvKeyStr), $proxyCanonical, true)) {
                    $savedProxyServer[$srvKeyStr] = $_SERVER[$srvKey];
                    unset($_SERVER[$srvKey]);
                }
            }
            foreach (array_keys($_ENV) as $arrKey) {
                $arrKeyStr = (string) $arrKey;
                if (in_array(strtolower($arrKeyStr), $proxyCanonical, true)) {
                    $savedProxyEnvArr[$arrKeyStr] = $_ENV[$arrKey];
                    unset($_ENV[$arrKey]);
                }
            }
            $proxySnapTaken = true;
            if (function_exists('putenv')) {
                foreach ($proxyClearList as $clearKey) {
                    putenv($clearKey);
                }
                putenv('NO_PROXY=127.0.0.1,localhost');
                putenv('no_proxy=127.0.0.1,localhost');
            }
            $_SERVER['NO_PROXY'] = '127.0.0.1,localhost';
            $_SERVER['no_proxy'] = '127.0.0.1,localhost';
            $_ENV['NO_PROXY'] = '127.0.0.1,localhost';
            $_ENV['no_proxy'] = '127.0.0.1,localhost';

            $reserveLoopbackPort = static function (): int {
                $sock = @stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
                if (!is_resource($sock)) {
                    throw new RuntimeException("Could not reserve loopback port: {$errstr}");
                }
                $name = stream_socket_get_name($sock, false);
                fclose($sock);
                if (!is_string($name) || !str_contains($name, ':')) {
                    throw new RuntimeException('Could not determine reserved loopback port.');
                }

                return (int) substr($name, strrpos($name, ':') + 1);
            };

            $port = 0;
            $blockedPort = 0;
            $ready = false;
            $lastStartError = '';

            for ($attempt = 1; $attempt <= 3; $attempt++) {
                $attemptError = '';
                $probeToken = bin2hex(random_bytes(8));
                $port = $reserveLoopbackPort();
                $blockedPort = $reserveLoopbackPort();
                $portGuard = 0;
                while ($blockedPort === $port && $portGuard < 5) {
                    $blockedPort = $reserveLoopbackPort();
                    $portGuard++;
                }
                $this->assertNotSame($port, $blockedPort, 'Loopback server port and blocked SSRF port must differ.');

                if ($routerFile !== null && is_file($routerFile)) {
                    @unlink($routerFile);
                }
                if ($redirSsrfHitFile !== null && is_file($redirSsrfHitFile)) {
                    @unlink($redirSsrfHitFile);
                }
                $routerFile = sys_get_temp_dir() . DIRECTORY_SEPARATOR
                    . 'qa-httpclient-router-' . getmypid() . '-' . bin2hex(random_bytes(4)) . '.php';
                $redirSsrfHitFile = sys_get_temp_dir() . DIRECTORY_SEPARATOR
                    . 'qa-httpclient-ssrf-hits-' . getmypid() . '-' . bin2hex(random_bytes(4)) . '.txt';
                $redirSsrfHitFileExport = var_export($redirSsrfHitFile, true);
                $routerScript = <<<PHP
<?php
\$path = parse_url(\$_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
if (\$path === '/__qa_health') {
    http_response_code(200);
    header('Content-Type: text/plain');
    echo 'QA_HEALTH_{$probeToken}';
    return true;
}
if (\$path === '/ok') {
    http_response_code(200);
    header('Content-Type: text/plain');
    echo 'QA_HTTP_CLIENT_REAL_OK';
    return true;
}
if (\$path === '/redirect-ok') {
    http_response_code(302);
    header('Location: http://127.0.0.1:{$port}/ok');
    return true;
}
if (\$path === '/redirect-loop') {
    http_response_code(302);
    header('Location: http://127.0.0.1:{$port}/redirect-loop');
    return true;
}
if (\$path === '/redirect-ssrf') {
    file_put_contents({$redirSsrfHitFileExport}, "1\n", FILE_APPEND);
    http_response_code(302);
    header('Location: http://127.0.0.1:{$blockedPort}/secret');
    return true;
}
if (\$path === '/slow') {
    usleep(1_700_000);
    http_response_code(200);
    echo 'LATE_BODY';
    return true;
}
http_response_code(404);
echo 'NOT_FOUND';
return true;
PHP;
                $this->assertNotFalse(file_put_contents($routerFile, $routerScript));

                $loopbackServer = new Process(self::buildLoopbackServerCommand($port, $routerFile));
                $loopbackServer->setTimeout(null);
                $loopbackServer->start();

                $deadline = microtime(true) + 5.0;
                while (microtime(true) < $deadline) {
                    if (!$loopbackServer->isRunning()) {
                        $attemptError = sprintf(
                            'attempt %d on 127.0.0.1:%d exited early (code=%s, stderr=%s, stdout=%s)',
                            $attempt,
                            $port,
                            (string) ($loopbackServer->getExitCode() ?? 'null'),
                            trim($loopbackServer->getErrorOutput()),
                            trim($loopbackServer->getOutput()),
                        );
                        break;
                    }
                    $probeSock = @fsockopen('127.0.0.1', $port, $eNo, $eStr, 0.2);
                    if (is_resource($probeSock)) {
                        stream_set_timeout($probeSock, 0, 300_000);
                        @fwrite($probeSock, "GET /__qa_health HTTP/1.0\r\nHost: 127.0.0.1\r\nConnection: close\r\n\r\n");
                        $probeResp = (string) @stream_get_contents($probeSock);
                        fclose($probeSock);
                        /** @phpstan-ignore booleanAnd.rightAlwaysTrue */
                        if (str_contains($probeResp, "QA_HEALTH_{$probeToken}") && $loopbackServer->isRunning()) {
                            $ready = true;
                            break;
                        }
                    }
                    usleep(50_000);
                }

                if ($ready) {
                    break;
                }
                $lastStartError = $attemptError !== ''
                    ? $attemptError
                    : "attempt {$attempt} timed out waiting for verified /__qa_health on 127.0.0.1:{$port}";
                $loopbackServer->stop(1);
            }

            $this->assertTrue(
                $ready,
                "Ephemeral loopback php -S must become ready within 3 attempts (last error: {$lastStartError})."
            );

            $allowedList = ["127.0.0.1:{$port}"];

            // 4a. Un-allowlisted Client::send() MUST reject even the live loopback server before hitting transport.
            $blockedDirect = null;
            try {
                $realClient->send(new GuzzlePsr7Request('GET', "http://127.0.0.1:{$port}/ok"));
            } catch (NotAllowedInternalHost $e) {
                $blockedDirect = $e;
            }
            $this->assertInstanceOf(
                NotAllowedInternalHost::class,
                $blockedDirect,
                'Client::send() without allowlist must block live 127.0.0.1 server.'
            );
            $this->assertSame(
                "Not allowed internal host in 'http://127.0.0.1:{$port}/ok'.",
                $blockedDirect->getMessage()
            );

            // 4b. Allowlisted Client::send() with Redirect(allow: false): 200 OK succeeds, 302 is NOT followed.
            $allowNoRedirClient = new HttpClientInstance(
                new HttpClientOptions(
                    protocols: [HttpClientProtocol::http],
                    redirect: new HttpClientRedirect(allow: false),
                    timeout: 5,
                    connectTimeout: 3,
                    internalHostRestriction: new InternalHostRestriction(restrict: true, allowed: $allowedList),
                    stream: true,
                ),
                $realUrlCheck,
            );
            $okResp = $allowNoRedirClient->send(new GuzzlePsr7Request('GET', "http://127.0.0.1:{$port}/ok"));
            $this->assertSame(200, $okResp->getStatusCode());
            $this->assertSame('QA_HTTP_CLIENT_REAL_OK', (string) $okResp->getBody());

            $resp302 = $allowNoRedirClient->send(new GuzzlePsr7Request('GET', "http://127.0.0.1:{$port}/redirect-ok"));
            $this->assertSame(302, $resp302->getStatusCode(), 'Redirect(allow: false) must return 302 without following.');
            $this->assertSame("http://127.0.0.1:{$port}/ok", $resp302->getHeaderLine('Location'));

            // 4c. Allowlisted Client::send() with Redirect(allow: true, maxNumber: 1):
            //     - /redirect-ok -> follows to 200 OK
            //     - /redirect-loop -> throws Espo TooManyRedirectsException (real exception translation)
            //     - /redirect-ssrf -> throws NotAllowedInternalHost before hitting unallowlisted 127.0.0.1:<blockedPort>
            $allowRedirClient = new HttpClientInstance(
                new HttpClientOptions(
                    protocols: [HttpClientProtocol::http],
                    redirect: new HttpClientRedirect(allow: true, protocols: [HttpClientProtocol::http], maxNumber: 1),
                    timeout: 5,
                    connectTimeout: 3,
                    internalHostRestriction: new InternalHostRestriction(restrict: true, allowed: $allowedList),
                    stream: true,
                ),
                $realUrlCheck,
            );
            $followedResp = $allowRedirClient->send(new GuzzlePsr7Request('GET', "http://127.0.0.1:{$port}/redirect-ok"));
            $this->assertSame(200, $followedResp->getStatusCode());
            $this->assertSame('QA_HTTP_CLIENT_REAL_OK', (string) $followedResp->getBody());

            $tooManyCaught = null;
            try {
                $allowRedirClient->send(new GuzzlePsr7Request('GET', "http://127.0.0.1:{$port}/redirect-loop"));
            } catch (TooManyRedirectsException $e) {
                $tooManyCaught = $e;
            }
            $this->assertInstanceOf(
                TooManyRedirectsException::class,
                $tooManyCaught,
                'Real Client::send() must translate Guzzle redirect overflow into Espo TooManyRedirectsException.'
            );
            $this->assertInstanceOf(
                \GuzzleHttp\Exception\TooManyRedirectsException::class,
                $tooManyCaught->getPrevious()
            );
            $this->assertStringContainsString(
                'Will not follow more than 1 redirects',
                $tooManyCaught->getPrevious()->getMessage()
            );

            $redirSsrfCaught = null;
            try {
                $allowRedirClient->send(new GuzzlePsr7Request('GET', "http://127.0.0.1:{$port}/redirect-ssrf"));
            } catch (NotAllowedInternalHost $e) {
                $redirSsrfCaught = $e;
            }
            $this->assertInstanceOf(
                NotAllowedInternalHost::class,
                $redirSsrfCaught,
                'Real Client::send() must block 302 redirect targeting unallowlisted internal port.'
            );
            $this->assertSame(
                "Not allowed internal host in 'http://127.0.0.1:{$blockedPort}/secret'.",
                $redirSsrfCaught->getMessage(),
                'NotAllowedInternalHost must identify the redirected unallowlisted internal port, not hop #1.'
            );
            $this->assertFileExists($redirSsrfHitFile, 'Initial request must reach allowlisted /redirect-ssrf before hop #2 is blocked.');
            $redirSsrfHits = file($redirSsrfHitFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
            $this->assertIsArray($redirSsrfHits);
            $this->assertCount(1, $redirSsrfHits, 'Allowlisted /redirect-ssrf must be hit exactly once before SSRF redirect is blocked.');

            // 4d. Real Client::send() timeout -> Util::handleConnectException() -> ConnectException(Timeout)
            //     (executed last immediately before stopping php -S).
            $timeoutClient = new HttpClientInstance(
                new HttpClientOptions(
                    protocols: [HttpClientProtocol::http],
                    redirect: new HttpClientRedirect(allow: false),
                    timeout: 1,
                    connectTimeout: 1,
                    internalHostRestriction: new InternalHostRestriction(restrict: true, allowed: $allowedList),
                ),
                $realUrlCheck,
            );
            $timeoutCaught = null;
            try {
                $timeoutClient->send(new GuzzlePsr7Request('GET', "http://127.0.0.1:{$port}/slow"));
            } catch (HttpClientConnectException $e) {
                $timeoutCaught = $e;
            }
            $this->assertInstanceOf(
                HttpClientConnectException::class,
                $timeoutCaught,
                'Real Client::send() must translate cURL operation timeout into Espo ConnectException.'
            );
            $this->assertSame(
                ConnectErrorReason::Timeout,
                $timeoutCaught->getReason(),
                'Real Util::handleConnectException() must classify CURLE_OPERATION_TIMEDOUT as ConnectErrorReason::Timeout.'
            );
        } finally {
            if ($loopbackServer !== null) {
                $loopbackServer->stop(1);
            }
            if ($routerFile !== null && is_file($routerFile)) {
                @unlink($routerFile);
            }
            if ($redirSsrfHitFile !== null && is_file($redirSsrfHitFile)) {
                @unlink($redirSsrfHitFile);
            }
            if ($proxySnapTaken) {
                if (function_exists('putenv')) {
                    foreach ($proxyClearList as $clearKey) {
                        putenv($clearKey);
                    }
                    foreach ($savedProxyEnv as $origKey => $origVal) {
                        putenv("{$origKey}={$origVal}");
                    }
                }
                foreach (array_keys($_SERVER) as $srvKey) {
                    if (in_array(strtolower((string) $srvKey), $proxyCanonical, true)) {
                        unset($_SERVER[$srvKey]);
                    }
                }
                foreach ($savedProxyServer as $origKey => $origVal) {
                    $_SERVER[$origKey] = $origVal;
                }
                foreach (array_keys($_ENV) as $arrKey) {
                    if (in_array(strtolower((string) $arrKey), $proxyCanonical, true)) {
                        unset($_ENV[$arrKey]);
                    }
                }
                foreach ($savedProxyEnvArr as $origKey => $origVal) {
                    $_ENV[$origKey] = $origVal;
                }
            }
        }
    }

    /**
     * Verifies `SettingsService::setConfigData()` persists built-in ISO-4217 + `BTC` currency
     * codes into `data/config.php`, synchronizes & deactivates MariaDB `CurrencyRecord` and `Currency`
     * tables, rejects invalid empty `currencyList`/`defaultCurrency` with `BadRequest` (400) without
     * mutating persisted state, and blocks non-admin users with `Forbidden` (403), restoring all 4
     * currency config keys and DB rows unconditionally in `finally`.
     *
     * @noinspection PhpUnhandledExceptionInspection
     */
    #[NoTransaction] // @phpstan-ignore attribute.notFound
    public function testSettingsCurrencyListIso4217AndBtcRoundTrip(): void
    {
        $config = $this->getConfig();
        $origCurrencyList = $config->get('currencyList');
        $origDefaultCurrency = $config->get('defaultCurrency');
        $origBaseCurrency = $config->get('baseCurrency');
        $origCurrencyRates = $config->get('currencyRates');

        $this->createUser([
            'userName' => 'settings-currency-nonadmin',
            'lastName' => 'CurrencyNonAdmin',
        ], []);

        try {
            $this->authenticate();
            /** @var SettingsService $settingsService */
            $settingsService = $this->getInjectableFactory()->create(SettingsService::class);

            // 1. Positive round-trip: add ISO-4217 + BTC -> config + CurrencyRecord(Active) + Currency row
            $settingsService->setConfigData((object) [
                'currencyList' => ['USD', 'EUR', 'GBP', 'BTC'],
                'defaultCurrency' => 'EUR',
                'baseCurrency' => 'USD',
            ]);

            $this->getConfig()->update();
            $this->assertSame(['USD', 'EUR', 'GBP', 'BTC'], $this->getConfig()->get('currencyList'));
            $this->assertSame('EUR', $this->getConfig()->get('defaultCurrency'));
            $this->assertSame('USD', $this->getConfig()->get('baseCurrency'));

            $em = $this->getEntityManager();
            $btcRecord = $em->getRDBRepositoryByClass(CurrencyRecord::class)
                ->where([CurrencyRecord::FIELD_CODE => 'BTC'])
                ->findOne();
            $this->assertNotNull($btcRecord, 'SettingsService::setConfigData() must sync BTC into CurrencyRecord.');
            $this->assertSame(CurrencyRecord::STATUS_ACTIVE, $btcRecord->getStatus());

            $btcCurrencyRow = $em->getRDBRepositoryByClass(Currency::class)->getById('BTC');
            $this->assertNotNull($btcCurrencyRow, 'SettingsService::setConfigData() must populate BTC into currency table.');

            // 2. Deactivation round-trip: removing BTC marks CurrencyRecord Inactive and removes Currency row
            $settingsService->setConfigData((object) [
                'currencyList' => ['USD', 'EUR', 'GBP'],
                'defaultCurrency' => 'EUR',
                'baseCurrency' => 'USD',
            ]);

            $this->getConfig()->update();
            $this->assertSame(['USD', 'EUR', 'GBP'], $this->getConfig()->get('currencyList'));

            $btcRecordAfter = $em->getRDBRepositoryByClass(CurrencyRecord::class)
                ->where([CurrencyRecord::FIELD_CODE => 'BTC'])
                ->findOne();
            $this->assertNotNull($btcRecordAfter, 'Removed BTC CurrencyRecord should remain in DB as Inactive.');
            $this->assertSame(
                CurrencyRecord::STATUS_INACTIVE,
                $btcRecordAfter->getStatus(),
                'Removing BTC from currencyList must mark CurrencyRecord Inactive.'
            );
            $this->assertNull(
                $em->getRDBRepositoryByClass(Currency::class)->getById('BTC'),
                'Removing BTC from currencyList must remove BTC from currency table.'
            );
            $this->assertNotNull($em->getRDBRepositoryByClass(Currency::class)->getById('GBP'));

            // 3. Invalid inputs: empty currencyList, blank currency item, and null defaultCurrency throw BadRequest (400) without mutating state
            $emptyListEx = null;
            try {
                $settingsService->setConfigData((object) [
                    'currencyList' => [],
                ]);
            } catch (BadRequest $e) {
                $emptyListEx = $e;
            }
            $this->assertInstanceOf(
                BadRequest::class,
                $emptyListEx,
                'Empty currencyList must be rejected with BadRequest (400).'
            );
            $this->assertSame(400, $emptyListEx->getCode());

            $blankItemEx = null;
            try {
                $settingsService->setConfigData((object) [
                    'currencyList' => [''],
                ]);
            } catch (BadRequest $e) {
                $blankItemEx = $e;
            }
            $this->assertInstanceOf(
                BadRequest::class,
                $blankItemEx,
                'Blank currency item in currencyList must be rejected with BadRequest (400).'
            );
            $this->assertSame(400, $blankItemEx->getCode());

            $nullDefaultEx = null;
            try {
                $settingsService->setConfigData((object) [
                    'defaultCurrency' => null,
                ]);
            } catch (BadRequest $e) {
                $nullDefaultEx = $e;
            }
            $this->assertInstanceOf(
                BadRequest::class,
                $nullDefaultEx,
                'Null defaultCurrency must be rejected with BadRequest (400).'
            );
            $this->assertSame(400, $nullDefaultEx->getCode());

            $this->getConfig()->update();
            $this->assertSame(['USD', 'EUR', 'GBP'], $this->getConfig()->get('currencyList'));
            $this->assertSame('EUR', $this->getConfig()->get('defaultCurrency'));
            $this->assertNotNull($em->getRDBRepositoryByClass(Currency::class)->getById('EUR'));

            // 4. Non-admin authorization boundary: regular user receives Forbidden (403) without mutating config
            $this->authenticate('settings-currency-nonadmin');
            /** @var SettingsService $nonAdminSettingsService */
            $nonAdminSettingsService = $this->getInjectableFactory()->create(SettingsService::class);
            $forbiddenEx = null;
            try {
                $nonAdminSettingsService->setConfigData((object) [
                    'currencyList' => ['USD'],
                ]);
            } catch (Forbidden $e) {
                $forbiddenEx = $e;
            }
            $this->assertInstanceOf(
                Forbidden::class,
                $forbiddenEx,
                'Non-admin user must receive Forbidden (403) from SettingsService::setConfigData().'
            );
            $this->assertSame(403, $forbiddenEx->getCode());

            $this->authenticate();
            $this->getConfig()->update();
            $this->assertSame(
                ['USD', 'EUR', 'GBP'],
                $this->getConfig()->get('currencyList'),
                'Rejected non-admin SettingsService call must not mutate persisted currencyList.'
            );
        } finally {
            $this->authenticate();
            $this->setConfigParams([
                'currencyList' => $origCurrencyList,
                'defaultCurrency' => $origDefaultCurrency,
                'baseCurrency' => $origBaseCurrency,
                'currencyRates' => $origCurrencyRates,
            ]);
            $this->getConfig()->update();
            $this->getDataManager()->clearCache();
            $this->getInjectableFactory()->create(CurrencySyncManager::class)->sync();
            $this->getInjectableFactory()->create(DatabasePopulator::class)->process();
        }
    }

    /**
     * Verifies `Pdf\Service::generate()`, `Pdf\MassService::generate()`, `HtmlizerFactory`,
     * `TemplateRendererFactory`, and Formula `ext\pdf\generate` ACL/rendering/error baselines on real
     * MariaDB with deterministic disk cleanup (`FileStorageManager::unlink()` + `Zipper` temp-file
     * snapshot sweep) and `massPrintPdfMaxCount` restoration in `finally`.
     *
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testPdfServiceMassServiceHtmlizerAndFormulaGenerateBaselines(): void
    {
        $em = $this->getEntityManager();
        /** @var FileStorageManager $fileStorageManager */
        $fileStorageManager = $this->getContainer()->get('fileStorageManager');
        $origMassPrintMaxCount = $this->getConfig()->get('massPrintPdfMaxCount');

        $this->createUser([
            'userName' => 'pdf-baseline-reader',
            'lastName' => 'PdfReader',
        ], [
            'data' => [
                Account::ENTITY_TYPE => [Table::ACTION_READ => Table::LEVEL_OWN],
                Template::ENTITY_TYPE => [Table::ACTION_READ => Table::LEVEL_ALL],
            ],
            Role::FIELD_FIELD_DATA => [
                Account::ENTITY_TYPE => [
                    'description' => [Table::ACTION_READ => Table::LEVEL_NO],
                ],
            ],
        ]);
        $this->createUser([
            'userName' => 'pdf-baseline-notpl',
            'lastName' => 'PdfNoTpl',
        ], [
            'data' => [
                Account::ENTITY_TYPE => [Table::ACTION_READ => Table::LEVEL_ALL],
                Template::ENTITY_TYPE => [Table::ACTION_READ => Table::LEVEL_NO],
            ],
        ]);
        $readerUser = $em->getRDBRepositoryByClass(User::class)->where(['userName' => 'pdf-baseline-reader'])->findOne();
        $this->assertNotNull($readerUser);

        $ownAccount = $em->createEntity(Account::ENTITY_TYPE, [
            'name' => 'Acme',
            'description' => 'TOP_SECRET_DESC',
            'assignedUserId' => $readerUser->getId(),
        ]);
        $foreignAccount = $em->createEntity(Account::ENTITY_TYPE, [
            'name' => 'Foreign Secret Corp',
            'description' => 'FOREIGN_SECRET_DESC',
        ]);
        $activeTemplate = $em->createEntity(Template::ENTITY_TYPE, [
            'name' => 'QA Active Account PDF Template',
            Template::FIELD_ENTITY_TYPE => Account::ENTITY_TYPE,
            'status' => 'Active',
            Template::FIELD_BODY => '<h1>{{name}}</h1><p>{{description}}</p>',
            'printHeader' => true,
            'header' => '<div>HDR:{{name}}|{{description}}</div>',
            'filename' => '{{name}}-{{description}}.pdf',
            'pageOrientation' => 'Portrait',
            'pageFormat' => 'A4',
        ]);
        $this->createUser([
            'userName' => 'pdf-baseline-noacc',
            'lastName' => 'PdfNoAcc',
        ], [
            'data' => [
                Account::ENTITY_TYPE => false,
                Template::ENTITY_TYPE => [Table::ACTION_READ => Table::LEVEL_ALL],
            ],
        ]);
        $inactiveTemplate = $em->createEntity(Template::ENTITY_TYPE, [
            'name' => 'QA Inactive Account PDF Template',
            Template::FIELD_ENTITY_TYPE => Account::ENTITY_TYPE,
            'status' => 'Inactive',
            Template::FIELD_BODY => '<h1>{{name}}</h1>',
        ]);
        $contactTemplate = $em->createEntity(Template::ENTITY_TYPE, [
            'name' => 'QA Contact Mismatch Template',
            Template::FIELD_ENTITY_TYPE => Contact::ENTITY_TYPE,
            'status' => 'Active',
            Template::FIELD_BODY => '<h1>{{name}}</h1>',
        ]);

        /** @var list<string> $createdAttachmentIds */
        $createdAttachmentIds = [];
        $tmpDir = sys_get_temp_dir();
        $listZipperCandidates = static function (string $dir): array {
            $entries = @scandir($dir);
            if (!is_array($entries)) {
                return [];
            }
            $out = [];
            foreach ($entries as $name) {
                if (preg_match('/^(?:espo-pdf-zip|esp[0-9a-f]{1,4}\.tmp$)/i', $name) === 1) {
                    $out[$name] = true;
                }
            }

            return $out;
        };
        $zipperTmpBefore = $listZipperCandidates($tmpDir);

        try {
            $this->authenticate('pdf-baseline-reader');

            /** @var PdfService $pdfService */
            $pdfService = $this->getInjectableFactory()->create(PdfService::class);
            $result = $pdfService->generate(
                Account::ENTITY_TYPE,
                $ownAccount->getId(),
                $activeTemplate->getId(),
                PdfParams::create()->withAcl(true),
            );
            $this->assertStringStartsWith('%PDF-', $result->getString());
            $this->assertGreaterThan(0, $result->getLength());
            $this->assertSame(
                'Acme-__description__.pdf',
                $result->getFilename(),
                'Pdf\\Service::prepareFilename() with ACL must NOT interpolate read=no field description.'
            );

            // Control: withAcl(false) interpolates description in filename.
            $noAclResult = $pdfService->generate(
                Account::ENTITY_TYPE,
                $ownAccount->getId(),
                $activeTemplate->getId(),
                PdfParams::create()->withAcl(false),
            );
            $this->assertSame('Acme-TOP_SECRET_DESC.pdf', $noAclResult->getFilename());

            // Negative controls for Pdf\Service::generate(): foreign Account, inactive Template, missing record/template, mismatched entityType.
            $this->assertForbiddenThrown(
                static function () use ($pdfService, $foreignAccount, $activeTemplate): void {
                    $pdfService->generate(
                        Account::ENTITY_TYPE,
                        $foreignAccount->getId(),
                        $activeTemplate->getId(),
                        PdfParams::create()->withAcl(true),
                    );
                },
                'No access to record.'
            );
            $this->assertForbiddenThrown(
                static function () use ($pdfService, $ownAccount, $inactiveTemplate): void {
                    $pdfService->generate(
                        Account::ENTITY_TYPE,
                        $ownAccount->getId(),
                        $inactiveTemplate->getId(),
                        PdfParams::create()->withAcl(true),
                    );
                },
                'Template is not active.'
            );

            $notFoundRec = null;
            try {
                $pdfService->generate(Account::ENTITY_TYPE, 'nonexistent-acc-id-999', $activeTemplate->getId(), PdfParams::create()->withAcl(true));
            } catch (NotFound $e) {
                $notFoundRec = $e;
            }
            $this->assertInstanceOf(NotFound::class, $notFoundRec);
            $this->assertSame(404, $notFoundRec->getCode());

            $notFoundTpl = null;
            try {
                $pdfService->generate(Account::ENTITY_TYPE, $ownAccount->getId(), 'nonexistent-tpl-id-999', PdfParams::create()->withAcl(true));
            } catch (NotFound $e) {
                $notFoundTpl = $e;
            }
            $this->assertInstanceOf(NotFound::class, $notFoundTpl);
            $this->assertSame(404, $notFoundTpl->getCode());

            $mismatchErr = null;
            try {
                $pdfService->generate(Account::ENTITY_TYPE, $ownAccount->getId(), $contactTemplate->getId(), PdfParams::create()->withAcl(true));
            } catch (EspoError $e) {
                $mismatchErr = $e;
            }
            $this->assertInstanceOf(EspoError::class, $mismatchErr);
            $this->assertSame(500, $mismatchErr->getCode());
            $this->assertStringContainsString('Not matching entity types.', $mismatchErr->getMessage());

            // Pdf\MassService::generate() with ACL enabled: pass BOTH own + foreign Account IDs -> foreign MUST be filtered out!
            /** @var PdfMassService $pdfMassService */
            $pdfMassService = $this->getInjectableFactory()->create(PdfMassService::class);
            $massAttId = $pdfMassService->generate(
                Account::ENTITY_TYPE,
                [$ownAccount->getId(), $foreignAccount->getId()],
                $activeTemplate->getId(),
                true,
            );
            $createdAttachmentIds[] = $massAttId;
            $massAtt = $this->getEntityManager()->getRDBRepositoryByClass(Attachment::class)->getById($massAttId);
            $this->assertNotNull($massAtt);
            $this->assertTrue($fileStorageManager->exists($massAtt));
            $massBytes = $fileStorageManager->getContents($massAtt);
            $this->assertSame('application/zip', $massAtt->getType(), 'Dompdf Pdf\\MassService must produce a ZIP archive.');
            $tmpZip = $tmpDir . DIRECTORY_SEPARATOR . 'qa-masspdf-' . getmypid() . '-' . bin2hex(random_bytes(4)) . '.zip';
            $zip = null;
            $zipOpened = false;
            try {
                $this->assertNotFalse(file_put_contents($tmpZip, $massBytes), 'Writing temporary MassService ZIP fixture must succeed.');
                $zip = new \ZipArchive();
                $zipOpened = ($zip->open($tmpZip) === true);
                $this->assertTrue($zipOpened, 'Pdf\\MassService ZIP attachment must be a valid ZipArchive.');
                $this->assertSame(1, $zip->numFiles, 'Pdf\\MassService with ACL must exclude foreign Account from ZIP.');
                $this->assertSame($ownAccount->getId() . '.pdf', $zip->getNameIndex(0));
                $firstEntry = $zip->getFromIndex(0);
                $this->assertIsString($firstEntry);
                $this->assertStringStartsWith('%PDF-', $firstEntry);
            } finally {
                if ($zipOpened && $zip instanceof \ZipArchive) {
                    $zip->close();
                }
                $zip = null;
                if (is_file($tmpZip)) {
                    @unlink($tmpZip);
                }
            }

            // Positive control: Pdf\MassService::generate() with withAcl=false MUST include BOTH own + foreign Account IDs.
            $massNoAclAttId = $pdfMassService->generate(
                Account::ENTITY_TYPE,
                [$ownAccount->getId(), $foreignAccount->getId()],
                $activeTemplate->getId(),
                false,
            );
            $createdAttachmentIds[] = $massNoAclAttId;
            $massNoAclAtt = $this->getEntityManager()->getRDBRepositoryByClass(Attachment::class)->getById($massNoAclAttId);
            $this->assertNotNull($massNoAclAtt);
            $this->assertSame('application/zip', $massNoAclAtt->getType());
            $tmpZipNoAcl = $tmpDir . DIRECTORY_SEPARATOR . 'qa-masspdf-noacl-' . getmypid() . '-' . bin2hex(random_bytes(4)) . '.zip';
            $zipNoAcl = null;
            $zipNoAclOpened = false;
            try {
                $this->assertNotFalse(file_put_contents($tmpZipNoAcl, $fileStorageManager->getContents($massNoAclAtt)), 'Writing temporary MassService no-ACL ZIP fixture must succeed.');
                $zipNoAcl = new \ZipArchive();
                $zipNoAclOpened = ($zipNoAcl->open($tmpZipNoAcl) === true);
                $this->assertTrue($zipNoAclOpened);
                $this->assertSame(2, $zipNoAcl->numFiles, 'Pdf\\MassService withAcl=false control must include both Account PDFs.');
                $noAclNames = [(string) $zipNoAcl->getNameIndex(0), (string) $zipNoAcl->getNameIndex(1)];
                $this->assertEqualsCanonicalizing(
                    [$ownAccount->getId() . '.pdf', $foreignAccount->getId() . '.pdf'],
                    $noAclNames
                );
            } finally {
                if ($zipNoAclOpened && $zipNoAcl instanceof \ZipArchive) {
                    $zipNoAcl->close();
                }
                $zipNoAcl = null;
                if (is_file($tmpZipNoAcl)) {
                    @unlink($tmpZipNoAcl);
                }
            }

            // Real Dompdf\HtmlComposer::composeMain() & composeHeaderFooter() field-level read=no redaction vs admin positive control
            // (Note: on 10.1.4 HtmlizerFactory::createForUser() omits nulling acl/user when applyAcl=false, falling back to
            // the active container session's Acl, so the positive control authenticates as admin to prove {{description}} renders.)
            /** @var HtmlComposer $htmlComposer */
            $htmlComposer = $this->getInjectableFactory()->create(HtmlComposer::class);
            $tplWrapper = new TemplateWrapper($activeTemplate);
            $mainAclHtml = $htmlComposer->composeMain($tplWrapper, $ownAccount, PdfParams::create()->withAcl(true), PdfData::create());
            $hdrAclHtml = $htmlComposer->composeHeaderFooter($tplWrapper, $ownAccount, PdfParams::create()->withAcl(true), PdfData::create());
            $this->assertStringContainsString('Acme', $mainAclHtml);
            $this->assertStringNotContainsString('TOP_SECRET_DESC', $mainAclHtml, 'HtmlComposer::composeMain() with ACL must redact read=no description.');
            $this->assertStringContainsString('HDR:Acme|', $hdrAclHtml);
            $this->assertStringNotContainsString('TOP_SECRET_DESC', $hdrAclHtml, 'HtmlComposer::composeHeaderFooter() with ACL must redact read=no description.');

            $this->authenticate();
            /** @var HtmlComposer $adminHtmlComposer */
            $adminHtmlComposer = $this->getInjectableFactory()->create(HtmlComposer::class);
            $mainAdminHtml = $adminHtmlComposer->composeMain($tplWrapper, $ownAccount, PdfParams::create()->withAcl(false), PdfData::create());
            $hdrAdminHtml = $adminHtmlComposer->composeHeaderFooter($tplWrapper, $ownAccount, PdfParams::create()->withAcl(false), PdfData::create());
            $this->assertStringContainsString('TOP_SECRET_DESC', $mainAdminHtml, 'HtmlComposer::composeMain() admin control must render description.');
            $this->assertStringContainsString('TOP_SECRET_DESC', $hdrAdminHtml, 'HtmlComposer::composeHeaderFooter() admin control must render description.');
            $this->authenticate('pdf-baseline-reader');

            // Boundary control: foreign-only all-denied Pdf\MassService::generate() MUST leak zero PDFs
            // (on 10.1.4 Dompdf Zipper closes 0-entry archive without writing disk file -> ZipContents RuntimeException
            // with 0 persisted Attachment; on hardened builds MassService throws NotFound('No records found for printing.')
            // or returns a 0-entry PK\x05\x06 ZIP).
            $attCountBeforeForeignOnly = $this->getEntityManager()->getRDBRepositoryByClass(Attachment::class)->count();
            $foreignOnlyAttId = null;
            $foreignOnlyZipErr = null;
            try {
                $foreignOnlyAttId = $pdfMassService->generate(
                    Account::ENTITY_TYPE,
                    [$foreignAccount->getId()],
                    $activeTemplate->getId(),
                    true,
                );
                $createdAttachmentIds[] = $foreignOnlyAttId;
            } catch (RuntimeException|NotFound $e) {
                $foreignOnlyZipErr = $e;
            }
            if ($foreignOnlyAttId !== null) {
                $foreignOnlyAtt = $this->getEntityManager()->getRDBRepositoryByClass(Attachment::class)->getById($foreignOnlyAttId);
                $this->assertNotNull($foreignOnlyAtt);
                $this->assertSame('application/zip', $foreignOnlyAtt->getType());
                $tmpZipEmpty = $tmpDir . DIRECTORY_SEPARATOR . 'qa-masspdf-empty-' . getmypid() . '-' . bin2hex(random_bytes(4)) . '.zip';
                $zipEmpty = null;
                $zipEmptyOpened = false;
                try {
                    $this->assertNotFalse(file_put_contents($tmpZipEmpty, $fileStorageManager->getContents($foreignOnlyAtt)), 'Writing temporary MassService empty ZIP fixture must succeed.');
                    $zipEmpty = new \ZipArchive();
                    $zipEmptyOpened = ($zipEmpty->open($tmpZipEmpty) === true);
                    $this->assertTrue($zipEmptyOpened);
                    $this->assertSame(0, $zipEmpty->numFiles, 'Foreign-only Pdf\\MassService with ACL must produce 0 PDFs.');
                } finally {
                    if ($zipEmptyOpened && $zipEmpty instanceof \ZipArchive) {
                        $zipEmpty->close();
                    }
                    $zipEmpty = null;
                    if (is_file($tmpZipEmpty)) {
                        @unlink($tmpZipEmpty);
                    }
                }
            } else {
                $this->assertTrue(
                    $foreignOnlyZipErr instanceof RuntimeException || $foreignOnlyZipErr instanceof NotFound,
                    'Foreign-only Pdf\\MassService must either return a 0-entry ZIP or fail with RuntimeException/NotFound before persisting any attachment.'
                );
                if ($foreignOnlyZipErr instanceof RuntimeException) {
                    $this->assertStringContainsString(
                        'Could not open',
                        $foreignOnlyZipErr->getMessage(),
                        '10.1.4 ZipContents RuntimeException on 0-entry archive must report "Could not open", got: ' . $foreignOnlyZipErr->getMessage()
                    );
                } else {
                    $this->assertStringContainsString(
                        'No records found',
                        $foreignOnlyZipErr->getMessage(),
                        'Hardened Pdf\\MassService NotFound on all-denied records must report "No records found", got: ' . $foreignOnlyZipErr->getMessage()
                    );
                }
                $this->assertSame(
                    $attCountBeforeForeignOnly,
                    $this->getEntityManager()->getRDBRepositoryByClass(Attachment::class)->count(),
                    'Failed foreign-only Pdf\\MassService must not persist any Attachment row.'
                );
            }

            // Pdf\MassService negative controls: NotFound template, massPrintPdfMaxCount exceeded (Error).
            $massNotFound = null;
            try {
                $pdfMassService->generate(Account::ENTITY_TYPE, [$ownAccount->getId()], 'nonexistent-mass-tpl-999', true);
            } catch (NotFound $e) {
                $massNotFound = $e;
            }
            $this->assertInstanceOf(NotFound::class, $massNotFound);
            $this->assertSame(404, $massNotFound->getCode());

            // HtmlizerFactory & TemplateRendererFactory field-level read=no redaction vs skipAcl: true positive control
            /** @var HtmlizerFactory $htmlizerFactory */
            $htmlizerFactory = $this->getInjectableFactory()->create(HtmlizerFactory::class);
            $renderedHtmlizer = $htmlizerFactory->create(skipAcl: false)->render($ownAccount, '<p>{{name}}|{{description}}</p>');
            $this->assertSame('<p>Acme|</p>', $renderedHtmlizer, 'HtmlizerFactory(skipAcl: false) must redact read=no field description.');
            $renderedHtmlizerNoAcl = $htmlizerFactory->create(skipAcl: true)->render($ownAccount, '<p>{{name}}|{{description}}</p>');
            $this->assertSame('<p>Acme|TOP_SECRET_DESC</p>', $renderedHtmlizerNoAcl);

            /** @var TemplateRendererFactory $rendererFactory */
            $rendererFactory = $this->getInjectableFactory()->create(TemplateRendererFactory::class);
            $renderedTpl = $rendererFactory->create()
                ->setEntity($ownAccount)
                ->setApplyAcl(true)
                ->renderTemplate('<p>{{name}}|{{description}}</p>');
            $this->assertSame('<p>Acme|</p>', $renderedTpl, 'TemplateRenderer(applyAcl: true) must redact read=no field description.');

            // Template read=no Forbidden check for BOTH Pdf\Service and Pdf\MassService
            $this->authenticate('pdf-baseline-notpl');
            /** @var PdfService $noTplPdfService */
            $noTplPdfService = $this->getInjectableFactory()->create(PdfService::class);
            $this->assertForbiddenThrown(
                static function () use ($noTplPdfService, $ownAccount, $activeTemplate): void {
                    $noTplPdfService->generate(
                        Account::ENTITY_TYPE,
                        $ownAccount->getId(),
                        $activeTemplate->getId(),
                        PdfParams::create()->withAcl(true),
                    );
                },
                'No access to template.'
            );
            /** @var PdfMassService $noTplMassService */
            $noTplMassService = $this->getInjectableFactory()->create(PdfMassService::class);
            $this->assertForbiddenThrown(
                static function () use ($noTplMassService, $ownAccount, $activeTemplate): void {
                    $noTplMassService->generate(Account::ENTITY_TYPE, [$ownAccount->getId()], $activeTemplate->getId(), true);
                }
            );

            // Scope check control: Template read=all, Account read=no -> MassService::generate() throws Forbidden (MassService.php:115-117)
            $this->authenticate('pdf-baseline-noacc');
            /** @var PdfMassService $noAccMassService */
            $noAccMassService = $this->getInjectableFactory()->create(PdfMassService::class);
            $this->assertForbiddenThrown(
                static function () use ($noAccMassService, $ownAccount, $activeTemplate): void {
                    $noAccMassService->generate(Account::ENTITY_TYPE, [$ownAccount->getId()], $activeTemplate->getId(), true);
                }
            );

            // massPrintPdfMaxCount exceeded -> EspoError
            $this->authenticate();
            $this->setConfigParams(['massPrintPdfMaxCount' => 1]);
            $this->getConfig()->update();
            $this->authenticate('pdf-baseline-reader');
            /** @var PdfMassService $cappedMassService */
            $cappedMassService = $this->getInjectableFactory()->create(PdfMassService::class);
            $maxCountErr = null;
            try {
                $cappedMassService->generate(
                    Account::ENTITY_TYPE,
                    [$ownAccount->getId(), $foreignAccount->getId()],
                    $activeTemplate->getId(),
                    true,
                );
            } catch (EspoError $e) {
                $maxCountErr = $e;
            }
            $this->assertInstanceOf(EspoError::class, $maxCountErr);
            $this->assertSame(500, $maxCountErr->getCode());
            $this->assertStringContainsString('max count exceeded', strtolower($maxCountErr->getMessage()));

            // Formula ext\pdf\generate positive + negative controls (inactive template & nonexistent record -> FunctionRuntimeError)
            $this->authenticate();
            /** @var FormulaManager $formulaManager */
            $formulaManager = $this->getInjectableFactory()->create(FormulaManager::class);
            $formulaAttId = $formulaManager->run(
                "ext\\pdf\\generate('Account', '{$ownAccount->getId()}', '{$activeTemplate->getId()}', 'formula-doc.pdf')"
            );
            $this->assertIsString($formulaAttId);
            $this->assertNotSame('', $formulaAttId);
            $createdAttachmentIds[] = $formulaAttId;

            $formulaAtt = $this->getEntityManager()->getRDBRepositoryByClass(Attachment::class)->getById($formulaAttId);
            $this->assertNotNull($formulaAtt);
            $this->assertSame('application/pdf', $formulaAtt->getType());
            $this->assertSame('formula-doc.pdf', $formulaAtt->getName());
            $this->assertSame(Account::ENTITY_TYPE, $formulaAtt->getRelatedType());
            $this->assertSame($ownAccount->getId(), $formulaAtt->getRelatedId());
            $this->assertTrue($fileStorageManager->exists($formulaAtt));
            $this->assertStringStartsWith('%PDF-', $fileStorageManager->getContents($formulaAtt));

            $findFunctionRuntimeCause = static function (?\Throwable $ex): ?FunctionRuntimeError {
                while ($ex !== null) {
                    if ($ex instanceof FunctionRuntimeError) {
                        return $ex;
                    }
                    $ex = $ex->getPrevious();
                }

                return null;
            };

            $attCountBeforeFormulaNeg = $this->getEntityManager()->getRDBRepositoryByClass(Attachment::class)->count();

            $formulaInactiveErr = null;
            try {
                $formulaManager->run(
                    "ext\\pdf\\generate('Account', '{$ownAccount->getId()}', '{$inactiveTemplate->getId()}')"
                );
            } catch (FormulaError $e) {
                $formulaInactiveErr = $e;
            }
            $this->assertInstanceOf(FormulaError::class, $formulaInactiveErr);
            $inactiveRuntimeCause = $findFunctionRuntimeCause($formulaInactiveErr);
            $this->assertInstanceOf(
                FunctionRuntimeError::class,
                $inactiveRuntimeCause,
                'Formula ext\\pdf\\generate on inactive template must wrap FunctionRuntimeError.'
            );
            $this->assertStringContainsString('Template is not active.', $inactiveRuntimeCause->getMessage());
            $this->assertInstanceOf(Forbidden::class, $inactiveRuntimeCause->getPrevious());
            $this->assertSame(403, $inactiveRuntimeCause->getPrevious()->getCode());

            $formulaMissingRecErr = null;
            try {
                $formulaManager->run(
                    "ext\\pdf\\generate('Account', 'nonexistent-formula-acc-999', '{$activeTemplate->getId()}')"
                );
            } catch (FormulaError $e) {
                $formulaMissingRecErr = $e;
            }
            $this->assertInstanceOf(FormulaError::class, $formulaMissingRecErr);
            $missingRecCause = $findFunctionRuntimeCause($formulaMissingRecErr);
            $this->assertInstanceOf(
                FunctionRuntimeError::class,
                $missingRecCause,
                'Formula ext\\pdf\\generate on nonexistent record must wrap FunctionRuntimeError.'
            );
            $this->assertStringContainsString(
                'Record Account nonexistent-formula-acc-999 does not exist.',
                $missingRecCause->getMessage()
            );

            $formulaMissingTplErr = null;
            try {
                $formulaManager->run(
                    "ext\\pdf\\generate('Account', '{$ownAccount->getId()}', 'nonexistent-formula-tpl-999')"
                );
            } catch (FormulaError $e) {
                $formulaMissingTplErr = $e;
            }
            $this->assertInstanceOf(FormulaError::class, $formulaMissingTplErr);
            $missingTplCause = $findFunctionRuntimeCause($formulaMissingTplErr);
            $this->assertInstanceOf(
                FunctionRuntimeError::class,
                $missingTplCause,
                'Formula ext\\pdf\\generate on nonexistent template must wrap FunctionRuntimeError.'
            );
            $this->assertStringContainsString(
                'Template nonexistent-formula-tpl-999 does not exist.',
                $missingTplCause->getMessage()
            );

            $formulaMismatchTplErr = null;
            try {
                $formulaManager->run(
                    "ext\\pdf\\generate('Account', '{$ownAccount->getId()}', '{$contactTemplate->getId()}')"
                );
            } catch (FormulaError $e) {
                $formulaMismatchTplErr = $e;
            }
            $this->assertInstanceOf(FormulaError::class, $formulaMismatchTplErr);
            $mismatchTplCause = $findFunctionRuntimeCause($formulaMismatchTplErr);
            $this->assertInstanceOf(
                FunctionRuntimeError::class,
                $mismatchTplCause,
                'Formula ext\\pdf\\generate on mismatched template entityType must wrap FunctionRuntimeError.'
            );
            $this->assertStringContainsString('Not matching entity types.', $mismatchTplCause->getMessage());

            $this->assertSame(
                $attCountBeforeFormulaNeg,
                $this->getEntityManager()->getRDBRepositoryByClass(Attachment::class)->count(),
                'Failed ext\\pdf\\generate calls must persist zero stray Attachment rows.'
            );
        } finally {
            $this->authenticate();
            $this->setConfigParams(['massPrintPdfMaxCount' => $origMassPrintMaxCount]);
            $this->getConfig()->update();
            $cleanupEm = $this->getEntityManager();
            foreach ($createdAttachmentIds as $attId) {
                $att = $cleanupEm->getRDBRepositoryByClass(Attachment::class)->getById($attId);
                if ($att !== null) {
                    if ($fileStorageManager->exists($att)) {
                        $fileStorageManager->unlink($att);
                    }
                    $cleanupEm->removeEntity($att);
                }
            }
            // Sweep Zipper temp files leaked by Dompdf collection fallback in sys_get_temp_dir()
            // (matching only newly created files whose magic header is %PDF- or PK\x03\x04).
            foreach (array_keys($listZipperCandidates($tmpDir)) as $name) {
                if (isset($zipperTmpBefore[$name])) {
                    continue;
                }
                $fullPath = $tmpDir . DIRECTORY_SEPARATOR . $name;
                if (!is_file($fullPath)) {
                    continue;
                }
                $head = @file_get_contents($fullPath, false, null, 0, 5);
                if (is_string($head) && (str_starts_with($head, '%PDF-') || str_starts_with($head, "PK\x03\x04") || str_starts_with($head, "PK\x05\x06"))) {
                    @unlink($fullPath);
                }
            }
        }
    }

    /**
     * Verifies a non-admin regular user (and a portal user) cannot mutate system configuration
     * via SettingsService::setConfigData(), throwing Forbidden and leaving persisted config
     * completely unchanged, while an admin user can legitimately update allowed settings.
     *
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testNonAdminCannotMutateSystemSettings(): void
    {
        $originalAppName = $this->getConfig()->get('applicationName');
        $originalExportDisabled = (bool) $this->getConfig()->get('exportDisabled');
        $originalRecordsPerPage = $this->getConfig()->get('recordsPerPage');
        $originalRestrictedMode = $this->getConfig()->get('restrictedMode');
        $originalAuthIpAddressCheck = $this->getConfig()->get('authIpAddressCheck');

        $this->createUser([
            'userName' => 'settings-non-admin',
            'lastName' => 'NonAdmin',
        ], [
            'data' => [
                Account::ENTITY_TYPE => [
                    Table::ACTION_CREATE => Table::LEVEL_YES,
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_EDIT => Table::LEVEL_ALL,
                    Table::ACTION_DELETE => Table::LEVEL_ALL,
                ],
            ],
        ]);

        $this->createUser([
            'userName' => 'settings-real-admin',
            'lastName' => 'RealAdmin',
            'type' => User::TYPE_ADMIN,
        ]);

        $em = $this->getEntityManager();
        $contact = $em->createEntity(Contact::ENTITY_TYPE, [
            'firstName' => 'Portal',
            'lastName' => 'Mutator',
        ]);
        $portal = $em->createEntity(Portal::ENTITY_TYPE, [
            'name' => 'Settings Mutation Portal',
        ]);

        $this->createUser([
            'userName' => 'settings-portal-mutator',
            'lastName' => 'PortalMutator',
            'portalsIds' => [$portal->getId()],
            'contactId' => $contact->getId(),
        ], [], true);

        $portalId = $portal->getId();

        try {
            // Regular non-admin user must be denied with Forbidden and getConfigData() must redact
            // system/admin-only keys (cryptKey, database, smtpPassword).
            $this->authenticate('settings-non-admin');

            $regularSettingsService = $this->getInjectableFactory()->create(SettingsService::class);
            $regularReadConfig = $regularSettingsService->getConfigData();
            $this->assertObjectHasProperty('applicationName', $regularReadConfig);
            $this->assertObjectNotHasProperty('cryptKey', $regularReadConfig);
            $this->assertObjectNotHasProperty('database', $regularReadConfig);
            $this->assertObjectNotHasProperty('smtpPassword', $regularReadConfig);
            $this->assertObjectNotHasProperty('jobMaxPortion', $regularReadConfig);

            $this->assertForbiddenThrown(
                static function () use ($regularSettingsService, $originalExportDisabled): void {
                    $regularSettingsService->setConfigData((object) [
                        'applicationName' => 'TamperedByRegularUser',
                        'exportDisabled' => !$originalExportDisabled,
                        'recordsPerPage' => 177,
                    ]);
                }
            );

            // Real HTTP controller entrypoint: Controllers\Settings::putActionUpdate() MUST also reject non-admin (403).
            $this->assertForbiddenThrown(
                function (): void {
                    $this->invokeSettingsUpdateController([
                        'applicationName' => 'TamperedViaSettingsController',
                    ]);
                }
            );

            $this->getConfig()->update();
            $this->reCreateApplication(reuse: true);

            $this->assertSame($originalAppName, $this->getConfig()->get('applicationName'));
            $this->assertSame($originalExportDisabled, (bool) $this->getConfig()->get('exportDisabled'));
            $this->assertSame($originalRecordsPerPage, $this->getConfig()->get('recordsPerPage'));

            // Positive control + system-param protection: effective admin can update allowed
            // settings, while systemItems (`cryptKey`, `restrictedMode`, `database`) MUST be stripped.
            $this->authenticate('settings-real-admin');

            $originalCryptKey = $this->getConfig()->get('cryptKey');
            $originalDatabase = $this->getConfig()->get('database');

            $adminSettingsService = $this->getInjectableFactory()->create(SettingsService::class);
            $adminSettingsService->setConfigData((object) [
                'applicationName' => 'UpdatedByAdminControl',
                'cryptKey' => 'tampered-crypt-key-should-be-stripped',
                'restrictedMode' => !$originalRestrictedMode,
                'database' => ['host' => 'tampered.invalid'],
            ]);

            $this->getConfig()->update();
            $this->assertSame('UpdatedByAdminControl', $this->getConfig()->get('applicationName'));
            $this->assertSame($originalCryptKey, $this->getConfig()->get('cryptKey'));
            $this->assertSame($originalRestrictedMode, $this->getConfig()->get('restrictedMode'));
            $this->assertSame($originalDatabase, $this->getConfig()->get('database'));

            // Restore original value before checking restrictedMode superAdminParamList stripping & portal user.
            $adminSettingsService->setConfigData((object) [
                'applicationName' => $originalAppName,
            ]);
            $this->getConfig()->update();
            $this->assertSame($originalAppName, $this->getConfig()->get('applicationName'));

            // Positive control 1: with restrictedMode = false, regular admin CAN persist `authIpAddressCheck = true`
            // via Controllers\Settings::putActionUpdate() (proves the key is not unconditionally stripped).
            $this->authenticate();
            $this->setConfigParams([
                'restrictedMode' => false,
                'authIpAddressCheck' => false,
            ]);

            $this->authenticate('settings-real-admin');
            $unrestrictedResp = $this->invokeSettingsUpdateController([
                'authIpAddressCheck' => true,
            ]);
            $this->assertSame(200, $unrestrictedResp->getStatusCode());
            $this->getConfig()->update();
            $this->assertTrue(
                (bool) $this->getConfig()->get('authIpAddressCheck'),
                'Positive control: regular admin with restrictedMode=false must be able to persist authIpAddressCheck=true.'
            );

            // Under restrictedMode = true, Controllers\Settings::putActionUpdate() as a regular (non-super)
            // User::TYPE_ADMIN MUST update allowed keys while stripping superAdminParamList (`authIpAddressCheck`).
            $this->authenticate();
            $this->setConfigParams([
                'restrictedMode' => true,
                'authIpAddressCheck' => false,
            ]);

            $this->authenticate('settings-real-admin');
            $restrictedResp = $this->invokeSettingsUpdateController([
                'applicationName' => 'AllowedUnderRestrictedMode',
                'authIpAddressCheck' => true,
            ]);
            $this->assertSame(200, $restrictedResp->getStatusCode());

            $this->getConfig()->update();
            $this->assertSame('AllowedUnderRestrictedMode', $this->getConfig()->get('applicationName'));
            $this->assertFalse(
                (bool) $this->getConfig()->get('authIpAddressCheck'),
                'Controllers\Settings::putActionUpdate() under restrictedMode=true must strip superAdminParamList for regular admin.'
            );

            // Positive control 2: under restrictedMode = true, a true super-admin (`User::TYPE_SUPER_ADMIN`)
            // MUST still be able to persist `authIpAddressCheck = true` via Controllers\Settings::putActionUpdate().
            $this->authenticate();
            $this->createUser([
                User::FIELD_USER_NAME => 'settings-super-admin',
                'lastName' => 'SettingsSuperAdmin',
                User::FIELD_TYPE => User::TYPE_SUPER_ADMIN,
            ]);
            $this->authenticate('settings-super-admin');
            $superAdminResp = $this->invokeSettingsUpdateController([
                'authIpAddressCheck' => true,
            ]);
            $this->assertSame(200, $superAdminResp->getStatusCode());
            $this->getConfig()->update();
            $this->assertTrue(
                (bool) $this->getConfig()->get('authIpAddressCheck'),
                'Positive control: super-admin under restrictedMode=true must still persist authIpAddressCheck=true.'
            );

            $this->authenticate();
            $this->setConfigParams([
                'applicationName' => $originalAppName,
                'restrictedMode' => $originalRestrictedMode,
                'authIpAddressCheck' => $originalAuthIpAddressCheck,
            ]);

            // Portal user must also be denied with Forbidden and getConfigData() must redact secrets.
            $this->auth(
                userName: 'settings-portal-mutator',
                portalId: $portalId,
            );

            $portalApp = $this->createApplication(
                portalId: $portalId,
                reuse: true,
            );

            $this->setApplication($portalApp);

            $portalSettingsService = $this->getInjectableFactory()->create(SettingsService::class);
            $portalReadConfig = $portalSettingsService->getConfigData();
            $this->assertObjectHasProperty('applicationName', $portalReadConfig);
            $this->assertObjectNotHasProperty('cryptKey', $portalReadConfig);
            $this->assertObjectNotHasProperty('database', $portalReadConfig);
            $this->assertObjectNotHasProperty('smtpPassword', $portalReadConfig);
            $this->assertObjectNotHasProperty('jobMaxPortion', $portalReadConfig);

            $this->assertForbiddenThrown(
                static function () use ($portalSettingsService): void {
                    $portalSettingsService->setConfigData((object) [
                        'applicationName' => 'TamperedByPortalUser',
                    ]);
                }
            );
            $this->assertForbiddenThrown(
                function (): void {
                    $this->invokeSettingsUpdateController([
                        'applicationName' => 'TamperedByPortalController',
                    ]);
                }
            );

            $this->getConfig()->update();
            $this->assertSame($originalAppName, $this->getConfig()->get('applicationName'));
        } finally {
            $this->authenticate();
            $this->setConfigParams([
                'applicationName' => $originalAppName,
                'exportDisabled' => $originalExportDisabled,
                'recordsPerPage' => $originalRecordsPerPage,
                'restrictedMode' => $originalRestrictedMode,
                'authIpAddressCheck' => $originalAuthIpAddressCheck,
            ]);
        }
    }

    /**
     * @param array<string, mixed> $payload
     * @noinspection PhpUnhandledExceptionInspection
     */
    private function invokeSettingsUpdateController(array $payload): \Espo\Core\Api\ResponseWrapper
    {
        $request = $this->createRequest(
            method: Method::PUT,
            headers: ['Content-Type' => 'application/json'],
            body: Json::encode($payload),
            resourcePath: '/Settings',
        );
        $response = $this->createResponse();

        return $this->getInjectableFactory()
            ->create(ControllerActionProcessor::class)
            ->process(Settings::ENTITY_TYPE, 'update', $request, $response);
    }

    /**
     * @noinspection PhpUnhandledExceptionInspection
     */
    private function assertSettingsAttachmentAccessForCurrentUser(
        string $companyLogoId,
        string $companyLogoRelatedOnlyId,
        string $otherSettingsAttachmentId,
        string $actorLabel,
    ): void {
        $repo = $this->getEntityManager()->getRDBRepositoryByClass(Attachment::class);

        $freshLogo = $repo->getById($companyLogoId);
        $freshLogoRelatedOnly = $repo->getById($companyLogoRelatedOnlyId);
        $freshOther = $repo->getById($otherSettingsAttachmentId);

        $this->assertNotNull($freshLogo);
        $this->assertNotNull($freshLogoRelatedOnly);
        $this->assertNotNull($freshOther);

        $acl = $this->getContainer()->getByClass(Acl::class);
        $attachmentService = $this->getContainer()
            ->getByClass(ServiceContainer::class)
            ->getByClass(Attachment::class);

        $this->assertTrue(
            $acl->checkEntityRead($freshLogo),
            "Expected $actorLabel to be allowed to read companyLogo attachment."
        );
        $fetchedLogo = $attachmentService->getEntity($companyLogoId);
        $this->assertNotNull($fetchedLogo);
        $this->assertSame($companyLogoId, $fetchedLogo->getId());

        // Check non-companyLogo Settings denial BEFORE relatedType-only companyLogo so 772d0dcbed~1
        // fails directly on the Settings ACL bypass (`parentType === 'Settings'` allowing any field).
        $this->assertFalse(
            $acl->checkEntityRead($freshOther),
            "Expected $actorLabel to be DENIED read access to non-companyLogo Settings attachment."
        );

        $this->assertForbiddenThrown(
            static function () use ($attachmentService, $otherSettingsAttachmentId): void {
                $attachmentService->getEntity($otherSettingsAttachmentId);
            }
        );

        $this->assertTrue(
            $acl->checkEntityRead($freshLogoRelatedOnly),
            "Expected $actorLabel to be allowed to read relatedType-only companyLogo attachment."
        );
        $fetchedLogoRelatedOnly = $attachmentService->getEntity($companyLogoRelatedOnlyId);
        $this->assertNotNull($fetchedLogoRelatedOnly);
        $this->assertSame($companyLogoRelatedOnlyId, $fetchedLogoRelatedOnly->getId());

        // Non-admin / portal users may read companyLogo but MUST be denied edit and delete (Forbidden 403).
        $this->assertFalse(
            $acl->checkEntityEdit($freshLogo),
            "Expected $actorLabel to be DENIED edit access to admin-owned companyLogo attachment."
        );
        $this->assertFalse(
            $acl->checkEntityDelete($freshLogo),
            "Expected $actorLabel to be DENIED delete access to admin-owned companyLogo attachment."
        );

        $this->assertForbiddenThrown(
            static function () use ($attachmentService, $companyLogoId): void {
                $attachmentService->update(
                    $companyLogoId,
                    (object) ['name' => 'tampered-company-logo.png'],
                    UpdateParams::create()
                );
            }
        );

        $this->assertForbiddenThrown(
            static function () use ($attachmentService, $companyLogoId): void {
                $attachmentService->delete($companyLogoId, DeleteParams::create());
            }
        );

        $logoAfterDeniedMutations = $repo->getById($companyLogoId);
        $this->assertNotNull(
            $logoAfterDeniedMutations,
            "companyLogo attachment must remain active after rejected $actorLabel delete."
        );
        $this->assertSame(
            'company-logo.png',
            $logoAfterDeniedMutations->getName(),
            "companyLogo attachment name must remain unchanged after rejected $actorLabel update."
        );
    }

    private function countCopiedAttachments(string $sourceAttachmentId): int
    {
        return $this->getEntityManager()
            ->getRDBRepositoryByClass(Attachment::class)
            ->where(['sourceId' => $sourceAttachmentId])
            ->count();
    }

    private function getValidPngBytes(): string
    {
        $decoded = base64_decode(self::VALID_1X1_PNG_BASE64, true);
        $this->assertIsString($decoded);

        return $decoded;
    }

    /**
     * Build the hardened loopback `php -S` command for real `HttpClient::send()` integration tests.
     *
     * @return list<string>
     */
    public static function buildLoopbackServerCommand(int $port, string $routerFile): array
    {
        $loopbackTmpDir = dirname($routerFile);

        return [
            PHP_BINARY,
            '-d', 'opcache.enable=0',
            '-d', 'opcache.restrict_api=',
            '-d', 'date.timezone=UTC',
            '-d', 'session.auto_start=0',
            '-d', 'display_errors=0',
            '-d', 'display_startup_errors=0',
            '-d', 'sys_temp_dir=' . $loopbackTmpDir,
            '-d', 'session.save_handler=files',
            '-d', 'session.save_path=' . $loopbackTmpDir,
            '-S', "127.0.0.1:{$port}",
            $routerFile,
        ];
    }

    /**
     * @param class-string<Forbidden> $expectedClass
     */
    private function assertForbiddenThrown(
        callable $callback,
        ?string $expectedMessageSubstring = null,
        string $expectedClass = Forbidden::class,
        bool $exactClass = false,
    ): void {
        $caught = null;

        try {
            $callback();
        } catch (Forbidden $e) {
            $caught = $e;
        }

        $this->assertInstanceOf($expectedClass, $caught, "Expected $expectedClass to be thrown.");
        if ($exactClass) {
            $this->assertSame($expectedClass, $caught::class, "Expected exact exception class $expectedClass.");
        }
        $this->assertSame(403, $caught->getCode(), "Expected $expectedClass to carry HTTP status code 403.");

        if ($expectedMessageSubstring !== null) {
            $this->assertStringContainsString($expectedMessageSubstring, $caught->getMessage());
        }
    }
}
