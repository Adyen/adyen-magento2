<?php

namespace Adyen\Payment\Test\Unit\Helper\Webhook;

use Adyen\Payment\Helper\Webhook\CancelOrRefundWebhookHandler;
use Adyen\Payment\Model\CleanupAdditionalInformation;
use Adyen\Payment\Model\Notification;
use Adyen\Payment\Test\Unit\AbstractAdyenTestCase;
use Adyen\Payment\Helper\Order as OrderHelper;
use Adyen\Payment\Logger\AdyenLogger;
use Adyen\Webhook\PaymentStates;
use Magento\Framework\Serialize\SerializerInterface;
use Magento\Quote\Api\Data\PaymentInterface;
use Magento\Sales\Model\Order;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;

#[AllowMockObjectsWithoutExpectations]
class CancelOrRefundWebhookHandlerTest extends AbstractAdyenTestCase
{
    protected $webhookHandler;
    protected $adyenLoggerMock;
    protected $serializerMock;
    protected $orderMock;

    // Set up before each test
    protected function setUp(): void
    {
        $this->orderMock = $this->getMockBuilder(Order::class)
            ->disableOriginalConstructor()
            ->getMock();

        $this->adyenLoggerMock = $this->createMock(AdyenLogger::class);
    }

    public function testHandleWebhookWithCancel(){
        $notificationMock = $this->createConfiguredMock(Notification::class, ['isSuccessful' => true]);
        $orderId = 123;

        $paymentMock = $this->createMock(Order\Payment::class);

        $this->orderMock->method('getIncrementId')->willReturn($orderId);
        $this->orderMock->method('isCanceled')->willReturn(false);
        $this->orderMock->method('getState')->willReturn(Order::STATE_NEW);
        $this->orderMock->method('canCancel')->willReturn(true);
        $this->orderMock->method('getPayment')->willReturn($paymentMock);

        $this->adyenLoggerMock->expects($this->once())
            ->method('addAdyenNotification')
            ->with(
                sprintf('Attempting to cancel order %s', $orderId),
                [
                    'pspReference' => $notificationMock->getPspreference(),
                    'merchantReference' => $notificationMock->getMerchantReference()
                ]
            );

        $webhookHandler = $this->createCancelOrRefundWebhookHandler($this->adyenLoggerMock,null,null);

        $transitionState = PaymentStates::STATE_NEW;

        $resultOrder = $webhookHandler->handleWebhook($this->orderMock, $notificationMock, $transitionState);

        $this->assertInstanceOf(Order::class, $resultOrder);
    }

    public function testHandleWebhookWithRefund()
    {
        $notificationMock = $this->createConfiguredMock(Notification::class, ['isSuccessful' => true]);
        $orderId = 123;

        $paymentMock = $this->createMock(Order\Payment::class);

        $this->orderMock->method('getIncrementId')->willReturn($orderId);
        $this->orderMock->method('isCanceled')->willReturn(false);
        $this->orderMock->method('getState')->willReturn(Order::STATE_NEW);
        $this->orderMock->method('canCancel')->willReturn(false);
        $this->orderMock->method('canHold')->willReturn(false);
        $this->orderMock->method('getPayment')->willReturn($paymentMock);

        $this->adyenLoggerMock->expects($this->once())
            ->method('addAdyenNotification')
            ->with(
                sprintf('Attempting to refund order %s', $orderId),
                [
                    'pspReference' => $notificationMock->getPspreference(),
                    'merchantReference' => $notificationMock->getMerchantReference()
                ]
            );
        $webhookHandler = $this->createCancelOrRefundWebhookHandler($this->adyenLoggerMock,null,null);

        $transitionState = PaymentStates::STATE_PAID;

        $resultOrder = $webhookHandler->handleWebhook($this->orderMock, $notificationMock, $transitionState);

        $this->assertInstanceOf(Order::class, $resultOrder);
    }

    public function testHandleWebhookWithMissingModificationAction()
    {
        // Prepare the necessary data for the test
        $notificationMock =  $this->createConfiguredMock(Notification::class, [
            'getAdditionalData' => '',
            'isSuccessful' => true
        ]);
        $orderId = 123; // Replace with the actual order ID for the test

        $this->orderMock = $this->createOrder();
        $this->orderMock->method('getIncrementId')->willReturn($orderId);
        $this->orderMock->method('isCanceled')->willReturn(false);
        $this->orderMock->method('getState')->willReturn(Order::STATE_NEW);
        $this->orderMock->method('canCancel')->willReturn(true);

        $webhookHandler = $this->createCancelOrRefundWebhookHandler();

        $transitionState = PaymentStates::STATE_NEW;

        // Call the handleWebhook method with the mock data (no modification.action in the additional data)
        $resultOrder = $webhookHandler->handleWebhook($this->orderMock, $notificationMock, $transitionState);

        // Add assertions to verify the expected behavior of the handler
        $this->assertInstanceOf(Order::class, $resultOrder);

    }

    public function testHandleWebhookWithOrderAlreadyCanceled()
    {
        $notificationMock = $this->createConfiguredMock(Notification::class, ['isSuccessful' => true]);
        $orderId = 123;

        $paymentMock = $this->createMock(Order\Payment::class);

        $this->orderMock->method('getIncrementId')->willReturn($orderId);
        $this->orderMock->method('isCanceled')->willReturn(true);
        $this->orderMock->method('getState')->willReturn(Order::STATE_NEW);
        $this->orderMock->method('canCancel')->willReturn(false);
        $this->orderMock->method('getPayment')->willReturn($paymentMock);

        $this->adyenLoggerMock->expects($this->once())
            ->method('addAdyenNotification')
            ->with(
                sprintf('Order %s is already cancelled or held, so do nothing', $orderId),
                [
                    'pspReference' => $notificationMock->getPspreference(),
                    'merchantReference' => $notificationMock->getMerchantReference()
                ]
            );

        $webhookHandler = $this->createCancelOrRefundWebhookHandler($this->adyenLoggerMock);

        $transitionState = PaymentStates::STATE_CANCELLED;

        $resultOrder = $webhookHandler->handleWebhook($this->orderMock, $notificationMock, $transitionState);

        $this->assertInstanceOf(Order::class, $resultOrder);
    }

    public static function modificationActionDataProvider(): array
    {
        return [
            'cancel' => ['cancel', 'holdCancelOrder', 'refundOrder'],
            'refund' => ['refund', 'refundOrder', 'holdCancelOrder']
        ];
    }

    #[DataProvider('modificationActionDataProvider')]
    public function testHandleWebhookWithModificationAction(
        string $modificationAction,
        string $expectedMethod,
        string $unexpectedMethod
    ) {
        $notificationMock = $this->createConfiguredMock(Notification::class, [
            'getAdditionalData' => json_encode(['modification.action' => $modificationAction]),
            'isSuccessful' => true
        ]);
        $serializerMock = $this->createConfiguredMock(SerializerInterface::class, [
            'unserialize' => ['modification.action' => $modificationAction]
        ]);
        $this->orderMock->method('getPayment')->willReturn($this->createMock(Order\Payment::class));

        $orderHelperMock = $this->createMock(OrderHelper::class);
        $orderHelperMock->expects($this->once())->method($expectedMethod)->willReturn($this->orderMock);
        $orderHelperMock->expects($this->never())->method($unexpectedMethod);
        $orderHelperMock->expects($this->never())->method('addModificationFailedNotice');

        $webhookHandler = $this->createCancelOrRefundWebhookHandler(null, $serializerMock, $orderHelperMock);
        $webhookHandler->handleWebhook($this->orderMock, $notificationMock, PaymentStates::STATE_REFUNDED);
    }

    public static function unsuccessfulWebhookDataProvider(): array
    {
        return [
            'cancel, order can be cancelled' => [['modification.action' => 'cancel'], true],
            'refund, order can not be cancelled' => [['modification.action' => 'refund'], false],
            'no modification action, order can be cancelled' => [[], true],
            'no modification action, order can not be cancelled' => [[], false]
        ];
    }

    #[DataProvider('unsuccessfulWebhookDataProvider')]
    public function testHandleUnsuccessfulWebhook(array $additionalData, bool $canCancel)
    {
        $notificationMock = $this->createConfiguredMock(Notification::class, [
            'getAdditionalData' => json_encode($additionalData),
            'isSuccessful' => false
        ]);
        $serializerMock = $this->createConfiguredMock(SerializerInterface::class, [
            'unserialize' => $additionalData
        ]);

        $this->orderMock->method('canCancel')->willReturn($canCancel);
        $this->orderMock->method('getPayment')->willReturn($this->createMock(Order\Payment::class));

        $orderHelperMock = $this->createMock(OrderHelper::class);
        $orderHelperMock->expects($this->never())->method('holdCancelOrder');
        $orderHelperMock->expects($this->never())->method('refundOrder');
        $orderHelperMock->expects($this->once())
            ->method('addModificationFailedNotice')
            ->with($this->orderMock, $notificationMock);

        $cleanupAdditionalInformationMock = $this->createMock(CleanupAdditionalInformation::class);
        $cleanupAdditionalInformationMock->expects($this->never())->method('execute');

        $webhookHandler = $this->createCancelOrRefundWebhookHandler(
            null,
            $serializerMock,
            $orderHelperMock,
            $cleanupAdditionalInformationMock
        );

        $resultOrder = $webhookHandler->handleWebhook(
            $this->orderMock,
            $notificationMock,
            PaymentStates::STATE_PAID
        );

        $this->assertSame($this->orderMock, $resultOrder);
    }

    protected function createCancelOrRefundWebhookHandler(
        $mockAdyenLogger = null,
        $mockSerializer = null,
        $mockOrderHelper = null,
        $cleanupAdditionalInformation = null

    ): CancelOrRefundWebhookHandler
    {
        if (is_null($mockAdyenLogger)) {
            $mockAdyenLogger = $this->createMock(AdyenLogger::class);
        }
        if (is_null($mockSerializer)) {
            $mockSerializer = $this->createMock(SerializerInterface::class);
        }
        if (is_null($mockOrderHelper)) {
            $mockOrderHelper = $this->createMock(OrderHelper::class);
        }
        if (is_null($cleanupAdditionalInformation)) {
            $cleanupAdditionalInformation = $this->createMock(CleanupAdditionalInformation::class);
        }

        return new CancelOrRefundWebhookHandler(
            $mockAdyenLogger,
            $mockSerializer,
            $mockOrderHelper,
            $cleanupAdditionalInformation
        );
    }

}
