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

        $this->assertSame([
            'FriendlyName', 'testMode', 'sandboxSecretKey', 'sandboxCallbackSecret', 'liveSecretKey', 'liveCallbackSecret',
            'allowedMethods', 'sessionLifetime', 'merchantRefPrefix', 'debugLog',
        ], array_keys($config));
        $this->assertSame(['Type' => 'System', 'Value' => 'CoolPay'], $config['FriendlyName']);
        $this->assertSame('yesno', $config['testMode']['Type']);
        $this->assertSame('Test Mode', $config['testMode']['FriendlyName']);
        foreach (['sandboxSecretKey', 'sandboxCallbackSecret', 'liveSecretKey', 'liveCallbackSecret'] as $field) {
            $this->assertSame('password', $config[$field]['Type'], $field);
        }
        $this->assertStringContainsString('cp_test_sk_', $config['sandboxSecretKey']['Description']);
        $this->assertStringContainsString('cp_live_whsec_', $config['liveCallbackSecret']['Description']);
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

    public function testSavingAPrefixThatEndsWithADigitIsRefused(): void
    {
        coolpay_config_validate(['merchantRefPrefix' => 'INV-'] + $this->gatewaySettings());
        coolpay_config_validate(['merchantRefPrefix' => ''] + $this->gatewaySettings());

        $this->expectException(\WHMCS\Exception\Module\InvalidConfiguration::class);
        $this->expectExceptionMessage('tidak boleh diakhiri angka');
        coolpay_config_validate(['merchantRefPrefix' => 'INV1'] + $this->gatewaySettings());
    }

    public function testTheSettingsSayOneAccountServesOneInstall(): void
    {
        $this->assertStringContainsString('Satu akun CoolPay hanya untuk satu instalasi WHMCS', coolpay_config()['sandboxCallbackSecret']['Description']);
        $this->assertStringContainsString('tidak boleh diakhiri angka', coolpay_config()['merchantRefPrefix']['Description']);
    }

    public function testConfigShowsTheCallbackUrlFromTheSystemUrl(): void
    {
        foreach (['sandboxCallbackSecret', 'liveCallbackSecret'] as $field) {
            $this->assertStringContainsString(
                'https://billing.example.test/modules/gateways/callback/coolpay.php',
                coolpay_config()[$field]['Description']
            );
        }
    }

    public function testCallbackUrlHintIsEscaped(): void
    {
        Setting::setValue('SystemURL', 'https://billing.example.test/"><script>alert(1)</script>/');

        $description = coolpay_config()['sandboxCallbackSecret']['Description'];

        $this->assertStringNotContainsString('<script>', $description);
        $this->assertStringContainsString('&quot;&gt;&lt;script&gt;', $description);
    }
}
