<?php

declare(strict_types=1);

namespace Adyen\Payment\Test\Unit\Controller\Adminhtml;

use Adyen\Payment\Test\Unit\AbstractAdyenTestCase;
use Magento\Backend\App\AbstractAction;
use PHPUnit\Framework\Attributes\DataProvider;

class AdminResourceTest extends AbstractAdyenTestCase
{
    private const CONTROLLER_NAMESPACE = 'Adyen\\Payment\\Controller\\Adminhtml\\';

    private const EXPECTED_RESOURCES = [
        'Configuration\\DownloadApplePayDomainAssociationFile' => 'Magento_Payment::payment',
        'Configuration\\MerchantAccounts' => 'Magento_Payment::payment',
        'Configuration\\WebhookTest' => 'Magento_Payment::payment',
        'Notifications\\Overview' => 'Adyen_Payment::notifications_overview',
        'Notifications\\WebhookReprocess' => 'Adyen_Payment::notifications_overview',
        'Support\\ConfigurationSettings' => 'Adyen_Payment::support',
        'Support\\ConfigurationSettingsForm' => 'Adyen_Payment::support',
        'Support\\OrderProcessing' => 'Adyen_Payment::support',
        'Support\\OrderProcessingForm' => 'Adyen_Payment::support',
        'Support\\OtherTopicsForm' => 'Adyen_Payment::support',
        'Support\\Success' => 'Adyen_Payment::support',
    ];

    public static function controllerProvider(): array
    {
        $controllers = [];
        foreach (self::EXPECTED_RESOURCES as $controller => $resource) {
            $controllers[$controller] = [self::CONTROLLER_NAMESPACE . $controller, $resource];
        }

        return $controllers;
    }

    #[DataProvider('controllerProvider')]
    public function testControllerRequiresItsAclResource(string $controllerClass, string $expectedResource): void
    {
        $this->assertSame($expectedResource, $controllerClass::ADMIN_RESOURCE);
    }

    public function testEveryAdminControllerDefinesItsOwnAclResource(): void
    {
        $controllerDirectory = dirname(__DIR__, 4) . '/Controller/Adminhtml';
        $files = glob($controllerDirectory . '/*/*.php');
        $this->assertNotEmpty($files);

        foreach ($files as $file) {
            $controller = basename(dirname($file)) . '\\' . basename($file, '.php');

            $this->assertArrayHasKey(
                $controller,
                self::EXPECTED_RESOURCES,
                sprintf('Admin controller %s has no expected ACL resource in this test.', $controller)
            );
            $this->assertNotSame(
                AbstractAction::ADMIN_RESOURCE,
                (self::CONTROLLER_NAMESPACE . $controller)::ADMIN_RESOURCE,
                sprintf('Admin controller %s falls back to the default ACL resource.', $controller)
            );
        }
    }
}
