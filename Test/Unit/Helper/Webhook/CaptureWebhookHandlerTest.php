<?php

namespace Adyen\Payment\Test\Unit\Helper\Webhook;

use Adyen\Payment\Api\Repository\AdyenOrderPaymentRepositoryInterface;
use Adyen\Payment\Helper\Webhook\CaptureWebhookHandler;
use Adyen\Payment\Helper\Invoice;
use Adyen\Payment\Helper\Order;
use Adyen\Payment\Helper\PaymentMethods;
use Adyen\Payment\Logger\AdyenLogger;
use Adyen\Payment\Model\Notification;
use Adyen\Payment\Helper\AdyenOrderPayment;
use Magento\Sales\Api\InvoiceRepositoryInterface;
use Magento\Sales\Model\Order as MagentoOrder;
use Adyen\Payment\Model\Invoice as AdyenInvoice;
use Adyen\Payment\Test\Unit\AbstractAdyenTestCase;
use Adyen\Payment\Model\Order\Payment;
use Adyen\Webhook\PaymentStates;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;

#[AllowMockObjectsWithoutExpectations]
class CaptureWebhookHandlerTest extends AbstractAdyenTestCase
{
    protected CaptureWebhookHandler $captureWebhookHandler;
    private MagentoOrder|MockObject $order;
    private Notification|MockObject $notification;

    protected function setUp(): void
    {
        parent::setUp();

        // Initialize the CaptureWebhookHandler with mock dependencies.
        $this->captureWebhookHandler = $this->createCaptureWebhookHandler();
        $this->order = $this->createOrder();
        $this->notification = $this->createWebhook();
        $this->notification->method('getEventCode')->willReturn('CAPTURE');
        $this->notification->method('getAmountValue')->willReturn(500); // Partial capture amount
        $this->notification->method('getOriginalReference')->willReturn('original_reference');
        $this->notification->method('getPspreference')->willReturn('ABCD1234GHJK5678');
        $this->notification->method('getPaymentMethod')->willReturn('ADYEN_CC');
    }

    private function createCaptureWebhookHandler(
        $invoiceHelper = null,
        $adyenOrderPaymentHelper = null,
        $adyenLogger = null,
        $orderHelper = null,
        $paymentMethodsHelper = null,
        $adyenOrderPaymentRepositoryMock = null
    ): CaptureWebhookHandler
    {
        if ($invoiceHelper == null) {
            $invoiceHelper = $this->createMockWithMethods(
                Invoice::class,
                ['handleCaptureWebhook', 'handleFailedCaptureWebhook'],
                []
            );
        }
        if ($adyenOrderPaymentHelper == null) {
            $adyenOrderPaymentHelper = $this->createMockWithMethods(
                AdyenOrderPayment::class,
                ['refreshPaymentCaptureStatus', 'isAutoCaptured'],
                []
            );
        }
        if ($adyenLogger == null) {
            $adyenLogger = $this->createGeneratedMock(AdyenLogger::class, ['addAdyenNotification', 'getInvoiceContext']);
        }
        if ($orderHelper == null) {
            $orderHelper = $this->createGeneratedMock(Order::class, ['fetchOrderByIncrementId', 'finalizeOrder']);
        }
        if ($paymentMethodsHelper == null) {
            $paymentMethodsHelper = $this->createGeneratedMock(PaymentMethods::class);
        }
        if ($adyenOrderPaymentRepositoryMock == null) {
            $adyenOrderPaymentRepositoryMock = $this->createGeneratedMock(AdyenOrderPaymentRepositoryInterface::class);
        }

        return new CaptureWebhookHandler(
            $invoiceHelper,
            $adyenOrderPaymentHelper,
            $adyenLogger,
            $orderHelper,
            $paymentMethodsHelper,
            $adyenOrderPaymentRepositoryMock
        );
    }

    public function testHandleWebhookWithAutoCapture()
    {
        $this->notification->method('isSuccessful')->willReturn(true);

        // Mock the paymentMethodsHelper to return true for isAutoCapture
        $paymentMethodsHelperMock = $this->createMock(PaymentMethods::class);
        $paymentMethodsHelperMock->method('isAutoCapture')->willReturn(true);

        $adyenLoggerMock = $this->createMock(AdyenLogger::class);
        $adyenLoggerMock->expects($this->once())->method('addAdyenNotification');

        $this->captureWebhookHandler = $this->createCaptureWebhookHandler(
            null,
            null,
            $adyenLoggerMock,
            null,
            $paymentMethodsHelperMock
        );

        // Test handleWebhook method
        $result = $this->captureWebhookHandler->handleWebhook($this->order, $this->notification, 'paid');

        // Assert that the order is not modified
        $this->assertSame($this->order, $result);
    }

    public function testHandleWebhookWithoutAutoCapture()
    {
        $adyenOrderPaymentId = 123;
        $invoiceId = 456;

        // Mock methods
        $adyenInvoice = $this->createConfiguredMock(
            AdyenInvoice::class,
            ['getAdyenPaymentOrderId' => $adyenOrderPaymentId, 'getInvoiceId' => $invoiceId]
        );
        $magentoInvoice = $this->createMock(MagentoOrder\Invoice::class);

        // Mock the paymentMethodsHelper to return false for isAutoCapture
        $paymentMethodsHelperMock = $this->createMockWithMethods(PaymentMethods::class, ['isAutoCapture'], []);
        $paymentMethodsHelperMock->method('isAutoCapture')->willReturn(false);

        $orderMock = $this->createMock(MagentoOrder::class);

        $this->notification->method('isSuccessful')->willReturn(true);

        // Set up expectations on the invoiceHelperMock
        $invoiceHelperMock = $this->createMockWithMethods(
            Invoice::class,
            ['handleCaptureWebhook', 'handleFailedCaptureWebhook'],
            []
        );
        $invoiceHelperMock->expects($this->once())->method('handleCaptureWebhook')->willReturn([
            $adyenInvoice,
            $magentoInvoice,
            $orderMock
        ]);
        $invoiceHelperMock->expects($this->never())->method('handleFailedCaptureWebhook');

        // Set up a partial mock of orderHelper to expect a call to fetchOrderByIncrementId
        $orderHelperMock = $this->createGeneratedMock(Order::class, [
            'fetchOrderByIncrementId',
            'finalizeOrder'
        ]);
        $orderHelperMock->expects($this->once())
            ->method('finalizeOrder')
            ->with($this->order, $this->notification)
            ->willReturn($this->order);

        $adyenOrderPaymentMock = $this->createMock(Payment::class);

        $adyenOrderPaymentRepositoryMock =
            $this->createMock(AdyenOrderPaymentRepositoryInterface::class);
        $adyenOrderPaymentRepositoryMock->expects($this->once())
            ->method('get')
            ->with($adyenOrderPaymentId)
            ->willReturn($adyenOrderPaymentMock);

        $adyenOrderPaymentHelperMock = $this->createMock(AdyenOrderPayment::class);

        $adyenOrderPaymentHelperMock->expects($this->once())
            ->method('refreshPaymentCaptureStatus')
            ->with($adyenOrderPaymentMock, $this->notification->getAmountCurrency());

        $this->captureWebhookHandler = $this->createCaptureWebhookHandler(
            $invoiceHelperMock,
            $adyenOrderPaymentHelperMock,
            null,
            $orderHelperMock,
            $paymentMethodsHelperMock,
            $adyenOrderPaymentRepositoryMock
        );

        // Test handleWebhook method
        $result = $this->captureWebhookHandler->handleWebhook($this->order, $this->notification, 'paid');

        // Assert that the order is finalized
        $this->assertEqualsCanonicalizing($this->order, $result);
    }

    public function testHandleWebhookWithPersistedAutoCaptureStatus()
    {
        $notification = $this->createWebhook('original_reference', 'ABCD1234GHJK5678');
        $notification->method('isSuccessful')->willReturn(true);

        $adyenOrderPaymentHelperMock = $this->createMock(AdyenOrderPayment::class);
        $adyenOrderPaymentHelperMock->expects($this->once())
            ->method('isAutoCaptured')
            ->with($this->order, 'original_reference')
            ->willReturn(true);
        $adyenOrderPaymentHelperMock->expects($this->never())->method('refreshPaymentCaptureStatus');

        $paymentMethodsHelperMock = $this->createMock(PaymentMethods::class);
        $paymentMethodsHelperMock->expects($this->never())->method('isAutoCapture');

        $invoiceHelperMock = $this->createMock(Invoice::class);
        $invoiceHelperMock->expects($this->never())->method('handleCaptureWebhook');

        $this->captureWebhookHandler = $this->createCaptureWebhookHandler(
            $invoiceHelperMock,
            $adyenOrderPaymentHelperMock,
            null,
            null,
            $paymentMethodsHelperMock
        );

        $result = $this->captureWebhookHandler->handleWebhook($this->order, $notification, 'paid');

        $this->assertSame($this->order, $result);
    }

    /**
     * The configured capture mode is auto capture, but the payment has been persisted as manual capture
     * (e.g. capture delay enforced by case management). The capture webhook should finalize the order.
     */
    public function testHandleWebhookWithPersistedManualCaptureStatus()
    {
        $adyenOrderPaymentId = 123;
        $adyenInvoice = $this->createConfiguredMock(
            AdyenInvoice::class,
            ['getAdyenPaymentOrderId' => $adyenOrderPaymentId, 'getInvoiceId' => 456]
        );
        $magentoInvoice = $this->createMock(MagentoOrder\Invoice::class);

        $this->notification->method('isSuccessful')->willReturn(true);

        $paymentMethodsHelperMock = $this->createMock(PaymentMethods::class);
        $paymentMethodsHelperMock->method('isAutoCapture')->willReturn(true);

        $invoiceHelperMock = $this->createMock(Invoice::class);
        $invoiceHelperMock->expects($this->once())
            ->method('handleCaptureWebhook')
            ->willReturn([$adyenInvoice, $magentoInvoice, $this->order]);

        $adyenOrderPaymentMock = $this->createMock(Payment::class);
        $adyenOrderPaymentRepositoryMock = $this->createMock(AdyenOrderPaymentRepositoryInterface::class);
        $adyenOrderPaymentRepositoryMock->method('get')->with($adyenOrderPaymentId)->willReturn($adyenOrderPaymentMock);

        $adyenOrderPaymentHelperMock = $this->createMock(AdyenOrderPayment::class);
        $adyenOrderPaymentHelperMock->method('isAutoCaptured')->willReturn(false);
        $adyenOrderPaymentHelperMock->expects($this->once())->method('refreshPaymentCaptureStatus');

        $orderHelperMock = $this->createMock(Order::class);
        $orderHelperMock->expects($this->once())
            ->method('finalizeOrder')
            ->with($this->order, $this->notification)
            ->willReturn($this->order);

        $this->captureWebhookHandler = $this->createCaptureWebhookHandler(
            $invoiceHelperMock,
            $adyenOrderPaymentHelperMock,
            null,
            $orderHelperMock,
            $paymentMethodsHelperMock,
            $adyenOrderPaymentRepositoryMock
        );

        $result = $this->captureWebhookHandler->handleWebhook($this->order, $this->notification, 'paid');

        $this->assertSame($this->order, $result);
    }

    public static function unsuccessfulCaptureTransitionStateDataProvider(): array
    {
        return [
            'complete order' => [PaymentStates::STATE_PAID],
            'processing order' => [PaymentStates::STATE_IN_PROGRESS]
        ];
    }

    #[DataProvider('unsuccessfulCaptureTransitionStateDataProvider')]
    public function testHandleWebhookUnsuccessfulCapture(string $transitionState)
    {
        $this->notification->method('isSuccessful')->willReturn(false);

        $paymentMethodsHelperMock = $this->createMockWithMethods(PaymentMethods::class, ['isAutoCapture'], []);
        $paymentMethodsHelperMock->method('isAutoCapture')->willReturn(false);

        $invoiceHelperMock = $this->createMockWithMethods(
            Invoice::class,
            ['handleCaptureWebhook', 'handleFailedCaptureWebhook'],
            []
        );
        $invoiceHelperMock->expects($this->never())->method('handleCaptureWebhook');
        $invoiceHelperMock->expects($this->once())
            ->method('handleFailedCaptureWebhook')
            ->with($this->order, $this->notification);

        $orderHelperMock = $this->createGeneratedMock(Order::class, ['fetchOrderByIncrementId', 'finalizeOrder']);
        $orderHelperMock->expects($this->never())->method('finalizeOrder');

        $adyenLoggerMock = $this->createMock(AdyenLogger::class);
        $adyenLoggerMock->expects($this->once())->method('addAdyenNotification');

        $this->captureWebhookHandler = $this->createCaptureWebhookHandler(
            $invoiceHelperMock,
            null,
            $adyenLoggerMock,
            $orderHelperMock,
            $paymentMethodsHelperMock
        );

        $result = $this->captureWebhookHandler->handleWebhook($this->order, $this->notification, $transitionState);

        $this->assertSame($this->order, $result);
    }

    public function testHandleWebhookTransitionNotPaid()
    {
        $this->notification->method('isSuccessful')->willReturn(true);

        // Test handleWebhook method with transition state different from "PAID"
        $result = $this->captureWebhookHandler->handleWebhook($this->order, $this->notification, 'NOT_PAID');

        // Assert that the order is not modified
        $this->assertEqualsCanonicalizing($this->order, $result);
    }
}
