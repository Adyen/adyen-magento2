<?php declare(strict_types=1);

/**
 * Adyen Payment module (https://www.adyen.com/)
 *
 * Copyright (c) 2023 Adyen N.V. (https://www.adyen.com/)
 * See LICENSE.txt for license details.
 *
 * Author: Adyen <magento@adyen.com>
 */

namespace Adyen\Payment\Test\Unit\Helper;

use Adyen\AdyenException;
use Adyen\Payment\Api\Data\NotificationInterface;
use Adyen\Payment\Api\Repository\AdyenCreditmemoRepositoryInterface;
use Adyen\Payment\Helper\AdyenOrderPayment;
use Adyen\Payment\Helper\ChargedCurrency;
use Adyen\Payment\Helper\Config;
use Adyen\Payment\Helper\Creditmemo as AdyenCreditmemoHelper;
use Adyen\Payment\Helper\Data;
use Adyen\Payment\Helper\Order;
use Adyen\Payment\Helper\PaymentMethods;
use Adyen\Payment\Helper\Webhook\RefundWebhookHandler;
use Adyen\Payment\Model\AdyenAmountCurrency;
use Adyen\Payment\Model\Creditmemo as AdyenCreditmemo;
use Adyen\Payment\Model\CreditmemoFactory;
use Adyen\Payment\Model\ResourceModel\Order\Payment as OrderPaymentResource;
use Adyen\Webhook\Notification as WebhookNotification;
use Adyen\Webhook\PaymentStates;
use Adyen\Webhook\Processor\ProcessorFactory;
use Adyen\Payment\Api\Data\CreditmemoInterface;
use Adyen\Payment\Model\Notification;
use Adyen\Payment\Model\ResourceModel\Order\Payment\CollectionFactory as OrderPaymentCollectionFactory;
use Adyen\Payment\Logger\AdyenLogger;
use Adyen\Payment\Test\Unit\AbstractAdyenTestCase;
use Magento\Framework\Api\SearchCriteriaBuilder;
use Magento\Framework\App\Helper\Context;
use Magento\Framework\DB\TransactionFactory;
use Magento\Framework\Notification\NotifierPool;
use Magento\Sales\Api\Data\OrderInterface;
use Magento\Sales\Model\Order as MagentoOrder;
use Magento\Sales\Model\Order\Email\Sender\OrderSender;
use Magento\Sales\Model\Order\Payment;
use Magento\Sales\Model\Order\Payment\Transaction;
use Magento\Sales\Model\Order\Payment\Transaction\Builder;
use Magento\Sales\Model\Order\Shipment;
use Magento\Sales\Model\Order\Status\HistoryFactory;
use Magento\Sales\Model\OrderRepository;
use Magento\Sales\Model\ResourceModel\Order\Status\CollectionFactory as OrderStatusCollectionFactory;
use Magento\Sales\Api\Data\TransactionInterface;
use Magento\Sales\Model\Service\OrderService;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;

#[AllowMockObjectsWithoutExpectations]
class OrderTest extends AbstractAdyenTestCase
{
    public function testFinalizeOrderFinalized()
    {
        $dataHelper = $this->createConfiguredMock(Data::class, ['formatAmount' => 'EUR123']);
        $adyenPaymentOrderHelper = $this->createConfiguredMock(AdyenOrderPayment::class, ['isFullAmountFinalized' => true]);
        $configHelper = $this->createConfiguredMock(Config::class, ['getConfigData' => 'payment_authorized']);
        $chargedCurrency = $this->createConfiguredMock(ChargedCurrency::class, [
            'getOrderAmountCurrency' => new AdyenAmountCurrency(1000, 'EUR')
        ]);

        $orderHelper = $this->createOrderHelper(
            $this->createOrderStatusCollection(MagentoOrder::STATE_PROCESSING),
            $configHelper,
            $adyenPaymentOrderHelper,
            $chargedCurrency,
            $dataHelper
        );

        $order = $this->createOrder('testStatus');
        $notification = $this->createWebhook();

        $order->expects($this->once())->method('setState')->with(MagentoOrder::STATE_PROCESSING);
        $orderHelper->finalizeOrder($order, $notification);
    }

    public function testFinalizeOrderPartialPayment()
    {
        $dataHelper = $this->createConfiguredMock(Data::class, ['formatAmount' => 'EUR123']);
        $chargedCurrency = $this->createConfiguredMock(ChargedCurrency::class, [
            'getOrderAmountCurrency' => new AdyenAmountCurrency(1000, 'EUR')
        ]);
        $adyenPaymentOrderHelper = $this->createConfiguredMock(AdyenOrderPayment::class, [
            'isFullAmountFinalized' => false
        ]);
        $configHelper = $this->createConfiguredMock(Config::class, [
            'getConfigData' => 'payment_authorized'
        ]);

        $orderHelper = $this->createOrderHelper(
            $this->createOrderStatusCollection(MagentoOrder::STATE_PROCESSING),
            $configHelper,
            $adyenPaymentOrderHelper,
            $chargedCurrency,
            $dataHelper
        );

        $order = $this->createOrder('testStatus');
        $notification = $this->createWebhook();

        $order->expects($this->never())->method('setState')->with(MagentoOrder::STATE_PROCESSING);
        $orderHelper->finalizeOrder($order, $notification);
    }

    public function testHoldCancelOrderCancel()
    {
        $configHelper = $this->createConfiguredMock(Config::class, [
            'getConfigData' => 'payment_cancelled',
            'getNotificationsCanCancel' => true
        ]);

        $orderHelper = $this->createOrderHelper(
            $this->createOrderStatusCollection(MagentoOrder::STATE_PROCESSING),
            $configHelper,
        );

        $order = $this->createOrder('testStatus');
        $order->method('hasInvoices')->willReturn(false);
        $order->method('canCancel')->willReturn(true);

        $order->expects($this->once())->method('cancel');
        $orderHelper->holdCancelOrder($order, false);
    }

    public function testHoldCancelOrderHold()
    {
        $configHelper = $this->createConfiguredMock(Config::class, [
            'getConfigData' => MagentoOrder::STATE_HOLDED,
            'getNotificationsCanCancel' => true
        ]);

        $orderHelper = $this->createOrderHelper(
            $this->createOrderStatusCollection(MagentoOrder::STATE_PROCESSING),
            $configHelper,
        );

        $order = $this->createOrder('testStatus');
        $order->method('hasInvoices')->willReturn(false);
        $order->method('canHold')->willReturn(true);

        $order->expects($this->once())->method('hold');
        $orderHelper->holdCancelOrder($order, false);
    }

    public function testHoldCancelOrderNotCancellable()
    {
        $configHelper = $this->createConfiguredMock(Config::class, [
            'getConfigData' => 'payment_cancelled',
            'getNotificationsCanCancel' => true
        ]);

        $orderHelper = $this->createOrderHelper(
            $this->createOrderStatusCollection(MagentoOrder::STATE_PROCESSING),
            $configHelper,
        );

        $order = $this->createOrder('testStatus');
        $order->method('hasInvoices')->willReturn(true);

        $order->expects($this->never())->method('cancel');
        $order->expects($this->never())->method('hold');
        $orderHelper->holdCancelOrder($order, false);
    }

    public static function voidNotificationDataProvider(): array
    {
        return [
            'open authorisation transaction' => [true, false, true],
            'closed authorisation transaction' => [true, true, false],
            'no authorisation transaction' => [false, false, false]
        ];
    }

    #[DataProvider('voidNotificationDataProvider')]
    public function testHoldCancelOrderCancelRegistersVoidNotification(
        bool $hasAuthorisationTransaction,
        bool $isAuthorisationTransactionClosed,
        bool $shouldRegisterVoid
    ) {
        $configHelper = $this->createConfiguredMock(Config::class, [
            'getConfigData' => 'payment_cancelled',
            'getNotificationsCanCancel' => true
        ]);

        $orderHelper = $this->createOrderHelper(
            $this->createOrderStatusCollection(MagentoOrder::STATE_PROCESSING),
            $configHelper,
        );

        $authorisationTransaction = $hasAuthorisationTransaction
            ? $this->createConfiguredMock(Transaction::class, ['getIsClosed' => $isAuthorisationTransactionClosed])
            : false;

        $paymentMock = $this->createMock(Payment::class);
        $paymentMock->method('getAuthorizationTransaction')->willReturn($authorisationTransaction);
        $paymentMock->expects($this->never())->method('canVoid');

        $order = $this->createMock(MagentoOrder::class);
        $order->method('getPayment')->willReturn($paymentMock);
        $order->method('hasInvoices')->willReturn(false);
        $order->method('canCancel')->willReturn(true);

        $calls = [];
        $paymentMock->expects($shouldRegisterVoid ? $this->once() : $this->never())
            ->method('registerVoidNotification')
            ->willReturnCallback(function () use (&$calls, $paymentMock) {
                $calls[] = 'registerVoidNotification';
                return $paymentMock;
            });
        $order->expects($this->once())
            ->method('cancel')
            ->willReturnCallback(function () use (&$calls, $order) {
                $calls[] = 'cancel';
                return $order;
            });

        $orderHelper->holdCancelOrder($order, true);

        $this->assertSame($shouldRegisterVoid ? ['registerVoidNotification', 'cancel'] : ['cancel'], $calls);
    }

    public function testHoldCancelOrderHoldDoesNotRegisterVoidNotification()
    {
        $configHelper = $this->createConfiguredMock(Config::class, [
            'getConfigData' => MagentoOrder::STATE_HOLDED,
            'getNotificationsCanCancel' => true
        ]);

        $orderHelper = $this->createOrderHelper(
            $this->createOrderStatusCollection(MagentoOrder::STATE_PROCESSING),
            $configHelper,
        );

        $paymentMock = $this->createMock(Payment::class);
        $paymentMock->method('getAuthorizationTransaction')
            ->willReturn($this->createConfiguredMock(Transaction::class, ['getIsClosed' => false]));
        $paymentMock->expects($this->never())->method('registerVoidNotification');

        $order = $this->createMock(MagentoOrder::class);
        $order->method('getPayment')->willReturn($paymentMock);
        $order->method('hasInvoices')->willReturn(false);
        $order->method('canHold')->willReturn(true);
        $order->expects($this->once())->method('hold');

        $orderHelper->holdCancelOrder($order, true);
    }

    public function testHoldCancelOrderNotConfigurableToCancel()
    {
        $storeId = 1;
        $configHelper = $this->createMock(Config::class);
        $configHelper->method('getNotificationsCanCancel')
            ->with($storeId)
            ->willReturn(false);

        $adyenLoggerMock = $this->createMock(AdyenLogger::class);
        $adyenLoggerMock->expects($this->once())
            ->method('addAdyenNotification')
            ->with(
                $this->stringContains('Order cannot be cancelled based on the plugin configuration'),
                $this->arrayHasKey('pspReference')
            );

        $paymentMock = $this->createMock(Payment::class);
        $paymentMock->method('getData')->willReturnMap([
            ['adyen_psp_reference', null, 'test_psp_reference'],
            ['entity_id', null, 'test_entity_id']
        ]);

        $orderMock = $this->createMock(MagentoOrder::class);
        $orderMock->method('getStoreId')->willReturn($storeId);
        $orderMock->method('getPayment')->willReturn($paymentMock);
        $orderMock->expects($this->never())->method('cancel');
        $orderMock->expects($this->never())->method('hold');

        $orderHelper = $this->createOrderHelper(
            null,
            $configHelper,
            null,
            null,
            null,
            null,
            null,
            $adyenLoggerMock
        );

        $result = $orderHelper->holdCancelOrder($orderMock, false);

        $this->assertSame($orderMock, $result);
    }

    public function testRefundOrderSuccessful()
    {
        $dataHelper = $this->createPartialMock(Data::class, []);

        $adyenOrderPaymentHelper = $this->createMock(AdyenOrderPayment::class);
        $adyenOrderPaymentHelper->expects($this->once())->method('refundAdyenOrderPayment');

        $adyenCreditmemoHelper = $this->createMock(AdyenCreditmemoHelper::class);
        $adyenCreditMemo = $this->createMock(CreditmemoInterface::class);
        $adyenCreditmemoHelper->expects($this->once())
            ->method('createAdyenCreditMemo')
            ->willReturn($adyenCreditMemo);
        $adyenCreditmemoHelper->expects($this->once())
            ->method('updateAdyenCreditmemosStatus')
            ->with($adyenCreditMemo, CreditmemoInterface::COMPLETED_STATUS);

        $orderHelper = $this->createOrderHelper(
            null,
            null,
            $adyenOrderPaymentHelper,
            null,
            $dataHelper,
            $this->createAdyenOrderPaymentCollection(1),
            null,
            null,
            null,
            null,
            null,
            null,
            null,
            null,
            $adyenCreditmemoHelper
        );

        $orderPaymentReturnMock = $this->createConfiguredMock(Payment::class, [
            'getCreditmemo' => $this->createMock(MagentoOrder\Creditmemo::class)
        ]);
        $orderPaymentMock = $this->createConfiguredMock(Payment::class, [
            'registerRefundNotification' => $orderPaymentReturnMock
        ]);
        $orderConfigMock = $this->createConfiguredMock(MagentoOrder\Config::class, [
            'getStateDefaultStatus' => MagentoOrder::STATE_CLOSED
        ]);
        $order = $this->createConfiguredMock(MagentoOrder::class, [
            'getPayment' => $orderPaymentMock,
            'getConfig' => $orderConfigMock,
            'canCreditmemo' => true
        ]);

        $notification = $this->createWebhook('123-refund', '123-pspref');
        $orderHelper->refundOrder($order, $notification);
    }

    public function testRefundOrderWhenCreditmemoCannotBeCreated()
    {
        $adyenOrderPaymentHelper = $this->createMock(AdyenOrderPayment::class);
        $adyenOrderPaymentHelper->expects($this->once())->method('refundAdyenOrderPayment');

        $adyenCreditmemoHelper = $this->createMock(AdyenCreditmemoHelper::class);
        $adyenCreditmemoHelper->expects($this->never())->method('createAdyenCreditMemo');
        $adyenCreditmemoHelper->expects($this->never())->method('updateAdyenCreditmemosStatus');

        $adyenCreditmemoRepositoryMock = $this->createMock(AdyenCreditmemoRepositoryInterface::class);
        $adyenCreditmemoRepositoryMock->expects($this->once())
            ->method('getByRefundWebhook')
            ->willReturn(null);

        $adyenLoggerMock = $this->createMock(AdyenLogger::class);
        $adyenLoggerMock->method('getOrderContext')->willReturn([]);
        $adyenLoggerMock->expects($this->exactly(2))
            ->method('addAdyenNotification')
            ->with($this->logicalOr(
                $this->stringContains('Refunding'),
                $this->stringContains('Could not create a credit memo')
            ));

        $orderHelper = $this->createOrderHelper(
            null,
            null,
            $adyenOrderPaymentHelper,
            null,
            null,
            $this->createAdyenOrderPaymentCollection(1),
            null,
            $adyenLoggerMock,
            null,
            null,
            null,
            null,
            null,
            null,
            $adyenCreditmemoHelper,
            null,
            $adyenCreditmemoRepositoryMock
        );

        $order = $this->createMock(MagentoOrder::class);
        $order->method('canCreditmemo')->willReturn(false);
        $order->expects($this->never())->method('setState');
        $order->expects($this->once())->method('addStatusHistoryComment');

        $notification = $this->createWebhook('123-refund', '123-pspref');

        $result = $orderHelper->refundOrder($order, $notification);

        $this->assertSame($order, $result);
    }

    public function testRefundOrderWithExistingAdyenCreditmemo()
    {
        $adyenOrderPaymentHelper = $this->createMock(AdyenOrderPayment::class);
        $adyenOrderPaymentHelper->expects($this->once())->method('refundAdyenOrderPayment');

        $adyenCreditMemo = $this->createMock(CreditmemoInterface::class);

        $adyenCreditmemoRepositoryMock = $this->createMock(AdyenCreditmemoRepositoryInterface::class);
        $adyenCreditmemoRepositoryMock->expects($this->once())
            ->method('getByRefundWebhook')
            ->willReturn($adyenCreditMemo);

        $adyenCreditmemoHelper = $this->createMock(AdyenCreditmemoHelper::class);
        $adyenCreditmemoHelper->expects($this->never())->method('createAdyenCreditMemo');
        $adyenCreditmemoHelper->expects($this->once())
            ->method('updateAdyenCreditmemosStatus')
            ->with($adyenCreditMemo, CreditmemoInterface::COMPLETED_STATUS);

        $orderHelper = $this->createOrderHelper(
            null,
            null,
            $adyenOrderPaymentHelper,
            null,
            null,
            $this->createAdyenOrderPaymentCollection(1),
            null,
            null,
            null,
            null,
            null,
            null,
            null,
            null,
            $adyenCreditmemoHelper,
            null,
            $adyenCreditmemoRepositoryMock
        );

        $order = $this->createMock(MagentoOrder::class);
        $order->expects($this->never())->method('canCreditmemo');
        $order->expects($this->once())->method('addStatusHistoryComment');

        $notification = $this->createWebhook('123-refund', '123-pspref');

        $result = $orderHelper->refundOrder($order, $notification);

        $this->assertSame($order, $result);
    }

    public function testRefundOrderSkipsWhenOriginalReferenceIsMissing()
    {
        $adyenOrderPaymentHelper = $this->createMock(AdyenOrderPayment::class);
        $adyenOrderPaymentHelper->expects($this->never())->method('refundAdyenOrderPayment');

        $adyenLoggerMock = $this->createMock(AdyenLogger::class);
        $adyenLoggerMock->method('getOrderContext')->willReturn([]);
        $adyenLoggerMock->expects($this->once())
            ->method('addAdyenWarning')
            ->with($this->stringContains('originalReference is missing'));

        $orderHelper = $this->createOrderHelper(
            null,
            null,
            $adyenOrderPaymentHelper,
            null,
            null,
            $this->createAdyenOrderPaymentCollection(null),
            null,
            $adyenLoggerMock
        );

        $order = $this->createMock(MagentoOrder::class);
        $notification = $this->createWebhook(null, '123-pspref');

        $result = $orderHelper->refundOrder($order, $notification);

        $this->assertSame($order, $result);
    }

    public static function splitRefundNotificationOrder(): array
    {
        return [
            'gift card succeeds first' => [false],
            'card fails first' => [true],
        ];
    }

    #[DataProvider('splitRefundNotificationOrder')]
    public function testSplitRefundKeepsTheFailedCardRefundSeparate(bool $failureFirst): void
    {
        $giftCard = $this->createConfiguredMock(Notification::class, [
            'getEventCode' => Notification::REFUND,
            'getPspreference' => 'gift-refund',
            'getOriginalReference' => 'gift-payment',
            'getAmountValue' => 2000,
            'getAmountCurrency' => 'EUR',
            'getSuccess' => 'true',
        ]);
        $card = $this->createConfiguredMock(Notification::class, [
            'getEventCode' => Notification::REFUND,
            'getPspreference' => 'card-refund',
            'getOriginalReference' => 'card-payment',
            'getAmountValue' => 500,
            'getAmountCurrency' => 'EUR',
            'getSuccess' => 'false',
            'getReason' => 'Insufficient in-process funds on account',
        ]);

        $giftMemo = $this->createPartialMock(AdyenCreditmemo::class, []);
        $giftMemo
            ->setPspreference('gift-refund')
            ->setOriginalReference('gift-payment')
            ->setAmount(20.0)
            ->setStatus(CreditmemoInterface::WAITING_FOR_WEBHOOK_STATUS);
        $cardMemo = $this->createPartialMock(AdyenCreditmemo::class, []);
        $cardMemo
            ->setPspreference('card-refund')
            ->setOriginalReference('card-payment')
            ->setAmount(5.0)
            ->setStatus(CreditmemoInterface::WAITING_FOR_WEBHOOK_STATUS);

        $repository = $this->createMock(AdyenCreditmemoRepositoryInterface::class);
        $repository->method('getByRefundWebhook')->willReturnMap([[$giftCard, $giftMemo], [$card, $cardMemo]]);
        $repository->expects($this->exactly(2))->method('save')->willReturnArgument(0);
        $creditmemoHelper = new AdyenCreditmemoHelper(
            $this->createStub(Context::class),
            $this->createStub(Data::class),
            $this->createGeneratedMock(CreditmemoFactory::class, ['create']),
            $this->createStub(OrderPaymentResource::class),
            $repository
        );

        $payments = $this->createMock(AdyenOrderPayment::class);
        $payments->expects($this->once())->method('refundAdyenOrderPayment')
            ->with($this->anything(), $this->identicalTo($giftCard));
        $orderHelper = $this->createOrderHelper(
            adyenPaymentOrderHelper: $payments,
            orderPaymentCollectionFactory: $this->createAdyenOrderPaymentCollection(1),
            adyenCreditmemoHelper: $creditmemoHelper,
            adyenCreditmemoRepositoryMock: $repository
        );
        $handler = new RefundWebhookHandler(
            $orderHelper,
            $this->createStub(Config::class),
            $this->createStub(AdyenLogger::class)
        );
        $order = $this->createMock(MagentoOrder::class);
        $order->expects($this->never())->method('canCreditmemo');

        foreach ($failureFirst ? [$card, $giftCard] : [$giftCard, $card] as $index => $notification) {
            $item = WebhookNotification::createItem([
                'eventCode' => $notification->getEventCode(),
                'success' => $notification->getSuccess(),
            ]);
            $state = ProcessorFactory::create($item, PaymentStates::STATE_PAID)->process();
            $handler->handleWebhook($order, $notification, $state);

            if ($index === 0) {
                $pending = $failureFirst ? $giftMemo : $cardMemo;
                $this->assertSame(CreditmemoInterface::WAITING_FOR_WEBHOOK_STATUS, $pending->getStatus());
            }
        }

        $this->assertSame(CreditmemoInterface::COMPLETED_STATUS, $giftMemo->getStatus());
        $this->assertSame(CreditmemoInterface::FAILED_STATUS, $cardMemo->getStatus());
        $this->assertSame('card-payment', $cardMemo->getOriginalReference());
        $this->assertSame(5.0, $cardMemo->getAmount());
    }

    public function testRefundFailedNotice()
    {
        $notification = $this->createMock(Notification::class);
        $notification->expects($this->exactly(2))
            ->method('getPspreference')
            ->willReturn('123');

        $adyenCreditmemoHelper = $this->createMock(AdyenCreditmemoHelper::class);
        $adyenCreditMemo = $this->createMock(CreditmemoInterface::class);

        $adyenCreditmemoRepositoryMock = $this->createMock(AdyenCreditmemoRepositoryInterface::class);
        $adyenCreditmemoRepositoryMock->expects($this->once())
            ->method('getByRefundWebhook')
            ->with($notification)
            ->willReturn($adyenCreditMemo);

        $adyenCreditmemoHelper->expects($this->once())
            ->method('updateAdyenCreditmemosStatus')
            ->with($adyenCreditMemo, CreditmemoInterface::FAILED_STATUS);

        $orderMock = $this->createMock(MagentoOrder::class);

        $orderHelper = $this->createOrderHelper(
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
            null,
            null,
            null,
            $adyenCreditmemoHelper,
            null,
            $adyenCreditmemoRepositoryMock
        );

        $result = $orderHelper->addRefundFailedNotice($orderMock, $notification);
        $this->assertInstanceOf(NotificationInterface::class, $result);
    }

    public function testRefundFailedNoticeIsNotAddedIfCreditmemoLookupFails()
    {
        $notification = $this->createMock(Notification::class);

        $adyenCreditmemoRepositoryMock = $this->createMock(AdyenCreditmemoRepositoryInterface::class);
        $adyenCreditmemoRepositoryMock->expects($this->once())
            ->method('getByRefundWebhook')
            ->with($notification)
            ->willThrowException(new AdyenException('Lookup failed'));

        $notifierPool = $this->createMock(NotifierPool::class);
        $notifierPool->expects($this->never())->method('addNotice');

        $orderMock = $this->createMock(MagentoOrder::class);
        $orderMock->expects($this->never())->method('addStatusHistoryComment');

        $orderHelper = $this->createOrderHelper(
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
            null,
            $notifierPool,
            null,
            null,
            null,
            $adyenCreditmemoRepositoryMock
        );

        $this->expectException(AdyenException::class);

        $orderHelper->addRefundFailedNotice($orderMock, $notification);
    }

    public function testUpdatePaymentDetailsWithOrderInitiallyInStatePaymentReview()
    {
        $pspReference = '123456ABCDEF';
        $notificationMock = $this->createMock(Notification::class);
        $notificationMock->method('getPspreference')->willReturn($pspReference);

        $paymentMock = $this->createMock(Payment::class);
        $paymentMock->expects($this->once())->method('setCcTransId')->with($pspReference);
        $paymentMock->expects($this->once())->method('setLastTransId')->with($pspReference);
        $paymentMock->expects($this->once())->method('setTransactionId')->with($pspReference);

        $orderMock = $this->createConfiguredMock(MagentoOrder::class, [
            'getPayment' => $paymentMock,
            'getState' => MagentoOrder::STATE_PAYMENT_REVIEW,
            'setState' => MagentoOrder::STATE_NEW
        ]);

        $transactionMock = $this->createMock(Transaction::class);
        $transactionMock->expects($this->once())->method('setIsClosed')->with(false);
        $transactionMock->expects($this->once())->method('save');

        $transactionBuilderMock = $this->createMock(Builder::class);
        $transactionBuilderMock->method('setPayment')->willReturnSelf();
        $transactionBuilderMock->method('setOrder')->willReturnSelf();
        $transactionBuilderMock->method('setTransactionId')->willReturnSelf();
        $transactionBuilderMock->method('build')->willReturn($transactionMock);

        $orderHelper = $this->createOrderHelper(
            null,
            null,
            null,
            null,
            null,
            null,
            $transactionBuilderMock
        );

        $result = $orderHelper->updatePaymentDetails($orderMock, $notificationMock);

        $this->assertInstanceOf(Transaction::class, $result);
    }

    public function testUpdatePaymentDetailsWithOrderNotInStatePaymentReview()
    {
        $pspReference = '123456789';
        $paymentMock = $this->createConfiguredMock(Payment::class, [
            'setCcTransId' => $pspReference,
            'setLastTransId' => $pspReference,
            'setTransactionId' => $pspReference
        ]);
        $orderMock = $this->createConfiguredMock(MagentoOrder::class, [
            'getPayment' => $paymentMock,
            'getState' => MagentoOrder::STATE_PAYMENT_REVIEW,
            'setState' => MagentoOrder::STATE_NEW
        ]);

        $notificationMock = $this->createConfiguredMock(Notification::class, [
            'getPspReference' => $pspReference
        ]);

        $transactionBuilderMock = $this->createMock(Builder::class);
        $transactionMock = $this->createMock(Transaction::class);
        $transactionBuilderMock->expects($this->once())
            ->method('setPayment')
            ->with($paymentMock)
            ->willReturnSelf();

        $transactionBuilderMock->expects($this->once())
            ->method('setOrder')
            ->with($orderMock)
            ->willReturnSelf();

        $transactionBuilderMock->expects($this->once())
            ->method('setTransactionId')
            ->with($pspReference)
            ->willReturnSelf();

        $transactionBuilderMock->expects($this->once())
            ->method('build')
            ->with(TransactionInterface::TYPE_AUTH)
            ->willReturn($transactionMock);

        $transactionMock->expects($this->once())
            ->method('setIsClosed')
            ->with(false);

        $transactionMock->expects($this->once())
            ->method('save');

        $orderHelper = $this->createOrderHelper(
            null,
            null,
            null,
            null,
            null,
            null,
            $transactionBuilderMock
        );

        $result = $orderHelper->updatePaymentDetails($orderMock, $notificationMock);

        $this->assertEquals($transactionMock, $result);
    }

    public function testAddWebhookStatusHistoryComment()
    {
        $eventCode = 'AUTHORISATION';
        $amountCurrency = 'EUR';
        $amountValue = 1000;
        $expectedComment = 'AUTHORISATION webhook notification w/amount EUR 10.00 was processed';
        $dataHelperMock = $this->createMock(Data::class);
        $orderMock = $this->createMock(MagentoOrder::class);
        $notificationMock = $this->createMock(Notification::class);

        $notificationMock->method('getEventCode')->willReturn($eventCode);
        $notificationMock->method('getAmountCurrency')->willReturn($amountCurrency);
        $notificationMock->method('getAmountValue')->willReturn($amountValue);

        $dataHelperMock->method('originalAmount')->with($amountValue, $amountCurrency)->willReturn('10.00');

        $orderMock->expects($this->once())
            ->method('addStatusHistoryComment')
            ->with($this->equalTo($expectedComment), $this->equalTo(false))
            ->willReturnSelf();

        $orderHelper = $this->createOrderHelper(
            null,
            null,
            null,
            null,
            $dataHelperMock
        );

        $result = $orderHelper->addWebhookStatusHistoryComment($orderMock, $notificationMock);

        $this->assertEquals($orderMock, $result);
    }

    public function testSendOrderMailSuccess()
    {
        $orderMock = $this->createMock(MagentoOrder::class);
        $adyenLoggerMock = $this->createMock(AdyenLogger::class);
        $orderSenderMock = $this->createMock(OrderSender::class);
        $paymentMock = $this->getMockBuilder(Payment::class)
            ->disableOriginalConstructor()
            ->getMock();

        $paymentMock->expects($this->exactly(2))
            ->method('getData')
            ->willReturnMap([
                ['adyen_psp_reference', null, 'test_psp_reference'],
                ['entity_id', null, 'test_entity_id']
            ]);

        $orderMock->expects($this->exactly(2))
            ->method('getPayment')
            ->willReturn($paymentMock);

        $orderSenderMock->expects($this->once())
            ->method('send')
            ->with($orderMock);

        $adyenLoggerMock->expects($this->once())
            ->method('addAdyenNotification')
            ->with(
                'Send order confirmation email to shopper',
                ['pspReference' => 'test_psp_reference', 'merchantReference' => 'test_entity_id']
            );

        $orderHelper = $this->createOrderHelper(
            null,
            null,
            null,
            null,
            null,
            null,
            null,
            $adyenLoggerMock,
            $orderSenderMock
        );

        $orderHelper->sendOrderMail($orderMock);
    }

    public function testCreateShipmentSuccess()
    {
        $adyenLoggerMock = $this->createMock(AdyenLogger::class);
        $orderMock = $this->createMock(MagentoOrder::class);
        $shipmentMock = $this->createPartialMock(Shipment::class, ['register', 'getOrder', 'addComment']);
        $shipmentMock->method('getOrder')->willReturn($orderMock);
        $transactionBuilderMock = $this->createMock(Builder::class);

        $orderMock->method('canShip')->willReturn(true);

        $orderHelper = $this->createOrderHelper(
            null,
            null,
            null,
            null,
            null,
            null,
            $transactionBuilderMock,
            $adyenLoggerMock
        );

        $result = $orderHelper->createShipment($orderMock);

        $this->assertEquals($orderMock, $result);
    }


    public function testCreateShipmentCannotShip()
    {
        $adyenLoggerMock = $this->createMock(AdyenLogger::class);
        $orderMock = $this->createMock(MagentoOrder::class);
        $transactionBuilderMock = $this->createMock(Builder::class);
        $paymentMock = $this->createMock(Payment::class);
        $paymentMock->method('getData')
            ->willReturnMap([
                ['adyen_psp_reference', null, 'test_psp_reference'],
                ['entity_id', null, 'test_entity_id']
            ]);
        $orderMock->method('canShip')->willReturn(false);
        $orderMock->method('getPayment')->willReturn($paymentMock);

        $adyenLoggerMock->expects($this->once())
            ->method('addAdyenNotification')
            ->with(
                'Order can\'t be shipped',
                $this->anything()
            );

        $orderHelper = $this->createOrderHelper(
            null,
            null,
            null,
            null,
            null,
            null,
            $transactionBuilderMock,
            $adyenLoggerMock
        );

        $result = $orderHelper->createShipment($orderMock);

        $this->assertEquals($orderMock, $result);
    }

    public function testSetPrePaymentAuthorized()
    {
        $storeId = 1;
        $status = 'pre_authorized';
        $adyenLoggerMock = $this->createMock(AdyenLogger::class);

        $orderMock = $this->createMock(MagentoOrder::class);
        $orderMock->method('getStoreId')->willReturn($storeId);
        $orderMock->expects($this->once())->method('setStatus')->with($status);
        $orderMock->expects($this->once())->method('getState')->willReturn('new');

        $configHelperMock = $this->createConfiguredMock(Config::class, ['getConfigData' => $status]);
        $adyenLoggerMock->expects($this->atLeastOnce())->method('addAdyenNotification');

        $paymentMock = $this->createMock(Payment::class);
        $paymentMock->method('getData')->willReturnMap([
            ['adyen_psp_reference', null, 'test_psp_reference'],
            ['entity_id', null, 'test_entity_id']
        ]);
        $orderMock->method('getPayment')->willReturn($paymentMock);
        $orderStatusCollectionMock = $this->createOrderStatusCollection(MagentoOrder::STATE_PROCESSING);

        $orderHelper = $this->createOrderHelper(
            $orderStatusCollectionMock,
            $configHelperMock,
            null,
            null,
            null,
            null,
            null,
            $adyenLoggerMock
        );

        $result = $orderHelper->setPrePaymentAuthorized($orderMock);

        $this->assertInstanceOf(MagentoOrder::class, $result);
        $this->assertEquals('new', $result->getState());
    }

    public function testSetPrePaymentAuthorizedNoStatus()
    {
        $storeId = 1;
        $eventLabel = "payment_pre_authorized";
        $adyenLoggerMock = $this->createMock(AdyenLogger::class);

        $orderMock = $this->createMock(MagentoOrder::class);
        $orderMock->method('getStoreId')->willReturn($storeId);
        $orderMock->method('getState')->willReturn('new');

        $configHelperMock = $this->createMock(Config::class);
        $configHelperMock->method('getConfigData')
            ->with($eventLabel, 'adyen_abstract', $storeId)
            ->willReturn('');

        $adyenLoggerMock->expects($this->once())->method('addAdyenNotification')
            ->with(
                $this->stringContains('No pre-authorised status is used so ignore'),
                $this->arrayHasKey('pspReference')
            );

        $paymentMock = $this->createMock(Payment::class);
        $paymentMock->method('getData')->willReturnMap([
            ['adyen_psp_reference', null, 'test_psp_reference'],
            ['entity_id', null, 'test_entity_id']
        ]);
        $orderMock->method('getPayment')->willReturn($paymentMock);

        $orderHelper = $this->createOrderHelper(
            null,
            $configHelperMock,
            null,
            null,
            null,
            null,
            null,
            $adyenLoggerMock
        );

        $result = $orderHelper->setPrePaymentAuthorized($orderMock);

        $this->assertInstanceOf(MagentoOrder::class, $result);
        $this->assertEquals('new', $result->getState());
    }

    public function testSetStatusOrderCreation()
    {
        $paymentMethodCode = 'adyen_cc';
        $storeId = 1;
        $assignedStatusForStateNew = 'pending';

        $paymentMock = $this->createMock(Payment::class);
        $paymentMock->method('getMethod')->willReturn($paymentMethodCode);

        $orderMock = $this->createMock(OrderInterface::class);
        $orderMock->method('getPayment')->willReturn($paymentMock);
        $orderMock->method('getStoreId')->willReturn($storeId);

        $configHelper = $this->createMock(Config::class);
        $configHelper->method('getConfigData')->with('order_status', $paymentMethodCode, $storeId)
            ->willReturn(MagentoOrder::STATE_NEW);

        $statusResolverMock = $this->createMock(MagentoOrder\StatusResolver::class);
        $statusResolverMock->method('getOrderStatusByState')->willReturn($assignedStatusForStateNew);

        $dataHelper = $this->createOrderHelper(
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
            null,
            null,
            null,
            null,
            $statusResolverMock
        );

        $result = $dataHelper->setStatusOrderCreation($orderMock);

        $this->assertInstanceOf(OrderInterface::class, $result);
    }

    public function testCancelOrderWithHoldedState()
    {
        $orderStatus = MagentoOrder::STATE_HOLDED;

        $paymentMock = $this->createConfiguredMock(Payment::class, [
            'getData' => 'test_value'
        ]);

        $orderMock = $this->createMock(MagentoOrder::class);
        $orderMock->method('canHold')->willReturn(true);
        $orderMock->expects($this->once())->method('hold')->willReturnSelf();
        $orderMock->expects($this->once())->method('save');

        $configHelper = $this->createConfiguredMock(Config::class, [
            'getAdyenAbstractConfigData' => $orderStatus
        ]);

        $orderHelper = $this->createOrderHelper(
            null, $configHelper, null, null, null, null, null, null, null, null, null, null, null, null, null, null, null,
            $this->createMock(OrderService::class)
        );

        $orderHelper->cancelOrder($orderMock);
    }

    public function testCancelOrderWithFallbackToLegacyCancel()
    {
        $orderStatus = MagentoOrder::STATE_CANCELED;
        $orderId = 456;

        $orderMock = $this->createMock(MagentoOrder::class);
        $orderMock->method('canCancel')->willReturn(true);
        $orderMock->method('getEntityId')->willReturn($orderId);
        $orderMock->expects($this->once())->method('cancel')->willReturnSelf();
        $orderMock->expects($this->once())->method('save');

        $paymentMock = $this->createMock(Payment::class);
        $paymentMock->method('getMethod')->willReturn('adyen_cc');
        $orderMock->method('getPayment')->willReturn($paymentMock);


        $orderManagementMock = $this->createMock(OrderService::class);
        $orderManagementMock->expects($this->once())->method('cancel')->with($orderId)->willReturn(false);

        $configHelper = $this->createConfiguredMock(Config::class, [
            'getAdyenAbstractConfigData' => $orderStatus
        ]);

        $adyenLoggerMock = $this->createMock(AdyenLogger::class);
        $adyenLoggerMock->expects($this->once())->method('addAdyenDebug')
            ->with($this->stringContains('Unsuccessful order canceling attempt by orderManagement service'));

        $orderHelper = $this->createOrderHelper(
            null, $configHelper, null, null, null, null, null, $adyenLoggerMock, null, null, null, null, null, null, null, null,
            null, $orderManagementMock
        );

        $orderHelper->cancelOrder($orderMock);
    }

    public function testCancelOrderWithNonCancellableOrder()
    {
        $orderStatus = MagentoOrder::STATE_CANCELED;
        $paymentMock = $this->createConfiguredMock(Payment::class, [
            'getData' => 'test_value'
        ]);

        $orderMock = $this->createMock(MagentoOrder::class);
        $orderMock->method('getPayment')->willReturn($paymentMock);
        $orderMock->method('canCancel')->willReturn(false);
        $orderMock->method('canHold')->willReturn(false);

        $adyenLoggerMock = $this->createMock(AdyenLogger::class);
        $adyenLoggerMock->expects($this->once())->method('addAdyenDebug')
            ->with($this->stringContains('Order can not be canceled'));

        $configHelper = $this->createConfiguredMock(Config::class, [
            'getAdyenAbstractConfigData' => $orderStatus
        ]);

        $orderHelper = $this->createOrderHelper(
            null, $configHelper, null, null, null, null, null, $adyenLoggerMock
        );

        $orderHelper->cancelOrder($orderMock);
    }


    protected function createOrderHelper(
        $orderStatusCollectionFactory = null,
        $configHelper = null,
        $adyenPaymentOrderHelper = null,
        $chargedCurrency = null,
        $dataHelper = null,
        $orderPaymentCollectionFactory = null,
        $builder = null,
        $adyenLogger = null,
        $orderSender = null,
        $transactionFactory = null,
        $searchCriteriaBuilder = null,
        $orderRepository = null,
        $notifierPool = null,
        $paymentMethodsHelper = null,
        $adyenCreditmemoHelper = null,
        $statusResolver = null,
        $adyenCreditmemoRepositoryMock = null,
        $orderManagermentMock = null,
        $orderHistoryFactoryMock = null
    ): Order
    {
        $context = $this->createMock(Context::class);

        if (is_null($builder)) {
            $builder = $this->createMock(Builder::class);
        }

        if (is_null($dataHelper)) {
            $dataHelper = $this->createMock(Data::class);
        }

        if (is_null($adyenLogger)) {
            $adyenLogger = $this->createMock(AdyenLogger::class);
        }

        if (is_null($orderSender)) {
            $orderSender = $this->createMock(OrderSender::class);
        }

        if (is_null($transactionFactory)) {
            $transactionFactory = $this->createGeneratedMock(TransactionFactory::class);
        }

        if (is_null($chargedCurrency)) {
            $chargedCurrency = $this->createMock(ChargedCurrency::class);
        }

        if (is_null($adyenPaymentOrderHelper)) {
            $adyenPaymentOrderHelper = $this->createMock(AdyenOrderPayment::class);
        }

        if (is_null($configHelper)) {
            $configHelper = $this->createMock(Config::class);
        }

        if (is_null($orderStatusCollectionFactory)) {
            $orderStatusCollectionFactory = $this->createGeneratedMock(OrderStatusCollectionFactory::class);
        }

        if (is_null($searchCriteriaBuilder)) {
            $searchCriteriaBuilder = $this->createMock(SearchCriteriaBuilder::class);
        }

        if (is_null($orderRepository)) {
            $orderRepository = $this->createMock(OrderRepository::class);
        }

        if (is_null($notifierPool)) {
            $notifierPool = $this->createMock(NotifierPool::class);
        }

        if (is_null($orderPaymentCollectionFactory)) {
            $orderPaymentCollectionFactory = $this->createGeneratedMock(OrderPaymentCollectionFactory::class);
        }

        if (is_null($paymentMethodsHelper)) {
            $paymentMethodsHelper = $this->createMock(PaymentMethods::class);
        }

        if (is_null($adyenCreditmemoHelper)) {
            $adyenCreditmemoHelper = $this->createMock(AdyenCreditmemoHelper::class);
        }

        if (is_null($statusResolver)) {
            $statusResolver = $this->createMock(MagentoOrder\StatusResolver::class);
        }

        if (is_null($adyenCreditmemoRepositoryMock)) {
            $adyenCreditmemoRepositoryMock = $this->createMock(AdyenCreditmemoRepositoryInterface::class);
        }

        if (is_null($orderManagermentMock)) {
            $orderManagermentMock = $this->createMock(OrderService::class);
        }

        if (is_null($orderHistoryFactoryMock)) {
            $orderHistoryFactoryMock = $this->createMock(HistoryFactory::class);
        }

        return new Order(
            $context,
            $builder,
            $dataHelper,
            $adyenLogger,
            $orderSender,
            $transactionFactory,
            $chargedCurrency,
            $adyenPaymentOrderHelper,
            $configHelper,
            $orderStatusCollectionFactory,
            $searchCriteriaBuilder,
            $orderRepository,
            $notifierPool,
            $orderPaymentCollectionFactory,
            $paymentMethodsHelper,
            $adyenCreditmemoHelper,
            $statusResolver,
            $adyenCreditmemoRepositoryMock,
            $orderManagermentMock,
            $orderHistoryFactoryMock
        );
    }
}
