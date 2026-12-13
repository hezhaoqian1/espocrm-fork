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

namespace Espo\Classes\FieldValidators;

use Espo\Core\Utils\Metadata;
use Espo\ORM\Defs;
use Espo\ORM\Entity;

class UrlMultipleType extends ArrayType
{
    private const MAX_ITEM_LENGTH = 255;

    public function __construct(Metadata $metadata, private Defs $defs)
    {
        parent::__construct($metadata, $defs);
    }

    public function checkNoEmptyString(Entity $entity, string $field, ?bool $validationValue): bool
    {
        return parent::checkNoEmptyString($entity, $field, true);
    }

    public function checkMaxItemLength(Entity $entity, string $field, ?int $validationValue): bool
    {
        return parent::checkMaxItemLength($entity, $field, $validationValue ?? self::MAX_ITEM_LENGTH);
    }

    public function checkPattern(Entity $entity, string $field, ?string $validationValue): bool
    {
        $value = $entity->get($field);

        if ($value === null) {
            return true;
        }

        if (!is_array($value)) {
            return false;
        }

        $protocolRequired = (bool) (
            $this->defs
                ->getEntity($entity->getEntityType())
                ->tryGetField($field)
                ?->getParam('protocolRequired')
        );

        $preparedPattern = null;

        foreach ($value as $item) {
            if (!is_string($item)) {
                return false;
            }

            if ($item === '') {
                continue;
            }

            if (!$this->isValidUrl($item, $protocolRequired, $preparedPattern)) {
                return false;
            }
        }

        return true;
    }

    private function isValidUrl(string $value, bool $protocolRequired, ?string &$preparedPattern): bool
    {
        if (!$this->hasAllowedSchemeAndNoControlChars($value, $protocolRequired)) {
            return false;
        }

        if ($protocolRequired) {
            return filter_var($value, FILTER_VALIDATE_URL) !== false;
        }

        if (filter_var($value, FILTER_VALIDATE_URL) !== false) {
            return true;
        }

        if ($preparedPattern === null) {
            /** @var string $pattern */
            $pattern = $this->metadata->get(['app', 'regExpPatterns', 'uriOptionalProtocol', 'pattern']);

            $preparedPattern = '/^' . $pattern . '$/D';
        }

        return (bool) preg_match($preparedPattern, $value);
    }

    private function hasAllowedSchemeAndNoControlChars(string $value, bool $protocolRequired): bool
    {
        if ($value === '' || $value !== trim($value)) {
            return false;
        }

        if (preg_match('/[\x00-\x1F\x7F]/', $value) === 1) {
            return false;
        }

        if (str_starts_with($value, '//')) {
            return false;
        }

        if (preg_match('/^([a-zA-Z][a-zA-Z0-9+\-.]*):\/\//', $value, $matches) === 1) {
            $scheme = strtolower($matches[1]);

            if ($scheme !== 'http' && $scheme !== 'https') {
                return false;
            }

            $host = parse_url($value, PHP_URL_HOST);

            return is_string($host) && $host !== '';
        }

        if ($protocolRequired) {
            return false;
        }

        if (preg_match('/^[a-zA-Z][a-zA-Z0-9+\-.]*:/', $value) === 1) {
            return preg_match('/^[a-zA-Z0-9-]+(?:\.[a-zA-Z0-9-]+)+:\d+(?:[\/?#].*)?$/', $value) === 1;
        }

        return true;
    }
}
