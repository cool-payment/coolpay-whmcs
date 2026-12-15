<?php

/**
 * CoolPay callback for WHMCS. Set this URL as the callback URL in the CoolPay Dashboard:
 * https://<your WHMCS>/modules/gateways/callback/coolpay.php
 *
 * @copyright 2026 PT Hobicode Teknologi Indonesia
 * @license   MIT
 */

require_once __DIR__ . '/../../../init.php';
App::load_function('gateway');
App::load_function('invoice');
require_once __DIR__ . '/../coolpay/bootstrap.php';

use CoolPay\Whmcs\CallbackHandler;

$gatewayModuleName = basename(__FILE__, '.php');
$gatewayParams = getGatewayVariables($gatewayModuleName);

if (empty($gatewayParams['type'])) {
    // Not active: answer an error so CoolPay retries once the module is activated again.
    http_response_code(503);
    die('Module Not Activated');
}

$signature = isset($_SERVER['HTTP_X_COOLPAY_SIGNATURE']) && is_string($_SERVER['HTTP_X_COOLPAY_SIGNATURE'])
    ? $_SERVER['HTTP_X_COOLPAY_SIGNATURE']
    : null;
$rawBody = file_get_contents('php://input');

$handler = new CallbackHandler($gatewayModuleName, $gatewayParams);
$handler->handle(
    isset($_SERVER['REQUEST_METHOD']) ? (string) $_SERVER['REQUEST_METHOD'] : 'GET',
    is_string($rawBody) ? $rawBody : '',
    $signature
)->send();
