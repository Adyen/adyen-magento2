<?php
/**
 *
 * Adyen Payment Module
 *
 * Copyright (c) 2026 Adyen N.V.
 * This file is open source and available under the MIT license.
 * See the LICENSE file for more info.
 *
 * Author: Adyen <magento@adyen.com>
 */
declare(strict_types=1);

namespace Adyen\Payment\Model\Api;

use Adyen\Payment\Helper\Quote as QuoteHelper;
use Magento\Authorization\Model\UserContextInterface;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Quote\Model\Quote;
use Magento\Store\Model\StoreManagerInterface;
use Magento\Webapi\Model\Authorization\TokenUserContext;

class MaskedCartResolver
{
    public function __construct(
        private readonly QuoteHelper $quoteHelper,
        private readonly TokenUserContext $tokenUserContext,
        private readonly StoreManagerInterface $storeManager
    ) {
    }

    /**
     * @throws NoSuchEntityException
     */
    public function resolve(string $cartId): Quote
    {
        $customerId = $this->tokenUserContext->getUserType() === UserContextInterface::USER_TYPE_CUSTOMER
            ? (int) $this->tokenUserContext->getUserId()
            : null;

        try {
            return $this->quoteHelper->getCartForUser(
                $cartId,
                $customerId,
                (int) $this->storeManager->getStore()->getId()
            );
        } catch (NoSuchEntityException) {
            // Do not distinguish another customer's cart from a missing cart.
            throw new NoSuchEntityException();
        }
    }
}
