<?php

declare(strict_types=1);

namespace CoolPay\Whmcs\Tests\Unit;

use CoolPay\Whmcs\SessionStore;
use CoolPay\Whmcs\Tests\Support\Harness;
use CoolPay\Whmcs\Tests\TestCase;
use WHMCS\Config\Setting;
use WHMCS\Database\Capsule;

final class LinkTest extends TestCase
{
    /**
     * The _link output for an invoice, with the parameters WHMCS builds (getGatewayVariables with the invoice).
     */
    private function link(int $invoiceId): string
    {
        return coolpay_link(getGatewayVariables('coolpay', $invoiceId));
    }

    public function testCreatesASessionAndRendersThePayButton(): void
    {
        $id = $this->invoice();
        $this->transport->push(201, self::sessionResponse('cs_01', 'tok_abc123'));

        $html = $this->link($id);

        $this->assertCount(1, $this->transport->requests);
        $request = $this->transport->requests[0];
        $this->assertSame('POST', $request->getMethod());
        $this->assertSame('https://api.coolpay.id/v1/checkout/sessions', $request->getUrl());
        $this->assertSame('Bearer ' . self::SECRET_KEY, $request->getHeader('Authorization'));
        $this->assertMatchesRegularExpression('/^whmcs-[0-9a-f]{10}-' . $id . '-300000-sandbox-1$/', (string) $request->getHeader('Idempotency-Key'));
        $this->assertStringStartsWith('CoolPay-WHMCS/1.0.0 (WHMCS 8.13.1-release.1; PHP ', (string) $request->getHeader('User-Agent'));
        $this->assertSame([
            'merchant_ref' => 'INV-' . $id,
            'amount' => 300000,
            'items' => [['name' => 'Hosting Paket Rumahan 12 bulan', 'qty' => 1, 'price' => 300000]],
            'expires_in' => 86400,
            'customer' => ['name' => 'Budi Santoso', 'email' => 'budi.santoso@example.com', 'phone' => '081234567890'],
        ], $this->transport->body());

        $this->assertStringContainsString('>Bayar sekarang</button>', $html);
        $this->assertStringContainsString('data-coolpay-token="tok_abc123"', $html);
        $this->assertStringContainsString('data-coolpay-success-url="https://billing.example.test/viewinvoice.php?id=' . $id . '&amp;paymentsuccess=true"', $html);
        $this->assertStringContainsString('<script src="https://coolpay.id/v1/coolpay.js"></script>', $html);
        $this->assertStringContainsString('window.CoolPay.pay(button.getAttribute(\'data-coolpay-token\')', $html);
        $this->assertStringContainsString('QRIS dan Virtual Account', $html);

        $row = Capsule::table(SessionStore::TABLE)->where('invoice_id', $id)->first();
        $this->assertNotNull($row);
        $this->assertSame('cs_01', $row->session_id);
        $this->assertSame('tok_abc123', $row->token);
        $this->assertSame(300000, (int) $row->amount);
        $this->assertSame('sandbox', $row->mode);
        $this->assertSame(1, (int) $row->attempt);
    }

    public function testTheSameInvoiceReusesItsSession(): void
    {
        $id = $this->invoice();
        $this->transport->push(201, self::sessionResponse('cs_01', 'tok_first'));

        $first = $this->link($id);
        $second = $this->link($id);

        $this->assertCount(1, $this->transport->requests);
        $this->assertStringContainsString('data-coolpay-token="tok_first"', $second);
        $this->assertSame($first, $second);
    }

    public function testASessionCloseToItsEndIsReplacedWithTheNextAttempt(): void
    {
        $id = $this->invoice();
        $this->storeSession($id, 300000, 'sandbox', time() + 600, 1, 'cs_old');
        $this->transport->push(200, ['status' => 'open'] + self::sessionResponse('cs_old', 'tok_old', 300000, time() + 600));
        $this->transport->push(201, self::sessionResponse('cs_02', 'tok_second'));

        $html = $this->link($id);

        // The old session is read first (it is still payable), then replaced.
        $this->assertCount(2, $this->transport->requests);
        $this->assertSame('GET', $this->transport->requests[0]->getMethod());
        $this->assertStringEndsWith('/v1/checkout/sessions/cs_old', $this->transport->requests[0]->getUrl());
        $this->assertStringEndsWith('-' . $id . '-300000-sandbox-2', (string) $this->transport->requests[1]->getHeader('Idempotency-Key'));
        $this->assertStringContainsString('data-coolpay-token="tok_second"', $html);
        $this->assertSame(2, Capsule::table(SessionStore::TABLE)->where('invoice_id', $id)->count());
    }

    public function testEverySessionIsItsOwnRowSoConcurrentSavesNeverDropOne(): void
    {
        // Two invoice pages opened at the same time may store two sessions (or the same replayed one): the store
        // inserts one row per session id and never rewrites a list, so no stored session can be lost.
        $id = $this->invoice();
        $store = new SessionStore();
        SessionStore::ensureTable();
        $now = time();
        $store->save($id, 300000, 'sandbox', 1, self::sessionResponse('cs_a', 'tok_a'), $now);
        $store->save($id, 300000, 'sandbox', 1, self::sessionResponse('cs_b', 'tok_b'), $now);
        $store->save($id, 300000, 'sandbox', 1, self::sessionResponse('cs_a', 'tok_a'), $now);

        $this->assertSame(['cs_a', 'cs_b'], Capsule::table(SessionStore::TABLE)->where('invoice_id', $id)->orderBy('session_id')->pluck('session_id')->all());
        $this->assertTrue($store->has($id, 300000, 'sandbox'));
    }

    public function testTheSameSessionStoredTwiceIsAlreadyStored(): void
    {
        // Two page loads received the same replayed session at the same moment: the second insert hits the unique
        // session_id. No exception reaches the customer, and the one row stays as it was.
        $id = $this->invoice();
        $store = new SessionStore();
        SessionStore::ensureTable();
        $store->save($id, 300000, 'sandbox', 1, self::sessionResponse('cs_same', 'tok_same'), time());

        $store->save($id, 300000, 'sandbox', 1, self::sessionResponse('cs_same', 'tok_same'), time());

        $rows = Capsule::table(SessionStore::TABLE)->where('session_id', 'cs_same')->get();
        $this->assertCount(1, $rows);
        $this->assertSame('tok_same', (string) $rows[0]->token);
    }

    public function testAReplayedSessionThatIsAlreadyStoredStillShowsThePayButton(): void
    {
        // The stored session has under 20 minutes left, so the page asks for a new one; CoolPay replays the same
        // session (same id) and the insert finds it already stored.
        $id = $this->invoice();
        $this->storeSession($id, 300000, 'sandbox', time() + 600, 1, 'cs_same');
        $this->transport->push(200, self::sessionResponse('cs_same', 'tok_same', 300000, time() + 600));
        $this->transport->push(201, self::sessionResponse('cs_same', 'tok_same', 300000, time() + 600));

        $html = $this->link($id);

        $this->assertStringContainsString('data-coolpay-token="tok_same"', $html);
        $this->assertSame(1, Capsule::table(SessionStore::TABLE)->where('session_id', 'cs_same')->count());
    }

    public function testOtherDatabaseErrorsWhileStoringStillSurface(): void
    {
        $id = $this->invoice();
        SessionStore::ensureTable();
        Capsule::schema()->drop(SessionStore::TABLE);

        $this->expectException(\PDOException::class);
        (new SessionStore())->save($id, 300000, 'sandbox', 1, self::sessionResponse('cs_x', 'tok_x'), time());
    }

    public function testACreditedInvoiceIsChargedItsTotalNetOfCredit(): void
    {
        // WHMCS hands the gateway the balance: total (already net of credit) minus payments. The lines no longer add
        // up to it, so one fallback line is sent.
        $id = $this->invoice(); // subtotal 300000
        Harness::applyCredit($id, 100000);
        $this->transport->push(201, self::sessionResponse('cs_cr', 'tok_cr', 200000));

        $this->link($id);

        $body = $this->transport->body();
        $this->assertSame(200000, $body['amount']);
        $this->assertSame([['name' => 'Tagihan #' . $id, 'qty' => 1, 'price' => 200000]], $body['items']);
    }

    public function testAPaidSessionCloseToItsEndIsNotReplaced(): void
    {
        // The customer paid on the old session and the callback has not arrived yet: no second session to pay again.
        $id = $this->invoice();
        $this->storeSession($id, 300000, 'sandbox', time() + 600, 1, 'cs_old');
        $this->transport->push(200, ['status' => 'completed'] + self::sessionResponse('cs_old', 'tok_old', 300000, time() + 600));

        $html = $this->link($id);

        $this->assertCount(1, $this->transport->requests);
        $this->assertSame('GET', $this->transport->requests[0]->getMethod());
        $this->assertStringContainsString('Pembayaran Anda sudah diterima dan sedang dicatat', $html);
        $this->assertStringNotContainsString('<button', $html);
        $this->assertSame(1, Capsule::table(SessionStore::TABLE)->where('invoice_id', $id)->count());
    }

    public function testAFailedReadOfTheOldSessionStillGivesANewSession(): void
    {
        $id = $this->invoice();
        $this->storeSession($id, 300000, 'sandbox', time() + 600, 1, 'cs_old');
        $this->transport->push(503, ['errorCode' => 'unavailable', 'message' => 'down']);
        $this->transport->push(201, self::sessionResponse('cs_02', 'tok_second'));

        $html = $this->link($id);

        $this->assertCount(2, $this->transport->requests);
        $this->assertStringContainsString('data-coolpay-token="tok_second"', $html);
    }

    public function testANewAmountGetsItsOwnSessionAndOneFallbackLine(): void
    {
        $id = $this->invoice();
        $this->storeSession($id, 300000);
        // A partial payment of Rp 50.000 was recorded: the balance no longer matches the invoice lines.
        Capsule::table('tblaccounts')->insert(['userid' => 1, 'gateway' => 'banktransfer', 'date' => date('Y-m-d H:i:s'), 'description' => 'Invoice Payment', 'amountin' => 50000, 'fees' => 0, 'transid' => 'BT-1', 'invoiceid' => $id]);
        $this->transport->push(200, self::sessionResponse('cs_1', 'tok_1'));
        $this->transport->push(201, self::sessionResponse('cs_03', 'tok_rest', 250000));

        $this->link($id);

        $body = $this->transport->body(1);
        $this->assertSame(250000, $body['amount']);
        $this->assertSame([['name' => 'Tagihan #' . $id, 'qty' => 1, 'price' => 250000]], $body['items']);
        $this->assertStringEndsWith('-' . $id . '-250000-sandbox-1', (string) $this->transport->requests[1]->getHeader('Idempotency-Key'));
    }

    public function testLinesThatDoNotAddUpBecomeOneLineWithTheInvoiceNumber(): void
    {
        // Two lines of Rp 150.000 plus 11% tax that is not an item: the lines do not add up to the total.
        $id = \CoolPay\Whmcs\Tests\Support\Harness::createInvoice(
            [['Hosting Paket Rumahan 12 bulan', '150000.00'], ['Domain .id 1 tahun', '150000.00']],
            ['invoicenum' => 'INV/2026/0042', 'tax' => 33000, 'total' => 333000]
        );
        $this->transport->push(201, self::sessionResponse('cs_04', 'tok_tax', 333000));

        $this->link($id);

        $this->assertSame([['name' => 'Tagihan #INV/2026/0042', 'qty' => 1, 'price' => 333000]], $this->transport->body()['items']);
    }

    public function testSeveralLinesAreSentWhenTheyAddUp(): void
    {
        $id = \CoolPay\Whmcs\Tests\Support\Harness::createInvoice([['Hosting Paket Rumahan 12 bulan', '250000.00'], ["Domain contoh.id\n(16/12/2026 - 15/12/2027)", '50000.00']]);
        $this->transport->push(201, self::sessionResponse());

        $this->link($id);

        $this->assertSame([
            ['name' => 'Hosting Paket Rumahan 12 bulan', 'qty' => 1, 'price' => 250000],
            ['name' => 'Domain contoh.id (16/12/2026 - 15/12/2027)', 'qty' => 1, 'price' => 50000],
        ], $this->transport->body()['items']);
    }

    public function testAllowedMethodsAndLifetimeComeFromTheSettings(): void
    {
        $this->setGateway(['allowedMethods' => 'qris, va_bca', 'sessionLifetime' => '1800']);
        $id = $this->invoice();
        $this->transport->push(201, self::sessionResponse());

        $this->link($id);

        $body = $this->transport->body();
        $this->assertSame(['qris', 'va_bca'], $body['methods']);
        $this->assertSame(3600, $body['expires_in']);
    }

    public function testOtherCurrenciesGetAMessageAndNoButton(): void
    {
        Capsule::table('tblclients')->where('id', 1)->update(['currency' => 2]);
        $id = $this->invoice('20.00');

        $html = $this->link($id);

        $this->assertStringContainsString('hanya tersedia untuk tagihan dalam Rupiah (IDR)', $html);
        $this->assertStringNotContainsString('<button', $html);
        $this->assertStringNotContainsString('coolpay.js', $html);
        $this->assertSame([], $this->transport->requests);
    }

    public function testAConvertedNonRupiahInvoiceGetsNoButton(): void
    {
        // "Convert To For Processing" = IDR on a USD invoice: WHMCS passes the converted amount and IDR.
        Capsule::table('tblclients')->where('id', 1)->update(['currency' => 2]);
        $id = $this->invoice('20.00');
        $params = getGatewayVariables('coolpay', $id);
        $params['currency'] = 'IDR';
        $params['amount'] = '320000.00';

        $html = coolpay_link($params);

        $this->assertStringContainsString('hanya tersedia untuk tagihan dalam Rupiah (IDR)', $html);
        $this->assertStringNotContainsString('<button', $html);
        $this->assertSame([], $this->transport->requests);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function badAmounts(): array
    {
        return [
            'below the minimum' => ['9999.00', 'Pembayaran CoolPay minimal Rp 10.000.'],
            'above the maximum' => ['100000001.00', 'Pembayaran CoolPay maksimal Rp 100.000.000.'],
            'not whole rupiah' => ['300000.50', 'hanya untuk tagihan dalam rupiah bulat'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('badAmounts')]
    public function testAmountsOutsideTheLimitsGetAMessage(string $amount, string $message): void
    {
        $id = $this->invoice($amount);

        $html = $this->link($id);

        $this->assertStringContainsString($message, $html);
        $this->assertStringNotContainsString('<button', $html);
        $this->assertSame([], $this->transport->requests);
    }

    public function testTheLimitsThemselvesArePayable(): void
    {
        $low = $this->invoice('10000.00');
        $high = $this->invoice('100000000.00');
        $this->transport->push(201, self::sessionResponse('cs_low', 'tok_low', 10000))->push(201, self::sessionResponse('cs_high', 'tok_high', 100000000));

        $this->assertStringContainsString('data-coolpay-token="tok_low"', $this->link($low));
        $this->assertStringContainsString('data-coolpay-token="tok_high"', $this->link($high));
    }

    public function testAPaidInvoiceHasNoBalanceToPay(): void
    {
        $id = $this->invoice();
        Capsule::table('tblaccounts')->insert(['userid' => 1, 'gateway' => 'coolpay', 'date' => date('Y-m-d H:i:s'), 'description' => 'Invoice Payment', 'amountin' => 300000, 'fees' => 0, 'transid' => 'TEST-1', 'invoiceid' => $id]);

        $this->assertStringContainsString('minimal Rp 10.000', $this->link($id));
        $this->assertSame([], $this->transport->requests);
    }

    public function testWithoutASecretKeyTheCustomerSeesAMessageAndTheAdminAnActivityLogLine(): void
    {
        $this->setGateway(['sandboxSecretKey' => '']);
        $id = $this->invoice();

        $html = $this->link($id);

        $this->assertStringContainsString('Pembayaran CoolPay belum siap dipakai', $html);
        $this->assertSame([], $this->transport->requests);
        $this->assertStringContainsString('CoolPay: Secret key mode sandbox belum diisi', (string) Capsule::table('tblactivitylog')->orderBy('id', 'desc')->value('description'));
    }

    public function testAKeyUsedWithAnotherBodyMovesToTheNextAttempt(): void
    {
        // Attempt 1 was created but never stored, then the client's name changed: CoolPay refuses key -1 for
        // 24 hours, so the invoice could not be paid without moving on.
        $id = $this->invoice();
        $this->transport
            ->push(422, ['errorCode' => 'validation', 'message' => 'This idempotency key was already used for a different request.'])
            ->push(201, self::sessionResponse('cs_02', 'tok_second'));

        $html = $this->link($id);

        $keys = array_map(static fn ($request) => (string) $request->getHeader('Idempotency-Key'), $this->transport->requests);
        $this->assertCount(2, $keys);
        $this->assertStringEndsWith('-' . $id . '-300000-sandbox-1', $keys[0]);
        $this->assertStringEndsWith('-' . $id . '-300000-sandbox-2', $keys[1]);
        $this->assertStringContainsString('data-coolpay-token="tok_second"', $html);
        $this->assertSame(2, (int) Capsule::table(SessionStore::TABLE)->where('invoice_id', $id)->value('attempt'));
    }

    public function testRefusedKeysAreTriedFiveTimesThenTheCustomerSeesTheMessage(): void
    {
        $id = $this->invoice();
        for ($i = 0; $i < 5; $i++) {
            $this->transport->push(422, ['errorCode' => 'validation', 'message' => 'This idempotency key was already used for a different request.']);
        }

        $html = $this->link($id);

        $this->assertCount(5, $this->transport->requests);
        $this->assertStringEndsWith('-sandbox-5', (string) $this->transport->requests[4]->getHeader('Idempotency-Key'));
        $this->assertStringContainsString('Pembayaran belum bisa dibuka', $html);
        $this->assertSame(0, Capsule::table(SessionStore::TABLE)->count());
    }

    public function testAReplayedExpiredSessionIsNotShown(): void
    {
        $id = $this->invoice();
        $this->transport
            ->push(201, self::sessionResponse('cs_old', 'tok_old', 300000, time() - 3600))
            ->push(201, self::sessionResponse('cs_02', 'tok_second'));

        $html = $this->link($id);

        $this->assertCount(2, $this->transport->requests);
        $this->assertStringContainsString('data-coolpay-token="tok_second"', $html);
        $this->assertSame('cs_02', Capsule::table(SessionStore::TABLE)->where('invoice_id', $id)->value('session_id'));
    }

    public function testThePageCallsCoolPayOnceWithAShortTimeout(): void
    {
        // A client's page request: no retries, short timeouts, so a slow CoolPay never holds the invoice page.
        $id = $this->invoice();
        $this->transport->push(503, ['errorCode' => 'unavailable', 'message' => 'down']);

        $html = $this->link($id);

        $this->assertCount(1, $this->transport->requests);
        $this->assertSame(8.0, $this->transport->requests[0]->getTimeout());
        $this->assertSame(3.0, $this->transport->requests[0]->getConnectTimeout());
        $this->assertStringContainsString('Pembayaran belum bisa dibuka', $html);
    }

    public function testAnApiErrorShowsAMessageAndStoresNothing(): void
    {
        $this->setGateway(['allowedMethods' => 'va_unknown']);
        $id = $this->invoice();
        $this->transport->push(422, ['errorCode' => 'validation', 'message' => 'Unknown payment method va_unknown', 'details' => []], ['X-Request-Id' => 'req_1']);

        $html = $this->link($id);

        $this->assertStringContainsString('Pembayaran belum bisa dibuka', $html);
        $this->assertStringNotContainsString('<button', $html);
        $this->assertSame(0, Capsule::table(SessionStore::TABLE)->count());
        $this->assertCount(1, $this->transport->requests); // other 422s are not retried
        $activity = (string) Capsule::table('tblactivitylog')->orderBy('id', 'desc')->value('description');
        $this->assertStringContainsString('CoolPay: Sesi pembayaran untuk invoice #' . $id . ' gagal dibuat', $activity);
        $this->assertStringContainsString('req_1', $activity);
        $this->assertStringNotContainsString(self::SECRET_KEY, $activity);
    }

    public function testEverythingInTheOutputIsEscaped(): void
    {
        Setting::setValue('SystemURL', 'https://billing.example.test/"><img src=x onerror=alert(1)>/');
        $id = $this->invoice();
        $this->transport->push(201, self::sessionResponse('cs_x', '"><script>alert(1)</script>'));

        $html = $this->link($id);

        $this->assertStringNotContainsString('<script>alert(1)', $html);
        $this->assertStringNotContainsString('<img src=x', $html);
        $this->assertStringContainsString('data-coolpay-token="&quot;&gt;&lt;script&gt;alert(1)&lt;/script&gt;"', $html);
        $this->assertStringContainsString('&quot;&gt;&lt;img src=x onerror=alert(1)&gt;', $html);
    }

    public function testEnglishClientsGetEnglishText(): void
    {
        Capsule::table('tblclients')->where('id', 1)->update(['language' => 'english']);
        $id = $this->invoice();
        $this->transport->push(201, self::sessionResponse());

        $html = $this->link($id);

        $this->assertStringContainsString('>Pay now</button>', $html);
        $this->assertStringContainsString('QRIS and Virtual Account', $html);
    }

    public function testSwitchingToALiveKeyCreatesALiveSession(): void
    {
        $id = $this->invoice();
        $this->storeSession($id, 300000, 'sandbox');
        $this->useLiveMode();
        $this->transport->push(201, self::sessionResponse('cs_live', 'tok_live'));

        $html = $this->link($id);

        $this->assertStringContainsString('data-coolpay-token="tok_live"', $html);
        $this->assertStringEndsWith('-300000-live-1', (string) $this->transport->requests[0]->getHeader('Idempotency-Key'));
    }

    public function testDebugLogMasksTheKeyAndToken(): void
    {
        $this->setGateway(['debugLog' => 'on']);
        $id = $this->invoice();
        $this->transport->push(201, self::sessionResponse('cs_dbg', 'tok_debug_secret_token'));

        $this->link($id);
        $this->link($id);

        $rows = Capsule::table('tblmodulelog')->orderBy('id')->get();
        $this->assertSame(['CreateCheckoutSession', 'ReuseCheckoutSession'], $rows->pluck('action')->all());
        $all = (string) json_encode($rows);
        $this->assertStringContainsString('INV-' . $id, $all);
        $this->assertStringNotContainsString('tok_debug_secret_token', $all);
        $this->assertStringNotContainsString(self::SECRET_KEY, $all);
        $this->assertStringNotContainsString(self::CALLBACK_SECRET, $all);
    }

    public function testWithoutDebugNothingGoesToTheModuleLog(): void
    {
        $id = $this->invoice();
        $this->transport->push(201, self::sessionResponse());

        $this->link($id);

        $this->assertSame(0, Capsule::table('tblmodulelog')->count());
    }
}
