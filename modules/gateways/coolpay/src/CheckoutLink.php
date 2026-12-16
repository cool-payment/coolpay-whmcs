<?php

namespace CoolPay\Whmcs;

use CoolPay\Client;
use CoolPay\Exception\CoolPayException;
use CoolPay\Exception\ValidationException;
use CoolPay\Util\CheckoutItems;
use CoolPay\Util\Money;
use CoolPay\Util\Phone;

/**
 * The output of coolpay_link(): a "Bayar sekarang" button that opens the CoolPay popup for a checkout session of
 * the invoice, or a short message when the invoice cannot be paid with CoolPay.
 *
 * One session per invoice, amount, and mode is created and reused while it has time left. The Idempotency-Key is
 * stable for that session attempt, so a reload or a retried request never creates a second session.
 */
final class CheckoutLink
{
    /** @var Settings */
    private $settings;

    /** @var Lang */
    private $lang;

    /** @var SessionStore */
    private $store;

    /** @var callable(): int */
    private $clock;

    /** Idempotency keys tried per checkout before a refusal is passed on. */
    private const MAX_TRIES = 5;

    public function __construct(Settings $settings, Lang $lang, SessionStore $store, ?callable $clock = null)
    {
        $this->settings = $settings;
        $this->lang = $lang;
        $this->store = $store;
        $this->clock = $clock ?? static function (): int {
            return time();
        };
    }

    /**
     * @param array<string, mixed> $params the _link parameters from WHMCS
     */
    public function render(array $params): string
    {
        $invoiceId = (int) ($params['invoiceid'] ?? 0);
        if ($invoiceId <= 0) {
            return $this->notice('unavailable');
        }

        // Both the processing currency and the invoice's own currency must be rupiah: with "Convert To For
        // Processing" set to IDR on a non-IDR invoice, the payment would be booked in the wrong currency.
        if (strtoupper(trim((string) ($params['currency'] ?? ''), " \t\n\r\0\x0B")) !== 'IDR' || Gateway::invoiceCurrency($invoiceId) !== 'IDR') {
            return $this->notice('currency_only');
        }

        $amount = $this->amount($params['amount'] ?? null);
        if (is_string($amount)) {
            return $amount;
        }

        $mode = $this->settings->mode();
        if ($mode === null) {
            $active = $this->settings->activeMode();
            $this->activity('Secret key mode ' . $active . ' belum diisi atau bukan kunci ' . $active
                . ($active === 'sandbox' ? ' (cp_test_sk_...)' : ' (cp_live_sk_...)') . '. Mode dipilih dengan Test Mode.');

            return $this->notice('not_configured');
        }

        try {
            $token = $this->token($params, $invoiceId, $amount, $mode);
            if ($token === null) {
                return $this->notice('processing');
            }
        } catch (CoolPayException $e) {
            $this->activity('Sesi pembayaran untuk invoice #' . $invoiceId . ' gagal dibuat: ' . $e->getMessage());

            return $this->notice('unavailable');
        } catch (\InvalidArgumentException $e) {
            $this->activity('Sesi pembayaran untuk invoice #' . $invoiceId . ' gagal dibuat: ' . $e->getMessage());

            return $this->notice('unavailable');
        }

        return $this->button($token, (string) ($params['returnurl'] ?? ''), $invoiceId);
    }

    /**
     * Whole rupiah within the CoolPay limits, or the message to show instead.
     *
     * @param mixed $value
     * @return int|string
     */
    private function amount($value)
    {
        try {
            $rupiah = Money::toRupiah(is_string($value) || is_int($value) || is_float($value) ? $value : '');
        } catch (\InvalidArgumentException $e) {
            return $this->notice('amount_invalid');
        }
        // "300000.00" is fine; "300000.50" would be rounded, so the payment would not match the invoice.
        if (abs((float) $value - $rupiah) >= 0.005) {
            return $this->notice('amount_not_whole');
        }
        if ($rupiah < Client::MIN_AMOUNT) {
            return $this->notice('amount_too_low', ['min' => self::rupiah(Client::MIN_AMOUNT)]);
        }
        if ($rupiah > Client::MAX_AMOUNT) {
            return $this->notice('amount_too_high', ['max' => self::rupiah(Client::MAX_AMOUNT)]);
        }

        return $rupiah;
    }

    /**
     * The session token to pay with, or null when the invoice's open session is already paid (the callback records it).
     *
     * @param array<string, mixed> $params
     */
    private function token(array $params, int $invoiceId, int $amount, string $mode): ?string
    {
        SessionStore::ensureTable();
        $now = ($this->clock)();

        $existing = $this->store->reusable($invoiceId, $amount, $mode, $now);
        if ($existing !== null) {
            Gateway::debug($this->settings, 'ReuseCheckoutSession', ['invoiceid' => $invoiceId, 'amount' => $amount], ['id' => $existing->session_id, 'expires_at' => $existing->expires_at]);

            return (string) $existing->token;
        }

        $client = Gateway::client($this->settings, (string) ($params['whmcsVersion'] ?? ''));
        if ($this->openSessionIsPaid($client, $invoiceId, $mode, $now)) {
            return null;
        }
        $attempt = $this->store->nextAttempt($invoiceId, $amount, $mode);
        $body = $this->sessionBody($params, $invoiceId, $amount);
        $site = substr(sha1((string) ($params['systemurl'] ?? '')), 0, 10);

        // The attempt moves on when CoolPay refuses the key because it was used with another body (a session was
        // created but not stored, then the invoice or client details changed at the same amount: that key would be
        // refused for 24 hours), and when it replays a session that already expired. At most MAX_TRIES keys.
        for ($try = 1; ; $try++, $attempt++) {
            $key = sprintf('whmcs-%s-%d-%d-%s-%d', $site, $invoiceId, $amount, $mode, $attempt);
            try {
                $session = $client->checkoutSessions->create($body, ['idempotency_key' => $key]);
            } catch (CoolPayException $e) {
                Gateway::debug($this->settings, 'CreateCheckoutSession', $body + ['idempotency_key' => $key], $e->getMessage());
                if ($e instanceof ValidationException && $e->isIdempotencyKeyReused() && $try < self::MAX_TRIES) {
                    continue;
                }

                throw $e;
            }
            $expiresAt = is_string($session['expires_at'] ?? null) ? strtotime($session['expires_at']) : false;
            if ($try >= self::MAX_TRIES || $expiresAt === false || $expiresAt > $now) {
                break;
            }
            Gateway::debug($this->settings, 'CreateCheckoutSession', $body + ['idempotency_key' => $key], 'Replayed an expired session; trying the next attempt.');
        }
        if (!isset($session['id'], $session['token']) || !is_string($session['token']) || $session['token'] === '') {
            throw new \InvalidArgumentException('CoolPay answered without a session token.');
        }
        Gateway::debug(
            $this->settings,
            'CreateCheckoutSession',
            $body + ['idempotency_key' => $key],
            ['id' => $session['id'], 'status' => $session['status'] ?? null, 'expires_at' => $session['expires_at'] ?? null],
            [$session['token']]
        );

        $this->store->save($invoiceId, $amount, $mode, $attempt, $session, $now);

        return $session['token'];
    }

    /**
     * Before a session is replaced (under 20 minutes left, or another amount): its bills stay payable until its own end,
     * so read it once. When it is completed, the customer already paid and must not get a new session; the callback
     * records the payment. A failed read creates the new session anyway (a second payment is flagged by the callback).
     */
    private function openSessionIsPaid(Client $client, int $invoiceId, string $mode, int $now): bool
    {
        $open = $this->store->latestOpen($invoiceId, $mode, $now);
        if ($open === null) {
            return false;
        }
        try {
            $read = $client->checkoutSessions->retrieve((string) $open->session_id);
        } catch (CoolPayException | \InvalidArgumentException $e) {
            Gateway::debug($this->settings, 'RetrieveCheckoutSession', ['id' => $open->session_id], $e->getMessage());

            return false;
        }
        Gateway::debug($this->settings, 'RetrieveCheckoutSession', ['id' => $open->session_id], ['status' => $read['status'] ?? null]);

        return ($read['status'] ?? null) === 'completed';
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    private function sessionBody(array $params, int $invoiceId, int $amount): array
    {
        $invoice = self::invoice($invoiceId);
        $number = isset($invoice['invoicenum']) && is_string($invoice['invoicenum']) && trim($invoice['invoicenum'], " \t\n\r\0\x0B") !== ''
            ? trim($invoice['invoicenum'], " \t\n\r\0\x0B")
            : (string) $invoiceId;

        $lines = [];
        foreach ($invoice['items']['item'] ?? [] as $item) {
            if (is_array($item)) {
                $lines[] = ['name' => (string) ($item['description'] ?? ''), 'qty' => 1, 'price' => $item['amount'] ?? null];
            }
        }

        $body = [
            'merchant_ref' => $this->settings->merchantRef($invoiceId),
            'amount' => $amount,
            'items' => CheckoutItems::build($lines, $amount, 0, 'Tagihan #' . $number),
            'expires_in' => $this->settings->lifetime(),
        ];

        $customer = self::customer(is_array($params['clientdetails'] ?? null) ? $params['clientdetails'] : []);
        if ($customer !== []) {
            $body['customer'] = $customer;
        }
        $methods = $this->settings->allowedMethods();
        if ($methods !== []) {
            $body['methods'] = $methods;
        }

        return $body;
    }

    /**
     * The invoice from the WHMCS local API (GetInvoice), or an empty array when it is not available.
     *
     * @return array<string, mixed>
     */
    private static function invoice(int $invoiceId): array
    {
        if (!function_exists('localAPI')) {
            return [];
        }
        $result = localAPI('GetInvoice', ['invoiceid' => $invoiceId]);

        return is_array($result) && ($result['result'] ?? '') === 'success' ? $result : [];
    }

    /**
     * @param array<string, mixed> $client
     * @return array<string, string>
     */
    private static function customer(array $client): array
    {
        $name = trim((string) ($client['firstname'] ?? ''), " \t\n\r\0\x0B") . ' ' . trim((string) ($client['lastname'] ?? ''), " \t\n\r\0\x0B");
        $name = trim($name, " \t\n\r\0\x0B");
        if ($name === '') {
            $name = trim((string) ($client['companyname'] ?? ''), " \t\n\r\0\x0B");
        }
        $name = trim((string) preg_replace('/\s+/u', ' ', $name), " \t\n\r\0\x0B");
        if (function_exists('mb_substr')) {
            $name = mb_substr($name, 0, 100, 'UTF-8');
        }

        $customer = [];
        if ($name !== '' && preg_match('//u', $name) === 1) {
            $customer['name'] = $name;
        }
        $email = trim((string) ($client['email'] ?? ''), " \t\n\r\0\x0B");
        if ($email !== '' && strlen($email) <= 254 && filter_var($email, FILTER_VALIDATE_EMAIL) !== false) {
            $customer['email'] = $email;
        }
        $phone = Phone::normalize((string) ($client['phonenumber'] ?? ''));
        if ($phone === null && isset($client['phonenumberformatted'])) {
            $phone = Phone::normalize(str_replace('.', '', (string) $client['phonenumberformatted']));
        }
        if ($phone !== null) {
            $customer['phone'] = $phone;
        }

        return $customer;
    }

    private function button(string $token, string $returnUrl, int $invoiceId): string
    {
        $successUrl = self::successUrl($returnUrl);
        $id = 'coolpay-pay-' . $invoiceId;
        $messages = [
            'script_error' => $this->lang->get('script_error'),
            'closed' => $this->lang->get('closed'),
            'paid' => $this->lang->get('paid'),
            'expired' => $this->lang->get('expired'),
        ];

        return '<div class="coolpay-pay" id="' . self::e($id) . '">'
            . '<button type="button" class="btn btn-success btn-lg coolpay-pay-button"'
            . ' data-coolpay-token="' . self::e($token) . '"'
            . ' data-coolpay-success-url="' . self::e($successUrl) . '"'
            . ' data-coolpay-messages="' . self::e((string) json_encode($messages, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) . '"'
            . '>' . self::e($this->lang->get('pay_now')) . '</button>'
            . '<p class="coolpay-pay-methods small text-muted" style="margin:8px 0 0">' . self::e($this->lang->get('methods')) . '</p>'
            . '<p class="coolpay-pay-status small" role="status" aria-live="polite" style="margin:8px 0 0" hidden></p>'
            . '</div>'
            . '<script src="' . self::e(Settings::jsBase() . '/v1/coolpay.js') . '"></script>'
            . '<script>' . self::script($id) . '</script>';
    }

    /** The invoice URL with paymentsuccess=true, or an empty string when WHMCS gave no usable return URL. */
    private static function successUrl(string $returnUrl): string
    {
        $returnUrl = trim($returnUrl, " \t\n\r\0\x0B");
        if (preg_match('#^https?://#i', $returnUrl) !== 1) {
            return '';
        }
        $returnUrl = (string) preg_replace('/([?&])paymentsuccess=[^&#]*&?/', '$1', $returnUrl);
        $returnUrl = rtrim($returnUrl, '?&');

        return $returnUrl . (strpos($returnUrl, '?') === false ? '?' : '&') . 'paymentsuccess=true';
    }

    /**
     * The button script. It only opens the popup and reloads the invoice page: WHMCS marks the invoice paid from
     * the signed server callback, never from this browser event.
     */
    private static function script(string $id): string
    {
        $js = <<<'JS'
(function () {
  var root = document.getElementById(__ID__);
  if (!root) return;
  var button = root.querySelector('.coolpay-pay-button');
  var status = root.querySelector('.coolpay-pay-status');
  var messages = {};
  try { messages = JSON.parse(button.getAttribute('data-coolpay-messages')) || {}; } catch (e) {}
  var leaving = false;
  function say(key) {
    status.textContent = messages[key] || '';
    status.hidden = !status.textContent;
  }
  function popupOpen() {
    return document.querySelector('iframe[title="Pembayaran CoolPay"]') !== null;
  }
  function reload() {
    if (leaving) return;
    leaving = true;
    var target = button.getAttribute('data-coolpay-success-url');
    var waited = 0;
    var timer = window.setInterval(function () {
      waited += 250;
      if (!popupOpen() || waited >= 10000) {
        window.clearInterval(timer);
        if (target && /^https?:\/\//i.test(target)) window.location.assign(target);
        else window.location.reload();
      }
    }, 250);
  }
  button.addEventListener('click', function () {
    if (leaving) return;
    if (!window.CoolPay || typeof window.CoolPay.pay !== 'function') { say('script_error'); return; }
    say('');
    window.CoolPay.pay(button.getAttribute('data-coolpay-token'), {
      onSuccess: function () { say('paid'); reload(); },
      onError: function (error) {
        if (error && error.code === 'checkout_session_closed') {
          if (error.status === 'completed') { say('paid'); reload(); } else { say('expired'); }
          return;
        }
        say('script_error');
      },
      onClose: function () { if (!leaving) say('closed'); }
    });
  });
})();
JS;

        return str_replace('__ID__', (string) json_encode($id, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT), $js);
    }

    /**
     * @param array<string, string> $replace
     */
    private function notice(string $key, array $replace = []): string
    {
        return '<div class="coolpay-pay-notice alert alert-warning" role="alert">' . self::e($this->lang->get($key, $replace)) . '</div>';
    }

    private function activity(string $message): void
    {
        if (function_exists('logActivity')) {
            logActivity('CoolPay: ' . $message);
        }
    }

    private static function rupiah(int $amount): string
    {
        return 'Rp ' . number_format($amount, 0, ',', '.');
    }

    private static function e(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
