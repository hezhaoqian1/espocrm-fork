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

namespace Espo\Core\Action\Actions;

use Espo\Core\Acl;
use Espo\Core\Acl\Table;
use Espo\Core\Action\Action;
use Espo\Core\Action\Data;
use Espo\Core\Action\Params;
use Espo\Core\Currency\ConfigDataProvider as CurrencyConfigDataProvider;
use Espo\Core\ORM\Entity as CoreEntity;
use Espo\Core\Currency\Rates as CurrencyRates;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Exceptions\NotFound;
use Espo\Core\ORM\EntityManager;
use Espo\Core\ORM\Repository\Option\SaveOption;
use Espo\Core\Utils\Metadata;
use Espo\Entities\User;
use Espo\ORM\Repository\RDBRepository;
use Espo\Tools\Currency\Conversion\EntityConverterFactory;
use RuntimeException;
use stdClass;

/**
 * @noinspection PhpUnused
 */
class ConvertCurrency implements Action
{
    private const float MIN_RATE = 1e-12;
    private const float MAX_RATE = 1e12;

    public function __construct(
        private EntityConverterFactory $converterFactory,
        private Acl $acl,
        private EntityManager $entityManager,
        private Metadata $metadata,
        private CurrencyConfigDataProvider $configDataProvider,
        private User $user
    ) {}

    public function process(Params $params, Data $data): void
    {
        $entityType = $params->getEntityType();
        $id = $params->getId();

        if (
            $entityType === '' ||
            trim($entityType) !== $entityType ||
            $id === '' ||
            trim($id) !== $id
        ) {
            throw new BadRequest();
        }

        if (
            !$this->acl->tryCheck($entityType, Table::ACTION_READ) ||
            !$this->acl->tryCheck($entityType, Table::ACTION_EDIT)
        ) {
            throw new Forbidden();
        }

        if (
            !$this->entityManager->hasRepository($entityType) ||
            !$this->entityManager->getRepository($entityType) instanceof RDBRepository ||
            $this->metadata->get(['entityDefs', $entityType, 'skipRebuild'])
        ) {
            throw new Forbidden("Entity type '{$entityType}' is not supported.");
        }

        $this->checkFieldAccess($entityType);

        $baseCurrency = $this->configDataProvider->getBaseCurrency();
        $targetCurrency = $data->get('targetCurrency');

        if (
            !is_string($targetCurrency) ||
            $targetCurrency === '' ||
            trim($targetCurrency) !== $targetCurrency
        ) {
            throw new BadRequest("No target currency.");
        }

        if (strlen($targetCurrency) !== 3 || !$this->configDataProvider->hasCurrency($targetCurrency)) {
            throw new BadRequest("Unknown target currency '{$targetCurrency}'.");
        }

        $rates = $this->getRatesFromData($data) ??
            $this->configDataProvider->getCurrencyRates();

        if ($targetCurrency !== $baseCurrency && !$rates->hasRate($targetCurrency)) {
            throw new BadRequest("Target currency rate is not specified.");
        }

        $entity = $this->entityManager->getEntityById($entityType, $id);

        if (!$entity) {
            throw new NotFound();
        }

        if (
            !$this->acl->tryCheck($entity, Table::ACTION_READ) ||
            !$this->acl->tryCheck($entity, Table::ACTION_EDIT)
        ) {
            throw new Forbidden("No read or edit access.");
        }

        if (!$entity instanceof CoreEntity) {
            throw new RuntimeException("Only Core-Entity allowed.");
        }

        $converter = $this->converterFactory->create($entityType);

        $converter->convert($entity, $targetCurrency, $rates);

        $this->entityManager->saveEntity($entity, [SaveOption::MODIFIED_BY_ID => $this->user->getId()]);
    }

    /**
     * @throws BadRequest
     */
    private function getRatesFromData(Data $data): ?CurrencyRates
    {
        $ratesRaw = $data->get('rates');

        if ($ratesRaw === null) {
            return null;
        }

        if (!$ratesRaw instanceof stdClass) {
            throw new BadRequest("Invalid 'rates'.");
        }

        $baseCurrency = $this->configDataProvider->getBaseCurrency();

        $ratesArray = $this->configDataProvider->getCurrencyRates()->toAssoc();

        /** @var array<int|string, mixed> $ratesVars */
        $ratesVars = get_object_vars($ratesRaw);

        foreach ($ratesVars as $code => $rate) {
            if (
                !is_string($code) ||
                $code === '' ||
                trim($code) !== $code ||
                strlen($code) !== 3 ||
                !$this->configDataProvider->hasCurrency($code)
            ) {
                throw new BadRequest("Unknown currency code '{$code}'.");
            }

            if (!is_int($rate) && !is_float($rate)) {
                throw new BadRequest("Invalid currency rate for '{$code}'.");
            }

            $floatRate = (float) $rate;

            if (
                !is_finite($floatRate) ||
                $floatRate < self::MIN_RATE ||
                $floatRate > self::MAX_RATE
            ) {
                throw new BadRequest("Invalid currency rate for '{$code}'.");
            }

            $ratesArray[$code] = $floatRate;
        }

        $ratesArray[$baseCurrency] = 1.0;

        return CurrencyRates::fromAssoc($ratesArray, $baseCurrency);
    }

    /**
     * @throws Forbidden
     */
    private function checkFieldAccess(string $entityType): void
    {
        /** @var string[] $requiredFieldList */
        $requiredFieldList = $this->metadata->get(['scopes', $entityType, 'currencyConversionAccessRequiredFieldList']);

        if ($requiredFieldList === null) {
            return;
        }

        foreach ($requiredFieldList as $field) {
            if (
                !$this->acl->checkField($entityType, $field, Table::ACTION_READ) ||
                !$this->acl->checkField($entityType, $field, Table::ACTION_EDIT)
            ) {
                throw new Forbidden("No read or edit access to field `$field`.");
            }
        }
    }
}
