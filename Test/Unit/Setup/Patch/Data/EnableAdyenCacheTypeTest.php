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

namespace Adyen\Payment\Test\Unit\Setup\Patch\Data;

use Adyen\Payment\Logger\AdyenLogger;
use Adyen\Payment\Setup\Patch\Data\EnableAdyenCacheType;
use Adyen\Payment\Test\Unit\AbstractAdyenTestCase;
use Magento\Framework\App\Cache\Manager;
use Magento\Framework\App\DeploymentConfig;
use Magento\Framework\Exception\FileSystemException;
use Magento\Framework\Phrase;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;

#[AllowMockObjectsWithoutExpectations]
class EnableAdyenCacheTypeTest extends AbstractAdyenTestCase
{
    private Manager&MockObject $cacheManager;
    private DeploymentConfig&MockObject $deploymentConfig;
    private AdyenLogger&MockObject $adyenLogger;
    private EnableAdyenCacheType $patch;

    protected function setUp(): void
    {
        $this->cacheManager = $this->createMock(Manager::class);
        $this->deploymentConfig = $this->createMock(DeploymentConfig::class);
        $this->adyenLogger = $this->createMock(AdyenLogger::class);

        $this->patch = new EnableAdyenCacheType($this->cacheManager, $this->deploymentConfig, $this->adyenLogger);
    }

    public static function cacheTypeNotConfiguredDataProvider(): array
    {
        return [
            'no cache types configured' => ['cacheTypes' => null],
            'adyen cache type missing' => ['cacheTypes' => ['config' => 1, 'full_page' => 1]]
        ];
    }

    #[DataProvider('cacheTypeNotConfiguredDataProvider')]
    public function testApplyEnablesAdyenCacheTypeWhenNotConfigured(?array $cacheTypes): void
    {
        $this->deploymentConfig->method('get')->with('cache_types')->willReturn($cacheTypes);

        $this->cacheManager->expects($this->once())
            ->method('setEnabled')
            ->with(['adyen'], true);

        $this->assertSame($this->patch, $this->patch->apply());
    }

    public static function cacheTypeConfiguredDataProvider(): array
    {
        return [
            'adyen cache type enabled' => ['status' => 1],
            'adyen cache type disabled by the merchant' => ['status' => 0]
        ];
    }

    #[DataProvider('cacheTypeConfiguredDataProvider')]
    public function testApplyKeepsConfiguredAdyenCacheTypeStatus(int $status): void
    {
        $this->deploymentConfig->method('get')->with('cache_types')->willReturn(['config' => 1, 'adyen' => $status]);

        $this->cacheManager->expects($this->never())->method('setEnabled');

        $this->patch->apply();
    }

    public function testApplyLogsErrorWhenEnvConfigIsNotWritable(): void
    {
        $this->deploymentConfig->method('get')->with('cache_types')->willReturn([]);
        $this->cacheManager->method('setEnabled')
            ->willThrowException(new FileSystemException(new Phrase('env.php is not writable')));

        $this->adyenLogger->expects($this->once())
            ->method('error')
            ->with($this->stringContains('bin/magento cache:enable adyen'));

        $this->assertSame($this->patch, $this->patch->apply());
    }

    public function testGetDependenciesAndAliasesAreEmpty(): void
    {
        $this->assertSame([], EnableAdyenCacheType::getDependencies());
        $this->assertSame([], $this->patch->getAliases());
    }
}
