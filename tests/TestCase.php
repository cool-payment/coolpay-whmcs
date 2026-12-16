<?php

declare(strict_types=1);

namespace CoolPay\Whmcs\Tests;

use CoolPay\Webhook;
use CoolPay\Whmcs\Gateway;
use CoolPay\Whmcs\SessionStore;
use CoolPay\Whmcs\Tests\Support\FakeTransport;
use CoolPay\Whmcs\Tests\Support\Harness;
use CoolPay\Whmcs\Tests\Support\HarnessServer;
use WHMCS\Database\Capsule;

abstract class TestCase extends \PHPUnit\Framework\TestCase
{
    /** Fake values: well-formed, never valid anywhere. */
    protected const SECRET_KEY = 'cp_test_sk_FAKEFAKEFAKEFAKE0123456789';
    protected const LIVE_KEY = 'cp_live_sk_FAKEFAKEFAKEFAKE0123456789';
    protected const CALLBACK_SECRET = 'cp_test_whsec_fake_callback_secret_for_tests';
    protected const LIVE_CALLBACK_SECRET = 'cp_live_whsec_fake_live_callback_secret_for_tests';

    protected FakeTransport $transport;

    protected string $systemUrl = 'https://billing.example.test';

    protected function setUp(): void
    {
        parent::setUp();
        Harness::reset($this->systemUrl);
        Harness::configureGateway($this->gatewaySettings());
        $this->transport = new FakeTransport();
        Gateway::$transport = $this->transport;
    }

    protected function tearDown(): void
    {
        Gateway::$transport = null;
        parent::tearDown();
    }

    /**
     * @return array<string, string>
     */
    protected function gatewaySettings(): array
    {
        return [
            'testMode' => 'on',
            'sandboxSecretKey' => self::SECRET_KEY,
            'sandboxCallbackSecret' => self::CALLBACK_SECRET,
            'liveSecretKey' => '',
            'liveCallbackSecret' => '',
            'allowedMethods' => '',
            'sessionLifetime' => '86400',
            'merchantRefPrefix' => 'INV-',
            'debugLog' => '',
        ];
    }

    /**
     * @param array<string, string> $settings
     */
    protected function setGateway(array $settings): void
    {
        Harness::configureGateway(array_merge($this->gatewaySettings(), $settings));
    }

    protected function invoice(string $amount = '300000.00'): int
    {
        return Harness::createInvoice([['Hosting Paket Rumahan 12 bulan', $amount]]);
    }

    /** A session as coolpay_link() stores it. */
    protected function storeSession(int $invoiceId, int $amount, string $mode = 'sandbox', ?int $expiresAt = null, int $attempt = 1, string $id = ''): void
    {
        SessionStore::ensureTable();
        $now = gmdate('Y-m-d H:i:s');
        Capsule::table(SessionStore::TABLE)->insert([
            'invoice_id' => $invoiceId,
            'session_id' => $id !== '' ? $id : 'cs_' . bin2hex(random_bytes(8)),
            'token' => 'tok_' . bin2hex(random_bytes(12)),
            'amount' => $amount,
            'mode' => $mode,
            'attempt' => $attempt,
            'expires_at' => gmdate('Y-m-d H:i:s', $expiresAt ?? time() + 86400),
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    /**
     * A checkout session answer of POST /v1/checkout/sessions.
     *
     * @return array<string, mixed>
     */
    protected static function sessionResponse(string $id = 'cs_01', string $token = 'tok_abc123', int $amount = 300000, ?int $expiresAt = null): array
    {
        return [
            'id' => $id,
            'token' => $token,
            'status' => 'open',
            'mode' => 'sandbox',
            'merchant_ref' => 'INV-1',
            'amount' => $amount,
            'shipping_fee' => 0,
            'methods' => ['qris', 'va_bca'],
            'items' => [],
            'expires_at' => gmdate('Y-m-d\TH:i:s.000\Z', $expiresAt ?? time() + 86400),
            'created_at' => gmdate('Y-m-d\TH:i:s.000\Z'),
        ];
    }

    /**
     * A callback body like CoolPay sends.
     *
     * @param array<string, mixed> $overrides
     */
    protected static function callbackBody(int $invoiceId, array $overrides = []): string
    {
        return (string) json_encode(array_merge([
            'event' => 'payment.succeeded',
            'reference' => 'TEST-0007',
            'merchant_code' => 'MRC-1000001',
            'merchant_ref' => 'INV-' . $invoiceId,
            'amount' => 300000,
            'fee' => 4000,
            'total_paid' => 300000,
            'method' => 'VA_BCA',
            'status' => 'PAID',
            'paid_at' => '2026-12-16T10:00:00.000Z',
            'sandbox' => true,
        ], $overrides), JSON_UNESCAPED_SLASHES);
    }

    protected function server(): HarnessServer
    {
        return HarnessServer::get(COOLPAY_WHMCS_TEST_DOCROOT);
    }

    /**
     * Posts a callback to the real modules/gateways/callback/coolpay.php.
     *
     * @return array{status: int, body: string, json: array<string, mixed>|null}
     */
    /** Live mode with both pairs filled in. */
    protected function useLiveMode(): void
    {
        $this->setGateway(['testMode' => '', 'liveSecretKey' => self::LIVE_KEY, 'liveCallbackSecret' => self::LIVE_CALLBACK_SECRET]);
    }

    protected function sendCallback(string $body, ?string $signature = null): array
    {
        $headers = ['Content-Type' => 'application/json', 'User-Agent' => 'CoolPay-Callback/1.0', 'X-CoolPay-Event' => 'payment'];
        $signature ??= Webhook::computeSignature($body, self::CALLBACK_SECRET);
        if ($signature !== '') {
            $headers['X-CoolPay-Signature'] = $signature;
        }
        $response = $this->server()->request('POST', '/modules/gateways/callback/coolpay.php', $body, $headers);
        $json = json_decode($response['body'], true);

        return $response + ['json' => is_array($json) ? $json : null];
    }

    /**
     * @return list<string> the Gateway Log results, oldest first
     */
    protected static function logResults(): array
    {
        return Capsule::table('tblgatewaylog')->orderBy('id')->pluck('result')->map(static fn ($r) => (string) $r)->all();
    }

    protected static function lastLogData(): string
    {
        return (string) Capsule::table('tblgatewaylog')->orderBy('id', 'desc')->value('data');
    }

    protected static function invoiceStatus(int $invoiceId): string
    {
        return (string) Capsule::table('tblinvoices')->where('id', $invoiceId)->value('status');
    }
}
