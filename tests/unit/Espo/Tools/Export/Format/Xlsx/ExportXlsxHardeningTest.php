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

namespace tests\unit\Espo\Tools\Export\Format\Xlsx;

use ArrayIterator;
use Espo\Core\FileStorage\Attachment as StorageAttachment;
use Espo\Core\FileStorage\Manager as FileStorageManager;
use Espo\Core\FileStorage\Storages\EspoUploadDir;
use Espo\Core\Utils\Config;
use Espo\Core\Utils\Config\ApplicationConfig;
use Espo\Core\Utils\DateTime as DateTimeUtil;
use Espo\Core\Utils\File\Exceptions\FileError;
use Espo\Core\Utils\File\Manager as FileManager;
use Espo\Core\Utils\File\Permission;
use Espo\Core\Utils\Language;
use Espo\Core\Utils\Metadata;
use Espo\Core\ORM\EntityManager;
use Espo\ORM\Defs;
use Espo\ORM\Defs\EntityDefs;
use Espo\ORM\Defs\RelationDefs;
use Espo\ORM\Entity;
use Espo\Tools\Export\Collection;
use Espo\Tools\Export\Format\CellValuePreparator;
use Espo\Tools\Export\Format\CellValuePreparatorFactory;
use Espo\Tools\Export\Format\Xlsx\CellValuePreparators\DateTime as DateTimePreparator;
use Espo\Tools\Export\Format\Xlsx\CellValuePreparators\DateTimeOptional as DateTimeOptionalPreparator;
use Espo\Tools\Export\Format\Xlsx\CellValuePreparators\Enumeration as EnumerationPreparator;
use Espo\Tools\Export\Format\Xlsx\CellValuePreparators\Floating as FloatingPreparator;
use Espo\Tools\Export\Format\Xlsx\CellValuePreparators\General as GeneralPreparator;
use Espo\Tools\Export\Format\Xlsx\CellValuePreparators\Integer as IntegerPreparator;
use Espo\Tools\Export\Format\Xlsx\DateFormatConverter;
use Espo\Tools\Export\Format\Xlsx\FieldData;
use Espo\Tools\Export\Format\Xlsx\FieldHelper;
use Espo\Tools\Export\Format\Xlsx\OpenSpoutProcessor;
use Espo\Tools\Export\Format\Xlsx\PhpSpreadsheetProcessor;
use Espo\Tools\Export\Processor\Params;
use Espo\Tools\Export\Processor\TempFileStream;
use GuzzleHttp\Psr7\Utils;
use LogicException;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\StreamInterface;
use RuntimeException;
use ZipArchive;

class ExportXlsxHardeningTest extends TestCase
{
    public function testNumericAndEnumPreparatorsPreserveNullValues(): void
    {
        $entity = $this->createMock(Entity::class);
        $entity->method('has')->willReturn(true);
        $entity->method('get')->willReturnMap([
            ['nullInt', null],
            ['zeroInt', 0],
            ['posInt', 42],
            ['nullFloat', null],
            ['zeroFloat', 0.0],
            ['posFloat', 3.5],
            ['nullEnum', null],
        ]);

        $intPrep = new IntegerPreparator();
        $this->assertNull($intPrep->prepare($entity, 'nullInt'));
        $this->assertSame(0, $intPrep->prepare($entity, 'zeroInt'));
        $this->assertSame(42, $intPrep->prepare($entity, 'posInt'));

        $floatPrep = new FloatingPreparator();
        $this->assertNull($floatPrep->prepare($entity, 'nullFloat'));
        $this->assertSame(0.0, $floatPrep->prepare($entity, 'zeroFloat'));
        $this->assertSame(3.5, $floatPrep->prepare($entity, 'posFloat'));

        $language = $this->createMock(Language::class);
        $language->expects($this->never())->method('translateOption');

        $enumPrep = new EnumerationPreparator(
            $this->createMock(Defs::class),
            $language,
            $this->createMock(FieldHelper::class)
        );
        $this->assertNull($enumPrep->prepare($entity, 'nullEnum'));
    }

    public function testDateTimePreparatorsUseBoundUserTimeZone(): void
    {
        $tokyoDateTime = new DateTimeUtil('MM/DD/YYYY', 'hh:mm A', 'Asia/Tokyo');

        $entity = $this->createMock(Entity::class);
        $entity->method('get')->willReturnMap([
            ['createdAt', '2026-06-15 10:00:00'],
            ['dateStartDate', null],
            ['dateStart', '2026-06-15 10:00:00'],
            ['allDayDate', '2026-06-20'],
            ['allDay', '2026-06-20 00:00:00'],
        ]);

        $dtVal = (new DateTimePreparator($tokyoDateTime))->prepare($entity, 'createdAt');
        $this->assertNotNull($dtVal);
        $this->assertSame('2026-06-15 19:00:00', $dtVal->toDateTime()->format('Y-m-d H:i:s'));

        $optPrep = new DateTimeOptionalPreparator($tokyoDateTime);
        $optTimed = $optPrep->prepare($entity, 'dateStart');
        $this->assertInstanceOf(\Espo\Core\Field\DateTime::class, $optTimed);
        $this->assertSame('2026-06-15 19:00:00', $optTimed->toDateTime()->format('Y-m-d H:i:s'));

        $optAllDay = $optPrep->prepare($entity, 'allDay');
        $this->assertInstanceOf(\Espo\Core\Field\Date::class, $optAllDay);
        $this->assertSame('2026-06-20', $optAllDay->toString());
    }

    public function testDateFormatConverterHandlesAllMomentFormats(): void
    {
        $this->assertSame('mm/dd/yyyy hh:mm AM/PM', DateFormatConverter::convert('MM/DD/YYYY hh:mm A'));
        $this->assertSame('dd.mm.yyyy hh:mmAM/PM', DateFormatConverter::convert('DD.MM.YYYY hh:mma'));
        $this->assertSame('yyyy-mm-dd hh:mm', DateFormatConverter::convert('YYYY-MM-DD HH:mm'));
        $this->assertSame('dd/mm/yyyy', DateFormatConverter::convert('DD/MM/YYYY'));
        $this->assertSame('dd mmm yyyy', DateFormatConverter::convert('DD MMM YYYY'));
        $this->assertSame('mmmm dd, yyyy', DateFormatConverter::convert('MMMM DD, YYYY'));
    }

    public function testFieldHelperReturnsNullForUnknownForeignField(): void
    {
        $relationDefs = $this->createMock(RelationDefs::class);
        $relationDefs->method('hasForeignEntityType')->willReturn(true);
        $relationDefs->method('getForeignEntityType')->willReturn('Account');

        $contactDefs = $this->createMock(EntityDefs::class);
        $contactDefs->method('hasField')->willReturn(false);
        $contactDefs->method('hasRelation')->with('account')->willReturn(true);
        $contactDefs->method('getRelation')->with('account')->willReturn($relationDefs);

        $accountDefs = $this->createMock(EntityDefs::class);
        $accountDefs->method('hasField')->with('noSuchField')->willReturn(false);

        $defs = $this->createMock(Defs::class);
        $defs->method('hasEntity')->with('Account')->willReturn(true);
        $defs->method('getEntity')->willReturnMap([
            ['Contact', $contactDefs],
            ['Account', $accountDefs],
        ]);

        $helper = new FieldHelper($defs);
        $this->assertNull($helper->getData('Contact', 'account_noSuchField'));
    }

    public function testOpenSpoutSanitizesFormulaHeadersAndCleansTempFile(): void
    {
        $tempDir = sys_get_temp_dir();

        $fieldHelper = $this->createMock(FieldHelper::class);
        $fieldHelper->method('getData')->willReturn(new FieldData('Account', 'name', 'varchar', null));
        $fieldHelper->method('isForeignReference')->willReturn(false);

        $preparatorFactory = $this->createMock(CellValuePreparatorFactory::class);
        $preparatorFactory->method('create')->willReturn(new GeneralPreparator());

        $language = $this->createMock(Language::class);
        $language->method('translateLabel')->willReturn('=SUM(1,2)');

        $processor = new OpenSpoutProcessor(
            $fieldHelper,
            $preparatorFactory,
            $language,
            new DateTimeUtil('MM/DD/YYYY', 'hh:mm A', 'UTC'),
            $this->createMock(Config::class),
            $this->createMock(Metadata::class)
        );

        $entity = $this->createMock(Entity::class);
        $entity->method('get')->with('name')->willReturn('SafeName');

        $collection = $this->createMock(Collection::class);
        $collection->method('getIterator')->willReturn(new ArrayIterator([$entity]));

        $params = (new Params('test.xlsx', ['name'], ['name']))
            ->withEntityType('Account');

        $stream = $processor->process($params, $collection);
        $this->assertInstanceOf(TempFileStream::class, $stream);

        $tempFilePath = $stream->getMetadata('uri');
        $this->assertIsString($tempFilePath);
        $this->assertFileExists($tempFilePath);

        // TempFileStream must block serialize/unserialize/clone.
        $threwSer = false;
        try {
            serialize($stream);
        } catch (LogicException) {
            $threwSer = true;
        }
        $this->assertTrue($threwSer);

        $xlsxBytes = $stream->getContents();
        $stream->close();

        $this->assertFileDoesNotExist($tempFilePath, 'OpenSpoutProcessor must unlink its temp export file on close.');

        // Verify header cell is an inline/shared string sanitized with leading apostrophe, NOT an active <f> formula.
        $tmpCheck = tempnam($tempDir, 'espo-check-xlsx-');
        $this->assertNotFalse($tmpCheck);

        try {
            file_put_contents($tmpCheck, $xlsxBytes);
            $zip = new ZipArchive();
            $this->assertTrue($zip->open($tmpCheck) === true);
            $sheetXml = (string) $zip->getFromName('xl/worksheets/sheet1.xml');
            $zip->close();

            $this->assertStringNotContainsString('<f>', $sheetXml, 'Header must not produce an active Excel formula cell.');
            $this->assertStringContainsString("'=SUM(1,2)", html_entity_decode($sheetXml, ENT_QUOTES | ENT_XML1));
        } finally {
            @unlink($tmpCheck);
        }
    }

    public function testPhpSpreadsheetFormats12hDatesAllDayLinksAndBlocksUnsafeSchemes(): void
    {
        $userDateTime = new DateTimeUtil('MM/DD/YYYY', 'hh:mm A', 'Asia/Tokyo');

        $fieldHelper = $this->createMock(FieldHelper::class);
        $fieldHelper->method('getData')->willReturnCallback(
            static function (string $entityType, string $name): FieldData {
                return match ($name) {
                    'name' => new FieldData($entityType, 'name', 'varchar', null),
                    'account' => new FieldData($entityType, 'account', 'link', null),
                    'website' => new FieldData($entityType, 'website', 'url', null),
                    'badUrl' => new FieldData($entityType, 'badUrl', 'url', null),
                    'dateStart' => new FieldData($entityType, 'dateStart', 'datetimeOptional', null),
                    default => new FieldData($entityType, $name, 'varchar', null),
                };
            }
        );
        $fieldHelper->method('isForeignReference')->willReturn(false);

        $dtOptPrep = new DateTimeOptionalPreparator($userDateTime);
        $generalPrep = new GeneralPreparator();

        $preparatorFactory = $this->createMock(CellValuePreparatorFactory::class);
        $preparatorFactory->method('create')->willReturnCallback(
            static function (string $format, string $type) use ($dtOptPrep, $generalPrep): CellValuePreparator {
                if ($type === 'datetimeOptional') {
                    return $dtOptPrep;
                }

                if ($type === 'link') {
                    return new class () implements CellValuePreparator {
                        public function prepare(Entity $entity, string $name): ?string
                        {
                            $v = $entity->get($name . 'Name');

                            return is_string($v) ? $v : null;
                        }
                    };
                }

                return $generalPrep;
            }
        );

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')->willReturnCallback(
            static function (array|string $path) {
                if ($path === ['entityDefs', 'Meeting', 'links', 'account', 'entity']) {
                    return 'Account';
                }

                return null;
            }
        );

        $appConfig = $this->createMock(ApplicationConfig::class);
        $appConfig->method('getSiteUrl')->willReturn('https://crm.example.test');

        $language = $this->createMock(Language::class);
        $language->method('translate')->willReturn('Meetings');
        $language->method('translateLabel')->willReturnCallback(static fn (string $k): string => $k);

        $processor = new PhpSpreadsheetProcessor(
            $this->createMock(Config::class),
            $metadata,
            $language,
            $userDateTime,
            $this->createMock(EntityManager::class),
            $this->createMock(FileStorageManager::class),
            $fieldHelper,
            $preparatorFactory,
            $appConfig
        );

        $timedMeeting = $this->createMock(Entity::class);
        $timedMeeting->method('getEntityType')->willReturn('Meeting');
        $timedMeeting->method('hasId')->willReturn(true);
        $timedMeeting->method('getId')->willReturn('m1');
        $timedMeeting->method('get')->willReturnMap([
            ['name', 'Timed Call'],
            ['accountId', 'acc1'],
            ['accountName', 'Acme'],
            ['website', 'https://safe.example.test'],
            ['badUrl', 'file:///etc/passwd'],
            ['dateStartDate', null],
            ['dateStart', '2026-06-15 10:00:00'],
        ]);

        $allDayMeeting = $this->createMock(Entity::class);
        $allDayMeeting->method('getEntityType')->willReturn('Meeting');
        $allDayMeeting->method('hasId')->willReturn(true);
        $allDayMeeting->method('getId')->willReturn('m2');
        $allDayMeeting->method('get')->willReturnMap([
            ['name', 'All-Day Summit'],
            ['accountId', null],
            ['accountName', null],
            ['website', 'smb://evil.local/share'],
            ['badUrl', 'javascript:alert(1)'],
            ['dateStartDate', '2026-06-20'],
            ['dateStart', '2026-06-20 00:00:00'],
        ]);

        $fields = ['name', 'account', 'website', 'badUrl', 'dateStart'];

        // Case 1: recordLinks = true
        $collection1 = $this->createMock(Collection::class);
        $collection1->method('getIterator')->willReturn(new ArrayIterator([$timedMeeting, $allDayMeeting]));

        $paramsOn = (new Params('meetings.xlsx', $fields, $fields))
            ->withEntityType('Meeting')
            ->withParam('recordLinks', true);

        $streamOn = $processor->process($paramsOn, $collection1);
        $tmpOn = tempnam(sys_get_temp_dir(), 'espo-phpexcel-on-');
        $this->assertNotFalse($tmpOn);

        try {
            file_put_contents($tmpOn, $streamOn->getContents());
            $streamOn->close();

            $sheet = IOFactory::load($tmpOn)->getActiveSheet();

            // Standard link field MUST get hyperlink when recordLinks=true.
            $this->assertSame('https://crm.example.test/#Account/view/acc1', $sheet->getCell('B2')->getHyperlink()->getUrl());
            // Safe https URL allowed; file://, smb://, javascript: blocked.
            $this->assertSame('https://safe.example.test', $sheet->getCell('C2')->getHyperlink()->getUrl());
            $this->assertSame('', $sheet->getCell('D2')->getHyperlink()->getUrl());
            $this->assertSame('', $sheet->getCell('C3')->getHyperlink()->getUrl());
            $this->assertSame('', $sheet->getCell('D3')->getHyperlink()->getUrl());

            // 12-hour OOXML format code uses AM/PM (not literal A), and all-day cell uses date-only format.
            $this->assertSame('mm/dd/yyyy hh:mm AM/PM', $sheet->getStyle('E2')->getNumberFormat()->getFormatCode());
            $this->assertSame('mm/dd/yyyy', $sheet->getStyle('E3')->getNumberFormat()->getFormatCode());
            $this->assertSame('06/15/2026 07:00 PM', $sheet->getCell('E2')->getFormattedValue());
            $this->assertSame('06/20/2026', $sheet->getCell('E3')->getFormattedValue());
        } finally {
            @unlink($tmpOn);
        }

        // Case 2: recordLinks = false -> name and account MUST NOT have hyperlinks, only safe URL does.
        $collection2 = $this->createMock(Collection::class);
        $collection2->method('getIterator')->willReturn(new ArrayIterator([$timedMeeting]));

        $paramsOff = (new Params('meetings.xlsx', $fields, $fields))
            ->withEntityType('Meeting')
            ->withParam('recordLinks', false);

        $streamOff = $processor->process($paramsOff, $collection2);
        $tmpOff = tempnam(sys_get_temp_dir(), 'espo-phpexcel-off-');
        $this->assertNotFalse($tmpOff);

        try {
            file_put_contents($tmpOff, $streamOff->getContents());
            $streamOff->close();

            $sheetOff = IOFactory::load($tmpOff)->getActiveSheet();
            $this->assertSame('', $sheetOff->getCell('A2')->getHyperlink()->getUrl());
            $this->assertSame('', $sheetOff->getCell('B2')->getHyperlink()->getUrl());
            $this->assertSame('https://safe.example.test', $sheetOff->getCell('C2')->getHyperlink()->getUrl());
        } finally {
            @unlink($tmpOff);
        }

        // Case 3: DATETIME_OPTIONAL in Column A must preserve per-cell date/datetime formatting (not wiped to '@'),
        // and opaque schemes (javascript:123, javascript:alert(1)@evil.com, mailto:, data:, //evil.com) must be blocked
        // while bare host:port (example.com:8080/path) is accepted.
        $opaqueRow1 = $this->createMock(Entity::class);
        $opaqueRow1->method('getEntityType')->willReturn('Meeting');
        $opaqueRow1->method('hasId')->willReturn(true);
        $opaqueRow1->method('getId')->willReturn('m3');
        $opaqueRow1->method('get')->willReturnMap([
            ['dateStartDate', null],
            ['dateStart', '2026-06-15 10:00:00'],
            ['website', 'example.com:8080/path'],
            ['badUrl', 'javascript:123'],
        ]);

        $opaqueRow2 = $this->createMock(Entity::class);
        $opaqueRow2->method('getEntityType')->willReturn('Meeting');
        $opaqueRow2->method('hasId')->willReturn(true);
        $opaqueRow2->method('getId')->willReturn('m4');
        $opaqueRow2->method('get')->willReturnMap([
            ['dateStartDate', '2026-06-20'],
            ['dateStart', '2026-06-20 00:00:00'],
            ['website', 'javascript:alert(1)@evil.com'],
            ['badUrl', 'mailto:victim@example.com'],
        ]);

        $opaqueRow3 = $this->createMock(Entity::class);
        $opaqueRow3->method('getEntityType')->willReturn('Meeting');
        $opaqueRow3->method('hasId')->willReturn(true);
        $opaqueRow3->method('getId')->willReturn('m5');
        $opaqueRow3->method('get')->willReturnMap([
            ['dateStartDate', null],
            ['dateStart', null],
            ['website', 'data:text/html,foo'],
            ['badUrl', '//evil.com/phish'],
        ]);

        $colAFields = ['dateStart', 'website', 'badUrl'];
        $collection3 = $this->createMock(Collection::class);
        $collection3->method('getIterator')->willReturn(new ArrayIterator([$opaqueRow1, $opaqueRow2, $opaqueRow3]));

        $paramsColA = (new Params('colA.xlsx', $colAFields, $colAFields))
            ->withEntityType('Meeting')
            ->withParam('recordLinks', false);

        $streamColA = $processor->process($paramsColA, $collection3);
        $tmpColA = tempnam(sys_get_temp_dir(), 'espo-phpexcel-cola-');
        $this->assertNotFalse($tmpColA);

        try {
            file_put_contents($tmpColA, $streamColA->getContents());
            $streamColA->close();

            $sheetColA = IOFactory::load($tmpColA)->getActiveSheet();

            // Column A DATETIME_OPTIONAL cells must retain their per-cell OOXML format codes.
            $this->assertSame('mm/dd/yyyy hh:mm AM/PM', $sheetColA->getStyle('A2')->getNumberFormat()->getFormatCode());
            $this->assertSame('06/15/2026 07:00 PM', $sheetColA->getCell('A2')->getFormattedValue());
            $this->assertSame('mm/dd/yyyy', $sheetColA->getStyle('A3')->getNumberFormat()->getFormatCode());
            $this->assertSame('06/20/2026', $sheetColA->getCell('A3')->getFormattedValue());

            // Bare host:port allowed; opaque/protocol-relative schemes blocked.
            $this->assertSame('https://example.com:8080/path', $sheetColA->getCell('B2')->getHyperlink()->getUrl());
            $this->assertSame('', $sheetColA->getCell('C2')->getHyperlink()->getUrl());
            $this->assertSame('', $sheetColA->getCell('B3')->getHyperlink()->getUrl());
            $this->assertSame('', $sheetColA->getCell('C3')->getHyperlink()->getUrl());
            $this->assertSame('', $sheetColA->getCell('B4')->getHyperlink()->getUrl());
            $this->assertSame('', $sheetColA->getCell('C4')->getHyperlink()->getUrl());
        } finally {
            @unlink($tmpColA);
        }
    }

    public function testEspoUploadDirStreamsChunksAtomicallyWithoutTempLeaks(): void
    {
        $testDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'espo-upload-stream-' . bin2hex(random_bytes(4));
        mkdir($testDir, 0777, true);

        try {
            $perm = $this->createMock(Permission::class);
            $perm->method('setDefaultPermissions')->willReturn(true);

            $fileManager = $this->createMock(FileManager::class);
            $fileManager->method('isDir')->willReturn(true);
            $fileManager->method('getPermissionUtils')->willReturn($perm);

            $storage = new class ($fileManager, $testDir) extends EspoUploadDir {
                public function __construct(FileManager $fileManager, private string $baseDir)
                {
                    parent::__construct($fileManager);
                }

                protected function getFilePath(StorageAttachment $attachment): string
                {
                    return $this->baseDir . DIRECTORY_SEPARATOR . basename($attachment->getSourceId());
                }
            };

            $makeAttachment = function (string $id): StorageAttachment {
                $attachment = $this->createMock(StorageAttachment::class);
                $attachment->method('getSourceId')->willReturn($id);

                return $attachment;
            };

            // 1. 200KB payload exercises multiple 64KB chunk iterations.
            $payload = str_repeat('0123456789ABCDEF', 12800);
            $storage->putStream($makeAttachment('chunked-test-id'), Utils::streamFor($payload));

            $targetPath = $testDir . DIRECTORY_SEPARATOR . 'chunked-test-id';
            $this->assertFileExists($targetPath);
            $this->assertSame($payload, file_get_contents($targetPath));

            // 2. 0-byte empty stream.
            $storage->putStream($makeAttachment('empty-test-id'), Utils::streamFor(''));
            $emptyPath = $testDir . DIRECTORY_SEPARATOR . 'empty-test-id';
            $this->assertFileExists($emptyPath);
            $this->assertSame('', file_get_contents($emptyPath));

            // 3. Non-seekable stream (and returns '' once without flipping eof -> must break cleanly, no hang).
            $nonSeekable = $this->createMock(StreamInterface::class);
            $nonSeekable->method('isSeekable')->willReturn(false);
            $nonSeekable->expects($this->never())->method('rewind');
            $nonSeekable->method('eof')->willReturn(false);
            $nonSeekable->method('read')->willReturnOnConsecutiveCalls('non-seekable-data', '');

            $storage->putStream($makeAttachment('nonseek-test-id'), $nonSeekable);
            $this->assertSame('non-seekable-data', file_get_contents($testDir . DIRECTORY_SEPARATOR . 'nonseek-test-id'));

            // 4. Mid-stream read exception must leave ZERO temp files and no partial target file.
            $failingStream = $this->createMock(StreamInterface::class);
            $failingStream->method('isSeekable')->willReturn(false);
            $failingStream->method('eof')->willReturn(false);
            $failingStream->method('read')->willReturnCallback(static function (): string {
                static $calls = 0;
                $calls++;

                if ($calls === 1) {
                    return 'partial-chunk';
                }

                throw new RuntimeException('disk read interrupted');
            });

            $threwFail = false;
            try {
                $storage->putStream($makeAttachment('failed-test-id'), $failingStream);
            } catch (FileError) {
                $threwFail = true;
            }
            $this->assertTrue($threwFail);
            $this->assertFileDoesNotExist($testDir . DIRECTORY_SEPARATOR . 'failed-test-id');

            // Exact directory inventory check (works on Windows 3-char tempnam prefixes too!).
            $actualFiles = array_values(array_diff(scandir($testDir) ?: [], ['.', '..']));
            sort($actualFiles);
            $this->assertSame(['chunked-test-id', 'empty-test-id', 'nonseek-test-id'], $actualFiles);
        } finally {
            foreach (glob($testDir . DIRECTORY_SEPARATOR . '*') ?: [] as $f) {
                @unlink($f);
            }
            foreach (glob($testDir . DIRECTORY_SEPARATOR . '.*') ?: [] as $f) {
                if (!in_array(basename($f), ['.', '..'], true)) {
                    @unlink($f);
                }
            }
            @rmdir($testDir);
        }
    }
}
