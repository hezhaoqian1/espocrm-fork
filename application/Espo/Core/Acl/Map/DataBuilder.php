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

namespace Espo\Core\Acl\Map;

use Espo\Core\Acl\Table;
use Espo\Core\ORM\Type\FieldType;
use Espo\Core\Utils\FieldUtil;
use Espo\Core\Utils\Json;
use Espo\Entities\Email;
use stdClass;

class DataBuilder
{
    /** @var array<string, array<string, string[]>> */
    public const array SCOPE_DEPENDENT_FIELD_MAP = [
        Email::ENTITY_TYPE => [
            'name' => ['subject'],
            'subject' => ['name'],
            'body' => ['bodyPlain'],
            'from' => ['fromString', 'fromName', 'fromAddress', 'fromEmailAddress', 'addressNameMap', 'sentBy', 'personStringData'],
            'to' => ['toEmailAddresses', 'addressNameMap', 'personStringData'],
            'cc' => ['ccEmailAddresses', 'addressNameMap'],
            'bcc' => ['bccEmailAddresses', 'addressNameMap'],
            'replyTo' => ['replyToString', 'replyToName', 'replyToAddress', 'replyToEmailAddresses', 'addressNameMap'],
        ],
        'Opportunity' => [
            'amount' => ['amountConverted', 'amountWeightedConverted'],
            'probability' => ['amountWeightedConverted'],
        ],
    ];
    /** @var string[] */
    private $actionList = [
        Table::ACTION_READ,
        Table::ACTION_STREAM,
        Table::ACTION_EDIT,
        Table::ACTION_DELETE,
        Table::ACTION_CREATE,
    ];
    /** @var string[] */
    private $fieldActionList = [
        Table::ACTION_READ,
        Table::ACTION_EDIT,
    ];
    /** @var string[] */
    private $fieldLevelList = [
        Table::LEVEL_YES,
        Table::LEVEL_NO,
    ];

    public function __construct(private MetadataProvider $metadataProvider, private FieldUtil $fieldUtil)
    {}

    /**
     * @return stdClass & object{
     *     table: stdClass,
     *     fieldTable: stdClass,
     *     hash: string,
     * }
     */
    public function build(Table $table): stdClass
    {
        $data = (object) [];

        $data->table = (object) [];
        $data->fieldTable = (object) [];

        foreach ($this->metadataProvider->getScopeList() as $scope) {
            $data->table->$scope = $this->getScopeRawData($table, $scope);

            $fieldData = $this->getScopeFieldData($table, $scope);

            if ($fieldData !== null) {
                $data->fieldTable->$scope = $fieldData;
            }
        }

        foreach ($this->metadataProvider->getPermissionList() as $permission) {
            $data->{$permission . 'Permission'} = $table->getPermissionLevel($permission);
        }

        $data->hash = hash('xxh128', Json::encode($data));

        $data->fieldTableQuickAccess = $this->buildFieldTableQuickAccess($data->fieldTable);

        /** @var stdClass & object{table: stdClass, fieldTable: stdClass, hash: string} $data */
        return $data;
    }

    /**
     * @return bool|stdClass
     */
    private function getScopeRawData(Table $table, string $scope)
    {
        $data = $table->getScopeData($scope);

        if ($data->isBoolean()) {
            return $data->isTrue();
        }

        $rawData = (object) [];

        foreach ($this->actionList as $action) {
            $rawData->$action = $data->get($action);
        }

        return $rawData;
    }

    private function getScopeFieldData(Table $table, string $scope): ?stdClass
    {
        if (!$this->metadataProvider->isScopeEntity($scope)) {
            return null;
        }

        $fieldList = $this->metadataProvider->getScopeFieldList($scope);

        $rawData = (object) [];

        foreach ($fieldList as $field) {
            $data = $table->getFieldData($scope, $field);

            if (
                $data->getRead() === Table::LEVEL_YES &&
                $data->getEdit() === Table::LEVEL_YES
            ) {
                continue;
            }

            $rawData->$field = (object) [
                Table::ACTION_READ => $data->getRead(),
                Table::ACTION_EDIT => $data->getEdit(),
            ];
        }

        if (isset(self::SCOPE_DEPENDENT_FIELD_MAP[$scope])) {
            foreach (self::SCOPE_DEPENDENT_FIELD_MAP[$scope] as $parentField => $dependentFieldList) {
                if (!isset($rawData->$parentField)) {
                    continue;
                }

                foreach ($this->fieldActionList as $action) {
                    if (($rawData->$parentField->$action ?? null) !== Table::LEVEL_NO) {
                        continue;
                    }

                    foreach ($dependentFieldList as $dependentField) {
                        if (!isset($rawData->$dependentField)) {
                            $depData = $table->getFieldData($scope, $dependentField);
                            $rawData->$dependentField = (object) [
                                Table::ACTION_READ => $depData->getRead(),
                                Table::ACTION_EDIT => $depData->getEdit(),
                            ];
                        }

                        $rawData->$dependentField->$action = Table::LEVEL_NO;
                    }
                }
            }
        }

        // Dynamically propagate currency -> <field>Converted & <field>Currency LEVEL_NO for all entities
        // (e.g. Lead.opportunityAmount -> opportunityAmountConverted, opportunityAmountCurrency).
        $fieldSet = array_flip($fieldList);

        foreach ($fieldList as $field) {
            if (!isset($rawData->$field)) {
                continue;
            }

            if ($this->fieldUtil->getFieldType($scope, $field) !== FieldType::CURRENCY) {
                continue;
            }

            $dependentCurrencyFields = [];
            $convertedField = $field . 'Converted';

            if (
                isset($fieldSet[$convertedField]) &&
                $this->fieldUtil->getFieldType($scope, $convertedField) === FieldType::CURRENCY_CONVERTED
            ) {
                $dependentCurrencyFields[] = $convertedField;
            }

            $currencySubField = $field . 'Currency';

            if (
                isset($fieldSet[$currencySubField]) &&
                $this->fieldUtil->getFieldType($scope, $currencySubField) === FieldType::ENUM
            ) {
                $dependentCurrencyFields[] = $currencySubField;
            }

            if ($dependentCurrencyFields === []) {
                continue;
            }

            foreach ($this->fieldActionList as $action) {
                if (($rawData->$field->$action ?? null) !== Table::LEVEL_NO) {
                    continue;
                }

                foreach ($dependentCurrencyFields as $depCurrencyField) {
                    if (!isset($rawData->$depCurrencyField)) {
                        $depData = $table->getFieldData($scope, $depCurrencyField);
                        $rawData->$depCurrencyField = (object) [
                            Table::ACTION_READ => $depData->getRead(),
                            Table::ACTION_EDIT => $depData->getEdit(),
                        ];
                    }

                    $rawData->$depCurrencyField->$action = Table::LEVEL_NO;
                }
            }
        }

        return $rawData;
    }

    protected function buildFieldTableQuickAccess(stdClass $fieldTable): stdClass
    {
        $quickAccess = (object) [];

        foreach (get_object_vars($fieldTable) as $scope => $scopeData) {
            $quickAccess->$scope = $this->buildFieldTableQuickAccessScope($scope, $scopeData);
        }

        return $quickAccess;
    }

    private function buildFieldTableQuickAccessScope(string $scope, stdClass $data): stdClass
    {
        $quickAccess = (object) [
            'attributes' => (object) [],
            'fields' => (object) [],
        ];

        foreach ($this->fieldActionList as $action) {
            $quickAccess->attributes->$action = (object) [];
            $quickAccess->fields->$action = (object) [];

            foreach ($this->fieldLevelList as $level) {
                $quickAccess->attributes->$action->$level = [];
                $quickAccess->fields->$action->$level = [];
            }
        }

        foreach (get_object_vars($data) as $field => $fieldData) {
            $attributeList = $this->fieldUtil->getAttributeList($scope, $field);

            foreach ($this->fieldActionList as $action) {
                if (!isset($fieldData->$action)) {
                    continue;
                }

                foreach ($this->fieldLevelList as $level) {
                    if ($fieldData->$action === $level) {
                        $quickAccess->fields->$action->{$level}[] = $field;

                        foreach ($attributeList as $attribute) {
                            $quickAccess->attributes->$action->{$level}[] = $attribute;
                        }
                    }
                }
            }
        }

        return $quickAccess;
    }
}
