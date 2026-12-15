<?php

/**
 * CoolPay payment gateway for WHMCS (third party gateway): the customer pays an invoice with QRIS or Virtual
 * Account in the CoolPay popup on the invoice page, and CoolPay's signed callback marks the invoice paid.
 *
 * @copyright 2026 PT Hobicode Teknologi Indonesia
 * @license   MIT
 */

use CoolPay\Whmcs\CheckoutLink;
use CoolPay\Whmcs\Lang;
use CoolPay\Whmcs\SessionStore;
use CoolPay\Whmcs\Settings;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

require_once __DIR__ . '/coolpay/bootstrap.php';

/**
 * @return array<string, mixed>
 */
function coolpay_MetaData()
{
    return [
        'DisplayName' => 'CoolPay',
        'APIVersion' => '1.1',
        'DisableLocalCreditCardInput' => true,
        'TokenisedStorage' => false,
    ];
}

/**
 * @return array<string, mixed>
 */
function coolpay_config()
{
    $callbackUrl = '/modules/gateways/callback/coolpay.php';
    if (class_exists('WHMCS\\Config\\Setting')) {
        $systemUrl = (string) \WHMCS\Config\Setting::getValue('SystemURL');
        if ($systemUrl !== '') {
            $callbackUrl = rtrim($systemUrl, '/') . $callbackUrl;
        }
    }
    $e = static function (string $text): string {
        return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    };

    return [
        'FriendlyName' => [
            'Type' => 'System',
            'Value' => 'CoolPay',
        ],
        'secretKey' => [
            'FriendlyName' => 'Secret key',
            'Type' => 'password',
            'Size' => '60',
            'Default' => '',
            'Description' => 'Kunci rahasia API dari Dashboard CoolPay, menu Integrasi: cp_test_sk_... untuk sandbox, cp_live_sk_... untuk live.',
        ],
        'callbackSecret' => [
            'FriendlyName' => 'Callback secret',
            'Type' => 'password',
            'Size' => '60',
            'Default' => '',
            'Description' => $e('Rahasia callback (cp_test_whsec_... atau cp_live_whsec_...). Isi URL callback di Dashboard CoolPay dengan: ' . $callbackUrl),
        ],
        'allowedMethods' => [
            'FriendlyName' => 'Metode yang diizinkan',
            'Type' => 'text',
            'Size' => '60',
            'Default' => '',
            'Description' => 'Kosongkan untuk semua metode. Atau isi kode metode dipisah koma, misalnya: qris, va_bca, va_mandiri, va_bni, va_bri, va_permata, va_cimb',
        ],
        'sessionLifetime' => [
            'FriendlyName' => 'Masa berlaku sesi (detik)',
            'Type' => 'text',
            'Size' => '10',
            'Default' => (string) Settings::DEFAULT_LIFETIME,
            'Description' => 'Bawaan 86400 (24 jam), paling sedikit 3600 (1 jam).',
        ],
        'merchantRefPrefix' => [
            'FriendlyName' => 'Awalan merchant_ref',
            'Type' => 'text',
            'Size' => '20',
            'Default' => Settings::DEFAULT_PREFIX,
            'Description' => 'Ditambah ID invoice, misalnya INV-123. Huruf, angka, titik, garis bawah, atau tanda minus, paling panjang 20. Jangan diubah selama masih ada invoice yang menunggu pembayaran.',
        ],
        'debugLog' => [
            'FriendlyName' => 'Debug log',
            'Type' => 'yesno',
            'Description' => 'Catat permintaan ke CoolPay di Module Log (kunci dan token disamarkan).',
        ],
    ];
}

/**
 * The payment button on the invoice page.
 *
 * @param array<string, mixed> $params
 * @return string
 */
function coolpay_link($params)
{
    $link = new CheckoutLink(new Settings($params), Lang::forParams($params), new SessionStore());

    return $link->render($params);
}
