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

use Espo\Core\Acl;
use Espo\Core\Htmlizer\TemplateRenderer;
use Espo\Core\Htmlizer\TemplateRendererFactory;
use Espo\Core\Utils\Config;
use Espo\Core\Utils\Log;
use Espo\ORM\Entity;
use Espo\Tools\Pdf\Contents;
use Espo\Tools\Pdf\Data;
use Espo\Tools\Pdf\Dompdf\HtmlComposer;
use Espo\Tools\Pdf\Dompdf\ImageSourceProvider;
use Espo\Tools\Pdf\Params;
use Espo\Tools\Pdf\Template;
use Espo\Tools\Pdf\ZipContents;
use Espo\Tools\Pdf\Zipper;
use GuzzleHttp\Psr7\Utils;
use LogicException;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\StreamInterface;
use RuntimeException;
use ZipArchive;

class ZipperAndComposerTest extends TestCase
{
    public function testZipperAndZipContentsCleanUpTempFiles(): void
    {
        $tempDir = sys_get_temp_dir();
        $beforeItems = glob($tempDir . DIRECTORY_SEPARATOR . 'espo-pdf-zip-item*') ?: [];

        $makeContents = static function (string $body): Contents {
            return new class ($body) implements Contents {
                public function __construct(private string $body) {}

                public function getStream(): StreamInterface
                {
                    return Utils::streamFor($this->body);
                }

                public function getString(): string
                {
                    return $this->body;
                }

                public function getLength(): int
                {
                    return strlen($this->body);
                }
            };
        };

        $zipper = new Zipper();
        $zipper->add($makeContents('%PDF-1.4 first'), 'doc-1');
        $zipper->add($makeContents('%PDF-1.4 second'), 'doc-2');
        $zipper->archive();

        $afterItems = glob($tempDir . DIRECTORY_SEPARATOR . 'espo-pdf-zip-item*') ?: [];
        $leakedItems = array_diff($afterItems, $beforeItems);

        $this->assertSame([], array_values($leakedItems), 'Zipper must unlink all item temp files after archiving.');

        $zipPath = $zipper->getFilePath();
        $this->assertFileExists($zipPath);

        $zipContents = new ZipContents($zipPath);
        $this->assertGreaterThan(0, $zipContents->getLength());

        // Cloning must not unlink the zip file when the clone is destroyed.
        $cloned = clone $zipContents;
        unset($cloned);
        $this->assertFileExists($zipPath, 'Destroying a cloned ZipContents must not delete the zip file.');

        // Serialization and deserialization POP gadgets must be rejected.
        $threwSerialize = false;
        try {
            serialize($zipContents);
        } catch (LogicException) {
            $threwSerialize = true;
        }
        $this->assertTrue($threwSerialize, 'ZipContents must reject serialization.');

        $threwZipperSerialize = false;
        try {
            serialize($zipper);
        } catch (LogicException) {
            $threwZipperSerialize = true;
        }
        $this->assertTrue($threwZipperSerialize, 'Zipper must reject serialization.');

        $threwUnserialize = false;
        try {
            $propName = "\0" . ZipContents::class . "\0filePath";
            $payload = sprintf(
                'O:%d:"%s":1:{s:%d:"%s";s:%d:"%s";}',
                strlen(ZipContents::class),
                ZipContents::class,
                strlen($propName),
                $propName,
                strlen($zipPath),
                $zipPath
            );
            unserialize($payload);
        } catch (LogicException) {
            $threwUnserialize = true;
        }
        $this->assertTrue($threwUnserialize, 'ZipContents must reject unserialize POP gadgets.');
        $this->assertFileExists($zipPath, 'Rejected unserialize must not trigger __destruct unlink.');

        $archive = new ZipArchive();
        $this->assertTrue($archive->open($zipPath) === true);
        $this->assertSame(2, $archive->numFiles);
        $this->assertSame('%PDF-1.4 first', $archive->getFromName('doc-1.pdf'));
        $this->assertSame('%PDF-1.4 second', $archive->getFromName('doc-2.pdf'));
        $archive->close();

        unset($zipContents);

        $this->assertFileDoesNotExist($zipPath, 'ZipContents must unlink temp zip file on destruction.');
    }

    public function testZipperAddCleansTempFileWhenContentsThrows(): void
    {
        $tempDir = sys_get_temp_dir();
        $beforeItems = glob($tempDir . DIRECTORY_SEPARATOR . 'espo-pdf-zip-item*') ?: [];

        $throwingContents = new class () implements Contents {
            public function getStream(): StreamInterface
            {
                throw new RuntimeException("boom");
            }

            public function getString(): string
            {
                throw new RuntimeException("boom");
            }

            public function getLength(): int
            {
                return 0;
            }
        };

        $zipper = new Zipper();

        $threw = false;
        try {
            $zipper->add($throwingContents, 'broken');
        } catch (RuntimeException) {
            $threw = true;
        }

        $this->assertTrue($threw);

        $afterItems = glob($tempDir . DIRECTORY_SEPARATOR . 'espo-pdf-zip-item*') ?: [];
        $leakedItems = array_diff($afterItems, $beforeItems);

        $this->assertSame([], array_values($leakedItems), 'Zipper::add() must unlink temp file when getString() throws.');
    }

    public function testHtmlComposerFixesHeaderMarginsEnforcesTitleAclAndSanitizesBarcodes(): void
    {
        $config = $this->createMock(Config::class);
        $config->method('get')->willReturn(12);

        $renderer = $this->createMock(TemplateRenderer::class);
        $renderer->method('setApplyAcl')->willReturnSelf();
        $renderer->method('setEntity')->willReturnSelf();
        $renderer->method('setSkipInlineAttachmentHandling')->willReturnSelf();
        $renderer->method('setData')->willReturnSelf();
        $renderer->method('renderTemplate')->willReturnCallback(static fn (string $tpl): string => $tpl);

        $rendererFactory = $this->createMock(TemplateRendererFactory::class);
        $rendererFactory->method('create')->willReturn($renderer);

        $imageSourceProvider = $this->createMock(ImageSourceProvider::class);
        $log = $this->createMock(Log::class);

        $acl = $this->createMock(Acl::class);
        $acl->method('checkField')
            ->with('Account', 'name')
            ->willReturn(false);

        $composer = new HtmlComposer($config, $rendererFactory, $imageSourceProvider, $log, $acl);

        $template = $this->createMock(Template::class);
        $template->method('getTopMargin')->willReturn(10.0);
        $template->method('getRightMargin')->willReturn(28.0);
        $template->method('getBottomMargin')->willReturn(15.0);
        $template->method('getLeftMargin')->willReturn(12.0);
        $template->method('getHeaderPosition')->willReturn(5.0);
        $template->method('getFooterPosition')->willReturn(5.0);
        $template->method('hasTitle')->willReturn(true);
        $template->method('getTitle')->willReturn('Invoice - {$name}');
        $template->method('getStyle')->willReturn('');

        $entity = $this->createMock(Entity::class);
        $entity->method('getEntityType')->willReturn('Account');
        $entity->method('get')->with('name')->willReturn('TOP-SECRET-ACME');

        $headWithAcl = $composer->composeHead($template, $entity, Params::create()->withAcl());

        $this->assertStringContainsString('margin-left: -12mm;', $headWithAcl);
        $this->assertStringContainsString('margin-right: -28mm;', $headWithAcl);
        $this->assertStringNotContainsString('margin-left: -28mm;', $headWithAcl);
        $this->assertStringNotContainsString('TOP-SECRET-ACME', $headWithAcl);

        $headNoAcl = $composer->composeHead($template, $entity, Params::create());
        $this->assertStringContainsString('TOP-SECRET-ACME', $headNoAcl);

        $maliciousPayload = rawurlencode((string) json_encode([
            'value' => '123456',
            'type' => 'CODE128',
            'width' => '50mm; background:url(http://evil)" onerror="alert(1)',
            'height' => '-10',
            'color' => 'red" onclick="evil()',
        ]));

        $invalidEan13Payload = rawurlencode((string) json_encode([
            'value' => 'NOT-A-VALID-EAN13',
            'type' => 'EAN13',
        ]));

        $invalidEan13LenPayload = rawurlencode((string) json_encode([
            'value' => '123456789012345',
            'type' => 'EAN13',
        ]));

        $template->method('getBody')->willReturn(
            '<barcodeimage data="not-valid-json"/>' .
            '<barcodeimage data="' . $invalidEan13Payload . '"/>' .
            '<barcodeimage data="' . $invalidEan13LenPayload . '"/>' .
            '<barcodeimage data="' . $maliciousPayload . '"/>'
        );

        $mainHtml = $composer->composeMain($template, $entity, Params::create()->withAcl(), Data::create());

        $this->assertStringContainsString('style="width: 60mm; height: 30mm;"', $mainHtml);
        $this->assertStringNotContainsString('onerror', $mainHtml);
        $this->assertStringNotContainsString('http://evil', $mainHtml);
        $this->assertStringNotContainsString('onclick', $mainHtml);
    }
}
