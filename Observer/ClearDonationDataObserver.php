<?php
/**
 *
 * Adyen Payment module (https://www.adyen.com/)
 *
 * Copyright (c) 2026 Adyen N.V. (https://www.adyen.com/)
 * See LICENSE.txt for license details.
 *
 * Author: Adyen <magento@adyen.com>
 */

namespace Adyen\Payment\Observer;

use Adyen\Payment\Helper\DonationsHelper;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Magento\Sales\Model\Order;

class ClearDonationDataObserver implements ObserverInterface
{
    /**
     * @param Observer $observer
     * @return void
     */
    public function execute(Observer $observer): void
    {
        /** @var Order $order */
        $order = $observer->getEvent()->getOrder();
        $payment = $order->getPayment();

        if (!$payment || !$payment->getAdditionalInformation('donationToken')) {
            return;
        }

        $payment->unsAdditionalInformation('donationToken');
        $payment->unsAdditionalInformation('donationCampaignId');
        $payment->unsAdditionalInformation(DonationsHelper::DONATION_CAMPAIGN_AMOUNTS);
    }
}
