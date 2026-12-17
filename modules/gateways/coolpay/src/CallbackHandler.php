<?php

namespace CoolPay\Whmcs;

use CoolPay\Exception\SignatureVerificationException;
use CoolPay\Exception\UnexpectedValueException;
use CoolPay\Webhook;
use WHMCS\Database\Capsule;

/**
 * Handles one CoolPay callback for WHMCS (modules/gateways/callback/coolpay.php).
 *
 * The signature is verified on the raw body first, against the callback secrets of both modes: sandbox and live
 * share one callback URL and one ordered delivery queue, so a callback of the mode not picked with "Test Mode" is
 * verified, logged and answered 200 (refusing it would hold every later callback for about an hour). So is a
 * callback whose `sandbox` flag disagrees with the secret that signed it.
 *
 * A paid callback is applied with addInvoicePayment() only when the merchant_ref names an existing unpaid invoice
 * of this module, the amount equals a checkout session this module created for that invoice in the same mode, and
 * the CoolPay reference is not recorded yet. Failed and expired callbacks are logged only. Every outcome is written
 * to the Gateway Log; no secret is ever logged.
 *
 * Answers: 200 for every handled callback (also the ones that change nothing, so CoolPay stops retrying), 401 when
 * no callback secret verifies, 400 for a malformed body, 405 for anything but POST, and 500 or 503 for faults
 * CoolPay should retry: no callback secret configured, or a payment that could not be recorded yet (the reference
 * check keeps the retry from paying twice).
 */
final class CallbackHandler
{
    private const PAYABLE_STATUSES = ['Unpaid', 'Payment Pending'];

    /** Seconds a callback waits for the invoice lock. */
    private const LOCK_WAIT = 3;

    /** @var string */
    private $module;

    /** @var Settings */
    private $settings;

    /** @var SessionStore */
    private $store;

    /**
     * @param array<string, mixed> $gatewayParams from getGatewayVariables()
     */
    public function __construct(string $module, array $gatewayParams, ?SessionStore $store = null)
    {
        $this->module = $module;
        $this->settings = new Settings($gatewayParams);
        $this->store = $store ?? new SessionStore();
    }

    public function handle(string $method, string $rawBody, ?string $signature): CallbackResult
    {
        if (strtoupper($method) !== 'POST') {
            return new CallbackResult(405, ['error' => 'method_not_allowed']);
        }

        // Without a usable callback secret for the active mode, a real payment could only be refused with 401 and
        // dropped after CoolPay's retries; 500 keeps it coming back until the admin fixes the setting.
        $active = $this->settings->activeMode();
        $problem = $this->settings->callbackSecretProblem($active);
        if ($problem !== null) {
            $note = self::secretProblemNote($active, $problem) . ' Mode aktif: ' . $active . ' (Test Mode). Callback dijawab 500 supaya '
                . 'CoolPay mengirim ulang setelah kolom itu diperbaiki di Configuration > System Settings > Payment Gateways > CoolPay.';
            $this->log(['catatan' => $note], $problem === 'empty' ? 'Rahasia callback belum diisi' : 'Rahasia callback salah isi');
            self::activity('Callback belum bisa diterima. ' . $note);

            return new CallbackResult(500, ['error' => 'not_configured']);
        }
        $other = $active === 'sandbox' ? 'live' : 'sandbox';
        $otherProblem = $this->settings->callbackSecretProblem($other);
        if ($otherProblem !== null && $otherProblem !== 'empty') {
            self::activity(self::secretProblemNote($other, $otherProblem) . ' Nilai itu tidak dipakai: callback mode ' . $other
                . ' dijawab 401 dan menahan antrean callback sampai kolom itu diperbaiki.');
        }
        $secrets = $this->settings->callbackSecrets();

        try {
            $payload = Webhook::constructEvent($rawBody, $signature, $secrets);
        } catch (SignatureVerificationException $e) {
            $this->log(self::rawData($rawBody, $signature, $e->getMessage()), 'Tanda tangan tidak valid');

            return new CallbackResult(401, ['error' => 'invalid_signature']);
        } catch (UnexpectedValueException $e) {
            $this->log(self::rawData($rawBody, $signature, $e->getMessage()), 'Data callback rusak');

            return new CallbackResult(400, ['error' => 'malformed']);
        }

        $data = self::payloadData($payload);
        // The secrets are checked for their prefix in Settings, so the mode of the verifying one is always known.
        $mode = (string) Webhook::verify($rawBody, $signature, $secrets);
        $data['mode'] = $mode;

        // Payment links and open payment codes of the same CoolPay account share this callback URL. This module only
        // creates checkout sessions, so those payments never belong to one of its invoices, whatever their merchant_ref.
        $source = self::otherSource($payload);
        if ($source !== null) {
            $this->log($data + ['catatan' => $source . ' Bukan sesi checkout modul ini, jadi invoice tidak diubah.'], 'Bukan pembayaran invoice');

            return self::ok('not_checkout');
        }

        $active = $this->settings->activeMode();
        if ($mode !== $active) {
            $note = 'Callback mode ' . $mode . ', modul memakai mode ' . $active . ' (Test Mode). Diabaikan, invoice tidak diubah.';
            $this->log($data + ['catatan' => $note], 'Mode lain, diabaikan');
            // Real money ignored in Test Mode must reach staff (once per reference) when it names an invoice of this
            // module; a sandbox payment ignored in live mode is only logged.
            if ($mode === 'live' && $payload['event'] === Webhook::EVENT_PAYMENT_SUCCEEDED) {
                $invoiceId = $this->settings->invoiceIdFromRef(is_string($payload['merchant_ref'] ?? null) ? $payload['merchant_ref'] : '');
                if ($invoiceId !== null && Capsule::table('tblinvoices')->where('id', $invoiceId)->exists()) {
                    $this->notice($payload, $invoiceId, 'diabaikan karena Test Mode aktif. Periksa dan catat manual bila perlu.');
                }
            }

            return self::ok('other_mode');
        }
        if (Webhook::eventMode($payload) !== $mode) {
            $note = 'Field sandbox callback tidak sesuai dengan callback secret ' . $mode . ' yang menandatanganinya. Diabaikan.';
            $this->log($data + ['catatan' => $note], 'Mode tidak cocok');

            return self::ok('mode_mismatch');
        }

        $merchantRef = is_string($payload['merchant_ref'] ?? null) ? $payload['merchant_ref'] : '';
        $invoiceId = $this->settings->invoiceIdFromRef($merchantRef);
        if ($invoiceId === null) {
            $this->log($data + ['catatan' => 'merchant_ref tidak memakai awalan ' . $this->settings->prefix() . ' modul ini.'], 'Invoice tidak dikenal');

            return self::ok('unknown_invoice');
        }
        $data['invoice_id'] = (string) $invoiceId;

        if (!Capsule::table('tblinvoices')->where('id', $invoiceId)->exists()) {
            $this->log($data, 'Invoice tidak ditemukan');

            return self::ok('unknown_invoice');
        }
        // WHMCS's own check: halts the script if the invoice does not exist (already ruled out above).
        $invoiceId = (int) checkCbInvoiceID($invoiceId, $this->settings->displayName());

        switch ($payload['event']) {
            case Webhook::EVENT_PAYMENT_SUCCEEDED:
                if ($payload['status'] !== Webhook::STATUS_PAID) {
                    $this->log($data, 'Status tidak dikenal');

                    return self::ok('ignored');
                }

                return $this->paid($invoiceId, $payload, $data, $mode);
            case Webhook::EVENT_PAYMENT_FAILED:
            case Webhook::EVENT_PAYMENT_EXPIRED:
                // Per bill, not per invoice: the customer can pick another method in the same session, and bills of
                // an older session stay payable until it ends. The invoice is never changed by these events.
                $failed = $payload['event'] === Webhook::EVENT_PAYMENT_FAILED;
                $this->log($data + ['catatan' => 'Status satu tagihan CoolPay, bukan invoice. Pelanggan masih bisa membayar invoice ini '
                    . 'dengan metode lain. Invoice tidak diubah.'], $failed ? 'Tagihan gagal' : 'Tagihan kedaluwarsa');

                return self::ok($failed ? 'failed' : 'expired');
            default:
                $this->log($data, 'Event tidak dikenal');

                return self::ok('ignored');
        }
    }

    /**
     * @param array<string, mixed>  $payload
     * @param array<string, string> $data
     */
    private function paid(int $invoiceId, array $payload, array $data, string $mode): CallbackResult
    {
        $reference = (string) $payload['reference'];
        $amount = $payload['amount'] ?? null;
        $fee = $payload['fee'] ?? 0;
        if (!is_int($amount) || $amount <= 0 || !is_int($fee) || $fee < 0) {
            $this->log($data, 'Data callback rusak');

            return new CallbackResult(400, ['error' => 'malformed']);
        }

        $lock = 'coolpay_whmcs_invoice_' . $invoiceId;
        if (!self::lock($lock)) {
            $this->log($data, 'Invoice sedang diproses, dicoba lagi nanti');

            return new CallbackResult(503, ['error' => 'busy']);
        }

        try {
            $recorded = Capsule::table('tblaccounts')->where('transid', $reference)->first();
            if ($recorded instanceof \stdClass) {
                if ($this->unfinished($recorded, $invoiceId)) {
                    // The payment row is saved but WHMCS never marked the invoice paid (for example another module's
                    // hook failed inside addInvoicePayment): finish the job instead of calling this a duplicate.
                    processPaidInvoice($invoiceId);
                    $this->log($data + ['catatan' => 'Pembayaran ini sudah tercatat tetapi invoice belum ditandai lunas; sekarang ditandai lunas.'], 'Berhasil (dilanjutkan)');

                    return self::ok('paid');
                }
                $this->log($data, 'Callback ganda');

                return self::ok('duplicate');
            }

            $invoice = Capsule::table('tblinvoices')->where('id', $invoiceId)->first();
            if (!$invoice instanceof \stdClass) {
                // Deleted after the first check: permanent, so 200 (a 5xx would only hold the callback queue).
                $this->log($data, 'Invoice tidak ditemukan');

                return self::ok('unknown_invoice');
            }
            $status = (string) $invoice->status;
            if ($status === 'Paid') {
                $note = 'Invoice sudah lunas dengan transaksi lain. Pembayaran ini tidak dicatat; kembalikan dana pelanggan dari Dashboard CoolPay bila perlu.';
                $this->log($data + ['catatan' => $note], 'Pembayaran ganda');
                $this->notice($payload, $invoiceId, 'adalah pembayaran ganda. ' . $note);

                return self::ok('paid_twice');
            }
            if (!in_array($status, self::PAYABLE_STATUSES, true)) {
                $note = 'Status invoice ' . $status . '. Pembayaran tidak dicatat otomatis; periksa dan catat manual bila perlu.';
                $this->log($data + ['catatan' => $note], 'Invoice tidak menunggu pembayaran');
                $this->notice($payload, $invoiceId, 'tidak dicatat. ' . $note);

                return self::ok('not_payable');
            }
            $currency = Gateway::invoiceCurrency($invoiceId);
            if ($currency !== 'IDR') {
                $note = 'Mata uang invoice ' . ($currency ?? '?') . ', bukan IDR. Pembayaran tidak dicatat otomatis; periksa dan catat manual bila perlu.';
                $this->log($data + ['catatan' => $note], 'Mata uang tidak cocok');
                $this->notice($payload, $invoiceId, 'tidak dicatat. ' . $note);

                return self::ok('currency_mismatch');
            }
            if (!$this->store->has($invoiceId, $amount, $mode)) {
                $note = 'Tidak ada sesi CoolPay modul ini untuk invoice ini dengan nominal Rp ' . number_format($amount, 0, ',', '.')
                    . ' (mode ' . $mode . '). Pembayaran tidak dicatat; periksa dan catat manual bila perlu.';
                $this->log($data + ['catatan' => $note], 'Nominal tidak cocok');
                $this->notice($payload, $invoiceId, 'tidak dicatat. ' . $note);

                return self::ok('amount_mismatch');
            }

            // WHMCS's own duplicate check: halts the script if the reference is already recorded.
            checkCbTransID($reference);

            $recorded = addInvoicePayment($invoiceId, $reference, $amount, $fee, $this->module);
            if ($recorded === false) {
                // Deleted in the meantime: permanent, a retry cannot fix it.
                if (!Capsule::table('tblinvoices')->where('id', $invoiceId)->exists()) {
                    $this->log($data + ['catatan' => 'Invoice dihapus saat pembayaran dicatat. Periksa dan catat manual bila perlu.'], 'Invoice tidak ditemukan');
                    $this->notice($payload, $invoiceId, 'tidak dicatat karena invoice sudah tidak ada. Periksa dan catat manual bila perlu.');

                    return self::ok('unknown_invoice');
                }
                $this->log($data, 'Gagal mencatat pembayaran');

                return new CallbackResult(500, ['error' => 'not_recorded']);
            }
        } catch (\Throwable $e) {
            $this->log($data + ['error' => get_class($e) . ': ' . $e->getMessage()], 'Gagal mencatat pembayaran');

            return new CallbackResult(500, ['error' => 'not_recorded']);
        } finally {
            self::unlock($lock);
        }

        $this->log($data, 'Berhasil');

        return self::ok('paid');
    }

    /**
     * @param array<string, string> $data
     */
    private function log(array $data, string $result): void
    {
        $clean = [];
        foreach ($data as $key => $value) {
            $clean[$key] = self::mask($value);
        }
        logTransaction($this->settings->displayName(), $clean, $result);
    }

    /**
     * The callback fields worth keeping in the Gateway Log, as text.
     *
     * @param array<string, mixed> $payload
     * @return array<string, string>
     */
    private static function payloadData(array $payload): array
    {
        $data = [];
        $keys = ['event', 'reference', 'merchant_ref', 'merchant_code', 'status', 'method', 'amount', 'fee', 'total_paid', 'paid_at', 'sandbox', 'payment_type', 'parent_reference', 'payment_link_id', 'payment_link_code'];
        foreach ($keys as $key) {
            if (!array_key_exists($key, $payload)) {
                continue;
            }
            $value = $payload[$key];
            if (is_bool($value)) {
                $data[$key] = $value ? 'true' : 'false';
            } elseif (is_scalar($value)) {
                $data[$key] = substr((string) $value, 0, 200);
            } elseif ($value === null) {
                $data[$key] = '';
            }
        }

        return $data;
    }

    /**
     * @return array<string, string>
     */
    private static function rawData(string $rawBody, ?string $signature, string $reason): array
    {
        $excerpt = substr($rawBody, 0, 500);
        if (preg_match('//u', $excerpt) !== 1) {
            $excerpt = '(bukan UTF-8)';
        }

        return [
            'alasan' => $reason,
            'signature' => $signature === null || trim($signature, " \t\n\r\0\x0B") === '' ? 'tidak ada' : 'ada',
            'body_length' => (string) strlen($rawBody),
            'body' => $excerpt,
            'ip' => isset($_SERVER['REMOTE_ADDR']) && is_string($_SERVER['REMOTE_ADDR']) ? $_SERVER['REMOTE_ADDR'] : '',
        ];
    }

    /** Masks anything that looks like a CoolPay key or callback secret. */
    private static function mask(string $value): string
    {
        return (string) preg_replace_callback('/cp_(test|live)_(sk|whsec)_[A-Za-z0-9_-]+/', static function (array $m): string {
            return 'cp_' . $m[1] . '_' . $m[2] . '_****' . substr($m[0], -4);
        }, $value);
    }

    /** What is wrong with a callback secret field, for the admin; names the field, never the value. */
    private static function secretProblemNote(string $mode, string $problem): string
    {
        $field = 'Kolom ' . Settings::callbackSecretLabel($mode);
        switch ($problem) {
            case 'empty':
                return $field . ' kosong.';
            case 'other_mode':
                return $field . ' berisi callback secret mode ' . ($mode === 'live' ? 'sandbox' : 'live') . '.';
            case 'secret_key':
                return $field . ' berisi secret key, bukan callback secret.';
            default:
                return $field . ' tidak diawali ' . ($mode === 'live' ? 'cp_live_whsec_' : 'cp_test_whsec_') . ' atau berisi spasi.';
        }
    }

    private static function ok(string $result): CallbackResult
    {
        return new CallbackResult(200, ['received' => true, 'result' => $result]);
    }

    /**
     * Whether the payment row of this reference belongs to this invoice, the invoice still awaits payment, and the
     * recorded payments already cover it: addInvoicePayment saved the row but did not get to mark the invoice paid.
     * Like WHMCS's own check: tblinvoices.total is already net of applied credit (updateInvoiceTotal), so the
     * payments must cover total itself; credit is not subtracted again.
     */
    private function unfinished(\stdClass $recorded, int $invoiceId): bool
    {
        if ((int) $recorded->invoiceid !== $invoiceId || (string) $recorded->gateway !== $this->module || !function_exists('processPaidInvoice')) {
            return false;
        }
        $invoice = Capsule::table('tblinvoices')->where('id', $invoiceId)->first();
        if (!$invoice instanceof \stdClass || !in_array((string) $invoice->status, self::PAYABLE_STATUSES, true)) {
            return false;
        }
        $paid = (float) Capsule::table('tblaccounts')->where('invoiceid', $invoiceId)->sum('amountin')
            - (float) Capsule::table('tblaccounts')->where('invoiceid', $invoiceId)->sum('amountout');

        return $paid >= (float) $invoice->total - 0.005;
    }

    /**
     * Why a verified callback is not a payment of this module's checkout sessions: a payment link or an open payment
     * code of the same account. Null for a checkout session (or a direct transaction) payment.
     *
     * @param array<string, mixed> $payload
     */
    private static function otherSource(array $payload): ?string
    {
        if (isset($payload['payment_link_id']) || isset($payload['payment_link_code'])) {
            $code = $payload['payment_link_code'] ?? $payload['payment_link_id'];

            return 'Pembayaran lewat link pembayaran CoolPay' . (is_scalar($code) ? ' ' . (string) $code : '') . '.';
        }
        if (($payload['payment_type'] ?? null) === 'open') {
            $parent = $payload['parent_reference'] ?? null;

            return 'Pembayaran ke kode bayar terbuka CoolPay' . (is_scalar($parent) ? ' ' . (string) $parent : '') . '.';
        }

        return null;
    }

    /**
     * One Activity Log line per CoolPay reference for a payment that names an invoice of this module but is not
     * recorded, with the reference, mode and amount, so staff can check it and record it by hand. $what completes
     * the sentence and says what to do.
     *
     * @param array<string, mixed> $payload
     */
    private function notice(array $payload, int $invoiceId, string $what): void
    {
        $reference = (string) $payload['reference'];
        $amount = $payload['amount'] ?? null;
        $mode = ($payload['sandbox'] ?? null) === false ? 'live' : 'sandbox';
        StaffNotice::once(
            $reference,
            $invoiceId,
            'Pembayaran ' . $mode . ' ' . $reference . ' sebesar ' . (is_int($amount) ? 'Rp ' . number_format($amount, 0, ',', '.') : '(nominal tidak terbaca)')
                . ' untuk invoice #' . $invoiceId . ' ' . $what
        );
    }

    private static function activity(string $message): void
    {
        if (function_exists('logActivity')) {
            logActivity('CoolPay: ' . $message);
        }
    }

    /**
     * A MySQL named lock per invoice, so two callbacks (or a retry) for one invoice never run at the same time. The
     * wait is at most LOCK_WAIT seconds: CoolPay drops a delivery after 10 seconds, so a busy invoice answers 503 and
     * the retry comes later.
     */
    private static function lock(string $name): bool
    {
        if (!self::namedLocks()) {
            return true;
        }
        $row = Capsule::connection()->selectOne('SELECT GET_LOCK(?, ?) AS l', [$name, self::LOCK_WAIT]);

        return $row !== null && (int) $row->l === 1;
    }

    private static function unlock(string $name): void
    {
        if (self::namedLocks()) {
            Capsule::connection()->selectOne('SELECT RELEASE_LOCK(?) AS l', [$name]);
        }
    }

    private static function namedLocks(): bool
    {
        return in_array(Capsule::connection()->getDriverName(), ['mysql', 'mariadb'], true);
    }
}
