<?php

declare(strict_types=1);

namespace CoolPay\Whmcs\Tests\Integration;

use CoolPay\Webhook;
use CoolPay\Whmcs\Tests\Support\Harness;
use CoolPay\Whmcs\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use WHMCS\Database\Capsule;

/**
 * The real modules/gateways/callback/coolpay.php, served by `php -S` from the harness docroot (NOT WHMCS).
 */
final class CallbackTest extends TestCase
{
    public function testAPaidCallbackMarksTheInvoicePaidWithTheReferenceAndFee(): void
    {
        $id = $this->invoice();
        $this->storeSession($id, 300000);

        $response = $this->sendCallback(self::callbackBody($id, ['reference' => 'TEST-0042', 'fee' => 4000]));

        $this->assertSame(200, $response['status']);
        $this->assertSame(['received' => true, 'result' => 'paid'], $response['json']);
        $this->assertSame('Paid', self::invoiceStatus($id));
        $this->assertNotNull(Capsule::table('tblinvoices')->where('id', $id)->value('datepaid'));
        $accounts = Capsule::table('tblaccounts')->where('invoiceid', $id)->get();
        $this->assertCount(1, $accounts);
        $this->assertSame('TEST-0042', $accounts[0]->transid);
        $this->assertSame('coolpay', $accounts[0]->gateway);
        $this->assertSame('300000.00', (string) $accounts[0]->amountin);
        $this->assertSame('4000.00', (string) $accounts[0]->fees);
        $this->assertSame(['Berhasil'], self::logResults());
        $log = self::lastLogData();
        $this->assertStringContainsString('reference => TEST-0042', $log);
        $this->assertStringContainsString('invoice_id => ' . $id, $log);
        $this->assertSame('CoolPay', Capsule::table('tblgatewaylog')->value('gateway'));
    }

    public function testTheSameCallbackTwiceIsRecordedOnce(): void
    {
        $id = $this->invoice();
        $this->storeSession($id, 300000);
        $body = self::callbackBody($id);

        $first = $this->sendCallback($body);
        $second = $this->sendCallback($body);

        $this->assertSame('paid', $first['json']['result'] ?? null);
        $this->assertSame(200, $second['status']);
        $this->assertSame('duplicate', $second['json']['result'] ?? null);
        $this->assertSame(1, Capsule::table('tblaccounts')->where('invoiceid', $id)->count());
        $this->assertSame(['Berhasil', 'Callback ganda'], self::logResults());
    }

    public function testASecondPaidReferenceForAPaidInvoiceIsLoggedNotPaid(): void
    {
        $id = $this->invoice();
        $this->storeSession($id, 300000);
        $this->sendCallback(self::callbackBody($id, ['reference' => 'TEST-0001']));

        $response = $this->sendCallback(self::callbackBody($id, ['reference' => 'TEST-0002', 'method' => 'QRIS']));

        $this->assertSame(200, $response['status']);
        $this->assertSame('paid_twice', $response['json']['result'] ?? null);
        $this->assertSame(['TEST-0001'], Capsule::table('tblaccounts')->where('invoiceid', $id)->pluck('transid')->all());
        $this->assertSame(['Berhasil', 'Pembayaran ganda'], self::logResults());
        $this->assertStringContainsString('reference => TEST-0002', self::lastLogData());
        $this->assertStringContainsString('kembalikan dana', self::lastLogData());
        $this->assertStringContainsString('TEST-0002 sebesar Rp 300.000 untuk invoice #' . $id . ' adalah pembayaran ganda', (string) Capsule::table('tblactivitylog')->orderBy('id', 'desc')->value('description'));
    }

    public function testALateFailedOrExpiredCallbackNeverTouchesAPaidInvoice(): void
    {
        $id = $this->invoice();
        $this->storeSession($id, 300000);
        $this->sendCallback(self::callbackBody($id, ['reference' => 'TEST-0001']));

        $failed = $this->sendCallback(self::callbackBody($id, ['event' => 'payment.failed', 'status' => 'FAILED', 'reference' => 'TEST-0003', 'paid_at' => null]));
        $expired = $this->sendCallback(self::callbackBody($id, ['event' => 'payment.expired', 'status' => 'EXPIRED', 'reference' => 'TEST-0004', 'paid_at' => null]));

        $this->assertSame([200, 'failed'], [$failed['status'], $failed['json']['result'] ?? null]);
        $this->assertSame([200, 'expired'], [$expired['status'], $expired['json']['result'] ?? null]);
        $this->assertSame('Paid', self::invoiceStatus($id));
        $this->assertSame(1, Capsule::table('tblaccounts')->where('invoiceid', $id)->count());
        $this->assertSame(['Berhasil', 'Tagihan gagal', 'Tagihan kedaluwarsa'], self::logResults());
    }

    public function testAFailedOrExpiredBillLeavesAnUnpaidInvoiceUnpaidAndPayable(): void
    {
        $id = $this->invoice();
        $this->storeSession($id, 300000);
        $before = (array) Capsule::table('tblinvoices')->where('id', $id)->first();

        $failed = $this->sendCallback(self::callbackBody($id, ['event' => 'payment.failed', 'status' => 'FAILED', 'reference' => 'TEST-0001', 'paid_at' => null]));
        $expired = $this->sendCallback(self::callbackBody($id, ['event' => 'payment.expired', 'status' => 'EXPIRED', 'reference' => 'TEST-0002', 'paid_at' => null]));

        $this->assertSame([200, 'failed'], [$failed['status'], $failed['json']['result'] ?? null]);
        $this->assertSame([200, 'expired'], [$expired['status'], $expired['json']['result'] ?? null]);
        // Per bill: the invoice row is exactly as before, and another bill of the session still pays it.
        $this->assertSame($before, (array) Capsule::table('tblinvoices')->where('id', $id)->first());
        $this->assertSame(['Tagihan gagal', 'Tagihan kedaluwarsa'], self::logResults());
        $this->assertStringContainsString('Status satu tagihan CoolPay, bukan invoice', self::lastLogData());

        $paid = $this->sendCallback(self::callbackBody($id, ['reference' => 'TEST-0003', 'method' => 'QRIS']));
        $this->assertSame('paid', $paid['json']['result'] ?? null);
        $this->assertSame('Paid', self::invoiceStatus($id));
    }

    /**
     * @return array<string, array{int}>
     */
    public static function sessionAmounts(): array
    {
        return ['the older session' => [300000], 'the newer session' => [250000]];
    }

    #[DataProvider('sessionAmounts')]
    public function testAPaymentOnAnyStoredSessionOfTheInvoiceIsApplied(int $amount): void
    {
        // The invoice total changed after the first session: both sessions stay payable until their own end,
        // and the callback carries merchant_ref and amount, not the session id.
        $id = $this->invoice();
        $this->storeSession($id, 300000, 'sandbox', time() + 900, 1, 'cs_old');
        $this->storeSession($id, 250000, 'sandbox', time() + 86400, 2, 'cs_new');

        $response = $this->sendCallback(self::callbackBody($id, ['amount' => $amount, 'total_paid' => $amount]));

        $this->assertSame('paid', $response['json']['result'] ?? null);
        $this->assertSame((string) $amount . '.00', (string) Capsule::table('tblaccounts')->where('invoiceid', $id)->value('amountin'));
    }

    public function testAnotherMerchantCodeNeverStopsAPayment(): void
    {
        // The module has no merchant code setting: a verified signature proves the merchant.
        $id = $this->invoice();
        $this->storeSession($id, 300000);

        $response = $this->sendCallback(self::callbackBody($id, ['merchant_code' => 'MRC-9999999']));

        $this->assertSame('paid', $response['json']['result'] ?? null);
        $this->assertSame('Paid', self::invoiceStatus($id));
    }

    public function testAnInvoiceDeletedWhileThePaymentIsRecordedIsAcknowledged(): void
    {
        $id = $this->invoice();
        $this->storeSession($id, 300000);
        \WHMCS\Config\Setting::setValue('HarnessDeleteInvoiceBeforePayment', (string) $id);

        $response = $this->sendCallback(self::callbackBody($id));

        // Permanent: 200 and logged, never a 5xx that would hold the callback queue.
        $this->assertSame(200, $response['status']);
        $this->assertSame('unknown_invoice', $response['json']['result'] ?? null);
        $this->assertSame(['Invoice tidak ditemukan'], self::logResults());
        $this->assertStringContainsString('tidak dicatat karena invoice sudah tidak ada', (string) Capsule::table('tblactivitylog')->orderBy('id', 'desc')->value('description'));
    }

    /**
     * @return array<string, array{string, int}>
     */
    public static function failedRecordings(): array
    {
        return [
            'addInvoicePayment reports failure' => ['false', 0],
            'database fault before the payment row' => ['throw-before', 0],
            'another module fails after the payment row' => ['throw-after', 1],
        ];
    }

    /**
     * Nothing marks a reference handled except a recorded payment: when WHMCS's own step fails, the callback answers
     * 500, and the retry records the payment or finishes marking the invoice paid, never "Callback ganda".
     */
    #[DataProvider('failedRecordings')]
    public function testAFailedRecordingAnswers500AndTheRetryFinishesThePayment(string $failure, int $rowsAfterFailure): void
    {
        $id = $this->invoice();
        $this->storeSession($id, 300000);
        \WHMCS\Config\Setting::setValue('HarnessAddPaymentFailure', $failure);

        $first = $this->sendCallback(self::callbackBody($id));

        $this->assertSame([500, ['error' => 'not_recorded']], [$first['status'], $first['json']]);
        $this->assertSame('Unpaid', self::invoiceStatus($id));
        $this->assertSame($rowsAfterFailure, Capsule::table('tblaccounts')->where('invoiceid', $id)->count());

        $retry = $this->sendCallback(self::callbackBody($id));

        $this->assertSame([200, 'paid'], [$retry['status'], $retry['json']['result'] ?? null]);
        $this->assertSame('Paid', self::invoiceStatus($id));
        $this->assertSame(1, Capsule::table('tblaccounts')->where('invoiceid', $id)->count());
        $this->assertSame(
            ['Gagal mencatat pembayaran', $rowsAfterFailure === 1 ? 'Berhasil (dilanjutkan)' : 'Berhasil'],
            self::logResults()
        );

        $again = $this->sendCallback(self::callbackBody($id));
        $this->assertSame('duplicate', $again['json']['result'] ?? null);
    }

    /**
     * @return array<string, array{int, string, string}>
     */
    public static function creditedInvoicePayments(): array
    {
        return [
            'payment below the total net of credit' => [150000, 'duplicate', 'Unpaid'],
            'payment covering the total net of credit' => [200000, 'paid', 'Paid'],
        ];
    }

    /**
     * WHMCS stores tblinvoices.total net of applied credit. A replayed callback whose payment row exists resumes only
     * when the payments cover that total; subtracting the credit again would mark a partly paid invoice paid.
     */
    #[DataProvider('creditedInvoicePayments')]
    public function testACreditedInvoiceIsResumedOnlyWhenThePaymentsCoverItsTotal(int $recorded, string $result, string $status): void
    {
        $id = $this->invoice(); // subtotal 300000
        Harness::applyCredit($id, 100000); // total 200000, credit 100000
        $this->storeSession($id, $recorded);
        Capsule::table('tblaccounts')->insert(['userid' => 1, 'gateway' => 'coolpay', 'date' => date('Y-m-d H:i:s'), 'description' => 'Invoice Payment', 'amountin' => $recorded, 'fees' => 4000, 'transid' => 'TEST-0007', 'invoiceid' => $id]);

        $replay = $this->sendCallback(self::callbackBody($id, ['amount' => $recorded, 'total_paid' => $recorded]));

        $this->assertSame([200, $result], [$replay['status'], $replay['json']['result'] ?? null]);
        $this->assertSame($status, self::invoiceStatus($id));
        $this->assertSame(1, Capsule::table('tblaccounts')->where('invoiceid', $id)->count());
        $this->assertSame([$result === 'paid' ? 'Berhasil (dilanjutkan)' : 'Callback ganda'], self::logResults());
    }

    public function testAPaymentRowOfAnotherInvoiceIsNeverResumed(): void
    {
        // The reference is recorded on another invoice: a duplicate, this invoice is not touched.
        $other = $this->invoice();
        $id = $this->invoice();
        $this->storeSession($id, 300000);
        Capsule::table('tblaccounts')->insert(['userid' => 1, 'gateway' => 'coolpay', 'date' => date('Y-m-d H:i:s'), 'description' => 'Invoice Payment', 'amountin' => 300000, 'fees' => 0, 'transid' => 'TEST-0007', 'invoiceid' => $other]);

        $response = $this->sendCallback(self::callbackBody($id));

        $this->assertSame('duplicate', $response['json']['result'] ?? null);
        $this->assertSame('Unpaid', self::invoiceStatus($id));
    }

    public function testAnAmountWithoutAMatchingSessionIsNotPaid(): void
    {
        $id = $this->invoice();
        $this->storeSession($id, 300000);

        $response = $this->sendCallback(self::callbackBody($id, ['amount' => 250000, 'total_paid' => 250000]));

        $this->assertSame(200, $response['status']);
        $this->assertSame('amount_mismatch', $response['json']['result'] ?? null);
        $this->assertSame('Unpaid', self::invoiceStatus($id));
        $this->assertSame(0, Capsule::table('tblaccounts')->count());
        $this->assertSame(['Nominal tidak cocok'], self::logResults());
        $activity = (string) Capsule::table('tblactivitylog')->orderBy('id', 'desc')->value('description');
        $this->assertStringContainsString('CoolPay: Pembayaran sandbox TEST-0007 sebesar Rp 250.000 untuk invoice #' . $id . ' tidak dicatat', $activity);
    }

    public function testAnInvoiceWithoutAnySessionOfThisModuleIsNotPaid(): void
    {
        $id = $this->invoice();

        $response = $this->sendCallback(self::callbackBody($id));

        $this->assertSame('amount_mismatch', $response['json']['result'] ?? null);
        $this->assertSame('Unpaid', self::invoiceStatus($id));
    }

    public function testAnUnknownInvoiceIsAcknowledgedAndLogged(): void
    {
        $response = $this->sendCallback(self::callbackBody(987654));

        $this->assertSame(200, $response['status']);
        $this->assertSame('unknown_invoice', $response['json']['result'] ?? null);
        $this->assertSame(['Invoice tidak ditemukan'], self::logResults());
        $this->assertStringContainsString('merchant_ref => INV-987654', self::lastLogData());
    }

    public function testAMerchantRefOfAnotherShopIsAcknowledgedAndLogged(): void
    {
        $id = $this->invoice();
        $this->storeSession($id, 300000);

        $response = $this->sendCallback(self::callbackBody($id, ['merchant_ref' => 'WC-' . $id]));

        $this->assertSame(200, $response['status']);
        $this->assertSame('unknown_invoice', $response['json']['result'] ?? null);
        $this->assertSame('Unpaid', self::invoiceStatus($id));
        $this->assertSame(['Invoice tidak dikenal'], self::logResults());
    }

    /**
     * @return array<string, array{string}>
     */
    public static function badSignatures(): array
    {
        return [
            'signed with another secret' => [Webhook::computeSignature('{}', 'cp_test_whsec_someone_else')],
            'not hex' => ['sha256=' . str_repeat('z', 64)],
            'no prefix' => [str_repeat('a', 64)],
            'missing' => [''],
        ];
    }

    #[DataProvider('badSignatures')]
    public function testABadSignatureIsRefusedWith401AndLogged(string $signature): void
    {
        $id = $this->invoice();
        $this->storeSession($id, 300000);

        $response = $this->sendCallback(self::callbackBody($id), $signature);

        $this->assertSame(401, $response['status']);
        $this->assertSame(['error' => 'invalid_signature'], $response['json']);
        $this->assertSame('Unpaid', self::invoiceStatus($id));
        $this->assertSame(0, Capsule::table('tblaccounts')->count());
        $this->assertSame(['Tanda tangan tidak valid'], self::logResults());
        $this->assertStringContainsString('signature => ' . ($signature === '' ? 'tidak ada' : 'ada'), self::lastLogData());
    }

    public function testASignatureOverAnotherBodyIsRefused(): void
    {
        $id = $this->invoice();
        $this->storeSession($id, 300000);
        $signature = Webhook::computeSignature(self::callbackBody($id, ['amount' => 10000]), self::CALLBACK_SECRET);

        $this->assertSame(401, $this->sendCallback(self::callbackBody($id), $signature)['status']);
        $this->assertSame('Unpaid', self::invoiceStatus($id));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function malformedBodies(): array
    {
        return [
            'not json' => ['event=payment.succeeded'],
            'json list' => ['[1,2]'],
            'missing reference' => ['{"event":"payment.succeeded","status":"PAID","merchant_ref":"INV-1"}'],
            'reference not a string' => ['{"event":"payment.succeeded","reference":7,"status":"PAID","merchant_ref":"INV-1"}'],
        ];
    }

    #[DataProvider('malformedBodies')]
    public function testAMalformedButSignedBodyIsRefusedWith400(string $body): void
    {
        $response = $this->sendCallback($body);

        $this->assertSame(400, $response['status']);
        $this->assertSame(['error' => 'malformed'], $response['json']);
        $this->assertSame(['Data callback rusak'], self::logResults());
    }

    public function testAPaidCallbackWithoutAWholeAmountIsRefusedWith400(): void
    {
        $id = $this->invoice();
        $this->storeSession($id, 300000);

        $response = $this->sendCallback(self::callbackBody($id, ['amount' => '300000']));

        $this->assertSame(400, $response['status']);
        $this->assertSame('Unpaid', self::invoiceStatus($id));
    }

    public function testASandboxPaymentIsIgnoredWithoutRefusalInLiveMode(): void
    {
        $this->useLiveMode();
        $id = $this->invoice();
        $this->storeSession($id, 300000, 'sandbox');
        $this->storeSession($id, 300000, 'live');

        $response = $this->sendCallback(self::callbackBody($id, ['sandbox' => true]));

        // 200, not 401: both modes share one callback queue, and a refusal would hold later live callbacks.
        $this->assertSame(200, $response['status']);
        $this->assertSame('other_mode', $response['json']['result'] ?? null);
        $this->assertSame('Unpaid', self::invoiceStatus($id));
        $this->assertSame(0, Capsule::table('tblaccounts')->count());
        $this->assertSame(['Mode lain, diabaikan'], self::logResults());
        $this->assertStringContainsString('mode => sandbox', self::lastLogData());
        // A sandbox payment ignored in live mode is only logged, never an Activity Log entry.
        $this->assertSame(0, Capsule::table('tblactivitylog')->where('description', 'like', '%diabaikan%')->count());
    }

    public function testALivePaymentIsIgnoredInTestMode(): void
    {
        $this->setGateway(['liveSecretKey' => self::LIVE_KEY, 'liveCallbackSecret' => self::LIVE_CALLBACK_SECRET]);
        $id = $this->invoice();
        $this->storeSession($id, 300000, 'live');
        $body = self::callbackBody($id, ['sandbox' => false, 'reference' => 'TRX-0001']);

        $response = $this->sendCallback($body, Webhook::computeSignature($body, self::LIVE_CALLBACK_SECRET));

        $this->assertSame(200, $response['status']);
        $this->assertSame('other_mode', $response['json']['result'] ?? null);
        $this->assertSame('Unpaid', self::invoiceStatus($id));
        $this->assertSame(['Mode lain, diabaikan'], self::logResults());
        // Real money ignored in Test Mode reaches staff, with its reference and amount.
        $this->assertStringContainsString(
            'CoolPay: Pembayaran live TRX-0001 sebesar Rp 300.000 untuk invoice #' . $id . ' diabaikan karena Test Mode aktif',
            (string) Capsule::table('tblactivitylog')->orderBy('id', 'desc')->value('description')
        );
    }

    /**
     * @return array<string, array{string}>
     */
    public static function unappliedLivePayments(): array
    {
        return ['Test Mode on' => ['test_mode'], 'no stored session' => ['no_session'], 'amount differs' => ['other_amount']];
    }

    #[DataProvider('unappliedLivePayments')]
    public function testAnUnappliedLivePaymentReachesStaffOncePerReference(string $case): void
    {
        if ($case === 'test_mode') {
            $this->setGateway(['liveSecretKey' => self::LIVE_KEY, 'liveCallbackSecret' => self::LIVE_CALLBACK_SECRET]);
        } else {
            $this->useLiveMode();
        }
        $id = $this->invoice();
        if ($case !== 'no_session') {
            $this->storeSession($id, 300000, 'live');
        }
        $amount = $case === 'other_amount' ? 250000 : 300000;
        $body = self::callbackBody($id, ['sandbox' => false, 'reference' => 'TRX-0009', 'amount' => $amount, 'total_paid' => $amount]);

        // CoolPay may deliver the same callback again (a resend from the dashboard): still one line for staff.
        $first = $this->sendCallback($body, Webhook::computeSignature($body, self::LIVE_CALLBACK_SECRET));
        $second = $this->sendCallback($body, Webhook::computeSignature($body, self::LIVE_CALLBACK_SECRET));

        $expected = $case === 'test_mode' ? 'other_mode' : 'amount_mismatch';
        $this->assertSame([200, $expected], [$first['status'], $first['json']['result'] ?? null]);
        $this->assertSame([200, $expected], [$second['status'], $second['json']['result'] ?? null]);
        $this->assertSame('Unpaid', self::invoiceStatus($id));
        $this->assertSame(0, Capsule::table('tblaccounts')->count());
        $lines = Capsule::table('tblactivitylog')->where('description', 'like', '%TRX-0009%')->pluck('description')->all();
        $this->assertCount(1, $lines);
        $this->assertStringContainsString(
            'CoolPay: Pembayaran live TRX-0009 sebesar Rp ' . number_format($amount, 0, ',', '.') . ' untuk invoice #' . $id,
            (string) $lines[0]
        );
        $this->assertCount(2, self::logResults());
    }

    public function testALivePaymentInTestModeForAnotherPrefixIsOnlyLogged(): void
    {
        $this->setGateway(['liveSecretKey' => self::LIVE_KEY, 'liveCallbackSecret' => self::LIVE_CALLBACK_SECRET]);
        $id = $this->invoice();
        $body = self::callbackBody($id, ['sandbox' => false, 'reference' => 'TRX-0010', 'merchant_ref' => 'SHOP-' . $id]);

        $response = $this->sendCallback($body, Webhook::computeSignature($body, self::LIVE_CALLBACK_SECRET));

        $this->assertSame('other_mode', $response['json']['result'] ?? null);
        $this->assertSame(0, Capsule::table('tblactivitylog')->where('description', 'like', '%TRX-0010%')->count());
    }

    /**
     * @return array<string, array{array<string, mixed>, string, string}>
     */
    public static function paymentsOfOtherSources(): array
    {
        return [
            'payment link' => [['payment_link_id' => 'pl_01HZX', 'payment_link_code' => 'LINK1234'], 'link pembayaran CoolPay LINK1234', 'sandbox'],
            'open payment code' => [['payment_type' => 'open', 'parent_reference' => 'OPN-0001'], 'kode bayar terbuka CoolPay OPN-0001', 'sandbox'],
            'live payment link in Test Mode' => [['payment_link_id' => 'pl_01HZY', 'payment_link_code' => 'LINK5678'], 'link pembayaran CoolPay LINK5678', 'live'],
        ];
    }

    /**
     * Payment links and open payment codes of the same account share the callback URL. Even with a merchant_ref
     * and amount that match an invoice and its stored session, they are never applied.
     *
     * @param array<string, mixed> $fields
     */
    #[DataProvider('paymentsOfOtherSources')]
    public function testAPaymentOfAnotherSourceOfTheAccountIsNeverApplied(array $fields, string $note, string $mode): void
    {
        $this->setGateway(['liveSecretKey' => self::LIVE_KEY, 'liveCallbackSecret' => self::LIVE_CALLBACK_SECRET]);
        $id = $this->invoice();
        $this->storeSession($id, 300000, $mode);
        $body = self::callbackBody($id, $fields + ['sandbox' => $mode === 'sandbox', 'reference' => 'TRX-0011']);
        $secret = $mode === 'live' ? self::LIVE_CALLBACK_SECRET : self::CALLBACK_SECRET;

        $response = $this->sendCallback($body, Webhook::computeSignature($body, $secret));

        $this->assertSame([200, 'not_checkout'], [$response['status'], $response['json']['result'] ?? null]);
        $this->assertSame('Unpaid', self::invoiceStatus($id));
        $this->assertSame(0, Capsule::table('tblaccounts')->count());
        $this->assertSame(['Bukan pembayaran invoice'], self::logResults());
        $this->assertStringContainsString($note, self::lastLogData());
        $this->assertStringContainsString('Bukan sesi checkout modul ini', self::lastLogData());
        $this->assertSame(0, Capsule::table('tblactivitylog')->where('description', 'like', '%TRX-0011%')->count());
    }

    public function testInLiveModeALivePaymentPaysTheInvoice(): void
    {
        $this->useLiveMode();
        $id = $this->invoice();
        $this->storeSession($id, 300000, 'live');
        $body = self::callbackBody($id, ['sandbox' => false, 'reference' => 'TRX-0001']);

        $response = $this->sendCallback($body, Webhook::computeSignature($body, self::LIVE_CALLBACK_SECRET));

        $this->assertSame('paid', $response['json']['result'] ?? null);
        $this->assertSame('Paid', self::invoiceStatus($id));
        $this->assertStringContainsString('mode => live', self::lastLogData());
    }

    public function testACallbackOfAModeWithoutItsSecretIsRefused(): void
    {
        $id = $this->invoice();
        $body = self::callbackBody($id, ['sandbox' => false]);

        $response = $this->sendCallback($body, Webhook::computeSignature($body, self::LIVE_CALLBACK_SECRET));

        $this->assertSame(401, $response['status']);
        $this->assertSame(['Tanda tangan tidak valid'], self::logResults());
    }

    /**
     * @return array<string, array{mixed}>
     */
    public static function disagreeingFlags(): array
    {
        return ['live flag' => [false], 'missing flag' => [null], 'flag as text' => ['true']];
    }

    #[DataProvider('disagreeingFlags')]
    public function testASandboxFlagThatDisagreesWithTheSigningSecretIsIgnored($flag): void
    {
        $id = $this->invoice();
        $this->storeSession($id, 300000, 'sandbox');
        $this->storeSession($id, 300000, 'live');

        $response = $this->sendCallback(self::callbackBody($id, ['sandbox' => $flag]));

        $this->assertSame(200, $response['status']);
        $this->assertSame('mode_mismatch', $response['json']['result'] ?? null);
        $this->assertSame('Unpaid', self::invoiceStatus($id));
        $this->assertSame(['Mode tidak cocok'], self::logResults());
    }

    public function testWithoutTheSecretKeyAPaidCallbackOfTheActiveModeIsStillRecorded(): void
    {
        // The mode comes from Test Mode, so a missing or malformed key never makes a verified payment get lost.
        $this->setGateway(['sandboxSecretKey' => '']);
        $id = $this->invoice();
        $this->storeSession($id, 300000, 'sandbox');

        $response = $this->sendCallback(self::callbackBody($id));

        $this->assertSame('paid', $response['json']['result'] ?? null);
        $this->assertSame('Paid', self::invoiceStatus($id));
    }

    public function testACancelledInvoiceIsNotPaidAutomatically(): void
    {
        $id = $this->invoice();
        $this->storeSession($id, 300000);
        Capsule::table('tblinvoices')->where('id', $id)->update(['status' => 'Cancelled']);

        $response = $this->sendCallback(self::callbackBody($id));

        $this->assertSame('not_payable', $response['json']['result'] ?? null);
        $this->assertSame('Cancelled', self::invoiceStatus($id));
        $this->assertSame(0, Capsule::table('tblaccounts')->count());
        $this->assertSame(['Invoice tidak menunggu pembayaran'], self::logResults());
    }

    public function testAPaymentForANonRupiahInvoiceIsNotRecorded(): void
    {
        Capsule::table('tblclients')->where('id', 1)->update(['currency' => 2]);
        $id = $this->invoice('20.00');
        $this->storeSession($id, 300000);

        $response = $this->sendCallback(self::callbackBody($id));

        $this->assertSame([200, 'currency_mismatch'], [$response['status'], $response['json']['result'] ?? null]);
        $this->assertSame('Unpaid', self::invoiceStatus($id));
        $this->assertSame(0, Capsule::table('tblaccounts')->count());
        $this->assertSame(['Mata uang tidak cocok'], self::logResults());
        $this->assertStringContainsString('Mata uang invoice USD', self::lastLogData());
    }

    public function testAnUnknownEventIsAcknowledged(): void
    {
        $id = $this->invoice();
        $this->storeSession($id, 300000);

        $response = $this->sendCallback(self::callbackBody($id, ['event' => 'payment.refunded', 'status' => 'REFUNDED']));

        $this->assertSame([200, 'ignored'], [$response['status'], $response['json']['result'] ?? null]);
        $this->assertSame('Unpaid', self::invoiceStatus($id));
        $this->assertSame(['Event tidak dikenal'], self::logResults());
    }

    public function testOnlyPostIsAccepted(): void
    {
        $response = $this->server()->request('GET', '/modules/gateways/callback/coolpay.php');

        $this->assertSame(405, $response['status']);
    }

    public function testACallbackWaitsAtMostThreeSecondsForTheInvoiceLock(): void
    {
        $id = $this->invoice();
        $this->storeSession($id, 300000);
        // Another process holds the invoice lock (this test's own connection).
        $held = Capsule::connection()->selectOne('SELECT GET_LOCK(?, 0) AS l', ['coolpay_whmcs_invoice_' . $id]);
        $this->assertSame(1, (int) $held->l);

        try {
            $started = microtime(true);
            $response = $this->sendCallback(self::callbackBody($id));
            $elapsed = microtime(true) - $started;
        } finally {
            Capsule::connection()->selectOne('SELECT RELEASE_LOCK(?) AS l', ['coolpay_whmcs_invoice_' . $id]);
        }

        // Well inside CoolPay's 10 second budget; 503 so the retry comes later.
        $this->assertSame(503, $response['status']);
        $this->assertSame(['error' => 'busy'], $response['json']);
        $this->assertGreaterThanOrEqual(2.9, $elapsed);
        $this->assertLessThan(6.0, $elapsed);
        $this->assertSame('Unpaid', self::invoiceStatus($id));

        $this->assertSame('paid', $this->sendCallback(self::callbackBody($id))['json']['result'] ?? null);
    }

    public function testAnInactiveModuleAnswers503SoCoolPayRetries(): void
    {
        $id = $this->invoice();
        Harness::deactivateGateway();

        $response = $this->sendCallback(self::callbackBody($id));

        $this->assertSame(503, $response['status']);
        $this->assertSame('Module Not Activated', $response['body']);
    }

    /**
     * @return array<string, array{array<string, string>, string, string}>
     */
    public static function unusableCallbackSecrets(): array
    {
        return [
            'empty' => [['sandboxCallbackSecret' => ''], 'Rahasia callback belum diisi', 'Kolom Callback secret sandbox kosong.'],
            'empty while the live one is set' => [
                ['sandboxCallbackSecret' => '', 'liveCallbackSecret' => self::LIVE_CALLBACK_SECRET],
                'Rahasia callback belum diisi',
                'Kolom Callback secret sandbox kosong.',
            ],
            'live secret in the sandbox field' => [
                ['sandboxCallbackSecret' => self::LIVE_CALLBACK_SECRET],
                'Rahasia callback salah isi',
                'Kolom Callback secret sandbox berisi callback secret mode live.',
            ],
            'secret key in the callback field' => [
                ['sandboxCallbackSecret' => self::SECRET_KEY],
                'Rahasia callback salah isi',
                'Kolom Callback secret sandbox berisi secret key, bukan callback secret.',
            ],
            'no mode prefix' => [
                ['sandboxCallbackSecret' => 'whsec_plain_secret'],
                'Rahasia callback salah isi',
                'Kolom Callback secret sandbox tidak diawali cp_test_whsec_ atau berisi spasi.',
            ],
        ];
    }

    /**
     * @param array<string, string> $settings
     */
    #[DataProvider('unusableCallbackSecrets')]
    public function testWithoutAUsableCallbackSecretForTheActiveModeCallbacksAreRetriedLater(array $settings, string $result, string $note): void
    {
        $this->setGateway($settings);
        $id = $this->invoice();
        $this->storeSession($id, 300000);

        $response = $this->sendCallback(self::callbackBody($id));

        // 500 so CoolPay delivers it again once the admin fixes the field, instead of dropping a payment after 401s.
        $this->assertSame(500, $response['status']);
        $this->assertSame(['error' => 'not_configured'], $response['json']);
        $this->assertSame('Unpaid', self::invoiceStatus($id));
        $this->assertSame([$result], self::logResults());
        $activity = (string) Capsule::table('tblactivitylog')->orderBy('id', 'desc')->value('description');
        $this->assertStringContainsString('CoolPay: Callback belum bisa diterima. ' . $note, $activity);
        $this->assertStringContainsString('Mode aktif: sandbox', $activity);
        foreach ([self::LIVE_CALLBACK_SECRET, self::SECRET_KEY, 'whsec_plain_secret'] as $value) {
            $this->assertStringNotContainsString($value, $activity);
            $this->assertStringNotContainsString($value, self::lastLogData());
        }
    }

    public function testABrokenSecretOfTheOtherModeIsReportedButPaymentsStillWork(): void
    {
        $this->setGateway(['liveCallbackSecret' => self::CALLBACK_SECRET]);
        $id = $this->invoice();
        $this->storeSession($id, 300000);

        $response = $this->sendCallback(self::callbackBody($id));

        $this->assertSame('paid', $response['json']['result'] ?? null);
        $this->assertSame('Paid', self::invoiceStatus($id));
        $activity = Capsule::table('tblactivitylog')->pluck('description')->map(static fn ($d) => (string) $d)->all();
        $this->assertNotEmpty(array_filter($activity, static fn (string $d): bool => str_contains($d, 'Kolom Callback secret live berisi callback secret mode sandbox. Nilai itu tidak dipakai')));
        $this->assertStringNotContainsString(self::CALLBACK_SECRET, implode("\n", $activity));
    }

    public function testTwoDifferentPaymentsAtTheSameMomentPayTheInvoiceOnce(): void
    {
        $id = $this->invoice();
        $this->storeSession($id, 300000);
        $requests = [];
        foreach (['TEST-0101', 'TEST-0102', 'TEST-0103', 'TEST-0101'] as $reference) {
            $body = self::callbackBody($id, ['reference' => $reference]);
            $requests[] = ['body' => $body, 'headers' => ['Content-Type' => 'application/json', 'X-CoolPay-Signature' => Webhook::computeSignature($body, self::CALLBACK_SECRET)]];
        }

        $responses = $this->server()->concurrent('/modules/gateways/callback/coolpay.php', $requests);

        foreach ($responses as $response) {
            $this->assertSame(200, $response['status'], $response['body']);
        }
        $this->assertSame(1, Capsule::table('tblaccounts')->where('invoiceid', $id)->count());
        $this->assertSame('Paid', self::invoiceStatus($id));
        $results = self::logResults();
        sort($results);
        $this->assertContains('Berhasil', $results);
        $this->assertSame(1, count(array_keys($results, 'Berhasil', true)));
    }

    public function testNoSecretEverReachesTheGatewayLog(): void
    {
        $this->setGateway(['liveSecretKey' => self::LIVE_KEY, 'liveCallbackSecret' => self::LIVE_CALLBACK_SECRET]);
        $id = $this->invoice();
        $this->storeSession($id, 300000);
        $this->sendCallback(self::callbackBody($id));
        $this->sendCallback(self::callbackBody($id, ['reference' => 'TEST-0009']));
        $this->sendCallback('{"leak":"' . self::SECRET_KEY . '"}', 'sha256=' . str_repeat('0', 64));

        $all = (string) json_encode(Capsule::table('tblgatewaylog')->get());

        $this->assertStringNotContainsString(self::SECRET_KEY, $all);
        $this->assertStringNotContainsString(self::CALLBACK_SECRET, $all);
        $this->assertStringNotContainsString(self::LIVE_KEY, $all);
        $this->assertStringNotContainsString(self::LIVE_CALLBACK_SECRET, $all);
        $this->assertStringContainsString('cp_test_sk_****6789', $all);
    }
}
