<?php
/**
 *
 * Adyen Payment Module
 *
 * Copyright (c) 2023 Adyen N.V.
 * This file is open source and available under the MIT license.
 * See the LICENSE file for more info.
 *
 * Author: Adyen <magento@adyen.com>
 */

namespace Adyen\Payment\Model\Api;

use Adyen\Payment\Api\GuestAdyenStateDataInterface;
use Adyen\Payment\Helper\StateData as StateDataHelper;
use Magento\Framework\Exception\AlreadyExistsException;
use Magento\Framework\Exception\InputException;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;

class GuestAdyenStateData implements GuestAdyenStateDataInterface
{
    /**
     * @param StateDataHelper $stateDataHelper
     * @param MaskedCartResolver $maskedCartResolver
     */
    public function __construct(
        private readonly StateDataHelper $stateDataHelper,
        private readonly MaskedCartResolver $maskedCartResolver
    ) {
    }

    /**
     * @param string $stateData
     * @param string $cartId
     * @return int
     * @throws InputException
     * @throws LocalizedException
     * @throws AlreadyExistsException
     */
    public function save(string $stateData, string $cartId): int
    {
        try {
            $cart = $this->maskedCartResolver->resolve($cartId);
        } catch (NoSuchEntityException) {
            throw new InputException(__('An error occurred: missing required parameter :cartId!'));
        }

        $stateData = $this->stateDataHelper->saveStateData($stateData, (int) $cart->getId());

        return $stateData->getEntityId();
    }

    /**
     * @throws NoSuchEntityException
     */
    public function remove(int $stateDataId, string $cartId): bool
    {
        $cart = $this->maskedCartResolver->resolve($cartId);

        return $this->stateDataHelper->removeStateData($stateDataId, (int) $cart->getId());
    }
}
