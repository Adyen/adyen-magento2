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

namespace Adyen\Payment\Helper;

use Adyen\AdyenException;
use Adyen\Payment\Model\Cache\Type\AdyenCache;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\Serialize\SerializerInterface;

class CachedConnectedTerminals
{
    const CACHE_ID_PREFIX = 'adyen_connected_terminals_';
    const CACHE_LIFETIME = 300;

    /**
     * @param ConnectedTerminals $connectedTerminalsHelper
     * @param AdyenCache $cache
     * @param SerializerInterface $serializer
     * @param Data $adyenHelper
     * @param Config $configHelper
     */
    public function __construct(
        private readonly ConnectedTerminals $connectedTerminalsHelper,
        private readonly AdyenCache $cache,
        private readonly SerializerInterface $serializer,
        private readonly Data $adyenHelper,
        private readonly Config $configHelper
    ) { }

    /**
     * Returns the connected terminals from the cache and requests them from Adyen if they are not cached yet.
     *
     * @param int $storeId
     * @return array
     * @throws AdyenException
     * @throws LocalizedException
     * @throws NoSuchEntityException
     */
    public function getConnectedTerminals(int $storeId): array
    {
        $cacheId = $this->getCacheId($storeId);

        $cachedConnectedTerminals = $this->cache->load($cacheId);
        if (!empty($cachedConnectedTerminals)) {
            return $this->serializer->unserialize($cachedConnectedTerminals);
        }

        $connectedTerminals = $this->connectedTerminalsHelper->getConnectedTerminals($storeId);

        if (!empty($connectedTerminals['uniqueTerminalIds'])) {
            $this->cache->save(
                $this->serializer->serialize($connectedTerminals),
                $cacheId,
                [],
                self::CACHE_LIFETIME
            );
        }

        return $connectedTerminals;
    }

    /**
     * Builds the cache ID from the parameters of the /connectedTerminals request and the environment.
     *
     * @param int $storeId
     * @return string
     */
    private function getCacheId(int $storeId): string
    {
        $cacheKeyParts = [
            $this->configHelper->isDemoMode($storeId) ? 'test' : 'live',
            $this->adyenHelper->getAdyenMerchantAccount('adyen_pos_cloud', $storeId),
            $this->adyenHelper->getPosStoreId($storeId)
        ];

        return self::CACHE_ID_PREFIX . hash('sha256', implode('|', $cacheKeyParts));
    }
}
