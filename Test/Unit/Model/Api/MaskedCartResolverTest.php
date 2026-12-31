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

namespace Adyen\Payment\Test\Unit\Model\Api;

use Adyen\Payment\Helper\Quote as QuoteHelper;
use Adyen\Payment\Model\Api\MaskedCartResolver;
use Adyen\Payment\Test\Unit\AbstractAdyenTestCase;
use Magento\Authorization\Model\UserContextInterface;
use Magento\Framework\Api\FilterBuilder;
use Magento\Framework\Api\SearchCriteriaBuilder;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Quote\Model\MaskedQuoteIdToQuoteIdInterface;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\QuoteRepository;
use Magento\Sales\Model\OrderRepository;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Model\StoreManagerInterface;
use Magento\Webapi\Model\Authorization\TokenUserContext;
use PHPUnit\Framework\Attributes\DataProvider;

class MaskedCartResolverTest extends AbstractAdyenTestCase
{
    #[DataProvider('cartAccessProvider')]
    public function testResolve(
        ?int $userType,
        ?int $userId,
        ?int $ownerId,
        int $storeId,
        bool $allowed
    ): void {
        $token = $this->createConfiguredStub(TokenUserContext::class, [
            'getUserType' => $userType,
            'getUserId' => $userId
        ]);
        $store = $this->createConfiguredStub(StoreInterface::class, ['getId' => 1]);
        $storeManager = $this->createConfiguredStub(StoreManagerInterface::class, ['getStore' => $store]);

        $cart = $this->createMockWithMethods(Quote::class, ['getStoreId'], ['getCustomerId']);
        $cart->expects($this->once())->method('getStoreId')->willReturn($storeId);
        $cart->method('getCustomerId')->willReturn($ownerId);
        $mask = $this->createMock(MaskedQuoteIdToQuoteIdInterface::class);
        $mask->expects($this->once())->method('execute')->with('masked')->willReturn(15);
        $repository = $this->createMock(QuoteRepository::class);
        $repository->expects($this->once())->method('get')->with(15)->willReturn($cart);
        $quoteHelper = new QuoteHelper(
            $repository,
            $repository,
            $mask,
            $this->createStub(OrderRepository::class),
            $this->createStub(SearchCriteriaBuilder::class),
            $this->createStub(FilterBuilder::class)
        );
        $resolver = new MaskedCartResolver($quoteHelper, $token, $storeManager);

        if (!$allowed) {
            $this->expectException(NoSuchEntityException::class);
        }
        $this->assertSame($cart, $resolver->resolve('masked'));
    }

    public static function cartAccessProvider(): array
    {
        return [
            'guest cart' => [null, null, null, 1, true],
            'no customer token' => [null, null, 42, 1, false],
            'owner' => [UserContextInterface::USER_TYPE_CUSTOMER, 42, 42, 1, true],
            'different customer' => [UserContextInterface::USER_TYPE_CUSTOMER, 17, 42, 1, false],
            'admin with same ID' => [UserContextInterface::USER_TYPE_ADMIN, 42, 42, 1, false],
            'integration with same ID' => [UserContextInterface::USER_TYPE_INTEGRATION, 42, 42, 1, false],
            'different store' => [UserContextInterface::USER_TYPE_CUSTOMER, 42, 42, 2, false]
        ];
    }
}
