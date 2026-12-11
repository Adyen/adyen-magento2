<?php
/**
 * Adyen Payment module (https://www.adyen.com/)
 *
 * Copyright (c) 2026 Adyen N.V. (https://www.adyen.com/)
 * See LICENSE.txt for license details.
 *
 * Author: Adyen <magento@adyen.com>
 */
declare(strict_types=1);

namespace Adyen\Payment\Setup\Patch\Data;

use Adyen\Payment\Logger\AdyenLogger;
use Adyen\Payment\Model\Cache\Type\AdyenCache;
use Magento\Framework\App\Cache\Manager;
use Magento\Framework\App\DeploymentConfig;
use Magento\Framework\Exception\FileSystemException;
use Magento\Framework\Setup\Patch\DataPatchInterface;

/**
 * Cache types are only enabled by `setup:install`, so the Adyen cache type stays disabled on installations
 * that existed before it was added. Enable it unless the merchant has already enabled or disabled it.
 */
class EnableAdyenCacheType implements DataPatchInterface
{
    public function __construct(
        private readonly Manager $cacheManager,
        private readonly DeploymentConfig $deploymentConfig,
        private readonly AdyenLogger $adyenLogger
    ) {}

    public function apply()
    {
        $cacheTypes = $this->deploymentConfig->get('cache_types') ?? [];

        if (!array_key_exists(AdyenCache::TYPE_IDENTIFIER, $cacheTypes)) {
            try {
                $this->cacheManager->setEnabled([AdyenCache::TYPE_IDENTIFIER], true);
            } catch (FileSystemException $e) {
                $this->adyenLogger->error(sprintf(
                    'The Adyen cache type could not be enabled, run `bin/magento cache:enable %s`: %s',
                    AdyenCache::TYPE_IDENTIFIER,
                    $e->getMessage()
                ));
            }
        }

        return $this;
    }

    public static function getDependencies()
    {
        return [];
    }

    public function getAliases()
    {
        return [];
    }
}
