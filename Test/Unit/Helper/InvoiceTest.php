<?php
/**
 *
 * Adyen Payment module (https://www.adyen.com/)
 *
 * Copyright (c) 2022 Adyen N.V. (https://www.adyen.com/)
 * See LICENSE.txt for license details.
 *
 * Author: Adyen <magento@adyen.com>
 */

namespace Adyen\Payment\Test\Unit\Helper;

use Adyen\Payment\Api\Data\InvoiceInterface;
use Adyen\Payment\Api\Data\OrderPaymentInterface;
use Adyen\Payment\Api\Repository\AdyenInvoiceRepositoryInterface;
use Adyen\Payment\Api\Repository\AdyenOrderPaymentRepositoryInterface;
use Adyen\Payment\Helper\ChargedCurrency;
use Adyen\Payment\Helper\Data;
use Adyen\Payment\Helper\Invoice;
use Adyen\Payment\Model\AdyenAmountCurrency;
use Adyen\Payment\Model\InvoiceFactory;
use Adyen\Payment\Model\Notification;
use Adyen\Payment\Model\Order\Payment;
use Adyen\Payment\Test\Unit\AbstractAdyenTestCase;
use Exception;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Exception\AlreadyExistsException;
use Magento\Framework\Exception\LocalizedException;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order as MagentoOrder;
use Magento\Sales\Model\Order\Invoice as InvoiceModel;
use Magento\Sales\Model\Order\Payment\Transaction as PaymentTransaction;
use Adyen\Payment\Logger\AdyenLogger;
use Adyen\Payment\Model\ResourceModel\Invoice\Collection;
use Adyen\Payment\Model\ResourceModel\Order\Payment as OrderPaymentResourceModel;
use Magento\Framework\App\Helper\Context;
use Magento\Framework\DB\Transaction;
use Magento\Sales\Api\InvoiceRepositoryInterface;
use Magento\Sales\Model\Order\Email\Sender\InvoiceSender;
use Adyen\Payment\Model\Invoice as AdyenInvoice;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;

#[AllowMockObjectsWithoutExpectations]
class InvoiceTest extends AbstractAdyenTestCase
{
    /**
     * @throws LocalizedException
     */
    public function testCreateInvoice()
    {
        $invoiceMock = $this->createConfiguredMock(InvoiceModel::class, [
            'getOrder' => $this->createMock(Order::class),
            'register' => $this->createMock(InvoiceModel::class)
        ]);

        $orderMock = $this->createConfiguredMock(MagentoOrder::class, [
            'prepareInvoice' => $invoiceMock,
            'canInvoice' => true,
        ]);

        $scopeConfigMock = $this->createConfiguredMock(ScopeConfigInterface::class, [
            'isSetFlag' => false
        ]);
        $contextMock = $this->createConfiguredMock(Context::class, [
            'getScopeConfig' => $scopeConfigMock
        ]);

        $invoiceHelper = $this->createInvoiceHelper($contextMock);

        $notificationMock = $this->createWebhook();

        $invoice = $invoiceHelper->createInvoice(
            $orderMock,
            $notificationMock,
            true
        );

        $this->assertInstanceOf(InvoiceModel::class, $invoice);
    }

    public static function notificationAmountDataProvider(): array
    {
        return [
            ['notificationAmount' => 0],
            ['notificationAmount' => 1000]
        ];
    }

    /**
     *
     * @throws LocalizedException
     */
    #[DataProvider('notificationAmountDataProvider')]
    public function testCreateInvoiceManualCapture($notificationAmount = 1000)
    {
        $invoiceMock = $this->createGeneratedMock(
            InvoiceModel::class,
            ['getOrder', 'register'],
            ['setRequestedCaptureCase']
        );
        $invoiceMock->method('getOrder')->willReturn($this->createMock(Order::class));
        $invoiceMock->method('register')->willReturn($this->createMock(InvoiceModel::class));

        $orderMock = $this->createConfiguredMock(MagentoOrder::class, [
            'prepareInvoice' => $invoiceMock,
            'canInvoice' => true,
        ]);

        $scopeConfigMock = $this->createConfiguredMock(ScopeConfigInterface::class, [
            'isSetFlag' => false
        ]);
        $contextMock = $this->createConfiguredMock(Context::class, [
            'getScopeConfig' => $scopeConfigMock
        ]);

        $invoiceHelper = $this->createInvoiceHelper($contextMock);

        $notificationMock = $this->createWebhook(null, null, $notificationAmount);

        if ($notificationAmount == 0) {
            $invoiceMock->expects($this->once())
                ->method('setRequestedCaptureCase')
                ->with(InvoiceModel::CAPTURE_OFFLINE);
        } else {
            $invoiceMock->expects($this->once())
                ->method('setRequestedCaptureCase')
                ->with(InvoiceModel::NOT_CAPTURE);
        }

        $invoice = $invoiceHelper->createInvoice(
            $orderMock,
            $notificationMock,
            false
        );

        $this->assertInstanceOf(InvoiceModel::class, $invoice);
    }

    public static function authorizationTransactionDataProvider(): array
    {
        return [
            'auto capture closes open authorization' => [true, 0, 1],
            'auto capture skips already closed authorization' => [true, 1, 0],
            'manual capture keeps authorization open' => [false, 0, 0]
        ];
    }

    /**
     * @throws LocalizedException
     */
    #[DataProvider('authorizationTransactionDataProvider')]
    public function testCreateInvoiceClosesAuthorizationTransaction(
        bool $isAutoCapture,
        int $isClosed,
        int $expectedCloseCalls
    ) {
        $authorizationTransactionMock = $this->createGeneratedMock(
            PaymentTransaction::class,
            ['close'],
            ['getIsClosed']
        );
        $authorizationTransactionMock->method('getIsClosed')->willReturn($isClosed);
        $authorizationTransactionMock->expects($this->exactly($expectedCloseCalls))->method('close');

        $orderPaymentMock = $this->createConfiguredMock(MagentoOrder\Payment::class, [
            'getAuthorizationTransaction' => $authorizationTransactionMock
        ]);

        $invoiceMock = $this->createConfiguredMock(InvoiceModel::class, [
            'getOrder' => $this->createMock(Order::class),
            'register' => $this->createMock(InvoiceModel::class)
        ]);

        $orderMock = $this->createConfiguredMock(MagentoOrder::class, [
            'prepareInvoice' => $invoiceMock,
            'canInvoice' => true,
            'getPayment' => $orderPaymentMock
        ]);

        $contextMock = $this->createConfiguredMock(Context::class, [
            'getScopeConfig' => $this->createConfiguredMock(ScopeConfigInterface::class, ['isSetFlag' => false])
        ]);

        $invoiceHelper = $this->createInvoiceHelper($contextMock);

        $invoice = $invoiceHelper->createInvoice($orderMock, $this->createWebhook(), $isAutoCapture);

        $this->assertInstanceOf(InvoiceModel::class, $invoice);
    }

    /**
     * @throws LocalizedException
     */
    public function testCreateInvoiceClosesAuthorizationBuiltForTheWebhook()
    {
        $builtAuthorizationMock = $this->createGeneratedMock(
            PaymentTransaction::class,
            ['close', 'getTxnType'],
            ['getIsClosed']
        );
        $builtAuthorizationMock->method('getTxnType')->willReturn(PaymentTransaction::TYPE_AUTH);
        $builtAuthorizationMock->method('getIsClosed')->willReturn(0);
        $builtAuthorizationMock->expects($this->once())->method('close');

        $orderPaymentMock = $this->createGeneratedMock(
            MagentoOrder\Payment::class,
            ['getAuthorizationTransaction'],
            ['getCreatedTransaction']
        );
        $orderPaymentMock->method('getCreatedTransaction')->willReturn($builtAuthorizationMock);
        $orderPaymentMock->expects($this->never())->method('getAuthorizationTransaction');

        $invoiceMock = $this->createConfiguredMock(InvoiceModel::class, [
            'getOrder' => $this->createMock(Order::class),
            'register' => $this->createMock(InvoiceModel::class)
        ]);

        $orderMock = $this->createConfiguredMock(MagentoOrder::class, [
            'prepareInvoice' => $invoiceMock,
            'canInvoice' => true,
            'getPayment' => $orderPaymentMock
        ]);

        $contextMock = $this->createConfiguredMock(Context::class, [
            'getScopeConfig' => $this->createConfiguredMock(ScopeConfigInterface::class, ['isSetFlag' => false])
        ]);

        $invoiceHelper = $this->createInvoiceHelper($contextMock);

        $invoice = $invoiceHelper->createInvoice($orderMock, $this->createWebhook(), true);

        $this->assertInstanceOf(InvoiceModel::class, $invoice);
    }

    public function testCreateAdyenInvoice()
    {
        $adyenInvoiceMockForFactory = $this->createMock(AdyenInvoice::class);
        $adyenInvoiceFactoryMock = $this->createGeneratedMock(InvoiceFactory::class, ['create']);
        $adyenInvoiceFactoryMock->method('create')->willReturn($adyenInvoiceMockForFactory);

        $orderPaymentResourceModelMock = $this->createConfiguredMock(OrderPaymentResourceModel::class, [
            'getOrderPaymentDetails' => [
                'entity_id' => 1000
            ]
        ]);

        $invoiceHelper = $this->createInvoiceHelper(
            null,
            null,
            null,
            null,
            $adyenInvoiceFactoryMock,
            $orderPaymentResourceModelMock
        );

        $orderPaymentMock = $this->createConfiguredMock(MagentoOrder\Payment::class, [
            'getOrder' => $this->createMock(Order::class)
        ]);

        $adyenInvoice = $invoiceHelper->createAdyenInvoice(
            $orderPaymentMock,
            'PSPREFERENCE',
            'ORIGINALREFERENCE',
            1000,
            1
        );

        $this->assertInstanceOf(AdyenInvoice::class, $adyenInvoice);
    }

    /**
     * @return void
     * @throws AlreadyExistsException
     */
    public function testHandleCaptureWebhook()
    {
        $magentoInvoiceId = 1;

        $scopeConfigMock = $this->createConfiguredMock(ScopeConfigInterface::class, [
            'isSetFlag' => false
        ]);
        $contextMock = $this->createConfiguredMock(Context::class, [
            'getScopeConfig' => $scopeConfigMock
        ]);

        $adyenInvoiceMock = $this->createMock(AdyenInvoice::class);
        $adyenInvoiceMock->method('getInvoiceId')->willReturn($magentoInvoiceId);

        $adyenInvoiceFactory = $this->createGeneratedMock(InvoiceFactory::class, ['create']);
        $adyenInvoiceFactory->method('create')->willReturn($adyenInvoiceMock);

        $invoiceOrderPaymentMock = $this->createConfiguredMock(MagentoOrder\Payment::class, [
            'getEntityId' => 100
        ]);
        $orderMock = $this->createConfiguredMock(MagentoOrder::class, [
            'getPayment' => $invoiceOrderPaymentMock
        ]);

        $invoiceLoadedMock = $this->createConfiguredMock(InvoiceModel::class, [
            'getOrder' => $orderMock
        ]);

        $invoiceMock = $this->createConfiguredMock(InvoiceModel::class, [
            'getId' => $magentoInvoiceId,
            'load' => $invoiceLoadedMock,
            'getOrder' => $orderMock
        ]);

        $magentoInvoiceRepositoryMock = $this->createMock(InvoiceRepositoryInterface::class);
        $magentoInvoiceRepositoryMock->method('get')->with($magentoInvoiceId)->willReturn($invoiceMock);

        $orderPaymentResourceModelMock = $this->createConfiguredMock(OrderPaymentResourceModel::class, [
            'getOrderPaymentDetails' => [
                'entity_id' => 1000
            ],
            'getLinkedAdyenOrderPayments' => []
        ]);

        $transactionMock = $this->createGeneratedMock(Transaction::class, ['addObject']);
        $transactionMock->method('addObject')->willReturn($invoiceMock);

        $adyenAmountCurrencyMock = $this->createMock(AdyenAmountCurrency::class);
        $adyenAmountCurrencyMock->method('getAmount')->willReturn(10);
        $adyenAmountCurrencyMock->method('getCurrencyCode')->willReturn('EUR');

        $invoiceAmountCurrency = $this->createMock(AdyenAmountCurrency::class);

        $chargedCurrencyMock = $this->createMock(ChargedCurrency::class);
        $chargedCurrencyMock->method('getOrderAmountCurrency')->willReturn($adyenAmountCurrencyMock);
        $chargedCurrencyMock->method('getInvoiceAmountCurrency')->willReturn($invoiceAmountCurrency);

        $adyenOrderPaymentRepositoryMock = $this->createConfiguredMock(AdyenOrderPaymentRepositoryInterface::class, [
            'get' => $this->createMock(Payment::class)
        ]);

        $invoiceHelper = $this->createInvoiceHelper(
            $contextMock,
            null,
            null,
            $magentoInvoiceRepositoryMock,
            $adyenInvoiceFactory,
            $orderPaymentResourceModelMock,
            null,
            null,
            $transactionMock,
            $chargedCurrencyMock,
            null,
            null,
            $adyenOrderPaymentRepositoryMock
        );

        $orderPaymentMock = $this->createConfiguredMock(MagentoOrder\Payment::class, [
            'getMethod' => 'adyen_cc',
            'getOrder' => $this->createMock(Order::class)
        ]);

        $orderMock = $this->createConfiguredMock(MagentoOrder::class, [
            'canInvoice' => true,
            'getPayment' => $orderPaymentMock,
            'getBaseGrandTotal' => 10,
            'getOrderCurrencyCode' => 'EUR',
            'prepareInvoice' => $invoiceMock
        ]);

        $notificationMock = $this->createWebhook(
            'ADY00000000XY',
            'ADY00000000TX'
        );

        $result = $invoiceHelper->handleCaptureWebhook(
            $orderMock,
            $notificationMock
        );

        $this->assertInstanceOf(AdyenInvoice::class, $result[0]);
    }

    public static function failedCaptureWebhookDataProvider(): array
    {
        return [
            'pending adyen_invoice is marked as failed' => [InvoiceInterface::STATUS_PENDING_WEBHOOK, true, true],
            'successful adyen_invoice is not downgraded' => [InvoiceInterface::STATUS_SUCCESSFUL, true, false],
            'no linked adyen_invoice' => [null, false, false]
        ];
    }

    /**
     * @return void
     * @throws AlreadyExistsException
     */
    #[DataProvider('failedCaptureWebhookDataProvider')]
    public function testHandleFailedCaptureWebhook(
        ?string $currentStatus,
        bool $hasAdyenInvoice,
        bool $expectFailed
    ) {
        $adyenInvoiceMock = $this->createMock(AdyenInvoice::class);
        $adyenInvoiceMock->method('getStatus')->willReturn($currentStatus);
        $adyenInvoiceMock->expects($expectFailed ? $this->once() : $this->never())
            ->method('setStatus')
            ->with(InvoiceInterface::STATUS_FAILED);

        $adyenInvoiceRepositoryMock = $this->createMock(AdyenInvoiceRepositoryInterface::class);
        $adyenInvoiceRepositoryMock->method('getByCaptureWebhook')
            ->willReturn($hasAdyenInvoice ? $adyenInvoiceMock : null);
        $adyenInvoiceRepositoryMock->expects($expectFailed ? $this->once() : $this->never())
            ->method('save')
            ->with($adyenInvoiceMock);

        $magentoInvoiceRepositoryMock = $this->createMock(InvoiceRepositoryInterface::class);
        $magentoInvoiceRepositoryMock->expects($this->never())->method('get');
        $magentoInvoiceRepositoryMock->expects($this->never())->method('save');

        $orderMock = $this->createMock(MagentoOrder::class);
        $orderMock->expects($expectFailed ? $this->once() : $this->never())
            ->method('addCommentToStatusHistory');

        $notificationMock = $this->createConfiguredMock(Notification::class, [
            'getEventCode' => 'CAPTURE',
            'getPspreference' => 'ADY00000000TX',
            'getOriginalReference' => 'ADY00000000XY',
            'isSuccessful' => false,
            'getReason' => 'Transaction is expired'
        ]);

        $invoiceHelper = $this->createInvoiceHelper(
            null,
            null,
            null,
            $magentoInvoiceRepositoryMock,
            null,
            null,
            null,
            null,
            null,
            null,
            null,
            $adyenInvoiceRepositoryMock
        );

        $invoiceHelper->handleFailedCaptureWebhook($orderMock, $notificationMock);
    }

    public function testLinkAndUpdateAdyenInvoices()
    {
        $adyenInvoiceMock = $this->createConfiguredMock(AdyenInvoice::class, [
            'getAmount' => 1000.0,
            'getEntityId' => 99,
        ]);

        $adyenInvoiceRepositoryMock = $this->createMock(AdyenInvoiceRepositoryInterface::class);
        $adyenInvoiceRepositoryMock->method('getByAdyenOrderPaymentId')->willReturn([$adyenInvoiceMock]);

        $invoiceHelper = $this->createInvoiceHelper(
            null,
            null,
            null,
            null,
            null,
            null,
            null,
            null,
            null,
            null,
            null,
            $adyenInvoiceRepositoryMock
        );

        $adyenOrderPaymentMock = $this->createMock(Payment::class);
        $adyenOrderPaymentMock->method('getEntityId')->willReturn(1);

        $invoiceMock = $this->createConfiguredMock(InvoiceModel::class, [
            'getEntityId' => 99
        ]);

        $linkedAmount = $invoiceHelper->linkAndUpdateAdyenInvoices(
            $adyenOrderPaymentMock,
            $invoiceMock
        );

        $this->assertEquals(1000.0, $linkedAmount);
    }

    /**
     * @return void
     */
    public function testIsFullInvoiceAmountManuallyCaptured()
    {
        $adyenInvoiceCollectionMock = $this->createConfiguredMock(Collection::class, [
            'getAdyenInvoicesLinkedToMagentoInvoice' => [
                [
                    InvoiceInterface::STATUS => InvoiceInterface::STATUS_SUCCESSFUL,
                    InvoiceInterface::AMOUNT => 1000
                ]
            ],
        ]);

        $orderPaymentResourceModelMock = $this->createConfiguredMock(OrderPaymentResourceModel::class, [
            'getLinkedAdyenOrderPayments' => []
        ]);

        $invoiceAmountCurrency = $this->createMock(AdyenAmountCurrency::class);
        $invoiceAmountCurrency->expects($this->once())
            ->method('getAmount')
            ->willReturn(1000);
        $invoiceAmountCurrency->expects($this->once())
            ->method('getCurrencyCode')
            ->willReturn('EUR');

        $chargedCurrencyMock = $this->createMock(ChargedCurrency::class);
        $chargedCurrencyMock->method('getInvoiceAmountCurrency')->willReturn($invoiceAmountCurrency);

        $paymentMock = $this->createConfiguredMock(MagentoOrder\Payment::class, [
            'getEntityId' => 100
        ]);
        $orderMock = $this->createConfiguredMock(MagentoOrder::class, [
            'getPayment' => $paymentMock
        ]);

        $invoiceHelper = $this->createInvoiceHelper(
            null,
            null,
            null,
            null,
            null,
            $orderPaymentResourceModelMock,
            $adyenInvoiceCollectionMock,
            null,
            null,
            $chargedCurrencyMock
        );

        $invoiceMock = $this->createConfiguredMock(InvoiceModel::class, [
            'getGrandTotal' => 1000,
            'getOrderCurrencyCode' => 'EUR',
            'getOrder' => $orderMock,
        ]);

        $isFullInvoiceAmountManuallyCaptured = $invoiceHelper->isFullInvoiceAmountManuallyCaptured(
            $invoiceMock
        );

        $this->assertTrue($isFullInvoiceAmountManuallyCaptured);
    }

    public function testIsFullInvoiceAmountManuallyCapturedWithMixedCapture()
    {
        $adyenInvoiceCollectionMock = $this->createConfiguredMock(Collection::class, [
            'getAdyenInvoicesLinkedToMagentoInvoice' => [
                [
                    InvoiceInterface::STATUS => InvoiceInterface::STATUS_SUCCESSFUL,
                    InvoiceInterface::AMOUNT => 50
                ]
            ],
        ]);

        $orderPaymentResourceModelMock = $this->createConfiguredMock(OrderPaymentResourceModel::class, [
            'getLinkedAdyenOrderPayments' => [
                [
                    OrderPaymentInterface::AMOUNT => 14,
                    OrderPaymentInterface::CAPTURE_STATUS => OrderPaymentInterface::CAPTURE_STATUS_AUTO_CAPTURE
                ]
            ]
        ]);

        $invoiceAmountCurrency = $this->createMock(AdyenAmountCurrency::class);
        $invoiceAmountCurrency->expects($this->once())
            ->method('getAmount')
            ->willReturn(64);
        $invoiceAmountCurrency->expects($this->once())
            ->method('getCurrencyCode')
            ->willReturn('EUR');

        $chargedCurrencyMock = $this->createMock(ChargedCurrency::class);
        $chargedCurrencyMock->method('getInvoiceAmountCurrency')->willReturn($invoiceAmountCurrency);

        $paymentMock = $this->createConfiguredMock(MagentoOrder\Payment::class, [
            'getEntityId' => 100
        ]);
        $orderMock = $this->createConfiguredMock(MagentoOrder::class, [
            'getPayment' => $paymentMock
        ]);

        $invoiceHelper = $this->createInvoiceHelper(
            null,
            null,
            null,
            null,
            null,
            $orderPaymentResourceModelMock,
            $adyenInvoiceCollectionMock,
            null,
            null,
            $chargedCurrencyMock
        );

        $invoiceMock = $this->createConfiguredMock(InvoiceModel::class, [
            'getGrandTotal' => 64,
            'getOrderCurrencyCode' => 'EUR',
            'getOrder' => $orderMock,
        ]);

        $isFullInvoiceAmountManuallyCaptured = $invoiceHelper->isFullInvoiceAmountManuallyCaptured(
            $invoiceMock
        );

        $this->assertTrue($isFullInvoiceAmountManuallyCaptured);
    }

    /**
     * @throws AlreadyExistsException
     */
    public function testCreateInvoiceFromWebhook()
    {
        $adyenOrderPaymentId = 1000;
        $adyenInvoiceMockForFactory = $this->createConfiguredMock(AdyenInvoice::class, [
            'getAdyenPaymentOrderId' => $adyenOrderPaymentId,
            'getAmount' => 10.0
        ]);
        $adyenInvoiceFactoryMock = $this->createGeneratedMock(InvoiceFactory::class, ['create']);
        $adyenInvoiceFactoryMock->method('create')->willReturn($adyenInvoiceMockForFactory);

        // The captured amount must be added to the adyen_order_payment since InvoiceObserver skips paid invoices
        $adyenOrderPaymentMock = $this->createMock(Payment::class);
        $adyenOrderPaymentMock->method('getTotalCaptured')->willReturn(5.0);
        $adyenOrderPaymentMock->expects($this->once())->method('setTotalCaptured')->with(15.0);

        $adyenOrderPaymentRepositoryMock = $this->createMock(AdyenOrderPaymentRepositoryInterface::class);
        $adyenOrderPaymentRepositoryMock->expects($this->once())
            ->method('get')
            ->with($adyenOrderPaymentId)
            ->willReturn($adyenOrderPaymentMock);

        $orderPaymentResourceModelMock = $this->createConfiguredMock(OrderPaymentResourceModel::class, [
            'getOrderPaymentDetails' => [
                'entity_id' => $adyenOrderPaymentId
            ]
        ]);
        $orderPaymentResourceModelMock->expects($this->once())->method('save')->with($adyenOrderPaymentMock);

        $scopeConfigMock = $this->createConfiguredMock(ScopeConfigInterface::class, [
            'isSetFlag' => false
        ]);
        $contextMock = $this->createConfiguredMock(Context::class, [
            'getScopeConfig' => $scopeConfigMock
        ]);

        $invoiceMock = $this->createConfiguredMock(InvoiceModel::class, [
            'getId' => 1,
            'getOrder' => $this->createMock(Order::class)
        ]);
        $transactionMock = $this->createGeneratedMock(Transaction::class, ['addObject']);
        $transactionMock->method('addObject')->willReturn($invoiceMock);

        $invoiceHelper = $this->createInvoiceHelper(
            $contextMock,
            null,
            null,
            null,
            $adyenInvoiceFactoryMock,
            $orderPaymentResourceModelMock,
            null,
            null,
            $transactionMock,
            null,
            null,
            null,
            $adyenOrderPaymentRepositoryMock
        );

        $authorizationTransactionMock = $this->createGeneratedMock(
            PaymentTransaction::class,
            ['close'],
            ['getIsClosed']
        );
        $authorizationTransactionMock->method('getIsClosed')->willReturn(0);
        $authorizationTransactionMock->expects($this->once())->method('close');

        $orderPaymentMock = $this->createConfiguredMock(MagentoOrder\Payment::class, [
            'getMethod' => 'adyen_cc',
            'getOrder' => $this->createMock(Order::class),
            'getAuthorizationTransaction' => $authorizationTransactionMock
        ]);

        $orderMock = $this->createConfiguredMock(MagentoOrder::class, [
            'prepareInvoice' => $invoiceMock,
            'getPayment' => $orderPaymentMock,
            'getIncrementId' => '000000001'
        ]);

        $notificationMock = $this->createWebhook(
            'ADY00000000XY',
            'ADY00000000TX'
        );

        $adyenInvoice = $invoiceHelper->createInvoiceFromWebhook(
            $orderMock,
            $notificationMock
        );

        $this->assertInstanceOf(AdyenInvoice::class, $adyenInvoice);
    }

    public function testSendInvoiceMailCatchesException()
    {
        $invoiceSenderMock = $this->createMock(InvoiceSender::class);
        $invoiceModelMock = $this->createMock(InvoiceModel::class);

        $invoiceSenderMock
            ->expects($this->once())
            ->method('send')
            ->willThrowException(new Exception('Test Exception Message'));

        $invoiceHelper = $this->createInvoiceHelper(
            null,
            null,
            null,
            null,
            null,
            null,
            null,
            $invoiceSenderMock
        );

        $invoiceHelper->sendInvoiceMail($invoiceModelMock);
    }

    /**
     * @param null $contextMock
     * @param null $adyenLoggerMock
     * @param null $adyenDataHelperMock
     * @param null $invoiceRepositoryInterfaceMock
     * @param null $adyenInvoiceFactory
     * @param null $orderPaymentResourceModelMock
     * @param null $adyenInvoiceCollectionMock
     * @param null $invoiceSenderMock
     * @param null $transactionMock
     * @param null $chargedCurrencyMock
     * @param null $orderRepositoryMock
     * @param null $adyenInvoiceRepositoryMock
     * @param null $adyenOrderPaymentRepositoryMock
     * @return Invoice
     */
    protected function createInvoiceHelper(
        $contextMock = null,
        $adyenLoggerMock = null,
        $adyenDataHelperMock = null,
        $invoiceRepositoryInterfaceMock = null,
        $adyenInvoiceFactory = null,
        $orderPaymentResourceModelMock = null,
        $adyenInvoiceCollectionMock = null,
        $invoiceSenderMock = null,
        $transactionMock = null,
        $chargedCurrencyMock = null,
        $orderRepositoryMock = null,
        $adyenInvoiceRepositoryMock = null,
        $adyenOrderPaymentRepositoryMock = null
    ): Invoice {
        if (is_null($contextMock)) {
            $contextMock = $this->createMock(Context::class);
        }

        if (is_null($adyenLoggerMock)) {
            $adyenLoggerMock = $this->createMock(AdyenLogger::class);
        }

        if (is_null($adyenDataHelperMock)) {
            $adyenDataHelperMock = $this->createPartialMock(Data::class, []);
        }

        if (is_null($invoiceRepositoryInterfaceMock)) {
            $invoiceRepositoryInterfaceMock = $this->createMock(InvoiceRepositoryInterface::class);
        }

        if (is_null($adyenInvoiceFactory)) {
            $adyenInvoiceFactory = $this->createGeneratedMock(InvoiceFactory::class);
        }

        if (is_null($orderPaymentResourceModelMock)) {
            $orderPaymentResourceModelMock = $this->createMock(OrderPaymentResourceModel::class);
        }

        if (is_null($adyenInvoiceCollectionMock)) {
            $adyenInvoiceCollectionMock = $this->createMock(Collection::class);
        }

        if (is_null($invoiceSenderMock)) {
            $invoiceSenderMock = $this->createMock(InvoiceSender::class);
        }

        if (is_null($transactionMock)) {
            $transactionMock = $this->createGeneratedMock(Transaction::class);
        }

        if (is_null($chargedCurrencyMock)) {
            $chargedCurrencyMock = $this->createMock(ChargedCurrency::class);
        }

        if (is_null($orderRepositoryMock)) {
            $orderRepositoryMock = $this->createMock(OrderRepositoryInterface::class);
        }

        if (is_null($adyenInvoiceRepositoryMock)) {
            $adyenInvoiceRepositoryMock = $this->createMock(AdyenInvoiceRepositoryInterface::class);
        }

        if (is_null($adyenOrderPaymentRepositoryMock)) {
            $adyenOrderPaymentRepositoryMock = $this->createMock(AdyenOrderPaymentRepositoryInterface::class);
        }

        return new Invoice(
            $contextMock,
            $adyenLoggerMock,
            $adyenDataHelperMock,
            $invoiceRepositoryInterfaceMock,
            $adyenInvoiceFactory,
            $orderPaymentResourceModelMock,
            $adyenInvoiceCollectionMock,
            $invoiceSenderMock,
            $transactionMock,
            $chargedCurrencyMock,
            $orderRepositoryMock,
            $adyenInvoiceRepositoryMock,
            $adyenOrderPaymentRepositoryMock
        );
    }
}
