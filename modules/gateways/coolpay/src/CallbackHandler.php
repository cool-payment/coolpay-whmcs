<?php

namespace CoolPay\Whmcs;

use CoolPay\Exception\SignatureVerificationException;
use CoolPay\Exception\UnexpectedValueException;
use CoolPay\Webhook;
use WHMCS\Database\Capsule;

/**
 * Handles one CoolPay callback for WHMCS (modules/gateways/callback/coolpay.php).
 *
 * The signature is verified on the raw body first. A paid callback is applied with addInvoicePayment() only when
 * the merchant_ref names an existing unpaid invoice of this module, the amount equals a checkout session this
 * module created for that invoice in the same mode, and the CoolPay reference is not recorded yet. Failed and
 * expired callbacks are logged only. Every outcome is written to the Gateway Log; no secret is ever logged.
 *
 * Answers: 200 for every handled callback (also the ones that change nothing, so CoolPay stops retrying), 401 for
 * a bad signature, 400 for a malformed body, 405 for anything but POST, and 500 or 503 when the payment could not
 * be recorded yet (CoolPay retries; the reference check keeps the retry from paying twice).
 */
final class CallbackHandler
{
    private const PAYABLE_STATUSES = ['Unpaid', 'Payment Pending'];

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

        $secret = $this->settings->callbackSecret();
        if ($secret === '') {
            $this->log(['catatan' => 'Isi rahasia callback di Setup > Payments > Payment Gateways > CoolPay.'], 'Rahasia callback belum diisi');

            return new CallbackResult(500, ['error' => 'not_configured']);
        }

        try {
            $payload = Webhook::constructEvent($rawBody, $signature, $secret);
        } catch (SignatureVerificationException $e) {
            $this->log(self::rawData($rawBody, $signature, $e->getMessage()), 'Tanda tangan tidak valid');

            return new CallbackResult(401, ['error' => 'invalid_signature']);
        } catch (UnexpectedValueException $e) {
            $this->log(self::rawData($rawBody, $signature, $e->getMessage()), 'Data callback rusak');

            return new CallbackResult(400, ['error' => 'malformed']);
        }

        $data = self::payloadData($payload);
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

                return $this->paid($invoiceId, $payload, $data);
            case Webhook::EVENT_PAYMENT_FAILED:
                // The invoice stays as it is: unpaid invoices can still be paid, paid invoices are never touched.
                $this->log($data, 'Pembayaran gagal');

                return self::ok('failed');
            case Webhook::EVENT_PAYMENT_EXPIRED:
                $this->log($data, 'Tagihan kedaluwarsa');

                return self::ok('expired');
            default:
                $this->log($data, 'Event tidak dikenal');

                return self::ok('ignored');
        }
    }

    /**
     * @param array<string, mixed>  $payload
     * @param array<string, string> $data
     */
    private function paid(int $invoiceId, array $payload, array $data): CallbackResult
    {
        $reference = (string) $payload['reference'];
        $amount = $payload['amount'] ?? null;
        $fee = $payload['fee'] ?? 0;
        if (!is_int($amount) || $amount <= 0 || !is_int($fee) || $fee < 0) {
            $this->log($data, 'Data callback rusak');

            return new CallbackResult(400, ['error' => 'malformed']);
        }

        $mode = $this->settings->mode();
        $payloadMode = ($payload['sandbox'] ?? null) === true ? 'sandbox' : (($payload['sandbox'] ?? null) === false ? 'live' : null);
        if ($mode === null || $payloadMode !== $mode) {
            $this->log($data + ['catatan' => 'Callback mode ' . ($payloadMode ?? '?') . ', kunci modul mode ' . ($mode ?? '?') . '. Pembayaran tidak dicatat.'], 'Mode tidak cocok');

            return self::ok('mode_mismatch');
        }

        $lock = 'coolpay_whmcs_invoice_' . $invoiceId;
        if (!self::lock($lock)) {
            $this->log($data, 'Invoice sedang diproses, dicoba lagi nanti');

            return new CallbackResult(503, ['error' => 'busy']);
        }

        try {
            if (Capsule::table('tblaccounts')->where('transid', $reference)->exists()) {
                $this->log($data, 'Callback ganda');

                return self::ok('duplicate');
            }

            $invoice = Capsule::table('tblinvoices')->where('id', $invoiceId)->first();
            $status = $invoice instanceof \stdClass ? (string) $invoice->status : '';
            if ($status === 'Paid') {
                $note = 'Invoice sudah lunas dengan transaksi lain. Pembayaran ini tidak dicatat; kembalikan dana pelanggan dari Dashboard CoolPay bila perlu.';
                $this->log($data + ['catatan' => $note], 'Pembayaran ganda');
                self::activity('Invoice #' . $invoiceId . ' menerima pembayaran ganda ' . $reference . '. ' . $note);

                return self::ok('paid_twice');
            }
            if (!in_array($status, self::PAYABLE_STATUSES, true)) {
                $note = 'Status invoice ' . $status . '. Pembayaran tidak dicatat otomatis; periksa dan catat manual bila perlu.';
                $this->log($data + ['catatan' => $note], 'Invoice tidak menunggu pembayaran');
                self::activity('Invoice #' . $invoiceId . ' (status ' . $status . ') menerima pembayaran ' . $reference . '. ' . $note);

                return self::ok('not_payable');
            }
            $currency = Gateway::invoiceCurrency($invoiceId);
            if ($currency !== 'IDR') {
                $note = 'Mata uang invoice ' . ($currency ?? '?') . ', bukan IDR. Pembayaran tidak dicatat otomatis; periksa dan catat manual bila perlu.';
                $this->log($data + ['catatan' => $note], 'Mata uang tidak cocok');
                self::activity('Invoice #' . $invoiceId . ' menerima pembayaran ' . $reference . '. ' . $note);

                return self::ok('currency_mismatch');
            }
            if (!$this->store->has($invoiceId, $amount, $mode)) {
                $this->log($data + ['catatan' => 'Tidak ada sesi CoolPay modul ini untuk invoice ini dengan nominal Rp ' . number_format($amount, 0, ',', '.') . '.'], 'Nominal tidak cocok');

                return self::ok('amount_mismatch');
            }

            // WHMCS's own duplicate check: halts the script if the reference is already recorded.
            checkCbTransID($reference);

            $recorded = addInvoicePayment($invoiceId, $reference, $amount, $fee, $this->module);
            if ($recorded === false) {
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
        $keys = ['event', 'reference', 'merchant_ref', 'merchant_code', 'status', 'method', 'amount', 'fee', 'total_paid', 'paid_at', 'sandbox', 'payment_type', 'parent_reference'];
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

    private static function ok(string $result): CallbackResult
    {
        return new CallbackResult(200, ['received' => true, 'result' => $result]);
    }

    private static function activity(string $message): void
    {
        if (function_exists('logActivity')) {
            logActivity('CoolPay: ' . $message);
        }
    }

    /** A MySQL named lock per invoice, so two callbacks (or a retry) for one invoice never run at the same time. */
    private static function lock(string $name): bool
    {
        if (!self::namedLocks()) {
            return true;
        }
        $row = Capsule::connection()->selectOne('SELECT GET_LOCK(?, 10) AS l', [$name]);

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
