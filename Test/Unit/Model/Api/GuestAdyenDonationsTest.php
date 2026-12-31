<?php
/**
 *
 * Adyen Payment module (https://www.adyen.com/)
 *
 * Copyright (c) 2023 Adyen N.V. (https://www.adyen.com/)
 * See LICENSE.txt for license details.
 *
 * Author: Adyen <magento@adyen.com>
 */

namespace Adyen\Payment\Test\Unit\Model\Api;

use Adyen\AdyenException;
use Adyen\Payment\Model\Api\AdyenDonations;
use Adyen\Payment\Model\Api\GuestAdyenDonations;
use Adyen\Payment\Model\Api\MaskedCartResolver;
use Adyen\Payment\Model\Sales\OrderRepository;
use Adyen\Payment\Test\Unit\AbstractAdyenTestCase;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Quote\Model\Quote;
use Magento\Sales\Model\Order;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\MockObject\MockObject;

class GuestAdyenDonationsTest extends AbstractAdyenTestCase
{
    private MaskedCartResolver|MockObject $resolver;
    private OrderRepository|MockObject $orders;
    private AdyenDonations|MockObject $donations;
    private GuestAdyenDonations $service;

    protected function setUp(): void
    {
        $this->resolver = $this->createMock(MaskedCartResolver::class);
        $this->orders = $this->createMock(OrderRepository::class);
        $this->donations = $this->createMock(AdyenDonations::class);
        $this->service = new GuestAdyenDonations($this->donations, $this->orders, $this->resolver);
    }

    public function testRejectsInaccessibleCartBeforeLoadingOrder(): void
    {
        $this->resolver->expects($this->once())->method('resolve')->with('masked')
            ->willThrowException(new NoSuchEntityException());
        $this->orders->expects($this->never())->method('getOrderByQuoteId');
        $this->donations->expects($this->never())->method('makeDonation');

        $this->expectException(NoSuchEntityException::class);
        $this->service->donate('masked', '{}');
    }

    public function testRejectsMissingOrder(): void
    {
        $cart = $this->createConfiguredStub(Quote::class, ['getId' => 15]);
        $this->resolver->expects($this->once())->method('resolve')->willReturn($cart);
        $this->orders->expects($this->once())->method('getOrderByQuoteId')->with(15)->willReturn(false);
        $this->donations->expects($this->never())->method('makeDonation');

        $this->expectException(AdyenException::class);
        $this->service->donate('masked', '{}');
    }

    #[TestWith([null, null, true])]
    #[TestWith([42, 42, true])]
    #[TestWith([null, 42, false])]
    #[TestWith([42, 17, false])]
    public function testDonationRequiresMatchingOwners(?int $cartOwner, ?int $orderOwner, bool $allowed): void
    {
        $cart = $this->createMockWithMethods(Quote::class, ['getId'], ['getCustomerId']);
        $cart->expects($this->once())->method('getId')->willReturn(15);
        $cart->method('getCustomerId')->willReturn($cartOwner);
        $this->resolver->expects($this->once())->method('resolve')->with('masked')->willReturn($cart);
        $order = $this->createConfiguredStub(Order::class, ['getCustomerId' => $orderOwner]);
        $this->orders->expects($this->once())->method('getOrderByQuoteId')->with(15)->willReturn($order);

        if ($allowed) {
            $this->donations->expects($this->once())->method('makeDonation')->with('{}', $order);
        } else {
            $this->donations->expects($this->never())->method('makeDonation');
            $this->expectException(NoSuchEntityException::class);
        }

        $this->service->donate('masked', '{}');
    }
}
