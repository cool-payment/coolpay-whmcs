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

    public function testTheMerchantRefMapsToAnInvoiceExactly(): void
    {
        $settings = new Settings(['merchantRefPrefix' => 'INV-']);

        $this->assertSame(42, $settings->invoiceIdFromRef('INV-42'));
        $this->assertSame(4294967295, $settings->invoiceIdFromRef('INV-4294967295'));
        // The prefix is compared case-sensitively and only digits may follow it, with nothing before or after.
        foreach (['inv-42', 'Inv-42', 'INV-42' . "\n", ' INV-42', 'INV-42 ', 'XINV-42', 'INV-+42', 'INV--42', 'INV-4 2', 'INV-4.2', 'INV-0', 'INV-4294967296', "INV-\u{0664}\u{0662}"] as $ref) {
            $this->assertNull($settings->invoiceIdFromRef($ref), json_encode($ref));
        }
        $this->assertNull((new Settings(['merchantRefPrefix' => 'Host.']))->invoiceIdFromRef('host.42'));
    }

    public function testThePrefixMustNotEndWithADigit(): void
    {
        // With a digit at the end, "INV1" + invoice 23 and "INV" + invoice 123 would be the same merchant_ref.
        foreach (['INV-', 'HOST_', 'A', 'inv.', 'TAGIHAN-2026-X', str_repeat('A', 20)] as $good) {
            $this->assertTrue(Settings::validPrefix($good), $good);
        }
        foreach (['INV1', 'INV-2026', '7', '', 'INV 1-', str_repeat('A', 21), 'INV/', "INV-\n"] as $bad) {
            $this->assertFalse(Settings::validPrefix($bad), $bad);
        }
        $this->assertSame('INV-', (new Settings(['merchantRefPrefix' => 'INV1']))->prefix());
    }

    public function testEndpointsMustUseHttpsExceptOnLoopback(): void
    {
        $this->assertSame('https://api.example.test', Settings::baseUrl('https://api.example.test/'));
        $this->assertSame('https://api.example.test:8443/v', Settings::baseUrl('https://api.example.test:8443/v'));
        $this->assertSame('http://127.0.0.1:3043', Settings::baseUrl('http://127.0.0.1:3043'));
        $this->assertSame('http://localhost:3043', Settings::baseUrl('http://localhost:3043/'));
        $this->assertSame('http://[::1]:3043', Settings::baseUrl('http://[::1]:3043'));
        foreach (['http://api.example.test', 'http://localhost.example.test', 'http://user@localhost', 'ftp://localhost', 'javascript:alert(1)', 'https://a b', '', null, 42] as $bad) {
            $this->assertNull(Settings::baseUrl($bad), var_export($bad, true));
        }
    }

    /** @return array<string, string> */
    private static function pairs(): array
    {
        return [
            'sandboxSecretKey' => 'cp_test_sk_sandboxkey',
            'sandboxCallbackSecret' => 'cp_test_whsec_sandboxsecret',
            'liveSecretKey' => ' cp_live_sk_livekey ',
            'liveCallbackSecret' => 'cp_live_whsec_livesecret',
        ];
    }

    public function testTestModePicksThePair(): void
    {
        $sandbox = new Settings(['testMode' => 'on'] + self::pairs());
        $live = new Settings(['testMode' => ''] + self::pairs());

        $this->assertSame('sandbox', $sandbox->activeMode());
        $this->assertSame('sandbox', $sandbox->mode());
        $this->assertSame('cp_test_sk_sandboxkey', $sandbox->secretKey());
        $this->assertSame('cp_test_whsec_sandboxsecret', $sandbox->callbackSecret());
        $this->assertSame(['cp_test_whsec_sandboxsecret', 'cp_live_whsec_livesecret'], $sandbox->callbackSecrets());

        $this->assertSame('live', $live->activeMode());
        $this->assertSame('live', $live->mode());
        $this->assertSame('cp_live_sk_livekey', $live->secretKey());
        $this->assertSame(['cp_live_whsec_livesecret', 'cp_test_whsec_sandboxsecret'], $live->callbackSecrets());
        $this->assertSame('live', (new Settings([]))->activeMode());
    }

    public function testAKeyInTheWrongFieldCountsAsMissing(): void
    {
        $settings = new Settings([
            'testMode' => 'on',
            'sandboxSecretKey' => 'cp_live_sk_livekey',
            'sandboxCallbackSecret' => 'cp_live_whsec_livesecret',
            'liveSecretKey' => '',
            'liveCallbackSecret' => 'cp_test_whsec_x',
        ]);

        $this->assertSame('', $settings->secretKey());
        $this->assertNull($settings->mode());
        $this->assertSame([], $settings->callbackSecrets());
        $this->assertSame('other_mode', $settings->callbackSecretProblem('sandbox'));
        $this->assertSame('other_mode', $settings->callbackSecretProblem('live'));
        $this->assertSame(['cp_live_sk_livekey', 'cp_live_whsec_livesecret', 'cp_test_whsec_x'], $settings->allSecrets());
    }

    public function testTheProblemOfACallbackSecretFieldIsNamedWithoutItsValue(): void
    {
        $problems = [
            '' => 'empty',
            'cp_test_whsec_ok' => null,
            " cp_test_whsec_ok\n" => null,
            'cp_live_whsec_x' => 'other_mode',
            'cp_test_sk_x' => 'secret_key',
            'cp_live_sk_x' => 'secret_key',
            'whsec_x' => 'malformed',
            'cp_test_whsec_has space' => 'malformed',
            'cp_test_whsec_' => 'malformed',
        ];
        foreach ($problems as $value => $problem) {
            $this->assertSame($problem, (new Settings(['sandboxCallbackSecret' => (string) $value]))->callbackSecretProblem('sandbox'), var_export($value, true));
        }
        $this->assertSame('Callback secret sandbox', Settings::callbackSecretLabel('sandbox'));
        $this->assertSame('Callback secret live', Settings::callbackSecretLabel('live'));
    }

    public function testOnlyOnePairCanBeFilledIn(): void
    {
        $settings = new Settings(['testMode' => 'on', 'sandboxSecretKey' => 'cp_test_sk_k', 'sandboxCallbackSecret' => 'cp_test_whsec_s']);

        $this->assertSame('sandbox', $settings->mode());
        $this->assertSame(['cp_test_whsec_s'], $settings->callbackSecrets());
        $this->assertNull((new Settings(['testMode' => '', 'sandboxSecretKey' => 'cp_test_sk_k']))->mode());
    }

    public function testDebugFlag(): void
    {
        $this->assertTrue((new Settings(['debugLog' => 'on']))->debug());
        $this->assertFalse((new Settings(['debugLog' => '']))->debug());
    }
}
