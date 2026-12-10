<?php
/**
 *
 * Adyen Payment module (https://www.adyen.com/)
 *
 * Copyright (c) 2022 Adyen BV (https://www.adyen.com/)
 * See LICENSE.txt for license details.
 *
 * Author: Adyen <magento@adyen.com>
 */

namespace Adyen\Payment\Helper;

use Adyen\AdyenException;
use Adyen\Payment\Model\Config\Source\NotificationProcessor;
use DateTimeInterface;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\Config\Storage\WriterInterface;
use Magento\Framework\Encryption\EncryptorInterface;
use Magento\Store\Model\ScopeInterface;
use Magento\Framework\Serialize\SerializerInterface;

class Config
{
    const XML_PAYMENT_PREFIX = "payment";
    const XML_ADYEN_ABSTRACT_PREFIX = "adyen_abstract";
    const XML_ADYEN_GIVING_PREFIX = "adyen_giving";
    const XML_MERCHANT_ACCOUNT = "merchant_account";
    const XML_PAYMENT_METHODS_ACTIVE= "payment_methods_active";
    const XML_NOTIFICATIONS_USERNAME = "notification_username";
    const XML_NOTIFICATIONS_PASSWORD = "notification_password";
    const XML_WEBHOOK_URL = "webhook_url";
    const XML_NOTIFICATIONS_CAN_CANCEL_FIELD = "notifications_can_cancel";
    const XML_NOTIFICATIONS_HMAC_KEY_LIVE = "notification_hmac_key_live";
    const XML_NOTIFICATIONS_HMAC_KEY_TEST = "notification_hmac_key_test";
    const XML_NOTIFICATIONS_IP_CHECK = "notifications_ip_check";
    const XML_CHARGED_CURRENCY = "charged_currency";
    const XML_HAS_HOLDER_NAME = "has_holder_name";
    const XML_HOLDER_NAME_REQUIRED = "holder_name_required";
    const XML_HOUSE_NUMBER_STREET_LINE = "house_number_street_line";
    const XML_ADYEN_ONECLICK = 'adyen_oneclick';
    const XML_ADYEN_HPP = 'adyen_hpp';
    const XML_ADYEN_CC = 'adyen_cc';
    const XML_ADYEN_HPP_VAULT = 'adyen_hpp_vault';
    const XML_ADYEN_CC_VAULT = 'adyen_cc_vault';
    const XML_ADYEN_MOTO = 'adyen_moto';
    const XML_ADYEN_RATEPAY = 'adyen_ratepay';
    const XML_PAYMENT_ORIGIN_URL = 'payment_origin_url';
    const XML_PAYMENT_RETURN_URL = 'payment_return_url';
    const XML_STATUS_FRAUD_MANUAL_REVIEW = 'fraud_manual_review_status';
    const XML_STATUS_FRAUD_MANUAL_REVIEW_ACCEPT = 'fraud_manual_review_accept_status';
    const XML_MOTO_MERCHANT_ACCOUNTS = 'moto_merchant_accounts';
    const XML_CONFIGURATION_MODE = 'configuration_mode';
    const XML_ADYEN_POS_CLOUD = 'adyen_pos_cloud';
    const XML_TERMINAL_API_REGION = 'terminal_api_region';
    const XML_PAYMENT_ACTION = 'payment_action';
    const XML_WEBHOOK_NOTIFICATION_PROCESSOR = 'webhook_notification_processor';
    const AUTO_CAPTURE_OPENINVOICE = 'auto';
    const XML_CAPTURE_MODE = 'capture_mode';
    const XML_SEPA_FLOW = 'sepa_flow';
    const XML_PAYPAL_CAPTURE_MODE = 'paypal_capture_mode';
    const XML_RECURRING_CONFIGURATION = 'recurring_configuration';
    const XML_ALLOW_MULTISTORE_TOKENS = 'allow_multistore_tokens';
    const XML_THREEDS_FLOW = 'threeds_flow';
    const XML_REMOVE_PROCESSED_WEBHOOKS = 'remove_processed_webhooks';
    const XML_PROCESSED_WEBHOOK_REMOVAL_TIME = 'processed_webhook_removal_time';
    const XML_CLEAN_ADYEN_PAYMENT_RESPONSE = 'clean_adyen_payment_response';
    const XML_PLATFORM_INTEGRATOR = 'platform_integrator';
    const XML_HAS_PLATFORM_INTEGRATOR = 'has_platform_integrator';
    const XML_OUTSIDE_CHECKOUT_DATA_COLLECTION = 'outside_checkout_data_collection';
    const XML_RELIABILITY_DATA_COLLECTION = 'reliability_data_collection';
    const XML_IGNORE_EXPIRE_WEBHOOK = 'ignore_expire_webhook';
    const XML_ADYEN_ANALYTICS_PREFIX = "adyen_analytics";
    const XML_INSTALLATION_TIME = 'installation_time';
    const XML_PAYMENT_METHOD_TITLE_OVERRIDES = 'payment_method_title_overrides';
    const XML_CASE_MANAGEMENT_CAPTURE_DELAY = 'case_management_capture_delay';
    const XML_BNPL_DISCLAIMER = 'bnpl_disclaimer';

    /**
     * @param ScopeConfigInterface $scopeConfig
     * @param EncryptorInterface $encryptor
     * @param WriterInterface $configWriter
     * @param SerializerInterface $serializer
     */
    public function __construct(
        protected readonly ScopeConfigInterface $scopeConfig,
        private readonly EncryptorInterface $encryptor,
        private readonly WriterInterface $configWriter,
        private readonly SerializerInterface $serializer
    ) { }

    /**
     * @param string $mode
     * @param mixed $storeId
     * @return string
     */
    public function getApiKey(string $mode, $storeId = null): string
    {
        $apiKey = $this->getConfigData('api_key_' . $mode, self::XML_ADYEN_ABSTRACT_PREFIX, $storeId);

        return $this->encryptor->decrypt($apiKey);
    }

    /**
     * @param string $mode
     * @param null $storeId
     * @return string|null
     */
    public function getClientKey(string $mode, $storeId = null): ?string
    {
        return $this->getConfigData('client_key_' . $mode, self::XML_ADYEN_ABSTRACT_PREFIX, $storeId);
    }

    /**
     * @param int|null $storeId
     * @return bool
     */
    public function getIsPaymentMethodsActive(?int $storeId = null): bool
    {
        return $this->getConfigData(
                self::XML_PAYMENT_METHODS_ACTIVE,
                self::XML_ADYEN_ABSTRACT_PREFIX,
                $storeId
            ) === '1';
    }

    /**
     * @param int|null $storeId
     * @return string|null
     */
    public function getMerchantAccount(?int $storeId = null): ?string
    {
        return $this->getConfigData(
            self::XML_MERCHANT_ACCOUNT,
            self::XML_ADYEN_ABSTRACT_PREFIX,
            $storeId
        );
    }

    /**
     * @param int|null $storeId
     * @return array|null
     */
    public function getMotoMerchantAccounts(?int $storeId = null): ?array
    {
        $serializedData = $this->getConfigData(
            self::XML_MOTO_MERCHANT_ACCOUNTS,
            self::XML_ADYEN_MOTO,
            $storeId
        );

        return $this->serializer->unserialize($serializedData);
    }

    /**
     * @param int|null $storeId
     * @return bool
     */
    public function isMotoPaymentMethodEnabled(?int $storeId = null): bool
    {
        return $this->getConfigData('active', Config::XML_ADYEN_MOTO, $storeId, true);
    }

    /**
     * Returns the properties of a MOTO merchant account in an array (API Key, Client Key, Demo Mode)
     *
     * @param string $motoMerchantAccount
     * @param int|null $storeId
     * @return array
     * @throws AdyenException
     */
    public function getMotoMerchantAccountProperties(string $motoMerchantAccount, ?int $storeId = null) : array
    {
        $motoMerchantAccounts = $this->getMotoMerchantAccounts($storeId);

        if (!isset($motoMerchantAccounts[$motoMerchantAccount])) {
            throw new AdyenException("Related MOTO merchant account couldn't be found.");
        }

        return $motoMerchantAccounts[$motoMerchantAccount];
    }

    /**
     * @param int|null $storeId
     * @return string|null
     */
    public function getNotificationsUsername(?int $storeId = null): ?string
    {
        return $this->getConfigData(
            self::XML_NOTIFICATIONS_USERNAME,
            self::XML_ADYEN_ABSTRACT_PREFIX,
            $storeId
        );
    }

    /**
     * @param int|null $storeId
     * @return string|null
     */
    public function getNotificationsPassword(?int $storeId = null): ?string
    {
        $key = $this->getConfigData(
            self::XML_NOTIFICATIONS_PASSWORD,
            self::XML_ADYEN_ABSTRACT_PREFIX,
            $storeId
        );

        if (is_null($key)) {
            return null;
        }
        return $this->encryptor->decrypt(trim((string) $key));
    }

    /**
     * @param int|null $storeId
     * @return string|null
     */
    public function getWebhookUrl(?int $storeId = null): ?string
    {
        return $this->getConfigData(
            self::XML_WEBHOOK_URL,
            self::XML_ADYEN_ABSTRACT_PREFIX,
            $storeId
        );
    }

    /**
     * @param int|null $storeId
     * @return string|null
     */
    public function getWebhookId(?int $storeId = null): ?string
    {
        return $this->getConfigData('webhook_id', self::XML_ADYEN_ABSTRACT_PREFIX, $storeId);
    }

    /**
     * Retrieve flag for notifications_can_cancel
     *
     * @param int|null $storeId
     * @return bool
     */
    public function getNotificationsCanCancel(?int $storeId = null): bool
    {
        return (bool)$this->getConfigData(
            self::XML_NOTIFICATIONS_CAN_CANCEL_FIELD,
            self::XML_ADYEN_ABSTRACT_PREFIX,
            $storeId,
            true
        );
    }

    /**
     * Retrieve key for notifications_hmac_key
     *
     * @param int|null $storeId
     * @return string|null
     */
    public function getNotificationsHmacKey(?int $storeId = null): ?string
    {
        if ($this->isDemoMode($storeId)) {
            $key = $this->getConfigData(
                self::XML_NOTIFICATIONS_HMAC_KEY_TEST,
                self::XML_ADYEN_ABSTRACT_PREFIX,
                $storeId,
                false
            );
        } else {
            $key = $this->getConfigData(
                self::XML_NOTIFICATIONS_HMAC_KEY_LIVE,
                self::XML_ADYEN_ABSTRACT_PREFIX,
                $storeId,
                false
            );
        }

        if (is_null($key)) {
            return null;
        }

        return $this->encryptor->decrypt(trim((string) $key));
    }

    /**
     * Retrieve flag for notifications_ip_check
     *
     * TODO:: `storeId` field should be removed. This field must be configured only on the default level (ECP-9838).
     *
     * @param int|null $storeId
     * @return bool
     */
    public function getNotificationsIpCheck(?int $storeId = null): bool
    {
        return (bool) $this->getConfigData(
            self::XML_NOTIFICATIONS_IP_CHECK,
            self::XML_ADYEN_ABSTRACT_PREFIX,
            $storeId,
            true
        );
    }

    /**
     * @param int|null $storeId
     * @return bool
     */
    public function isDemoMode(?int $storeId = null): bool
    {
        return $this->getConfigData('demo_mode', self::XML_ADYEN_ABSTRACT_PREFIX, $storeId, true);
    }

    /**
     * Retrieve charged currency selection (base or display)
     *
     * @param int|null $storeId
     * @return mixed
     */
    public function getChargedCurrency(?int $storeId = null)
    {
        return $this->getConfigData(self::XML_CHARGED_CURRENCY, self::XML_ADYEN_ABSTRACT_PREFIX, $storeId);
    }

    /**
     * Retrieve has_holder_name config
     *
     * @param int|null $storeId
     * @return mixed
     */
    public function getHasHolderName(?int $storeId = null)
    {
        return $this->getConfigData(self::XML_HAS_HOLDER_NAME, self::XML_ADYEN_ABSTRACT_PREFIX, $storeId, true);
    }

    /**
     * Retrieve house_number_street_line config
     *
     * @param int|null $storeId
     * @return mixed
     */
    public function getHouseNumberStreetLine(?int $storeId = null)
    {
        return $this->getConfigData(self::XML_HOUSE_NUMBER_STREET_LINE, self::XML_ADYEN_ABSTRACT_PREFIX, $storeId);
    }

    /**
     * Retrieve holder_name_required config
     *
     * @param int|null $storeId
     * @return mixed
     */
    public function getHolderNameRequired(?int $storeId = null)
    {
        return $this->getConfigData(self::XML_HOLDER_NAME_REQUIRED, self::XML_ADYEN_ABSTRACT_PREFIX, $storeId, true);
    }

    /**
     * Retrieve payment_origin_url config
     *
     * @param int|null $storeId
     * @return mixed
     */
    public function getPWAOriginUrl(?int $storeId = null)
    {
        return $this->getConfigData(self::XML_PAYMENT_ORIGIN_URL, self::XML_ADYEN_ABSTRACT_PREFIX, $storeId);
    }

    /**
     * @param int|null $storeId
     * @return mixed
     */
    public function adyenGivingEnabled(?int $storeId = null)
    {
        return $this->getConfigData('active', self::XML_ADYEN_GIVING_PREFIX, $storeId);
    }

    /**
     * Retrieve payment_return_url config
     *
     * @param int $storeId
     * @return mixed
     */
    public function getPWAReturnUrl(int $storeId)
    {
        return $this->getConfigData(self::XML_PAYMENT_RETURN_URL, self::XML_ADYEN_ABSTRACT_PREFIX, $storeId);
    }

    /**
     * Retrieve the passed fraud status config
     *
     * @param string $fraudStatus
     * @param int $storeId
     * @return mixed
     */
    public function getFraudStatus(string $fraudStatus, int $storeId)
    {
        return $this->getConfigData(
            $fraudStatus,
            Config::XML_ADYEN_ABSTRACT_PREFIX,
            $storeId
        );
    }

    /**
     * Determine whether or not to send additional riskdata properties in /payments and /authorize requests
     * @param int $storeId
     * @return bool
     */
    public function sendAdditionalRiskData(int $storeId): bool
    {
        return $this->getConfigData('send_additional_risk_data', self::XML_ADYEN_ABSTRACT_PREFIX, $storeId, true);
    }

    /**
     * @param int $storeId
     * @return bool
     */
    public function sendLevel23AdditionalData(int $storeId): bool
    {
        return $this->getConfigData('send_level23_data', self::XML_ADYEN_ABSTRACT_PREFIX, $storeId, true);
    }

    /**
     * @param int $storeId
     * @return bool|null
     */
    public function isClickToPayEnabled(int $storeId): ?bool
    {
        return $this->getConfigData('enable_click_to_pay', self::XML_ADYEN_CC, $storeId);
    }

    /**
     * @param int $storeId
     * @return bool
     */
    public function debugLogsEnabled(int $storeId): bool
    {
        return $this->getConfigData('debug', self::XML_ADYEN_ABSTRACT_PREFIX, $storeId, true);
    }

    /**
     * @param int $storeId
     * @return bool
     */
    public function getAutoCaptureOpenInvoice(int $storeId): bool
    {
        $captureForOpenInvoice = $this->getConfigData(
            'capture_for_openinvoice',
            self::XML_ADYEN_ABSTRACT_PREFIX,
            $storeId
        );
        return $captureForOpenInvoice === self::AUTO_CAPTURE_OPENINVOICE;
    }

    public function getSupportMailAddress(int $storeId): ?string
    {
        return $this->getConfigData('adyen_support_email_address', self::XML_ADYEN_ABSTRACT_PREFIX, $storeId);
    }

    public function getAdyenPosCloudConfigData(string $field, ?int $storeId = null, bool $flag = false)
    {
        return $this->getConfigData($field, self::XML_ADYEN_POS_CLOUD, $storeId, $flag);
    }

    public function getAdyenPosCloudPaymentAction(int $storeId): string
    {
        return $this->getAdyenPosCloudConfigData(self::XML_PAYMENT_ACTION, $storeId);
    }

    public function getTerminalApiRegion(?int $storeId = null): ?string
    {
        return $this->getAdyenPosCloudConfigData(self::XML_TERMINAL_API_REGION, $storeId);
    }

    public function useQueueProcessor(?int $storeId = null): bool
    {
        return $this->getConfigData(
                self::XML_WEBHOOK_NOTIFICATION_PROCESSOR,
                self::XML_ADYEN_ABSTRACT_PREFIX,
                $storeId
            ) === NotificationProcessor::QUEUE;
    }

    public function getConfigurationMode(int $storeId): string
    {
        return $this->getConfigData(
            self::XML_CONFIGURATION_MODE,
            self::XML_ADYEN_ABSTRACT_PREFIX,
            $storeId
        );
    }

    public function getAdyenAbstractConfigData(string $field, ?int $storeId = null): mixed
    {
        return $this->getConfigData($field, 'adyen_abstract', $storeId);
    }

    public function getLiveEndpointPrefix(?int $storeId = null): ?string
    {
        $prefix = $this->getAdyenAbstractConfigData('live_endpoint_url_prefix', $storeId);

        if (is_null($prefix)) {
            return null;
        }

        return trim($prefix);
    }

    public function getAdyenAbstractConfigDataFlag(string $field, ?int $storeId = null): mixed
    {
        return $this->getConfigData($field, 'adyen_abstract', $storeId, true);
    }

    public function getAdyenCcConfigData(string $field, ?int $storeId = null): mixed
    {
        return $this->getConfigData($field, 'adyen_cc', $storeId);
    }

    public function getAdyenHppConfigData(string $field, ?int $storeId = null): mixed
    {
        return $this->getConfigData($field, 'adyen_hpp', $storeId);
    }

    public function getAdyenHppVaultConfigDataFlag(string $field, ?int $storeId = null): mixed
    {
        return $this->getConfigData($field, 'adyen_hpp_vault', $storeId, true);
    }

    public function isHppVaultEnabled(?int $storeId = null): mixed
    {
        return $this->getAdyenHppVaultConfigDataFlag('active', $storeId);
    }

    public function getAdyenOneclickConfigData(string $field, ?int $storeId = null): mixed
    {
        return $this->getConfigData($field, 'adyen_oneclick', $storeId);
    }

    public function getAdyenOneclickConfigDataFlag(string $field, ?int $storeId = null): bool
    {
        return $this->getConfigData($field, 'adyen_oneclick', $storeId, true);
    }

    public function isPerStoreBillingAgreement(?int $storeId): bool //Only use of Flag above
    {
        return !$this->getAdyenOneclickConfigDataFlag('share_billing_agreement', $storeId);
    }

    public function getAdyenBoletoConfigData(string $field, ?int $storeId = null): mixed
    {
        return $this->getConfigData($field, 'adyen_boleto', $storeId);
    }

    public function getCheckoutFrontendRegion(?int $storeId = null): ?string
    {
        $checkoutFrontendRegion = $this->getAdyenAbstractConfigData('checkout_frontend_region', $storeId);

        if (is_null($checkoutFrontendRegion)) {
            return null;
        }

        return trim($checkoutFrontendRegion);
    }

    public function getRatePayId(?int $storeId = null)
    {
        return $this->getConfigData("ratepay_id", self::XML_ADYEN_RATEPAY, $storeId);
    }

    public function getAllowMultistoreTokens(?int $storeId = null): ?bool
    {
        return $this->getConfigData(
            self::XML_ALLOW_MULTISTORE_TOKENS,
            self::XML_ADYEN_ABSTRACT_PREFIX,
            $storeId,
            true
        );
    }

    /**
     * Returns the preferred ThreeDS authentication type for card and card vault payments.
     *
     * @param int|null $storeId
     * @return string
     */
    public function getThreeDSFlow(?int $storeId = null): string
    {
        return $this->getConfigData(
            self::XML_THREEDS_FLOW,
            self::XML_ADYEN_CC,
            $storeId
        );
    }

    /**
     * Indicates whether if the processed webhook removal cronjob is enabled or not.
     *
     * This field can only be configured on default scope level as
     * the notification table doesn't have nay relation with the stores.
     *
     * @return bool
     */
    public function getIsProcessedWebhookRemovalEnabled(): bool
    {
        return $this->getConfigData(
            self::XML_REMOVE_PROCESSED_WEBHOOKS,
            self::XML_ADYEN_ABSTRACT_PREFIX,
            null,
            true
        );
    }

    /**
     * Returns the configured amount of days a webhook has to be older than in order to be removed.
     *
     * This field can only be configured on default scope level as
     * the notification table doesn't have any relation with the stores.
     *
     * @return int
     */
    public function getProcessedWebhookRemovalTime(): int
    {
        return (int) $this->getConfigData(
            self::XML_PROCESSED_WEBHOOK_REMOVAL_TIME,
            self::XML_ADYEN_ABSTRACT_PREFIX,
            null
        );
    }

    /**
     * Indicates whether the adyen_payment_response cleanup cronjob is enabled.
     *
     * This field can only be configured on default scope level as the
     * adyen_payment_response table has no relation with the stores.
     *
     * @return bool
     */
    public function getIsPaymentResponseCleanupEnabled(): bool
    {
        return (bool) $this->getConfigData(
            self::XML_CLEAN_ADYEN_PAYMENT_RESPONSE,
            self::XML_ADYEN_ABSTRACT_PREFIX,
            null,
            true
        );
    }

    public function getIsCvcRequiredForRecurringCardPayments(?int $storeId = null): bool
    {
        return (bool) $this->getConfigData(
            'require_cvc',
            Config::XML_ADYEN_CC_VAULT,
            $storeId,
            true
        );
    }

    /**
     * Returns true if the store is managed by a system integrator
     *
     * @return bool
     */
    public function getHasPlatformIntegrator(): bool
    {
        return $this->getConfigData(
            Config::XML_HAS_PLATFORM_INTEGRATOR,
            Config::XML_ADYEN_ABSTRACT_PREFIX,
            null,
            true
        );
    }

    /**
     * Returns the name of the platform integrator
     *
     * @return string|null
     */
    public function getPlatformIntegratorName(): ?string
    {
        return $this->getConfigData(
            Config::XML_PLATFORM_INTEGRATOR,
            Config::XML_ADYEN_ABSTRACT_PREFIX,
            null
        );
    }

    /**
     * @param int|null $storeId
     * @return bool
     */
    public function isOutsideCheckoutDataCollectionEnabled(?int $storeId = null): bool
    {
        return $this->getConfigData(
            self::XML_OUTSIDE_CHECKOUT_DATA_COLLECTION,
            Config::XML_ADYEN_ABSTRACT_PREFIX,
            $storeId,
            true
        );
    }

    /**
     * Returns true if the reliability data collection is enabled
     *
     * @param int|null $storeId
     * @return bool
     */
    public function isReliabilityDataCollectionEnabled(?int $storeId = null): bool
    {
        return $this->getConfigData(
            Config::XML_RELIABILITY_DATA_COLLECTION,
            Config::XML_ADYEN_ABSTRACT_PREFIX,
            $storeId,
            true
        );
    }

    /**
     * @param int|null $storeId
     * @return bool
     */
    public function isExpireWebhookIgnored(?int $storeId = null): bool
    {
        return $this->getConfigData(
            self::XML_IGNORE_EXPIRE_WEBHOOK,
            Config::XML_ADYEN_ABSTRACT_PREFIX,
            $storeId,
            true
        );
    }

    /**
     * @param int|null $storeId
     * @return string|null
     */
    public function getCaptureMode(?int $storeId = null): ?string
    {
        return $this->getConfigData(self::XML_CAPTURE_MODE, Config::XML_ADYEN_ABSTRACT_PREFIX, $storeId);
    }

    /**
     * @param int|null $storeId
     * @return string|null
     */
    public function getSepaFlow(?int $storeId = null): ?string
    {
        return $this->getConfigData(self::XML_SEPA_FLOW, Config::XML_ADYEN_ABSTRACT_PREFIX, $storeId);
    }

    /**
     * @param int|null $storeId
     * @return bool
     */
    public function isPaypalManualCapture(?int $storeId = null): bool
    {
        return $this->getConfigData(
            self::XML_PAYPAL_CAPTURE_MODE,
            Config::XML_ADYEN_ABSTRACT_PREFIX,
            $storeId,
            true
        );
    }

    /**
     * @return string|null
     */
    public function getInstallationTime(): ?string
    {
        return $this->getConfigData(
            self::XML_INSTALLATION_TIME,
            Config::XML_ADYEN_ANALYTICS_PREFIX,
            null
        );
    }

    /**
     * @param DateTimeInterface $pluginInstallationTime
     * @return void
     */
    public function setInstallationTime(DateTimeInterface $pluginInstallationTime): void
    {
        $this->setConfigData(
            $pluginInstallationTime->format(DateTimeInterface::ISO8601_EXPANDED),
            self::XML_INSTALLATION_TIME,
            self::XML_ADYEN_ANALYTICS_PREFIX
        );
    }

    /**
     * Returns the payment method title overrides configured by the merchant as a map of
     * `[txVariant => customTitle]`. Returns an empty array when no overrides are configured
     * or when the stored value cannot be decoded.
     *
     * @param int|null $storeId
     * @return array<string, string>
     */
    public function getPaymentMethodTitleOverrides(?int $storeId = null): array
    {
        $serialized = $this->getConfigData(
            self::XML_PAYMENT_METHOD_TITLE_OVERRIDES,
            self::XML_ADYEN_ABSTRACT_PREFIX,
            $storeId
        );

        if (empty($serialized)) {
            return [];
        }

        try {
            $result = $this->serializer->unserialize($serialized);
            return is_array($result) ? $result : [];
        } catch (\InvalidArgumentException $e) {
            return [];
        }
    }

    /**
     * Returns true if the case management capture delay is enabled
     *
     * @param int|null $storeId
     * @return bool
     */
    public function isCaseManagementCaptureDelayEnabled(?int $storeId = null): bool
    {
        return $this->getConfigData(
            self::XML_CASE_MANAGEMENT_CAPTURE_DELAY,
            Config::XML_ADYEN_ABSTRACT_PREFIX,
            $storeId,
            true
        );
    }

    /**
     * Returns the BNPL disclaimer message (plain text with Markdown links) or null if not configured.
     *
     * @param int|null $storeId
     * @return string|null
     */
    public function getBnplDisclaimer(?int $storeId = null): ?string
    {
        $disclaimer = trim((string) $this->getConfigData(
            self::XML_BNPL_DISCLAIMER,
            self::XML_ADYEN_ABSTRACT_PREFIX,
            $storeId
        ));

        return $disclaimer === '' ? null : $disclaimer;
    }

    public function getConfigData(string $field, string $xmlPrefix, ?int $storeId, bool $flag = false): mixed
    {
        $path = implode("/", [self::XML_PAYMENT_PREFIX, $xmlPrefix, $field]);

        if (!$flag) {
            return $this->scopeConfig->getValue($path, ScopeInterface::SCOPE_STORE, $storeId);
        } else {
            return $this->scopeConfig->isSetFlag($path, ScopeInterface::SCOPE_STORE, $storeId);
        }
    }

    public function setConfigData(
        $value,
        string $field,
        string $xmlPrefix,
        string $scope = ScopeConfigInterface::SCOPE_TYPE_DEFAULT,
        int $scopeId = 0
    ): void {
        $path = implode("/", [self::XML_PAYMENT_PREFIX, $xmlPrefix, $field]);
        $this->configWriter->save($path, $value, $scope, $scopeId);
    }

    /**
     * Deletes config data
     * @param string $field
     * @param string $xmlPrefix
     * @param string $scope
     * @param int $scopeId
     * @return void
     */
    public function removeConfigData(
        string $field,
        string $xmlPrefix,
        string $scope = ScopeConfigInterface::SCOPE_TYPE_DEFAULT,
        int $scopeId = 0
    ): void {
        $path = implode("/", [self::XML_PAYMENT_PREFIX, $xmlPrefix, $field]);
        $this->configWriter->delete($path, $scope, $scopeId);
    }
}
