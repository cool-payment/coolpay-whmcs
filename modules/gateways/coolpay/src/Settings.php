<?php

namespace CoolPay\Whmcs;

use CoolPay\Client;
use CoolPay\Webhook;

/**
 * The gateway settings from getGatewayVariables() or the _link parameters, with the defaults and limits of this
 * module. Endpoints come from the COOLPAY_API_BASE and COOLPAY_JS_BASE constants (for testing against a CoolPay
 * development stack, defined in WHMCS configuration.php; https, or http on localhost), otherwise production.
 *
 * The module keeps a sandbox pair and a live pair of keys (secret key + callback secret) and a "Test Mode" switch
 * that picks the active pair. Both callback secrets verify callbacks, because sandbox and live share one callback
 * URL and one ordered delivery queue: a callback of the inactive mode is answered 200 and ignored, never refused.
 */
final class Settings
{
    public const MODULE = 'coolpay';
    public const VERSION = '1.0.0';

    public const DEFAULT_API_BASE = 'https://api.coolpay.id';
    public const DEFAULT_JS_BASE = 'https://coolpay.id';

    public const DEFAULT_LIFETIME = 86400;
    public const MIN_LIFETIME = 3600;
    public const MAX_LIFETIME = 86400;

    public const DEFAULT_PREFIX = 'INV-';

    /** Config field names of the key pairs, and the prefixes each must have. */
    private const PAIRS = [
        Client::MODE_SANDBOX => [
            'secretKey' => ['sandboxSecretKey', 'cp_test_sk_'],
            'callbackSecret' => ['sandboxCallbackSecret', 'cp_test_whsec_'],
        ],
        Client::MODE_LIVE => [
            'secretKey' => ['liveSecretKey', 'cp_live_sk_'],
            'callbackSecret' => ['liveCallbackSecret', 'cp_live_whsec_'],
        ],
    ];

    /** @var array<string, mixed> */
    private $params;

    /**
     * @param array<string, mixed> $params
     */
    public function __construct(array $params)
    {
        $this->params = $params;
    }

    /** The mode picked with "Test Mode": sandbox when ticked, live otherwise. */
    public function activeMode(): string
    {
        $value = $this->params['testMode'] ?? '';

        return $value === 'on' || $value === '1' || $value === 1 || $value === true || $value === 'yes'
            ? Client::MODE_SANDBOX
            : Client::MODE_LIVE;
    }

    /** The secret key of the active mode, or '' when it is missing or not a key of that mode. */
    public function secretKey(): string
    {
        return $this->secretKeyFor($this->activeMode());
    }

    /** The callback secret of the active mode, or '' when it is missing or not a secret of that mode. */
    public function callbackSecret(): string
    {
        return $this->callbackSecretFor($this->activeMode());
    }

    /** The secret key of a mode, or '' when the field is empty or holds no key of that mode. */
    public function secretKeyFor(string $mode): string
    {
        return $this->pairValue($mode, 'secretKey');
    }

    /** The callback secret of a mode, or '' when the field is empty or holds no secret of that mode. */
    public function callbackSecretFor(string $mode): string
    {
        $secret = $this->pairValue($mode, 'callbackSecret');

        return $secret !== '' && Webhook::secretMode($secret) === $mode ? $secret : '';
    }

    /**
     * The active mode when its secret key is filled in correctly, otherwise null (checkout sessions cannot be
     * created).
     */
    public function mode(): ?string
    {
        return $this->secretKey() !== '' ? $this->activeMode() : null;
    }

    /**
     * Every usable callback secret, the active mode's first. Callbacks are verified against all of them.
     *
     * @return list<string>
     */
    public function callbackSecrets(): array
    {
        $active = $this->activeMode();
        $secrets = [];
        foreach ([$active, $active === Client::MODE_SANDBOX ? Client::MODE_LIVE : Client::MODE_SANDBOX] as $mode) {
            $secret = $this->callbackSecretFor($mode);
            if ($secret !== '') {
                $secrets[] = $secret;
            }
        }

        return $secrets;
    }

    /**
     * Every secret value in the settings as entered (also misplaced ones), to mask them in logs.
     *
     * @return list<string>
     */
    public function allSecrets(): array
    {
        $values = [];
        foreach (self::PAIRS as $fields) {
            foreach ($fields as $field) {
                $value = $this->text($field[0]);
                if ($value !== '') {
                    $values[] = $value;
                }
            }
        }

        return $values;
    }

    /**
     * Why the callback secret of a mode cannot be used, or null when it can: `empty`, `other_mode` (the other
     * mode's callback secret), `secret_key` (a secret key instead of a callback secret), or `malformed` (no
     * cp_test_whsec_/cp_live_whsec_ prefix, or whitespace inside). Never returns the value.
     */
    public function callbackSecretProblem(string $mode): ?string
    {
        if (!isset(self::PAIRS[$mode])) {
            return 'malformed';
        }
        $value = $this->text(self::PAIRS[$mode]['callbackSecret'][0]);
        if ($value === '') {
            return 'empty';
        }
        if ($this->callbackSecretFor($mode) !== '') {
            return null;
        }
        $secretMode = Webhook::secretMode($value);
        if ($secretMode !== null && $secretMode !== $mode) {
            return 'other_mode';
        }
        if (strpos($value, 'cp_test_sk_') === 0 || strpos($value, 'cp_live_sk_') === 0) {
            return 'secret_key';
        }

        return 'malformed';
    }

    /** The admin label of a mode's callback secret field, as in the gateway settings. */
    public static function callbackSecretLabel(string $mode): string
    {
        return 'Callback secret ' . ($mode === Client::MODE_LIVE ? 'live' : 'sandbox');
    }

    /**
     * Method codes from the "allowed methods" field ("qris, va_bca"), lower case, without duplicates; empty means
     * every method that CoolPay offers for the session.
     *
     * @return list<string>
     */
    public function allowedMethods(): array
    {
        $codes = [];
        foreach (preg_split('/[\s,;]+/', strtolower($this->text('allowedMethods'))) ?: [] as $code) {
            if (preg_match('/^[a-z0-9_]{2,50}$/', $code) === 1 && !in_array($code, $codes, true)) {
                $codes[] = $code;
            }
        }

        return array_slice($codes, 0, 20);
    }

    /** Session lifetime in seconds, between 3600 and 86400. */
    public function lifetime(): int
    {
        $value = $this->text('sessionLifetime');
        if ($value === '' || preg_match('/^\d+$/', $value) !== 1) {
            return self::DEFAULT_LIFETIME;
        }

        return max(self::MIN_LIFETIME, min(self::MAX_LIFETIME, (int) $value));
    }

    /** The merchant_ref prefix when it is valid (see validPrefix()), otherwise "INV-". */
    public function prefix(): string
    {
        $value = $this->text('merchantRefPrefix');

        return self::validPrefix($value) ? $value : self::DEFAULT_PREFIX;
    }

    /**
     * Letters, digits, ".", "_" and "-", at most 20 characters, ending with a character that is not a digit: with a
     * digit at the end, "INV1" + invoice 23 and "INV" + invoice 123 would give the same merchant_ref.
     */
    public static function validPrefix(string $value): bool
    {
        return preg_match('/^[A-Za-z0-9._-]{0,19}[A-Za-z._-]\z/', $value) === 1;
    }

    public function debug(): bool
    {
        $value = $this->params['debugLog'] ?? '';

        return $value === 'on' || $value === '1' || $value === 1 || $value === true || $value === 'yes';
    }

    /** The display name WHMCS gives the module ($params['name']), used as the Gateway Log label. */
    public function displayName(): string
    {
        $name = $this->text('name');

        return $name !== '' ? $name : 'CoolPay';
    }

    public function merchantRef(int $invoiceId): string
    {
        return $this->prefix() . $invoiceId;
    }

    /** The invoice ID in a merchant_ref of this module ("INV-123" gives 123), or null for any other value. */
    public function invoiceIdFromRef(string $merchantRef): ?int
    {
        $prefix = $this->prefix();
        if (strpos($merchantRef, $prefix) !== 0) {
            return null;
        }
        $digits = substr($merchantRef, strlen($prefix));
        // \z, not $: "$" would also accept a trailing newline.
        if (preg_match('/^[1-9][0-9]{0,9}\z/', $digits) !== 1 || (int) $digits > 4294967295) {
            return null;
        }

        return (int) $digits;
    }

    public static function apiBase(): string
    {
        return self::constant('COOLPAY_API_BASE', self::DEFAULT_API_BASE);
    }

    public static function jsBase(): string
    {
        return self::constant('COOLPAY_JS_BASE', self::DEFAULT_JS_BASE);
    }

    /**
     * A URL constant from configuration.php: https, or plain http only for localhost, 127.0.0.1 and ::1 (the
     * secret key travels with every API request). Anything else falls back to the production default.
     */
    private static function constant(string $name, string $default): string
    {
        $value = defined($name) ? self::baseUrl(constant($name)) : null;

        return $value ?? $default;
    }

    /** The URL without a trailing slash when it is https, or http on a loopback host; otherwise null. */
    public static function baseUrl($value): ?string
    {
        if (!is_string($value) || preg_match('#^(https?)://([^/\s"\'<>:@]+|\[[0-9a-fA-F:]+\])(:\d{1,5})?(/[^\s"\'<>]*)?$#i', $value, $match) !== 1) {
            return null;
        }
        if (strtolower($match[1]) !== 'https' && !Client::isLoopbackHost(strtolower($match[2]))) {
            return null;
        }

        return rtrim($value, '/');
    }

    private function pairValue(string $mode, string $kind): string
    {
        if (!isset(self::PAIRS[$mode][$kind])) {
            return '';
        }
        [$field, $prefix] = self::PAIRS[$mode][$kind];
        $value = $this->text($field);

        return strpos($value, $prefix) === 0 && strlen($value) > strlen($prefix) ? $value : '';
    }

    private function text(string $key): string
    {
        $value = $this->params[$key] ?? '';

        return is_scalar($value) ? trim((string) $value, " \t\n\r\0\x0B") : '';
    }
}
