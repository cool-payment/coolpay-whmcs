<?php

namespace CoolPay\Whmcs;

use CoolPay\Client;

/**
 * The gateway settings from getGatewayVariables() or the _link parameters, with the defaults and limits of this
 * module. Endpoints come from the COOLPAY_API_BASE and COOLPAY_JS_BASE constants (for testing against a CoolPay
 * development stack, defined in WHMCS configuration.php), otherwise production.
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

    /** @var array<string, mixed> */
    private $params;

    /**
     * @param array<string, mixed> $params
     */
    public function __construct(array $params)
    {
        $this->params = $params;
    }

    public function secretKey(): string
    {
        return $this->text('secretKey');
    }

    public function callbackSecret(): string
    {
        return $this->text('callbackSecret');
    }

    /** "sandbox" or "live" from the secret key prefix, or null when the key is missing or not a CoolPay key. */
    public function mode(): ?string
    {
        $key = $this->secretKey();
        if (strpos($key, 'cp_test_sk_') === 0) {
            return Client::MODE_SANDBOX;
        }
        if (strpos($key, 'cp_live_sk_') === 0) {
            return Client::MODE_LIVE;
        }

        return null;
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

    /** The merchant_ref prefix: letters, digits, ".", "_" and "-", at most 20 characters; otherwise "INV-". */
    public function prefix(): string
    {
        $value = $this->text('merchantRefPrefix');

        return preg_match('/^[A-Za-z0-9._-]{1,20}$/', $value) === 1 ? $value : self::DEFAULT_PREFIX;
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
        if (preg_match('/^[1-9]\d{0,9}$/', $digits) !== 1 || (int) $digits > 4294967295) {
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

    private static function constant(string $name, string $default): string
    {
        if (defined($name)) {
            $value = constant($name);
            if (is_string($value) && preg_match('#^https?://[^\s"\'<>]+$#', $value) === 1) {
                return rtrim($value, '/');
            }
        }

        return $default;
    }

    private function text(string $key): string
    {
        $value = $this->params[$key] ?? '';

        return is_scalar($value) ? trim((string) $value, " \t\n\r\0\x0B") : '';
    }
}
