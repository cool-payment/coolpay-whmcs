<?php

namespace CoolPay\Whmcs;

use CoolPay\Client;
use CoolPay\Http\TransportInterface;
use WHMCS\Database\Capsule;

/**
 * Builds the CoolPay client for this module.
 */
final class Gateway
{
    /**
     * Transport used instead of cURL or streams when set (tests only).
     *
     * @var TransportInterface|null
     */
    public static $transport = null;

    /**
     * @throws \InvalidArgumentException when the secret key is missing or malformed
     */
    public static function client(Settings $settings, string $whmcsVersion = ''): Client
    {
        $options = [
            'base_url' => Settings::apiBase(),
            // Only used inside a client's invoice page request (never in the callback): fail fast, no retries.
            'timeout' => 8,
            'connect_timeout' => 3,
            'max_retries' => 0,
            'app_info' => [
                'name' => 'CoolPay-WHMCS',
                'version' => Settings::VERSION,
                'platform' => 'WHMCS ' . ($whmcsVersion !== '' ? preg_replace('/[^0-9A-Za-z.\-]/', '', $whmcsVersion) : 'unknown'),
            ],
        ];
        if (self::$transport !== null) {
            $options['transport'] = self::$transport;
        }

        return new Client($settings->secretKey(), $options);
    }

    /**
     * The invoice's own currency code: the currency of the client it belongs to (WHMCS bills a client in one
     * currency). Not $params['currency'], which is the "Convert To For Processing" currency when that is set.
     */
    public static function invoiceCurrency(int $invoiceId): ?string
    {
        $currencyId = Capsule::table('tblinvoices')
            ->join('tblclients', 'tblclients.id', '=', 'tblinvoices.userid')
            ->where('tblinvoices.id', $invoiceId)
            ->value('tblclients.currency');
        $query = Capsule::table('tblcurrencies');
        $code = (int) $currencyId > 0
            ? $query->where('id', (int) $currencyId)->value('code')
            : $query->where('default', 1)->value('code');

        return is_string($code) && $code !== '' ? strtoupper($code) : null;
    }

    /**
     * Writes to the WHMCS Module Log (Utilities > Logs > Module Log, when module debug logging is on there) if
     * the "Debug log" setting is ticked. Secret values are masked by WHMCS through $replaceVars.
     *
     * @param mixed        $request
     * @param mixed        $response
     * @param list<string> $replaceVars
     */
    public static function debug(Settings $settings, string $action, $request, $response, array $replaceVars = []): void
    {
        if (!$settings->debug() || !function_exists('logModuleCall')) {
            return;
        }
        foreach ($settings->allSecrets() as $secret) {
            $replaceVars[] = $secret;
        }
        $replaceVars = array_values(array_filter($replaceVars, static function ($value) {
            return is_string($value) && strlen($value) >= 8;
        }));

        logModuleCall(Settings::MODULE, $action, $request, $response, '', $replaceVars);
    }
}
