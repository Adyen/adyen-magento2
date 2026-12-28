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

namespace Adyen\Payment\Test\Unit\Observer;

use Adyen\Payment\Helper\DonationsHelper;
use Adyen\Payment\Observer\ClearDonationDataObserver;
use Adyen\Payment\Test\Unit\AbstractAdyenTestCase;
use Magento\Framework\Event;
use Magento\Framework\Event\Observer;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Payment;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;

#[CoversClass(ClearDonationDataObserver::class)]
#[AllowMockObjectsWithoutExpectations]
class ClearDonationDataObserverTest extends AbstractAdyenTestCase
{
    private ClearDonationDataObserver $clearDonationDataObserver;

    protected function setUp(): void
    {
        $this->clearDonationDataObserver = new ClearDonationDataObserver();
    }

    private function createObserverMock(?Payment $payment): Observer
    {
        $order = $this->createMock(Order::class);
        $order->method('getPayment')->willReturn($payment);

        $event = $this->getMockBuilder($this->createClassWithMagicMethods(Event::class, ['getOrder']))
            ->onlyMethods(['getOrder'])
            ->getMock();
        $event->method('getOrder')->willReturn($order);

        $observer = $this->createMock(Observer::class);
        $observer->method('getEvent')->willReturn($event);

        return $observer;
    }

    public function testClearsDonationDataOfCanceledOrder(): void
    {
        $payment = $this->createMock(Payment::class);
        $payment->method('getAdditionalInformation')->with('donationToken')->willReturn('donation-token');

        $unsetKeys = [];
        $payment->expects($this->exactly(3))
            ->method('unsAdditionalInformation')
            ->willReturnCallback(function ($key) use (&$unsetKeys, $payment) {
                $unsetKeys[] = $key;
                return $payment;
            });

        $this->clearDonationDataObserver->execute($this->createObserverMock($payment));

        $this->assertSame(
            ['donationToken', 'donationCampaignId', DonationsHelper::DONATION_CAMPAIGN_AMOUNTS],
            $unsetKeys
        );
    }

    public function testSkipsOrderWithoutDonationToken(): void
    {
        $payment = $this->createMock(Payment::class);
        $payment->method('getAdditionalInformation')->with('donationToken')->willReturn(null);
        $payment->expects($this->never())->method('unsAdditionalInformation');

        $this->clearDonationDataObserver->execute($this->createObserverMock($payment));
    }

    public function testSkipsOrderWithoutPayment(): void
    {
        $this->expectNotToPerformAssertions();

        $this->clearDonationDataObserver->execute($this->createObserverMock(null));
    }
}
