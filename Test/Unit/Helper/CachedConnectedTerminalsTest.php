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

namespace Adyen\Payment\Test\Unit\Helper;

use Adyen\Payment\Helper\CachedConnectedTerminals;
use Adyen\Payment\Helper\Config;
use Adyen\Payment\Helper\ConnectedTerminals;
use Adyen\Payment\Helper\Data;
use Adyen\Payment\Model\Cache\Type\AdyenCache;
use Adyen\Payment\Test\Unit\AbstractAdyenTestCase;
use Magento\Framework\Serialize\Serializer\Json;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;

#[AllowMockObjectsWithoutExpectations]
class CachedConnectedTerminalsTest extends AbstractAdyenTestCase
{
    private const STORE_ID = 1;
    private const CONNECTED_TERMINALS = ['uniqueTerminalIds' => ['P400Plus-123456789', 'S1F2-000158234567890']];

    private ConnectedTerminals&MockObject $connectedTerminalsHelper;
    private AdyenCache&MockObject $cache;

    public function testGetConnectedTerminalsReturnsCachedValueWithoutApiCall()
    {
        $cachedConnectedTerminals = $this->createCachedConnectedTerminals(true, 'TestMerchant', 'POS_STORE_1');

        $this->cache->expects($this->once())
            ->method('load')
            ->with($this->stringStartsWith(CachedConnectedTerminals::CACHE_ID_PREFIX))
            ->willReturn(json_encode(self::CONNECTED_TERMINALS));
        $this->connectedTerminalsHelper->expects($this->never())->method('getConnectedTerminals');
        $this->cache->expects($this->never())->method('save');

        $this->assertSame(self::CONNECTED_TERMINALS, $cachedConnectedTerminals->getConnectedTerminals(self::STORE_ID));
    }

    public function testGetConnectedTerminalsRequestsAndCachesTerminalsOnCacheMiss()
    {
        $cachedConnectedTerminals = $this->createCachedConnectedTerminals(true, 'TestMerchant', 'POS_STORE_1');

        $loadedCacheId = null;
        $this->cache->expects($this->once())
            ->method('load')
            ->willReturnCallback(function (string $cacheId) use (&$loadedCacheId) {
                $loadedCacheId = $cacheId;
                return false;
            });
        $this->connectedTerminalsHelper->expects($this->once())
            ->method('getConnectedTerminals')
            ->with(self::STORE_ID)
            ->willReturn(self::CONNECTED_TERMINALS);
        $this->cache->expects($this->once())
            ->method('save')
            ->with(
                json_encode(self::CONNECTED_TERMINALS),
                $this->callback(function (string $cacheId) use (&$loadedCacheId) {
                    return $cacheId === $loadedCacheId;
                }),
                [],
                300
            );

        $this->assertSame(self::CONNECTED_TERMINALS, $cachedConnectedTerminals->getConnectedTerminals(self::STORE_ID));
    }

    public static function noTerminalsDataProvider(): array
    {
        return [
            'request failed or POS API key missing' => ['connectedTerminals' => []],
            'no terminals connected' => ['connectedTerminals' => ['uniqueTerminalIds' => []]]
        ];
    }

    #[DataProvider('noTerminalsDataProvider')]
    public function testGetConnectedTerminalsDoesNotCacheResponseWithoutTerminals(array $connectedTerminals)
    {
        $cachedConnectedTerminals = $this->createCachedConnectedTerminals(true, 'TestMerchant', 'POS_STORE_1');

        $this->cache->method('load')->willReturn(false);
        $this->connectedTerminalsHelper->expects($this->once())
            ->method('getConnectedTerminals')
            ->willReturn($connectedTerminals);
        $this->cache->expects($this->never())->method('save');

        $this->assertSame($connectedTerminals, $cachedConnectedTerminals->getConnectedTerminals(self::STORE_ID));
    }

    public static function cacheIdConfigurationDataProvider(): array
    {
        return [
            'different environment' => [
                'first' => [true, 'TestMerchant', 'POS_STORE_1'],
                'second' => [false, 'TestMerchant', 'POS_STORE_1'],
                'sameCacheId' => false
            ],
            'different merchant account' => [
                'first' => [true, 'TestMerchant', 'POS_STORE_1'],
                'second' => [true, 'OtherMerchant', 'POS_STORE_1'],
                'sameCacheId' => false
            ],
            'different POS store ID' => [
                'first' => [true, 'TestMerchant', 'POS_STORE_1'],
                'second' => [true, 'TestMerchant', 'POS_STORE_2'],
                'sameCacheId' => false
            ],
            'POS store ID not configured' => [
                'first' => [true, 'TestMerchant', 'POS_STORE_1'],
                'second' => [true, 'TestMerchant', null],
                'sameCacheId' => false
            ],
            'same configuration on another Magento store' => [
                'first' => [true, 'TestMerchant', 'POS_STORE_1'],
                'second' => [true, 'TestMerchant', 'POS_STORE_1'],
                'sameCacheId' => true
            ]
        ];
    }

    #[DataProvider('cacheIdConfigurationDataProvider')]
    public function testCacheIdDependsOnEnvironmentMerchantAccountAndPosStoreId(
        array $first,
        array $second,
        bool $sameCacheId
    ) {
        $this->assertSame(
            $sameCacheId,
            $this->getLoadedCacheId(1, ...$first) === $this->getLoadedCacheId(2, ...$second)
        );
    }

    private function getLoadedCacheId(
        int $storeId,
        bool $isDemoMode,
        string $merchantAccount,
        ?string $posStoreId
    ): string {
        $cachedConnectedTerminals = $this->createCachedConnectedTerminals(
            $isDemoMode,
            $merchantAccount,
            $posStoreId,
            $storeId
        );

        $loadedCacheId = null;
        $this->cache->method('load')->willReturnCallback(function (string $cacheId) use (&$loadedCacheId) {
            $loadedCacheId = $cacheId;
            return json_encode(self::CONNECTED_TERMINALS);
        });

        $cachedConnectedTerminals->getConnectedTerminals($storeId);

        return $loadedCacheId;
    }

    private function createCachedConnectedTerminals(
        bool $isDemoMode,
        string $merchantAccount,
        ?string $posStoreId,
        int $storeId = self::STORE_ID
    ): CachedConnectedTerminals {
        $this->connectedTerminalsHelper = $this->createMock(ConnectedTerminals::class);
        $this->cache = $this->createMock(AdyenCache::class);

        $configHelper = $this->createMock(Config::class);
        $configHelper->method('isDemoMode')->with($storeId)->willReturn($isDemoMode);

        $adyenHelper = $this->createMock(Data::class);
        $adyenHelper->method('getAdyenMerchantAccount')
            ->with('adyen_pos_cloud', $storeId)
            ->willReturn($merchantAccount);
        $adyenHelper->method('getPosStoreId')->with($storeId)->willReturn($posStoreId);

        return new CachedConnectedTerminals(
            $this->connectedTerminalsHelper,
            $this->cache,
            new Json(),
            $adyenHelper,
            $configHelper
        );
    }
}
