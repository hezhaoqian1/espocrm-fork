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

namespace Espo\Tools\Pdf\Dompdf;

use DivisionByZeroError;
use Espo\Core\Acl;
use Espo\Core\Acl\GlobalRestriction;
use Espo\Core\Htmlizer\TemplateRenderer;
use Espo\Core\Htmlizer\TemplateRendererFactory;
use Espo\Core\Name\Field;
use Espo\Core\Utils\Config;
use Espo\Core\Utils\Log;
use Espo\ORM\Entity;
use Espo\Tools\Pdf\Data;
use Espo\Tools\Pdf\Params;
use Espo\Tools\Pdf\Template;
use Espo\Tools\Pdf\Util\InlineAttachmentUtil;
use Espo\Tools\Pdf\Util\RegExp;
use Picqer\Barcode\BarcodeGeneratorSVG;
use Picqer\Barcode\Exceptions\BarcodeException;
use Picqer\Barcode\Exceptions\UnknownTypeException;
use ValueError;

use chillerlan\QRCode\QRCode;
use chillerlan\QRCode\QRCodeException;
use chillerlan\QRCode\QROptions;
use chillerlan\QRCode\Common\EccLevel;
use chillerlan\QRCode\Output\QROutputInterface;

use RuntimeException;

/**
 * If ever implementing passing a user (for ACL), then need to also pass it to the ImageSourceProvider.
 */
class HtmlComposer
{
    public function __construct(
        private Config $config,
        private TemplateRendererFactory $templateRendererFactory,
        private ImageSourceProvider $imageSourceProvider,
        private Log $log,
        private ?Acl $acl = null,
    ) {}

    public function composeHead(Template $template, Entity $entity, ?Params $params = null): string
    {
        $topMargin = $template->getTopMargin();
        $rightMargin = $template->getRightMargin();
        $bottomMargin = $template->getBottomMargin();
        $leftMargin = $template->getLeftMargin();

        $fontSize = $this->config->get('pdfFontSize') ?? 12;

        $headerPosition = $template->getHeaderPosition();
        $footerPosition = $template->getFooterPosition();


        $titleHtml = '';

        if ($template->hasTitle()) {
            $applyAcl = $params !== null && $params->applyAcl();
            $title = $this->replacePlaceholders($template->getTitle(), $entity, $applyAcl);

            $titleHtml = "<title>" . htmlspecialchars($title) . "</title>";
        }

        $templateStyle = $template->getStyle() ?? '';
        $templateStyle = preg_replace('/<\/style/i', '<\/style', $templateStyle) ?? '';

        return <<<EOF
            <head>
                {$titleHtml}
                <meta http-equiv="Content-Type" content="text/html; charset=utf-8"/>
            </head>
            <style>
            @page {
                margin: {$topMargin}mm {$rightMargin}mm {$bottomMargin}mm {$leftMargin}mm;
            }

            body {
                font-size: {$fontSize}pt;
            }

            table.bordered, table.bordered td, table.bordered th {
                border: 1px solid;
            }

            > header {
                position: fixed;
                margin-top: -{$topMargin}mm;
                margin-left: -{$leftMargin}mm;
                margin-right: -{$rightMargin}mm;
                top: {$headerPosition}mm;
                left: {$leftMargin}mm;
                right: {$rightMargin}mm;
            }

            > footer {
                position: fixed;
                margin-bottom: -{$bottomMargin}mm;
                margin-left: -{$leftMargin}mm;
                margin-right: -{$rightMargin}mm;
                height: {$footerPosition}mm;
                bottom: 0;
                left: {$leftMargin}mm;
                right: {$rightMargin}mm;
            }

            > header .page-number:after,
            > footer .page-number:after {
                content: counter(page);
            }

            $templateStyle
            </style>
            EOF;
    }

    public function composeHeaderFooter(Template $template, Entity $entity, Params $params, Data $data): string
    {
        $html = "";

        $renderer = $this->templateRendererFactory
            ->create()
            ->setApplyAcl($params->applyAcl())
            ->setEntity($entity)
            ->setSkipInlineAttachmentHandling()
            ->setData($data->getAdditionalTemplateData());

        if ($template->hasHeader()) {
            $htmlHeader = $this->renderHeaderOrFooter($renderer, $params, $template->getHeader());

            $html .= "<header>$htmlHeader</header>";
        }

        if ($template->hasFooter()) {
            $htmlFooter = $this->renderHeaderOrFooter($renderer, $params, $template->getFooter());

            $html .= "<footer>$htmlFooter</footer>";
        }

        return $html;
    }

    private function renderHeaderOrFooter(TemplateRenderer $renderer, Params $params, string $templateContent): string
    {
        $attachmentIds = InlineAttachmentUtil::extractIds($templateContent);

        $output = $renderer->renderTemplate($templateContent);

        return $this->replaceHeadTags($output, $params, $attachmentIds);
    }

    public function composeMain(
        Template $template,
        Entity $entity,
        Params $params,
        Data $data
    ): string {

        $renderer = $this->templateRendererFactory
            ->create()
            ->setApplyAcl($params->applyAcl())
            ->setEntity($entity)
            ->setSkipInlineAttachmentHandling()
            ->setData($data->getAdditionalTemplateData());

        $attachmentIds = InlineAttachmentUtil::extractIds($template->getBody());

        $html = $renderer->renderTemplate($template->getBody());

        $html = $this->replaceTags($html, $params, $attachmentIds);

        return "<main>$html</main>";
    }

    /**
     * @param string[] $attachmentIds
     */
    private function replaceTags(string $html, Params $params, array $attachmentIds): string
    {
        /** @noinspection HtmlUnknownAttribute */
        $html = str_replace('<br pagebreak="true">', '<div style="page-break-after: always;"></div>', $html);
        $html = preg_replace('/src="@([A-Za-z0-9+\/]*={0,2})"/', 'src="data:image/jpeg;base64,$1"', $html) ?? '';

        $html = preg_replace_callback(RegExp::BARCODE, function ($matches) {
            $dataString = $matches[1];

            $data = json_decode(urldecode($dataString), true);

            if (!is_array($data)) {
                return '';
            }

            return $this->composeBarcode($data);
        }, $html) ?? '';

        return preg_replace_callback(RegExp::INLINE_ATTACHMENT, function ($matches) use ($params, $attachmentIds) {
            $id = $matches[1];

            if (!$id) {
                return '';
            }

            // Skip check for attachments referenced in the template.
            $applyAcl = $params->applyAcl() && !in_array($id, $attachmentIds, true);

            $src = $this->imageSourceProvider->get($id, $applyAcl);

            if (!$src) {
                return '';
            }

            return "src=\"$src\"";
        }, $html) ?? '';
    }

    /**
     * @param string[] $attachmentIds
     */
    private function replaceHeadTags(string $html, Params $params, array $attachmentIds): string
    {
        $html = str_replace('{pageNumber}', '<span class="page-number"></span>', $html);

        return $this->replaceTags($html, $params, $attachmentIds);
    }

    /**
     *
     * @param array<string, mixed> $data
     * @return string
     */
    private function composeBarcode(array $data): string
    {
        $value = $data['value'] ?? null;

        if (!is_string($value) && !is_int($value) && !is_float($value)) {
            return '';
        }

        $value = (string) $value;

        if ($value === '') {
            return '';
        }

        $codeType = is_string($data['type'] ?? null) ? $data['type'] : 'CODE128';

        /** @noinspection SpellCheckingInspection */
        $typeMap = [
            "CODE128" => 'C128',
            "CODE128A" => 'C128A',
            "CODE128B" => 'C128B',
            "CODE128C" => 'C128C',
            "EAN13" => 'EAN13',
            "EAN8" => 'EAN8',
            "EAN5" => 'EAN5',
            "EAN2" => 'EAN2',
            "UPC" => 'UPCA',
            "UPCE" => 'UPCE',
            "ITF14" => 'I25',
            "pharmacode" => 'PHARMA',
            "QRcode" => 'QRCODE,H',
        ];

        $type = $typeMap[$codeType] ?? null;

        /** @noinspection SpellCheckingInspection */
        if ($codeType === 'QRcode') {
            $width = $this->parsePositiveDimension($data['width'] ?? null, 40.0);
            $height = $this->parsePositiveDimension($data['height'] ?? null, 40.0);
            //$color = $data['color'] ?? '#000';

            $options = new QROptions();

            // @todo Revise and test after updating the lib.
            /** @phpstan-ignore-next-line property.protected */
            $options->outputType = QROutputInterface::MARKUP_SVG;
            /** @phpstan-ignore-next-line property.protected */
            $options->eccLevel = EccLevel::H;

            try {
                $code = (new QRCode($options))->render($value);
            } catch (QRCodeException $e) {
                $this->log->warning("QR code print error: " . $e->getMessage());

                return '';
            }

            $css = "width: {$width}mm; height: {$height}mm;";

            /** @noinspection HtmlRequiredAltAttribute */
            return "<img src=\"$code\" style=\"$css\">";
        }

        if (!$type || $type === 'QRCODE,H') {
            $this->log->warning("Not supported barcode type $codeType.");

            return '';
        }

        if ($type === 'PHARMA') {
            if (preg_match('/\A[1-9]\d*\z/', $value) !== 1 || (int) $value < 3 || (int) $value > 131070) {
                $this->log->warning("Invalid barcode value for type $codeType.");

                return '';
            }
        } elseif (
            in_array($codeType, ['EAN13', 'EAN8', 'EAN5', 'EAN2', 'UPC', 'UPCE', 'ITF14'], true) &&
            preg_match('/\A\d+\z/', $value) !== 1
        ) {
            $this->log->warning("Invalid numeric barcode value for type $codeType.");

            return '';
        }

        $width = $this->parsePositiveDimension($data['width'] ?? null, 60.0);
        $height = $this->parsePositiveDimension($data['height'] ?? null, 30.0);
        $color = $this->sanitizeCssColor($data['color'] ?? null, '#000');

        try {
            $code = (new BarcodeGeneratorSVG())->getBarcode($value, $type, 2, max(1, (int) round($height)), $color);
        } catch (UnknownTypeException $e) {
            throw new RuntimeException("Barcode print error.", previous: $e);
        } catch (BarcodeException | DivisionByZeroError | ValueError $e) {
            $this->log->warning("Barcode print error: " . $e->getMessage());

            return '';
        }

        $encoded = base64_encode($code);

        $css = "width: {$width}mm; height: {$height}mm;";

        /** @noinspection HtmlRequiredAltAttribute */
        return "<img src=\"data:image/svg+xml;base64,$encoded\" style=\"$css\">";
    }

    private function parsePositiveDimension(mixed $raw, float $default): float
    {
        if (!is_numeric($raw)) {
            return $default;
        }

        $value = (float) $raw;

        if (!is_finite($value) || $value <= 0 || $value > 1000.0) {
            return $default;
        }

        return $value;
    }

    private function sanitizeCssColor(mixed $raw, string $default): string
    {
        if (!is_string($raw)) {
            return $default;
        }

        $trimmed = trim($raw);

        if (preg_match('/\A#(?:[0-9a-fA-F]{3}|[0-9a-fA-F]{6})\z/', $trimmed) === 1) {
            return $trimmed;
        }

        $lower = strtolower($trimmed);

        if (in_array($lower, ['black', 'white', 'red', 'green', 'blue', 'yellow'], true)) {
            return $lower;
        }

        return $default;
    }

    private function replacePlaceholders(string $string, Entity $entity, bool $applyAcl = false): string
    {
        $newString = $string;
        $entityType = $entity->getEntityType();

        $attributeList = [Field::NAME];

        foreach ($attributeList as $attribute) {
            $placeholder = '{$' . $attribute . '}';

            if (!str_contains($newString, $placeholder)) {
                continue;
            }

            if (!$this->canReadPlaceholderAttribute($entityType, $attribute, $applyAcl)) {
                $newString = str_replace($placeholder, '', $newString);

                continue;
            }

            $rawValue = $entity->get($attribute);
            $value = is_scalar($rawValue) ? (string) $rawValue : '';

            $newString = str_replace($placeholder, $value, $newString);
        }

        return $newString;
    }

    private function canReadPlaceholderAttribute(string $entityType, string $attribute, bool $applyAcl): bool
    {
        if ($this->acl === null) {
            return true;
        }

        $restrictedAttributeList = $this->acl->getScopeRestrictedAttributeList(
            $entityType,
            [
                GlobalRestriction::TYPE_FORBIDDEN,
                GlobalRestriction::TYPE_INTERNAL,
                GlobalRestriction::TYPE_ONLY_ADMIN,
            ]
        );

        if (in_array($attribute, $restrictedAttributeList, true)) {
            return false;
        }

        if (!$applyAcl) {
            return true;
        }

        return
            $this->acl->checkField($entityType, $attribute) &&
            !in_array($attribute, $this->acl->getScopeForbiddenAttributeList($entityType), true);
    }
}
