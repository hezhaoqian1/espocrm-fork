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

namespace tests\integration\Espo\Export;

use Espo\Core\Acl\Cache\Clearer as AclCacheClearer;
use Espo\Core\Acl\Table;
use Espo\Core\Job\Job\Data as JobData;
use Espo\Core\ORM\Repository\Option\SaveOption;
use Espo\Entities\Attachment;
use Espo\Entities\Export as ExportEntity;
use Espo\Entities\Preferences;
use Espo\Entities\Role;
use Espo\Entities\Team;
use Espo\Modules\Crm\Entities\Account;
use Espo\Modules\Crm\Entities\Meeting;
use Espo\ORM\EntityManager;
use Espo\Tools\Export\Jobs\Process as ExportProcessJob;
use Espo\Tools\Export\Service as ExportService;
use Espo\Tools\Export\ServiceParams;
use PhpOffice\PhpSpreadsheet\IOFactory;
use RuntimeException;

use Espo\Core\{
    FileStorage\Manager as FileStorageManager,
    Select\SearchParams,
    Select\Where\Item as WhereItem,
};

use Espo\Tools\Export\{
    Factory,
    Params,
};

class ExportTest extends \tests\integration\Core\BaseTestCase
{
    /**
     * @var EntityManager
     */
    private $entityManager;

    /**
     * @var Factory
     */
    private $factory;

    /**
     * @var FileStorageManager
     */
    private $fileStorageManager;

    protected function setUp(): void
    {
        parent::setUp();

        $this->entityManager = $this->getContainer()->get('entityManager');

        $this->factory = $this->getContainer()
            ->get('injectableFactory')
            ->create(Factory::class);

        $this->fileStorageManager = $this->getContainer()->get('fileStorageManager');
    }

    public function testCsvWithFieldList(): void
    {
        $user =$this->entityManager->createEntity('User', [
            'id' => 'user-id',
            'userName' => 'user',
            'lastName' => 'User',
        ]);

        $this->entityManager->createEntity('Task', [
            'id' => '1',
            'name' => 'test-1',
            'assignedUserId' => $user->getId(),
        ]);

        $this->entityManager->createEntity('Task', [
            'id' => '2',
            'name' => 'test-2',
            'assignedUserId' => $user->getId(),
        ]);

        $this->entityManager->createEntity('Task', [
            'id' => '3',
            'name' => 'test-3',
        ]);

        $searchParams = SearchParams
            ::create()
            ->withWhere(WhereItem::fromRaw([
                'type' => 'equals',
                'attribute' => 'assignedUserId',
                'value' => $user->getId(),
            ]));

        $params = Params
            ::create('Task')
            ->withFieldList([
                'name',
                'assignedUser',
            ])
            ->withSearchParams($searchParams)
            ->withFormat('csv');

        $export = $this->factory->create();

        $attachmentId = $export
            ->setParams($params)
            ->run()
            ->getAttachmentId();

        $attachment = $this->entityManager->getEntityById('Attachment', $attachmentId);

        $contents = $this->fileStorageManager->getContents($attachment);

        $expectedContents =
            "name,assignedUserId,assignedUserName\n" .
            "test-2,user-id,User\n" .
            "test-1,user-id,User\n";

        $this->assertEquals($expectedContents, $contents);
    }

    public function testCsvWithAttributeList(): void
    {
        $user = $this->entityManager->createEntity('User', [
            'id' => 'user-id',
            'userName' => 'user',
            'lastName' => 'User',
        ]);

        $this->entityManager->createEntity('Task', [
            'id' => '1',
            'name' => 'test-1',
            'assignedUserId' => $user->getId(),
        ]);

        $this->entityManager->createEntity('Task', [
            'id' => '2',
            'name' => 'test-2',
            'assignedUserId' => $user->getId(),
        ]);

        $params = Params
            ::create('Task')
            ->withAttributeList([
                'id',
                'name',
                'assignedUserId',
            ])
            ->withAccessControl(false)
            ->withFormat('csv');

        $export = $this->factory->create();

        $attachmentId = $export
            ->setParams($params)
            ->run()
            ->getAttachmentId();

        $attachment = $this->entityManager->getEntityById('Attachment', $attachmentId);

        $contents = $this->fileStorageManager->getContents($attachment);

        $expectedContents =
            "id,name,assignedUserId\n" .
            "2,test-2,user-id\n" .
            "1,test-1,user-id\n";

        $this->assertEquals($expectedContents, $contents);
    }

    public function testCsvCollection(): void
    {
        $user = $this->entityManager->createEntity('User', [
            'id' => 'user-id',
            'userName' => 'user',
            'lastName' => 'User',
        ]);

        $this->entityManager->createEntity('Task', [
            'id' => '1',
            'name' => 'test-1',
            'assignedUserId' => $user->getId(),
        ]);

        $this->entityManager->createEntity('Task', [
            'id' => '2',
            'name' => 'test-2',
            'assignedUserId' => $user->getId(),
        ]);

        $this->entityManager->createEntity('Task', [
            'id' => '3',
            'name' => 'test-3',
        ]);

        $collection = $this->entityManager
            ->getRDBRepository('Task')
            ->where([
                'assignedUserId' => $user->getId(),
            ])
            ->order('id', 'ASC')
            ->find();

        $params = Params
            ::create('Task')
            ->withAttributeList([
                'name',
                'assignedUserId',
            ])
            ->withFieldList([
                'name',
                'assignedUser',
            ])
            ->withFormat('csv');

        $export = $this->factory->create();

        $attachmentId = $export
            ->setParams($params)
            ->setCollection($collection)
            ->run()
            ->getAttachmentId();

        $attachment = $this->entityManager->getEntityById('Attachment', $attachmentId);

        $contents = $this->fileStorageManager->getContents($attachment);

        $expectedContents =
            "name,assignedUserId\n" .
            "test-1,user-id\n" .
            "test-2,user-id\n";

        $this->assertEquals($expectedContents, $contents);
    }

    public function testIdleExportJobEnforcesPostSchedulingAclActiveUserPreferencesAndAtomicClaim(): void
    {
        $em = $this->getEntityManager();

        $user = $this->createUser('export_idle_user', [
            Role::FIELD_DATA => [
                Account::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                ],
            ],
            'exportPermission' => Table::LEVEL_YES,
        ]);

        /** @var Preferences $prefs */
        $prefs = $em->getEntityById(Preferences::ENTITY_TYPE, $user->getId());
        $prefs->set('exportDelimiter', ';');
        $em->saveEntity($prefs);

        $em->createEntity(Account::ENTITY_TYPE, [
            'name' => 'SecretExportAcme',
            'website' => 'https://export.example.test',
        ]);

        $params = Params::create(Account::ENTITY_TYPE)
            ->withFieldList(['name', 'website'])
            ->withFormat('csv');

        $serializedParams = base64_encode(serialize($params));

        $makeExport = static function () use ($em, $serializedParams, $user): ExportEntity {
            /** @var ExportEntity $exportEntity */
            $exportEntity = $em->getRDBRepositoryByClass(ExportEntity::class)->getNew();
            $exportEntity->set([
                'params' => $serializedParams,
                'status' => ExportEntity::STATUS_PENDING,
            ]);
            $em->saveEntity($exportEntity, [SaveOption::CREATED_BY_ID => $user->getId()]);

            return $exportEntity;
        };

        $expAllowed = $makeExport();
        $expRevokedPerm = $makeExport();
        $expDeactivated = $makeExport();

        // Execute in genuine background system user context (no logged-in HTTP user).
        $this->authenticate(null);
        $em = $this->getEntityManager();
        /** @var FileStorageManager $storage */
        $storage = $this->getContainer()->get('fileStorageManager');
        $job = $this->getInjectableFactory()->create(ExportProcessJob::class);

        // 1. Positive control: active authorized user succeeds and honors user's ';' delimiter preference.
        $job->run(JobData::create()->withTargetId($expAllowed->getId()));

        $expAllowedReloaded = $em->getRDBRepositoryByClass(ExportEntity::class)->getById($expAllowed->getId());
        $this->assertNotNull($expAllowedReloaded);
        $this->assertSame(ExportEntity::STATUS_SUCCESS, $expAllowedReloaded->getStatus());
        $this->assertNotNull($expAllowedReloaded->getAttachmentId());

        $att = $em->getRDBRepositoryByClass(Attachment::class)->getById($expAllowedReloaded->getAttachmentId());
        $this->assertNotNull($att);
        $csvContents = $storage->getContents($att);
        $this->assertStringContainsString("name;website\n", $csvContents, 'Idle CSV export must use requesting user exportDelimiter preference.');
        $this->assertStringContainsString("SecretExportAcme;https://export.example.test\n", $csvContents);

        // 2. Atomic claim: re-running already Success export must fail without regenerating.
        $threwDouble = false;
        try {
            $job->run(JobData::create()->withTargetId($expAllowed->getId()));
        } catch (RuntimeException) {
            $threwDouble = true;
        }
        $this->assertTrue($threwDouble, 'Re-running an already completed Export must be rejected.');

        // 3. Revoke exportPermission after scheduling -> job must fail and mark Export Failed.
        $role = $em->getRDBRepositoryByClass(Role::class)
            ->join('users')
            ->where(['users.id' => $user->getId()])
            ->findOne();
        $this->assertNotNull($role);
        $role->set('exportPermission', Table::LEVEL_NO);
        $em->saveEntity($role);

        $this->getInjectableFactory()->create(AclCacheClearer::class)->clearForUser($user);

        $threwRevoked = false;
        try {
            $job->run(JobData::create()->withTargetId($expRevokedPerm->getId()));
        } catch (RuntimeException) {
            $threwRevoked = true;
        }
        $this->assertTrue($threwRevoked, 'Idle Export job must reject user whose exportPermission was revoked.');

        $expRevokedReloaded = $em->getRDBRepositoryByClass(ExportEntity::class)->getById($expRevokedPerm->getId());
        $this->assertNotNull($expRevokedReloaded);
        $this->assertSame(ExportEntity::STATUS_FAILED, $expRevokedReloaded->getStatus());
        $this->assertNull($expRevokedReloaded->getAttachmentId());

        // Restore exportPermission, then deactivate user -> job must fail and mark Export Failed.
        $role->set('exportPermission', Table::LEVEL_YES);
        $em->saveEntity($role);
        $this->getInjectableFactory()->create(AclCacheClearer::class)->clearForUser($user);

        $userEntity = $em->getEntityById('User', $user->getId());
        $this->assertNotNull($userEntity);
        $userEntity->set('isActive', false);
        $em->saveEntity($userEntity);

        $threwInactive = false;
        try {
            $job->run(JobData::create()->withTargetId($expDeactivated->getId()));
        } catch (RuntimeException) {
            $threwInactive = true;
        }
        $this->assertTrue($threwInactive, 'Idle Export job must reject deactivated user.');

        $expDeactivatedReloaded = $em->getRDBRepositoryByClass(ExportEntity::class)->getById($expDeactivated->getId());
        $this->assertNotNull($expDeactivatedReloaded);
        $this->assertSame(ExportEntity::STATUS_FAILED, $expDeactivatedReloaded->getStatus());
        $this->assertNull($expDeactivatedReloaded->getAttachmentId());
    }

    public function testSyncXlsxExportPreservesNullNumbersAndUsesUserTimezoneAnd12HourFormat(): void
    {
        $em = $this->getEntityManager();

        $user = $this->createUser('export_xlsx_tz', [
            Role::FIELD_DATA => [
                Account::ENTITY_TYPE => [Table::ACTION_READ => Table::LEVEL_ALL],
                Meeting::ENTITY_TYPE => [Table::ACTION_READ => Table::LEVEL_ALL],
            ],
            'exportPermission' => Table::LEVEL_YES,
        ]);

        /** @var Preferences $prefs */
        $prefs = $em->getEntityById(Preferences::ENTITY_TYPE, $user->getId());
        $prefs->set([
            'timeZone' => 'Asia/Tokyo',
            'dateFormat' => 'MM/DD/YYYY',
            'timeFormat' => 'hh:mm A',
        ]);
        $em->saveEntity($prefs);

        $team = $em->createEntity(Team::ENTITY_TYPE, ['name' => 'Export Team']);

        $em->createEntity(Account::ENTITY_TYPE, [
            'name' => 'NullEmployeesCorp',
            'employees' => null,
            'teamsIds' => [$team->getId()],
        ]);

        $em->createEntity(Meeting::ENTITY_TYPE, [
            'name' => 'TokyoSyncMeeting',
            'dateStart' => '2026-06-15 10:00:00',
            'dateEnd' => '2026-06-15 11:00:00',
            'status' => 'Planned',
        ]);

        $em->createEntity(Meeting::ENTITY_TYPE, [
            'name' => 'AllDaySummit',
            'isAllDay' => true,
            'dateStartDate' => '2026-06-20',
            'dateEndDate' => '2026-06-20',
            'status' => 'Planned',
        ]);

        $this->authenticate('export_xlsx_tz');
        $em = $this->getEntityManager();
        /** @var FileStorageManager $storage */
        $storage = $this->getContainer()->get('fileStorageManager');
        $service = $this->getInjectableFactory()->create(ExportService::class);

        // 1. Account XLSX: NULL integer field must stay empty/null, NOT 0.
        $accRes = $service->process(
            Params::create(Account::ENTITY_TYPE)
                ->withFieldList(['name', 'employees'])
                ->withFormat('xlsx'),
            ServiceParams::create()
        );
        $accResult = $accRes->getResult();
        $this->assertNotNull($accResult);
        $accAtt = $em->getRDBRepositoryByClass(Attachment::class)->getById($accResult->getAttachmentId());
        $this->assertNotNull($accAtt);

        $tmpAcc = tempnam(sys_get_temp_dir(), 'espo-acc-xlsx-');
        $this->assertNotFalse($tmpAcc);

        try {
            file_put_contents($tmpAcc, $storage->getContents($accAtt));
            $sheet = IOFactory::load($tmpAcc)->getActiveSheet();
            $this->assertSame('NullEmployeesCorp', $sheet->getCell('A2')->getValue());
            $this->assertNull($sheet->getCell('B2')->getValue(), 'NULL integer field must NOT be coerced to 0 in XLSX.');
        } finally {
            @unlink($tmpAcc);
        }

        // 2. Meeting XLSX: user timezone Asia/Tokyo + valid AM/PM format + all-day date-only format.
        $mtgRes = $service->process(
            Params::create(Meeting::ENTITY_TYPE)
                ->withFieldList(['name', 'dateStart'])
                ->withSearchParams(SearchParams::create()->withOrderBy('name')->withOrder('ASC'))
                ->withFormat('xlsx'),
            ServiceParams::create()
        );
        $mtgResult = $mtgRes->getResult();
        $this->assertNotNull($mtgResult);
        $mtgAtt = $em->getRDBRepositoryByClass(Attachment::class)->getById($mtgResult->getAttachmentId());
        $this->assertNotNull($mtgAtt);

        $tmpMtg = tempnam(sys_get_temp_dir(), 'espo-mtg-xlsx-');
        $this->assertNotFalse($tmpMtg);

        try {
            file_put_contents($tmpMtg, $storage->getContents($mtgAtt));
            $sheet = IOFactory::load($tmpMtg)->getActiveSheet();

            // Row 2: AllDaySummit (all-day date-only)
            $this->assertSame('AllDaySummit', $sheet->getCell('A2')->getValue());
            $this->assertSame('mm/dd/yyyy', $sheet->getStyle('B2')->getNumberFormat()->getFormatCode());
            $this->assertSame('06/20/2026', $sheet->getCell('B2')->getFormattedValue());

            // Row 3: TokyoSyncMeeting (10:00 UTC -> 19:00 Asia/Tokyo = 07:00 PM)
            $this->assertSame('TokyoSyncMeeting', $sheet->getCell('A3')->getValue());
            $this->assertSame('mm/dd/yyyy hh:mm AM/PM', $sheet->getStyle('B3')->getNumberFormat()->getFormatCode());
            $this->assertSame('06/15/2026 07:00 PM', $sheet->getCell('B3')->getFormattedValue());
        } finally {
            @unlink($tmpMtg);
        }

        // 3. CSV Export All Fields succeeds cleanly without teamsIds/teamsNames columns.
        $csvRes = $service->process(
            Params::create(Account::ENTITY_TYPE)->withFormat('csv'),
            ServiceParams::create()
        );
        $csvResult = $csvRes->getResult();
        $this->assertNotNull($csvResult);
        $csvAtt = $em->getRDBRepositoryByClass(Attachment::class)->getById($csvResult->getAttachmentId());
        $this->assertNotNull($csvAtt);
        $csvLines = explode("\n", $storage->getContents($csvAtt));
        $this->assertStringNotContainsString('teamsIds', $csvLines[0]);
        $this->assertStringContainsString('NullEmployeesCorp', $csvLines[1] ?? '');
    }
}
