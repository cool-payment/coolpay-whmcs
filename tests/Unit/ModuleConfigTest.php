<?php

declare(strict_types=1);

namespace CoolPay\Whmcs\Tests\Unit;

use CoolPay\Whmcs\Tests\TestCase;
use WHMCS\Config\Setting;

final class ModuleConfigTest extends TestCase
{
    public function testMetaData(): void
    {
        $this->assertSame([
            'DisplayName' => 'CoolPay',
            'APIVersion' => '1.1',
            'DisableLocalCreditCardInput' => true,
            'TokenisedStorage' => false,
        ], coolpay_MetaData());
    }

    public function testConfigFields(): void
    {
        $config = coolpay_config();

        $this->assertSame(['FriendlyName', 'secretKey', 'callbackSecret', 'allowedMethods', 'sessionLifetime', 'merchantRefPrefix', 'debugLog'], array_keys($config));
        $this->assertSame(['Type' => 'System', 'Value' => 'CoolPay'], $config['FriendlyName']);
        $this->assertSame('password', $config['secretKey']['Type']);
        $this->assertSame('password', $config['callbackSecret']['Type']);
        $this->assertSame('text', $config['allowedMethods']['Type']);
        $this->assertStringContainsString('qris, va_bca', $config['allowedMethods']['Description']);
        $this->assertSame('86400', $config['sessionLifetime']['Default']);
        $this->assertStringContainsString('3600', $config['sessionLifetime']['Description']);
        $this->assertSame('INV-', $config['merchantRefPrefix']['Default']);
        $this->assertSame('yesno', $config['debugLog']['Type']);
        foreach ($config as $name => $field) {
            if ($name !== 'FriendlyName') {
                $this->assertArrayHasKey('FriendlyName', $field, $name);
                $this->assertArrayHasKey('Description', $field, $name);
            }
        }
    }

    public function testConfigShowsTheCallbackUrlFromTheSystemUrl(): void
    {
        $this->assertStringContainsString(
            'https://billing.example.test/modules/gateways/callback/coolpay.php',
            coolpay_config()['callbackSecret']['Description']
        );
    }

    public function testCallbackUrlHintIsEscaped(): void
    {
        Setting::setValue('SystemURL', 'https://billing.example.test/"><script>alert(1)</script>/');

        $description = coolpay_config()['callbackSecret']['Description'];

        $this->assertStringNotContainsString('<script>', $description);
        $this->assertStringContainsString('&quot;&gt;&lt;script&gt;', $description);
    }
}
