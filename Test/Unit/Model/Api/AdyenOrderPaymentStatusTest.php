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

namespace Adyen\Payment\Test\Unit\Model\Api;

use Adyen\Payment\Helper\Data;
use Adyen\Payment\Helper\DonationsHelper;
use Adyen\Payment\Helper\PaymentResponseHandler;
use Adyen\Payment\Logger\AdyenLogger;
use Adyen\Payment\Model\Api\AdyenOrderPaymentStatus;
use Adyen\Payment\Test\Unit\AbstractAdyenTestCase;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Model\Order;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;

#[CoversClass(AdyenOrderPaymentStatus::class)]
#[AllowMockObjectsWithoutExpectations]
class AdyenOrderPaymentStatusTest extends AbstractAdyenTestCase
{
    private AdyenOrderPaymentStatus $adyenOrderPaymentStatus;
    private OrderRepositoryInterface|MockObject $orderRepositoryMock;

    protected function setUp(): void
    {
        $this->orderRepositoryMock = $this->createMock(OrderRepositoryInterface::class);

        $this->adyenOrderPaymentStatus = new AdyenOrderPaymentStatus(
            $this->orderRepositoryMock,
            $this->createMock(AdyenLogger::class),
            $this->createMock(Data::class),
            $this->createPartialMock(PaymentResponseHandler::class, []),
            $this->createPartialMock(DonationsHelper::class, [])
        );
    }

    /**
     * @return array[]
     */
    public static function canDonateDataProvider(): array
    {
        return [
            'processing order with donation token' => [Order::STATE_PROCESSING, 'donation-token', true],
            'processing order without donation token' => [Order::STATE_PROCESSING, null, false],
            'canceled order with donation token' => [Order::STATE_CANCELED, 'donation-token', false],
            'closed order with donation token' => [Order::STATE_CLOSED, 'donation-token', false]
        ];
    }

    #[DataProvider('canDonateDataProvider')]
    public function testGetOrderPaymentStatusCanDonate(
        string $state,
        ?string $donationToken,
        bool $expectedCanDonate
    ): void {
        $paymentMock = $this->createMock(Order\Payment::class);
        $paymentMock->method('getAdditionalInformation')->willReturn([
            'resultCode' => PaymentResponseHandler::AUTHORISED,
            'donationToken' => $donationToken
        ]);

        $orderMock = $this->createMock(Order::class);
        $orderMock->method('getPayment')->willReturn($paymentMock);
        $orderMock->method('getState')->willReturn($state);

        $this->orderRepositoryMock->method('get')->with('50')->willReturn($orderMock);

        $result = json_decode($this->adyenOrderPaymentStatus->getOrderPaymentStatus('50'), true);

        $this->assertTrue($result['isFinal']);
        $this->assertSame(PaymentResponseHandler::AUTHORISED, $result['resultCode']);
        $this->assertSame($expectedCanDonate, $result['canDonate']);
    }
}
