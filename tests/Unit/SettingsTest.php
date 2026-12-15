<?php

declare(strict_types=1);

namespace CoolPay\Whmcs\Tests\Unit;

use CoolPay\Whmcs\Settings;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SettingsTest extends TestCase
{
    public function testDefaults(): void
    {
        $settings = new Settings([]);

        $this->assertSame([], $settings->allowedMethods());
        $this->assertSame(86400, $settings->lifetime());
        $this->assertSame('INV-', $settings->prefix());
        $this->assertFalse($settings->debug());
        $this->assertNull($settings->mode());
        $this->assertSame('CoolPay', $settings->displayName());
        $this->assertSame('https://api.coolpay.id', Settings::apiBase());
        $this->assertSame('https://coolpay.id', Settings::jsBase());
    }

    public function testAllowedMethodsAreParsed(): void
    {
        $settings = new Settings(['allowedMethods' => " QRIS, va_bca;va_bca  va_mandiri,, bad code!, <x> "]);

        // "code!" and "<x>" are not method codes; unknown but well-formed codes are left for CoolPay to refuse.
        $this->assertSame(['qris', 'va_bca', 'va_mandiri', 'bad'], $settings->allowedMethods());
    }

    /**
     * @return array<string, array{string, int}>
     */
    public static function lifetimes(): array
    {
        return [
            'default' => ['', 86400],
            'one hour' => ['3600', 3600],
            'below minimum' => ['600', 3600],
            'above maximum' => ['172800', 86400],
            'not a number' => ['1 day', 86400],
            'negative' => ['-5', 86400],
            'two hours' => [' 7200 ', 7200],
        ];
    }

    #[DataProvider('lifetimes')]
    public function testLifetimeIsClamped(string $value, int $expected): void
    {
        $this->assertSame($expected, (new Settings(['sessionLifetime' => $value]))->lifetime());
    }

    public function testPrefixAndInvoiceReferences(): void
    {
        $settings = new Settings(['merchantRefPrefix' => 'HOST-']);

        $this->assertSame('HOST-42', $settings->merchantRef(42));
        $this->assertSame(42, $settings->invoiceIdFromRef('HOST-42'));
        $this->assertNull($settings->invoiceIdFromRef('INV-42'));
        $this->assertNull($settings->invoiceIdFromRef('HOST-042'));
        $this->assertNull($settings->invoiceIdFromRef('HOST-42a'));
        $this->assertNull($settings->invoiceIdFromRef('HOST-'));
        $this->assertNull($settings->invoiceIdFromRef('HOST-99999999999'));
        $this->assertSame('INV-', (new Settings(['merchantRefPrefix' => 'bad prefix!']))->prefix());
        $this->assertSame('INV-', (new Settings(['merchantRefPrefix' => str_repeat('A', 21)]))->prefix());
    }

    public function testModeComesFromTheKey(): void
    {
        $this->assertSame('sandbox', (new Settings(['secretKey' => 'cp_test_sk_x']))->mode());
        $this->assertSame('live', (new Settings(['secretKey' => ' cp_live_sk_x ']))->mode());
        $this->assertNull((new Settings(['secretKey' => 'cp_test_whsec_x']))->mode());
    }

    public function testDebugFlag(): void
    {
        $this->assertTrue((new Settings(['debugLog' => 'on']))->debug());
        $this->assertFalse((new Settings(['debugLog' => '']))->debug());
    }
}
