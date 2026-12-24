<?php
/**
 *
 * Adyen Payment module (https://www.adyen.com/)
 *
 * Copyright (c) 2021 Adyen BV (https://www.adyen.com/)
 * See LICENSE.txt for license details.
 *
 * Author: Adyen <magento@adyen.com>
 */

namespace Adyen\Payment\Helper;

use Adyen\Payment\Api\Data\InvoiceInterface;
use Adyen\Payment\Api\Data\NotificationInterface;
use Adyen\Payment\Api\Data\OrderPaymentInterface;
use Adyen\Payment\Api\Repository\AdyenInvoiceRepositoryInterface;
use Adyen\Payment\Api\Repository\AdyenOrderPaymentRepositoryInterface;
use Adyen\Payment\Logger\AdyenLogger;
use Adyen\Payment\Model\Invoice as AdyenInvoice;
use Adyen\Payment\Model\InvoiceFactory;
use Adyen\Payment\Model\Notification;
use Adyen\Payment\Model\Order\Payment;
use Adyen\Payment\Model\ResourceModel\Invoice\Collection;
use Adyen\Payment\Model\ResourceModel\Order\Payment as OrderPaymentResourceModel;
use Adyen\Payment\Exception\AdyenWebhookException;
use Exception;
use Magento\Framework\App\Helper\AbstractHelper;
use Magento\Framework\App\Helper\Context;
use Magento\Framework\Exception\AlreadyExistsException;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\DB\Transaction;
use Magento\Sales\Api\InvoiceRepositoryInterface;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Email\Container\InvoiceIdentity;
use Magento\Sales\Model\Order\Email\Sender\InvoiceSender;
use Magento\Sales\Model\Order\Invoice as InvoiceModel;
use Magento\Sales\Api\Data\TransactionInterface;
use Magento\Sales\Model\Order\Payment as MagentoOrderPayment;
use Magento\Store\Model\ScopeInterface;

/**
 * Helper class for anything related to the invoice entity
 *
 * @package Adyen\Payment\Helper
 */
class Invoice extends AbstractHelper
{
    /**
     * @param Context $context
     * @param AdyenLogger $adyenLogger
     * @param Data $adyenDataHelper
     * @param InvoiceRepositoryInterface $invoiceRepository
     * @param InvoiceFactory $adyenInvoiceFactory
     * @param OrderPaymentResourceModel $orderPaymentResourceModel
     * @param Collection $adyenInvoiceCollection
     * @param InvoiceSender $invoiceSender
     * @param Transaction $transaction
     * @param ChargedCurrency $chargedCurrencyHelper
     * @param OrderRepositoryInterface $orderRepository
     * @param AdyenInvoiceRepositoryInterface $adyenInvoiceRepository
     * @param AdyenOrderPaymentRepositoryInterface $adyenOrderPaymentRepository
     */
    public function __construct(
        protected readonly Context $context,
        protected readonly AdyenLogger $adyenLogger,
        protected readonly Data $adyenDataHelper,
        protected readonly InvoiceRepositoryInterface $invoiceRepository,
        protected readonly InvoiceFactory $adyenInvoiceFactory,
        protected readonly OrderPaymentResourceModel $orderPaymentResourceModel,
        protected readonly Collection $adyenInvoiceCollection,
        protected readonly InvoiceSender $invoiceSender,
        protected readonly Transaction $transaction,
        protected readonly ChargedCurrency $chargedCurrencyHelper,
        protected readonly OrderRepositoryInterface $orderRepository,
        protected readonly AdyenInvoiceRepositoryInterface $adyenInvoiceRepository,
        protected readonly AdyenOrderPaymentRepositoryInterface $adyenOrderPaymentRepository
    ) {
        parent::__construct($context);
    }

    /**
     * @param Order $order
     * @param Notification $notification
     * @param bool $isAutoCapture
     * @return InvoiceModel|null
     * @throws LocalizedException
     */
    public function createInvoice(Order $order, Notification $notification, bool $isAutoCapture): ?InvoiceModel
    {
        $this->adyenLogger->addAdyenNotification(
            'Creating invoice for order',
            [
                'pspReference' => $notification->getPspreference(),
                'merchantReference' => $notification->getMerchantReference()
            ]
        );

        if ($order->canInvoice()) {
            /* We do not use this inside a transaction because order->save()
             * is always done on the end of the notification
             * and it could result in a deadlock see https://github.com/Adyen/magento/issues/334
             */
            try {
                $invoice = $order->prepareInvoice();
                $invoice->getOrder()->setIsInProcess(true);

                // set transaction id so you can do a online refund from credit memo
                $invoice->setTransactionId($notification->getPspreference());


                if ((!$isAutoCapture)) {
                    // if amount is zero create a offline invoice
                    $value = (int)$notification->getAmountValue();
                    if ($value == 0) {
                        $invoice->setRequestedCaptureCase(InvoiceModel::CAPTURE_OFFLINE);
                    } else {
                        $invoice->setRequestedCaptureCase(InvoiceModel::NOT_CAPTURE);
                    }

                    $invoice->register();
                } else {
                    $invoice->register()->pay();
                }

                $this->invoiceRepository->save($invoice);

                if ($isAutoCapture) {
                    $this->closeAuthorizationTransaction($order);
                }
                $this->adyenLogger->addAdyenNotification(sprintf(
                    'Notification %s created an invoice for order with pspReference %s and merchantReference %s',
                    $notification->getEntityId(),
                    $notification->getPspreference(),
                    $notification->getMerchantReference()
                ),
                    $this->adyenLogger->getInvoiceContext($invoice)
                );
            } catch (Exception $e) {
                $this->adyenLogger->addAdyenNotification(
                    'Error saving invoice: ' . $e->getMessage(),
                    [
                        'pspReference' => $notification->getPspreference(),
                        'merchantReference' => $notification->getMerchantReference()
                    ]

                );
                throw $e;
            }

            $invoiceAutoMail = $this->scopeConfig->isSetFlag(
                InvoiceIdentity::XML_PATH_EMAIL_ENABLED,
                ScopeInterface::SCOPE_STORE,
                $order->getStoreId()
            );

            if ($invoiceAutoMail) {
                $this->sendInvoiceMail($invoice);
            }

            return $invoice;
        } else {
            $this->adyenLogger->addAdyenNotification(
                sprintf('Unable to create invoice when handling Notification %s', $notification->getEntityId()),
                array_merge($this->adyenLogger->getOrderContext($order), [
                    'pspReference' => $notification->getPspReference(),
                    'canUnhold' => $order->canUnhold(),
                    'isPaymentReview' => $order->isPaymentReview(),
                    'isCancelled' => $order->isCanceled(),
                    'invoiceActionFlag' => $order->getActionFlag(Order::ACTION_FLAG_INVOICE)
                ])
            );

            return null;
        }
    }

    /**
     * Create an adyen_invoice entry
     *
     * @param Order\Payment $payment
     * @param string $pspReference
     * @param string $originalReference
     * @param int $captureAmountCents
     * @param int|null $invoiceId
     * @return AdyenInvoice
     */
    public function createAdyenInvoice(
        Order\Payment $payment,
        string $pspReference,
        string $originalReference,
        int $captureAmountCents,
        ?int $invoiceId = null
    ): AdyenInvoice {
        $order = $payment->getOrder();
        /** @var OrderPaymentInterface $adyenOrderPayment */
        $adyenOrderPayment = $this->orderPaymentResourceModel->getOrderPaymentDetails($originalReference, $payment->getEntityId());

        $adyenInvoice = $this->adyenInvoiceFactory->create();
        $adyenInvoice->setPspreference($pspReference);
        $adyenInvoice->setAdyenPaymentOrderId($adyenOrderPayment[OrderPaymentInterface::ENTITY_ID]);
        $adyenInvoice->setAmount($this->adyenDataHelper->originalAmount(
            $captureAmountCents,
            $order->getOrderCurrencyCode()
        ));
        $adyenInvoice->setStatus(InvoiceInterface::STATUS_PENDING_WEBHOOK);

        if (isset($invoiceId)) {
            $adyenInvoice->setInvoiceId($invoiceId);
        }

        $this->adyenInvoiceRepository->save($adyenInvoice);

        return $adyenInvoice;
    }

    /**
     * Handle a capture webhook notification by updating the acquirerReference and status fields of the adyen_invoice
     * Also if all adyen_invoice entries linked to the magento invoice have been captured, finalize the magento invoice
     *
     * @param Order $order
     * @param Notification $notification
     * @return array
     * @throws AdyenWebhookException
     * @throws AlreadyExistsException
     */
    public function handleCaptureWebhook(Order $order, Notification $notification): array
    {
        $adyenInvoice = $this->adyenInvoiceRepository->getByCaptureWebhook($notification);

        // No adyen_invoice found, trying to process external capture attempt
        if (is_null($adyenInvoice) && $order->canInvoice()) {
            $chargedCurrency = $this->chargedCurrencyHelper->getOrderAmountCurrency($order, false);
            $formattedAdyenOrderAmount = $this->adyenDataHelper->formatAmount(
                $chargedCurrency->getAmount(),
                $chargedCurrency->getCurrencyCode()
            );
            $notificationAmount = $notification->getAmountValue();
            $isFullAmountCaptured = $formattedAdyenOrderAmount == $notificationAmount;

            if ($isFullAmountCaptured) {
                $adyenInvoice = $this->createInvoiceFromWebhook($order, $notification);
            } else {
                $order->addStatusHistoryComment(__(sprintf(
                    'Partial %s webhook notification w/amount %s %s was processed, no invoice created.
                    Please create offline invoice.',
                    $notification->getEventCode(),
                    $notification->getAmountCurrency(),
                    $this->adyenDataHelper->originalAmount(
                        $notification->getAmountValue(),
                        $notification->getAmountCurrency())
                )), false);
                throw new AdyenWebhookException(__(sprintf(
                    'Unable to create adyen_invoice from CA partial capture linked to original reference %s,
                    psp reference %s, and order %s.',
                    $notification->getOriginalReference(),
                    $notification->getPspreference(),
                    $order->getIncrementId()
                )));
            }
        } elseif (is_null($adyenInvoice) && !$order->canInvoice()) {
            throw new AdyenWebhookException(__(sprintf(
                'Unable to find adyen_invoice linked to original reference %s, psp reference %s, and order %s.
                Cannot create invoice.',
                $notification->getOriginalReference(),
                $notification->getPspreference(),
                $order->getIncrementId()
            )));
        }

        $additionalData = $notification->getAdditionalData();
        $acquirerReference = $additionalData[Notification::ADDITIONAL_DATA] ?? null;
        $adyenInvoice->setAcquirerReference($acquirerReference);
        $adyenInvoice->setStatus(InvoiceInterface::STATUS_SUCCESSFUL);
        $this->adyenInvoiceRepository->save($adyenInvoice);

        /** @var InvoiceModel $magentoInvoice */
        $magentoInvoice = $this->invoiceRepository->get($adyenInvoice->getInvoiceId());

        if ($this->isFullInvoiceAmountManuallyCaptured($magentoInvoice)) {
            /*
             * Magento Invoice updates the Order object while paying the invoice. This creates two divergent
             * Order objects. In the downstream, some information might be missing due to setting them on the
             * wrong order object as the Order might be already updated in the upstream without persisting
             * it to the database. Setting the order again on the Invoice makes sure we are dealing
             * with the same order object always.
             */
            $magentoInvoice->setOrder($order);
            $magentoInvoice->pay();
            $this->invoiceRepository->save($magentoInvoice);
        }

        return [$adyenInvoice, $magentoInvoice, $order];
    }

    /**
     * Handle an unsuccessful capture webhook notification by marking the linked adyen_invoice as failed.
     * The magento invoice is not paid, and a successful adyen_invoice is never downgraded.
     *
     * @param Order $order
     * @param Notification $notification
     * @return void
     * @throws AlreadyExistsException
     */
    public function handleFailedCaptureWebhook(Order $order, Notification $notification): void
    {
        $adyenInvoice = $this->adyenInvoiceRepository->getByCaptureWebhook($notification);

        if (is_null($adyenInvoice) || $adyenInvoice->getStatus() === InvoiceInterface::STATUS_SUCCESSFUL) {
            return;
        }

        $adyenInvoice->setStatus(InvoiceInterface::STATUS_FAILED);
        $this->adyenInvoiceRepository->save($adyenInvoice);

        $order->addCommentToStatusHistory(__(
            'Capture with PSP reference %1 has failed. The invoice was not paid. Reason: %2',
            $notification->getPspreference(),
            $notification->getReason()
        ));
    }

    /**
     * Link all the adyen_invoices related to the adyen_order_payment with the passed invoiceModel
     *
     * @param Payment $adyenOrderPayment
     * @param InvoiceModel $invoice
     * @return float
     */
    public function linkAndUpdateAdyenInvoices(Payment $adyenOrderPayment, InvoiceModel $invoice): float
    {
        $linkedAmount = 0;

        $adyenInvoices = $this->adyenInvoiceRepository->getByAdyenOrderPaymentId($adyenOrderPayment->getEntityId());

        if (!is_null($adyenInvoices)) {
            /** @var AdyenInvoice $adyenInvoice */
            foreach ($adyenInvoices as $adyenInvoice) {
                if (is_null($adyenInvoice->getInvoiceId())) {
                    $adyenInvoice->setInvoiceId($invoice->getEntityId());
                    $this->adyenInvoiceRepository->save($adyenInvoice);
                    $linkedAmount += $adyenInvoice->getAmount();
                }
            }
        }

        return $linkedAmount;
    }

    /**
     * Check if the full amount of the invoice has been manually captured
     *
     * @param InvoiceModel $invoice
     * @return bool
     */
    public function isFullInvoiceAmountManuallyCaptured(InvoiceModel $invoice): bool
    {
        $invoiceCapturedAmount = 0;
        $adyenInvoices = $this->adyenInvoiceCollection->getAdyenInvoicesLinkedToMagentoInvoice($invoice->getEntityId());

        foreach ($adyenInvoices as $adyenInvoice) {
            if ($adyenInvoice[InvoiceInterface::STATUS] === InvoiceInterface::STATUS_SUCCESSFUL) {
                $invoiceCapturedAmount += $adyenInvoice[InvoiceInterface::AMOUNT];
            }
        }

        $autoCapturedPayments = $this->orderPaymentResourceModel->getLinkedAdyenOrderPayments(
            $invoice->getOrder()->getPayment()->getEntityId(),
            [OrderPaymentInterface::CAPTURE_STATUS_AUTO_CAPTURE]
        );

        foreach ($autoCapturedPayments as $autoCapturedPayment) {
            $invoiceCapturedAmount += $autoCapturedPayment[OrderPaymentInterface::AMOUNT];
        }

        $invoiceChargedCurrency = $this->chargedCurrencyHelper->getInvoiceAmountCurrency($invoice);

        $invoiceAmountCents = $this->adyenDataHelper->formatAmount(
            $invoiceChargedCurrency->getAmount(),
            $invoiceChargedCurrency->getCurrencyCode()
        );

        $invoiceCapturedAmountCents = $this->adyenDataHelper->formatAmount(
            $invoiceCapturedAmount,
            $invoice->getOrderCurrencyCode()
        );

        return $invoiceAmountCents === $invoiceCapturedAmountCents;
    }

    /**
     * Create both Adyen and Magento invoice from webhook if full amount is manually captured from Adyen CA
     *
     * @param Order $order
     * @param Notification $notification
     * @throws AlreadyExistsException
     * @return AdyenInvoice
     * @throws Exception
     */
    public function createInvoiceFromWebhook(Order $order, Notification $notification): AdyenInvoice
    {
        //Create entry in sales_invoice table
        $invoice = $order->prepareInvoice();
        $invoice->setGrandTotal(
            $this->adyenDataHelper->originalAmount(
                $notification->getAmountValue(),
                $notification->getAmountCurrency()
            ));
        $invoice->setTransactionId($notification->getPspreference());
        $invoice->register();
        $invoice->pay();

        $this->invoiceRepository->save($invoice);
        $this->closeAuthorizationTransaction($order);

        $transactionSave = $this->transaction->addObject(
            $invoice
        );
        $transactionSave->addObject(
            $invoice->getOrder()
        );
        $transactionSave->save();

        //Send Invoice mail to customer
        $invoiceAutoMail = $this->scopeConfig->isSetFlag(
            InvoiceIdentity::XML_PATH_EMAIL_ENABLED,
            ScopeInterface::SCOPE_STORE,
            $order->getStoreId()
        );

        if ($invoiceAutoMail) {
            $this->sendInvoiceMail($invoice);
            $order->addStatusHistoryComment(
                __('Notified customer about invoice creation #%1.', $invoice->getId())
            );
            $order->setIsCustomerNotified(true);
        } else {
            $order->addStatusHistoryComment(
                __('Created invoice #%1.', $invoice->getId())
            );
            $order->setIsCustomerNotified(false);
        }

        $this->orderRepository->save($order);

        //Create entry in adyen_invoice table
        $adyenInvoice = $this->createAdyenInvoice(
            $order->getPayment(),
            $notification->getPspreference(),
            $notification->getOriginalReference(),
            $notification->getAmountValue(),
            $invoice->getId()
        );

        /*
         * The invoice is paid before being saved, so InvoiceObserver doesn't link the adyen_invoice and doesn't
         * update the captured amount of the adyen_order_payment. Update it here to reflect the capture correctly.
         */
        $adyenOrderPayment = $this->adyenOrderPaymentRepository->get((int) $adyenInvoice->getAdyenPaymentOrderId());
        $adyenOrderPayment->setTotalCaptured(
            (float) $adyenOrderPayment->getTotalCaptured() + (float) $adyenInvoice->getAmount()
        );
        $this->orderPaymentResourceModel->save($adyenOrderPayment);

        $this->adyenLogger->addAdyenInfoLog(sprintf(
            'Created new adyen_invoice linked to original reference %s, psp reference %s, and order %s.',
            $notification->getOriginalReference(),
            $notification->getPspreference(),
            $order->getIncrementId()
        ));

        return $adyenInvoice;
    }

    public function sendInvoiceMail(InvoiceModel $invoice): void
    {
        try {
            $this->invoiceSender->send($invoice);
        } catch (Exception $exception) {
            $this->adyenLogger->addAdyenWarning(
                "Exception in Send Mail in Magento. This is an issue in the the core of Magento" .
                $exception->getMessage()
            );
        }
    }

    /**
     * Close the authorization once the invoice is paid without Magento's online capture.
     *
     * The capture already happened at Adyen, so no capture transaction is created that would close
     * the authorization. Left open, Magento still treats the payment as voidable.
     *
     * @param Order $order
     * @return void
     */
    private function closeAuthorizationTransaction(Order $order): void
    {
        $payment = $order->getPayment();
        if (!$payment instanceof MagentoOrderPayment) {
            return;
        }

        // The authorization built while processing this webhook is a related object of the order and is saved
        // again with the order, so that instance has to be closed, not a copy loaded from the repository.
        $authorizationTransaction = $payment->getCreatedTransaction();
        if (!$authorizationTransaction
            || $authorizationTransaction->getTxnType() !== TransactionInterface::TYPE_AUTH
        ) {
            $authorizationTransaction = $payment->getAuthorizationTransaction();
        }

        if ($authorizationTransaction && !$authorizationTransaction->getIsClosed()) {
            $authorizationTransaction->close();
        }
    }
}
