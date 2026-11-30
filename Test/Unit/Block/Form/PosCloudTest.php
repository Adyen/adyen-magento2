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

namespace Adyen\Payment\Test\Unit\Block\Form;

use Adyen\Payment\Block\Form\PosCloud;
use Adyen\Payment\Helper\CachedConnectedTerminals;
use Adyen\Payment\Helper\Config;
use Adyen\Payment\Helper\Data;
use Adyen\Payment\Helper\PointOfSale;
use Adyen\Payment\Test\Unit\AbstractAdyenTestCase;
use Magento\Backend\Model\Session\Quote;
use Magento\Framework\Serialize\SerializerInterface;
use Magento\Framework\View\Element\Template\Context;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;

#[AllowMockObjectsWithoutExpectations]
class PosCloudTest extends AbstractAdyenTestCase
{
    public static function connectedTerminalsDataProvider(): array
    {
        return [
            'terminals connected' => [
                'connectedTerminals' => ['uniqueTerminalIds' => ['P400Plus-123456789']],
                'expected' => ['P400Plus-123456789']
            ],
            'no terminals connected' => [
                'connectedTerminals' => [],
                'expected' => []
            ]
        ];
    }

    #[DataProvider('connectedTerminalsDataProvider')]
    public function testGetConnectedTerminalsUsesStoreOfAdminOrder(array $connectedTerminals, array $expected)
    {
        $backendSession = $this->createMockWithMethods(Quote::class, [], ['getStoreId']);
        $backendSession->method('getStoreId')->willReturn('2');

        $cachedConnectedTerminals = $this->createMock(CachedConnectedTerminals::class);
        $cachedConnectedTerminals->expects($this->once())
            ->method('getConnectedTerminals')
            ->with(2)
            ->willReturn($connectedTerminals);

        $block = new PosCloud(
            $this->createMock(Context::class),
            $cachedConnectedTerminals,
            $this->createMock(SerializerInterface::class),
            $this->createMock(Data::class),
            $backendSession,
            $this->createMock(PointOfSale::class),
            $this->createMock(Config::class)
        );

        $this->assertSame($expected, $block->getConnectedTerminals());
    }
}
