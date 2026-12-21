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

namespace Adyen\Payment\Test\Unit\Helper;

use Adyen\Payment\Helper\CachedConnectedTerminals;
use Adyen\Payment\Helper\Config;
use Adyen\Payment\Helper\MagentoPaymentDetails;
use Adyen\Payment\Helper\PaymentMethods;
use Adyen\Payment\Test\Unit\AbstractAdyenTestCase;
use Magento\Checkout\Api\Data\PaymentDetailsExtensionInterface;
use Magento\Checkout\Model\PaymentDetails;
use Magento\Payment\Model\Method\Adapter;
use Magento\Quote\Api\CartRepositoryInterface;
use Magento\Quote\Api\Data\CartInterface;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;

#[AllowMockObjectsWithoutExpectations]
class MagentoPaymentDetailsTest extends AbstractAdyenTestCase
{
    const PAYMENT_METHODS = [
        'adyen_alma',
        'adyen_paypal',
        'adyen_sepadirectdebit',
        'unknown',
        'adyen_clearpay',
        'adyen_ideal',
        'adyen_amazonpay',
        'undefined',
        'adyen_klarna_account'
    ];

    const CONNECTED_TERMINALS = [
        'uniqueTerminalIds' => [
            'ABC-123456XY',
            'DEF-678912TZ'
        ]
    ];

    const PAYMENT_METHODS_RESPONSE = <<<JSON
        {
          "paymentMethodsResponse": {
            "paymentMethods": [
              {
                "name": "SEPA Direct Debit",
                "type": "sepadirectdebit"
              },
              {
                "name": "Alma",
                "type": "alma"
              },
              {
                "configuration": {
                  "merchantId": "xxxxx",
                  "intent": "authorize"
                },
                "name": "PayPal",
                "type": "paypal"
              },
              {
                "name": "Clearpay",
                "type": "clearpay"
              },
              {
                "name": "Pay over time with Klarna.",
                "type": "klarna_account"
              }
            ]
          },
          "paymentMethodsExtraDetails": {
            "sepadirectdebit": {
              "icon": {
                "url": "https://localhost.store/static/version1695118335/frontend/Magento/luma/en_US/Adyen_Payment/images/logos/sepadirectdebit.svg",
                "width": 77,
                "height": 50
              },
              "isOpenInvoice": false,
              "configuration": {
                "amount": {
                  "value": 5900,
                  "currency": "EUR"
                },
                "currency": "EUR"
              }
            },
            "alma": {
              "icon": {
                "url": "https://localhost.store/static/version1695118335/frontend/Magento/luma/en_US/Adyen_Payment/images/logos/alma.svg",
                "width": 77,
                "height": 50
              },
              "isOpenInvoice": false,
              "configuration": {
                "amount": {
                  "value": 5900,
                  "currency": "EUR"
                },
                "currency": "EUR"
              }
            },
            "paypal": {
              "icon": {
                "url": "https://localhost.store/static/version1695118335/frontend/Magento/luma/en_US/Adyen_Payment/images/logos/paypal.svg",
                "width": 77,
                "height": 50
              },
              "isOpenInvoice": false,
              "configuration": {
                "amount": {
                  "value": 5900,
                  "currency": "EUR"
                },
                "currency": "EUR"
              }
            },
            "clearpay": {
              "icon": {
                "url": "https://localhost.store/static/version1695118335/frontend/Magento/luma/en_US/Adyen_Payment/images/logos/clearpay.svg",
                "width": 77,
                "height": 50
              },
              "isOpenInvoice": true,
              "configuration": {
                "amount": {
                  "value": 5900,
                  "currency": "EUR"
                },
                "currency": "EUR"
              }
            },
            "klarna_account": {
              "icon": {
                "url": "https://localhost.store/static/version1695118335/frontend/Magento/luma/en_US/Adyen_Payment/images/logos/klarna_account.svg",
                "width": 77,
                "height": 50
              },
              "isOpenInvoice": true,
              "configuration": {
                "amount": {
                  "value": 5900,
                  "currency": "EUR"
                },
                "currency": "EUR"
              }
            }
          }
        }
    JSON;

    private array $magentoPaymentMethods;

    protected function setUp(): void
    {
        parent::setUp();

        $this->magentoPaymentMethods = [];

        foreach (self::PAYMENT_METHODS as $paymentMethod) {
            $this->magentoPaymentMethods[] = $this->createConfiguredMock(Adapter::class, [
                'getCode' => $paymentMethod
            ]);
        }
    }

    public function testAddAdyenExtensionAttributes(): void
    {
        $quoteId = 1;
        $storeId = 1;
        $quoteMock = $this->createConfiguredMock(CartInterface::class, [
            'getId' => $quoteId,
            'getStoreId' => $storeId
        ]);

        $cartRepositoryInterfaceMock = $this->createConfiguredMock(CartRepositoryInterface::class, [
            'get' => $quoteMock
        ]);

        $extensionAttributesMock = $this->createMock(PaymentDetailsExtensionInterface::class);
        $extensionAttributesMock->method('getAdyenPaymentMethodsResponse')
            ->willReturn(self::PAYMENT_METHODS_RESPONSE);
        $extensionAttributesMock->method('getAdyenConnectedTerminals')
            ->willReturn(self::CONNECTED_TERMINALS);

        $paymentDetailsMock = $this->createConfiguredMock(PaymentDetails::class, [
            'getPaymentMethods' => $this->magentoPaymentMethods,
            'getExtensionAttributes' => $extensionAttributesMock
        ]);

        $connectedTerminalsMock = $this->createConfiguredMock(CachedConnectedTerminals::class, [
            'getConnectedTerminals' => self::CONNECTED_TERMINALS
        ]);

        $configHelperMock = $this->createConfiguredMock(Config::class, [
            'getIsPaymentMethodsActive' => true,
            'getAdyenPosCloudConfigData' => true
        ]);

        $paymentMethodsHelperMock = $this->createConfiguredMock(PaymentMethods::class, [
            'getApiResponse' => self::PAYMENT_METHODS_RESPONSE
        ]);

        $magentoPaymentDetails = $this->createMagentoPaymentDetailsHelper(
            $configHelperMock,
            $cartRepositoryInterfaceMock,
            $connectedTerminalsMock,
            $paymentMethodsHelperMock
        );

        $paymentDetails = $magentoPaymentDetails->addAdyenExtensionAttributes($paymentDetailsMock, $quoteId);
        $extensionAttributes = $paymentDetails->getExtensionAttributes();

        $adyenPaymentMethodsResponse = $extensionAttributes->getAdyenPaymentMethodsResponse();
        $adyenConnectedTerminals = $extensionAttributesMock->getAdyenConnectedTerminals();

        $this->assertEquals(self::CONNECTED_TERMINALS, $adyenConnectedTerminals);
        $this->assertEquals(self::PAYMENT_METHODS_RESPONSE, $adyenPaymentMethodsResponse);
    }

    public function testAddAdyenExtensionAttributesReturnsEarlyWhenBothDisabled(): void
    {
        $quoteId = 1;
        $storeId = 1;
        $quoteMock = $this->createConfiguredMock(CartInterface::class, [
            'getStoreId' => $storeId
        ]);

        $cartRepositoryInterfaceMock = $this->createConfiguredMock(CartRepositoryInterface::class, [
            'get' => $quoteMock
        ]);

        $paymentDetailsMock = $this->createMock(PaymentDetails::class);

        $configHelperMock = $this->createConfiguredMock(Config::class, [
            'getIsPaymentMethodsActive' => false,
            'getAdyenPosCloudConfigData' => false
        ]);

        $connectedTerminalsMock = $this->createMock(CachedConnectedTerminals::class);
        $connectedTerminalsMock->expects($this->never())
            ->method('getConnectedTerminals');

        $paymentMethodsHelperMock = $this->createMock(PaymentMethods::class);
        $paymentMethodsHelperMock->expects($this->never())
            ->method('getApiResponse');

        $magentoPaymentDetails = $this->createMagentoPaymentDetailsHelper(
            $configHelperMock,
            $cartRepositoryInterfaceMock,
            $connectedTerminalsMock,
            $paymentMethodsHelperMock
        );

        $result = $magentoPaymentDetails->addAdyenExtensionAttributes($paymentDetailsMock, $quoteId);

        $this->assertSame($paymentDetailsMock, $result);
    }

    private function createMagentoPaymentDetailsHelper(
        $configHelperMock = null,
        $cartRepositoryInterfaceMock = null,
        $connectedTerminalsMock = null,
        $paymentMethodsMock = null
    ): MagentoPaymentDetails {
        if (is_null($configHelperMock)) {
            $configHelperMock = $this->createMock(Config::class);
        }

        if (is_null($cartRepositoryInterfaceMock)) {
            $cartRepositoryInterfaceMock = $this->createMock(CartRepositoryInterface::class);
        }

        if (is_null($connectedTerminalsMock)) {
            $connectedTerminalsMock = $this->createMock(CachedConnectedTerminals::class);
        }

        if (is_null($paymentMethodsMock)) {
            $paymentMethodsMock = $this->createMock(PaymentMethods::class);
        }

        return new MagentoPaymentDetails(
            $configHelperMock,
            $cartRepositoryInterfaceMock,
            $connectedTerminalsMock,
            $paymentMethodsMock
        );
    }
}
