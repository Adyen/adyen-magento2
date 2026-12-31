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

use Adyen\AdyenException;
use Adyen\Payment\Api\GuestAdyenDonationsInterface;
use Adyen\Payment\Model\Sales\OrderRepository;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;

class GuestAdyenDonations implements GuestAdyenDonationsInterface
{
    /**
     * @param AdyenDonations $adyenDonationsModel
     * @param OrderRepository $orderRepository
     * @param MaskedCartResolver $maskedCartResolver
     */
    public function __construct(
        private readonly AdyenDonations $adyenDonationsModel,
        private readonly OrderRepository $orderRepository,
        private readonly MaskedCartResolver $maskedCartResolver
    ) {
    }

    /**
     * @param string $cartId
     * @param string $payload
     * @return void
     * @throws AdyenException
     * @throws LocalizedException
     */
    public function donate(string $cartId, string $payload): void
    {
        $cart = $this->maskedCartResolver->resolve($cartId);
        $order = $this->orderRepository->getOrderByQuoteId((int) $cart->getId());

        if (!$order) {
            throw new AdyenException(__('Donation Failed!'));
        }

        if ((int) $order->getCustomerId() !== (int) $cart->getCustomerId()) {
            throw new NoSuchEntityException();
        }

        $this->adyenDonationsModel->makeDonation($payload, $order);
    }
}
