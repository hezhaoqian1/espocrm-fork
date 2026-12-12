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

namespace Espo\Hooks\Common;

use Espo\Core\Formula\Exceptions\ValidationFunctionException;
use Espo\Core\HookManager;
use Espo\Core\ORM\Type\FieldType;
use Espo\ORM\Entity;
use Espo\ORM\Exceptions\PersistenceException;
use Espo\ORM\Exceptions\ValidationException;
use Espo\ORM\Repository\Option\SaveOptions;
use Espo\Core\Hook\Hook\BeforeSave;
use Espo\Core\Formula\Manager as FormulaManager;
use Espo\Core\Utils\Metadata;

use Exception;
use stdClass;

/**
 * @implements BeforeSave<Entity>
 */
class Formula implements BeforeSave
{
    public static int $order = 11;

    /** @var string[] */
    private const array CURRENCY_REFRESH_HOOK_SHORT_NAMES = [
        'CurrencyDefault',
        'CurrencyConverted',
        'AmountWeightedConverted',
    ];

    public function __construct(
        private Metadata $metadata,
        private FormulaManager $formulaManager,
        private ?HookManager $hookManager = null,
    ) {}

    public function beforeSave(Entity $entity, SaveOptions $options): void
    {
        if ($options->get('skipFormula')) {
            return;
        }

        $scriptList = $this->metadata->get(['formula', $entity->getEntityType(), 'beforeSaveScriptList'], []);

        $variables = (object) [];

        foreach ($scriptList as $script) {
            $this->runScript($script, $entity, $variables, $options);
        }

        $customScript = $this->metadata->get(['formula', $entity->getEntityType(), 'beforeSaveCustomScript']);

        if (!$customScript) {
            return;
        }

        $this->runScript($customScript, $entity, $variables, $options);
    }

    private function runScript(string $script, Entity $entity, stdClass $variables, SaveOptions $options): void
    {
        $trackedAttributes = $this->getTrackedCurrencyAttributeList($entity);
        $beforeValues = $this->snapshotAttributes($entity, $trackedAttributes);

        try {
            $this->formulaManager->run($script, $entity, $variables);
        } catch (Exception $e) {
            if ($e instanceof ValidationFunctionException) {
                throw new ValidationException("Before-save validation error.", previous: $e);
            }

            $entityType = $entity->getEntityType();

            throw new PersistenceException("Before-save formula script failed for '$entityType'.", previous: $e);
        }

        if (
            $this->hookManager !== null &&
            $trackedAttributes !== [] &&
            $this->hasTrackedAttributesChanged($entity, $trackedAttributes, $beforeValues)
        ) {
            $this->hookManager->processSelected(
                scope: $entity->getEntityType(),
                hookName: 'beforeSave',
                shortNameList: self::CURRENCY_REFRESH_HOOK_SHORT_NAMES,
                injection: $entity,
                options: $options->toAssoc(),
            );
        }
    }

    /**
     * @return string[]
     */
    private function getTrackedCurrencyAttributeList(Entity $entity): array
    {
        if ($this->hookManager === null) {
            return [];
        }

        $fieldDefs = $this->metadata->get(['entityDefs', $entity->getEntityType(), 'fields'], []);

        if (!is_array($fieldDefs)) {
            return [];
        }

        $attributes = [];

        foreach ($fieldDefs as $field => $defs) {
            if (!is_array($defs) || ($defs['type'] ?? null) !== FieldType::CURRENCY) {
                continue;
            }

            $attributes[] = $field;
            $attributes[] = $field . 'Currency';
        }

        if ($attributes !== [] && $entity->hasAttribute('probability')) {
            $attributes[] = 'probability';
        }

        return $attributes;
    }

    /**
     * @param string[] $attributes
     * @return array<string, array{bool, mixed}>
     */
    private function snapshotAttributes(Entity $entity, array $attributes): array
    {
        $snapshot = [];

        foreach ($attributes as $attribute) {
            $snapshot[$attribute] = [
                $entity->has($attribute),
                $entity->has($attribute) ? $entity->get($attribute) : null,
            ];
        }

        return $snapshot;
    }

    /**
     * @param string[] $attributes
     * @param array<string, array{bool, mixed}> $beforeValues
     */
    private function hasTrackedAttributesChanged(Entity $entity, array $attributes, array $beforeValues): bool
    {
        foreach ($attributes as $attribute) {
            $hasNow = $entity->has($attribute);
            $valNow = $hasNow ? $entity->get($attribute) : null;
            [$hasBefore, $valBefore] = $beforeValues[$attribute];

            if ($hasNow !== $hasBefore || $valNow !== $valBefore) {
                return true;
            }
        }

        return false;
    }
}
